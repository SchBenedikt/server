<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Atproto;

use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;

/**
 * Live diagnostics for a member's own AT Protocol handle.
 *
 * The identity status endpoint already lists the DNS TXT record and the
 * well-known URL an operator must publish; this service actually performs
 * both lookups so a member can tell whether their handle still resolves to
 * their DID after a domain or DNS change. Either proof alone is sufficient
 * for the AppView, so `verified` is true when at least one check matches.
 */
final class HandleVerifier
{
    private const TIMEOUT_SECONDS = 10;
    private const MAX_RESPONSE_BYTES = 4096;

    /**
     * @param null|\Closure(string, int): (array<int, array<string, mixed>>|false) $dnsLookup
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?FederationTargetGuard $guard,
        private readonly ?\Closure $dnsLookup = null,
    ) {
    }

    /**
     * @return array{verified: bool, checks: list<array{method: string, ok: bool, detail: string}>}
     */
    public function verify(string $handle, string $expectedDid): array
    {
        $handle = strtolower(trim($handle));
        $checks = [
            $this->dnsCheck($handle, $expectedDid),
            $this->wellKnownCheck($handle, $expectedDid),
        ];

        $verified = false;
        foreach ($checks as $check) {
            $verified = $verified || $check['ok'];
        }

        return ['verified' => $verified, 'checks' => $checks];
    }

    /**
     * @return array{method: string, ok: bool, detail: string}
     */
    private function dnsCheck(string $handle, string $expectedDid): array
    {
        $name = '_atproto.' . $handle;
        $lookup = $this->dnsLookup ?? static fn (string $host, int $type): array|false => dns_get_record($host, $type);

        try {
            $records = $lookup($name, DNS_TXT);
        } catch (\Throwable) {
            $records = false;
        }
        if ($records === false) {
            return ['method' => 'dns_txt', 'ok' => false, 'detail' => 'The DNS lookup failed.'];
        }
        if ($records === []) {
            return ['method' => 'dns_txt', 'ok' => false, 'detail' => 'No TXT record found at ' . $name . '.'];
        }

        foreach ($records as $record) {
            $txt = is_array($record) ? trim((string) ($record['txt'] ?? '')) : '';
            if ($txt !== '' && hash_equals($expectedDid, $txt)) {
                return ['method' => 'dns_txt', 'ok' => true, 'detail' => 'TXT record matches the account DID.'];
            }
        }

        return ['method' => 'dns_txt', 'ok' => false, 'detail' => 'The TXT record does not match the account DID.'];
    }

    /**
     * @return array{method: string, ok: bool, detail: string}
     */
    private function wellKnownCheck(string $handle, string $expectedDid): array
    {
        $url = 'https://' . $handle . '/.well-known/atproto-did';

        $addresses = [];
        try {
            $addresses = $this->guard?->addressesFor($url) ?? [];
        } catch (RemoteFetchException $exception) {
            return ['method' => 'well_known', 'ok' => false, 'detail' => 'The handle domain is blocked: ' . $exception->getMessage()];
        }

        try {
            if ($this->http instanceof BoundedHttpClient) {
                $response = $this->http->requestBounded(
                    'GET',
                    $url,
                    ['Accept' => 'text/plain'],
                    '',
                    self::TIMEOUT_SECONDS,
                    self::MAX_RESPONSE_BYTES,
                    $addresses,
                );
            } else {
                $response = $this->http->request('GET', $url, ['Accept' => 'text/plain'], '', self::TIMEOUT_SECONDS);
            }
        } catch (HttpClientException $exception) {
            return ['method' => 'well_known', 'ok' => false, 'detail' => 'The handle domain did not answer: ' . $exception->getMessage()];
        }

        if (!$response->isSuccessful()) {
            return ['method' => 'well_known', 'ok' => false, 'detail' => 'The well-known URL answered HTTP ' . $response->status . '.'];
        }

        $body = trim($response->body);
        if ($body === '') {
            return ['method' => 'well_known', 'ok' => false, 'detail' => 'The well-known URL returned an empty body.'];
        }

        return hash_equals($expectedDid, $body)
            ? ['method' => 'well_known', 'ok' => true, 'detail' => 'The well-known document matches the account DID.']
            : ['method' => 'well_known', 'ok' => false, 'detail' => 'The well-known document does not match the account DID.'];
    }
}
