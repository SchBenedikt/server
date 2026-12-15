<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Server\Federation\Atproto\HandleVerifier;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/**
 * Handle verification is the member-facing proof that their AT Protocol
 * handle still resolves to their DID: either the DNS TXT record or the
 * well-known document is sufficient, and each check reports its own detail.
 */
final class AtprotoHandleVerifierTest extends TestCase
{
    private const DID = 'did:plc:alice123';
    private const HANDLE = 'alice.example.test';

    public function testDnsTxtMatchVerifiesWithoutHttp(): void
    {
        $verifier = new HandleVerifier(
            new FailingVerifierHttpClient(),
            null,
            static fn (string $host, int $type): array => $host === '_atproto.' . self::HANDLE && $type === DNS_TXT
                ? [['txt' => self::DID]]
                : [],
        );

        $result = $verifier->verify(self::HANDLE, self::DID);

        self::assertTrue($result['verified']);
        self::assertTrue($result['checks'][0]['ok']);
        self::assertFalse($result['checks'][1]['ok']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T/', $result['checked_at']);
        self::assertSame('_atproto.' . self::HANDLE, $result['checks'][0]['name']);
        self::assertSame(self::DID, $result['checks'][0]['expected']);
        self::assertSame(self::DID, $result['checks'][0]['observed']);
        self::assertSame('https://' . self::HANDLE . '/.well-known/atproto-did', $result['checks'][1]['url']);
        self::assertNull($result['checks'][1]['observed']);
    }

    public function testDidWebDidVerifiesThroughTheSameProofs(): void
    {
        // did:web identities prove handle ownership with the exact same DNS
        // TXT / well-known documents as did:plc; the verifier compares the
        // DID as an opaque string, so no method-specific branch exists.
        $did = 'did:web:alice.example.test';
        $verifier = new HandleVerifier(
            new FailingVerifierHttpClient(),
            null,
            static fn (string $host, int $type): array => $host === '_atproto.' . self::HANDLE && $type === DNS_TXT
                ? [['txt' => $did]]
                : [],
        );

        $result = $verifier->verify(self::HANDLE, $did);

        self::assertTrue($result['verified']);
        self::assertTrue($result['checks'][0]['ok']);
    }

    public function testWellKnownMatchVerifiesWhenDnsHasNoRecord(): void
    {
        $http = new ScriptedVerifierHttpClient([
            'https://' . self::HANDLE . '/.well-known/atproto-did' => new HttpResponse(200, [], self::DID . "\n"),
        ]);
        $verifier = new HandleVerifier($http, null, static fn (): array => []);

        $result = $verifier->verify(self::HANDLE, self::DID);

        self::assertTrue($result['verified']);
        self::assertFalse($result['checks'][0]['ok']);
        self::assertTrue($result['checks'][1]['ok']);
        self::assertSame(200, $result['checks'][1]['status']);
        self::assertSame(self::DID, $result['checks'][1]['observed']);
    }

    public function testMismatchedDocumentsDoNotVerify(): void
    {
        $http = new ScriptedVerifierHttpClient([
            'https://' . self::HANDLE . '/.well-known/atproto-did' => new HttpResponse(200, [], 'did:plc:someoneelse'),
        ]);
        $verifier = new HandleVerifier($http, null, static fn (): array => [['txt' => 'did:plc:someoneelse']]);

        $result = $verifier->verify(self::HANDLE, self::DID);

        self::assertFalse($result['verified']);
        self::assertFalse($result['checks'][0]['ok']);
        self::assertFalse($result['checks'][1]['ok']);
        self::assertSame('did:plc:someoneelse', $result['checks'][0]['observed']);
        self::assertSame('did:plc:someoneelse', $result['checks'][1]['observed']);
        self::assertSame(200, $result['checks'][1]['status']);
    }

    public function testTransportFailureIsReportedNotFatal(): void
    {
        $http = new ScriptedVerifierHttpClient([
            'https://' . self::HANDLE . '/.well-known/atproto-did' => new HttpClientException('connection refused'),
        ]);
        $verifier = new HandleVerifier($http, null, static fn (): array|false => false);

        $result = $verifier->verify(self::HANDLE, self::DID);

        self::assertFalse($result['verified']);
        self::assertStringContainsString('did not answer', $result['checks'][1]['detail']);
        self::assertNull($result['checks'][1]['status']);
        self::assertNull($result['checks'][1]['observed']);
    }

    public function testHttpErrorStatusIsReported(): void
    {
        $http = new ScriptedVerifierHttpClient([
            'https://' . self::HANDLE . '/.well-known/atproto-did' => new HttpResponse(404, [], ''),
        ]);
        $verifier = new HandleVerifier($http, null, static fn (): array => []);

        $result = $verifier->verify(self::HANDLE, self::DID);

        self::assertFalse($result['verified']);
        self::assertStringContainsString('HTTP 404', $result['checks'][1]['detail']);
        self::assertSame(404, $result['checks'][1]['status']);
        self::assertNull($result['checks'][1]['observed']);
    }
}

final class ScriptedVerifierHttpClient implements BoundedHttpClient
{
    /** @param array<string, HttpResponse|HttpClientException> $script */
    public function __construct(
        private readonly array $script,
    ) {
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
    ): HttpResponse {
        return $this->answer($url);
    }

    public function requestBounded(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
        int $maxBytes = 1_048_576,
        array $resolvedIps = [],
    ): HttpResponse {
        return $this->answer($url);
    }

    private function answer(string $url): HttpResponse
    {
        $next = $this->script[$url] ?? null;
        if ($next instanceof HttpClientException) {
            throw $next;
        }
        Assert::assertInstanceOf(HttpResponse::class, $next, 'No scripted response for ' . $url);

        return $next;
    }
}

final class FailingVerifierHttpClient implements HttpClient
{
    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
    ): HttpResponse {
        throw new HttpClientException('must not be called');
    }
}
