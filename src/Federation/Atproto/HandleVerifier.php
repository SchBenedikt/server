<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Atproto;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;

use function array_slice;
use function hash_equals;
use function implode;
use function is_array;
use function mb_strlen;
use function mb_substr;
use function strtolower;
use function trim;

/**
 * Live diagnostics for a member's own AT Protocol handle.
 *
 * The identity status endpoint already lists the DNS TXT record and the
 * well-known URL an operator must publish; this service actually performs
 * both lookups so a member can tell whether their handle still resolves to
 * their DID after a domain or DNS change. Either proof alone is sufficient
 * for the AppView, so `verified` is true when at least one check matches.
 * Each check includes the observed value (bounded) and HTTP status so an
 * operator can see why a proof failed without guessing.
 */
final class HandleVerifier
{
    private const TIMEOUT_SECONDS = 10;

    private const MAX_RESPONSE_BYTES = 4096;

    private const MAX_OBSERVED_LENGTH = 255;

    /**
     * @param null|\Closure(string, int): (array<int, array<string, mixed>>|false) $dnsLookup
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?FederationTargetGuard $guard,
        private readonly ?\Closure $dnsLookup = null,
        private readonly ?Clock $clock = null,
    ) {
    }

    /**
     * @return array{verified: bool, checked_at: string, checks: list<array{method: string, ok: bool, detail: string, observed: string|null, status?: int|null}>}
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

        return [
            'verified' => $verified,
            'checked_at' => Time::format(($this->clock ?? new SystemClock())->now()),
            'checks' => $checks,
        ];
    }

    /**
     * @return array{method: string, ok: bool, detail: string, name: string, expected: string, observed: string|null}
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
            return [
                'method' => 'dns_txt',
                'ok' => false,
                'detail' => 'The DNS lookup failed.',
                'name' => $name,
                'expected' => $expectedDid,
                'observed' => null,
            ];
        }
        if ($records === []) {
            return [
                'method' => 'dns_txt',
                'ok' => false,
                'detail' => 'No TXT record found at ' . $name . '.',
                'name' => $name,
                'expected' => $expectedDid,
                'observed' => null,
            ];
        }

        $observed = [];
        foreach ($records as $record) {
            $txt = is_array($record) ? trim((string) ($record['txt'] ?? '')) : '';
            if ($txt === '') {
                continue;
            }
            $observed[] = $txt;
            if (hash_equals($expectedDid, $txt)) {
                return [
                    'method' => 'dns_txt',
                    'ok' => true,
                    'detail' => 'TXT record matches the account DID.',
                    'name' => $name,
                    'expected' => $expectedDid,
                    'observed' => $txt,
                ];
            }
        }

        return [
            'method' => 'dns_txt',
            'ok' => false,
            'detail' => $observed === []
                ? 'The TXT record is empty.'
                : 'The TXT record does not match the account DID.',
            'name' => $name,
            'expected' => $expectedDid,
            'observed' => $observed === [] ? null : self::bound(implode(' | ', array_slice($observed, 0, 3))),
        ];
    }

    /**
     * @return array{method: string, ok: bool, detail: string, url: string, expected: string, observed: string|null, status: int|null}
     */
    private function wellKnownCheck(string $handle, string $expectedDid): array
    {
        $url = 'https://' . $handle . '/.well-known/atproto-did';

        $addresses = [];
        try {
            $addresses = $this->guard?->addressesFor($url) ?? [];
        } catch (RemoteFetchException $exception) {
            return [
                'method' => 'well_known',
                'ok' => false,
                'detail' => 'The handle domain is blocked: ' . $exception->getMessage(),
                'url' => $url,
                'expected' => $expectedDid,
                'observed' => null,
                'status' => null,
            ];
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
            return [
                'method' => 'well_known',
                'ok' => false,
                'detail' => 'The handle domain did not answer: ' . $exception->getMessage(),
                'url' => $url,
                'expected' => $expectedDid,
                'observed' => null,
                'status' => null,
            ];
        }

        if (!$response->isSuccessful()) {
            return [
                'method' => 'well_known',
                'ok' => false,
                'detail' => 'The well-known URL answered HTTP ' . $response->status . '.',
                'url' => $url,
                'expected' => $expectedDid,
                'observed' => self::bound(trim($response->body)),
                'status' => $response->status,
            ];
        }

        $body = trim($response->body);
        if ($body === '') {
            return [
                'method' => 'well_known',
                'ok' => false,
                'detail' => 'The well-known URL returned an empty body.',
                'url' => $url,
                'expected' => $expectedDid,
                'observed' => null,
                'status' => $response->status,
            ];
        }

        return [
            'method' => 'well_known',
            'ok' => hash_equals($expectedDid, $body),
            'detail' => hash_equals($expectedDid, $body)
                ? 'The well-known document matches the account DID.'
                : 'The well-known document does not match the account DID.',
            'url' => $url,
            'expected' => $expectedDid,
            'observed' => self::bound($body),
            'status' => $response->status,
        ];
    }

    private static function bound(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return mb_strlen($value) <= self::MAX_OBSERVED_LENGTH
            ? $value
            : mb_substr($value, 0, self::MAX_OBSERVED_LENGTH - 1) . '…';
    }
}
