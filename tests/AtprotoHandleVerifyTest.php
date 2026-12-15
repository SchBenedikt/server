<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * GET /api/v1/host/atproto/identity/verify runs the live handle checks for
 * the signed-in member: the well-known document comes from the injected
 * HTTP client, the DNS TXT lookup runs against the real resolver and simply
 * reports whatever it finds.
 */
final class AtprotoHandleVerifyTest extends TestCase
{
    private TestServer $server;

    protected function setUp(): void
    {
        $this->server = new TestServer([
            'atproto_pds' => true,
            'atproto_pds_url' => 'https://social.example',
            'atproto_pds_handle_domain' => 'social.example',
            'atproto_plc_url' => 'https://plc.directory',
        ], new VerifyEndpointHttpClient([
            'https://alice.social.example/.well-known/atproto-did' => new HttpResponse(200, [], 'did:plc:test' . "\n"),
        ]), new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'alice.social.example' ? ['8.8.8.8'] : [];
            }
        });
        $this->server->createAccount('alice', 'alice@example.test');

        $this->server->runtime->database->execute(
            'INSERT INTO social_pds_identity'
            . ' (local_user_id, did, handle, signing_key_id, rotation_key_id, head_cid, head_rev, seq, created_at, updated_at)'
            . " VALUES ('alice', 'did:plc:test', 'alice.social.example', 'sign', 'rotate', NULL, NULL, 0,"
            . " '2026-11-18T10:00:00Z', '2026-11-18T10:00:00Z')",
        );
    }

    public function testVerifyReportsBothChecks(): void
    {
        $login = $this->server->signIn('alice');
        $response = $this->server->send('GET', '/api/v1/host/atproto/identity/verify', [
            'cookies' => $login['cookies'],
        ]);

        self::assertSame(200, $response->status, $response->body);
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('alice.social.example', $body['handle']);
        self::assertSame('did:plc:test', $body['did']);
        self::assertIsArray($body['checks']);
        self::assertCount(2, $body['checks']);
        self::assertContains('well_known', array_column($body['checks'], 'method'));
        self::assertContains('dns_txt', array_column($body['checks'], 'method'));
        // The well-known document matches; DNS for the fixture domain may or
        // may not exist, so `verified` follows whichever check succeeded.
        self::assertIsBool($body['verified']);
        self::assertTrue($body['verified']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T/', $body['checked_at']);
        self::assertArrayHasKey('verification', $body);
        self::assertSame('_atproto.alice.social.example', $body['verification']['dns_name']);
        self::assertSame('did:plc:test', $body['verification']['dns_value']);
        self::assertSame('https://alice.social.example/.well-known/atproto-did', $body['verification']['well_known_url']);
        $wellKnown = array_values(array_filter(
            $body['checks'],
            static fn (array $check): bool => $check['method'] === 'well_known',
        ))[0];
        self::assertSame(200, $wellKnown['status']);
        self::assertSame('did:plc:test', $wellKnown['observed']);
        self::assertSame('https://alice.social.example/.well-known/atproto-did', $wellKnown['url']);
    }

    public function testVerifyRequiresIdentity(): void
    {
        $this->server->createAccount('bob', 'bob@example.test');
        $login = $this->server->signIn('bob');
        $response = $this->server->send('GET', '/api/v1/host/atproto/identity/verify', [
            'cookies' => $login['cookies'],
        ]);

        self::assertSame(404, $response->status, $response->body);
    }

    public function testVerifyRequiresSignIn(): void
    {
        $response = $this->server->send('GET', '/api/v1/host/atproto/identity/verify');

        self::assertSame(401, $response->status, $response->body);
    }
}

final class VerifyEndpointHttpClient implements BoundedHttpClient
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
        $next = $this->script[$url] ?? new HttpResponse(404, [], '');
        if ($next instanceof HttpClientException) {
            throw $next;
        }

        return $next;
    }
}
