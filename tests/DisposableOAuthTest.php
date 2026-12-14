<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Server\Federation\BlueskyAccounts;
use AlohaSocial\Server\Tests\Support\LoopbackPdsHttpClient;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

use function array_merge;
use function array_values;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt_array;
use function fclose;
use function file_get_contents;
use function http_build_query;
use function is_file;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_str;
use function parse_url;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function strrpos;
use function stream_socket_get_name;
use function stream_socket_server;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;

use const CURLINFO_RESPONSE_CODE;
use const CURLOPT_CONNECTTIMEOUT;
use const CURLOPT_CUSTOMREQUEST;
use const CURLOPT_HTTPHEADER;
use const CURLOPT_POSTFIELDS;
use const CURLOPT_RETURNTRANSFER;
use const CURLOPT_TIMEOUT;
use const CURLOPT_URL;
use const JSON_THROW_ON_ERROR;

/**
 * Feature tests for the AT Protocol OAuth legs that need a live
 * authorization server.
 *
 * `tests/Support/disposable-oauth-as.php` runs under `php -S` next to the
 * disposable PDS and answers PAR, the simulated consent redirect, the token
 * endpoint (authorization_code + single-use refresh rotation), revocation
 * and RFC 7591-style discovery over real HTTP. `LoopbackPdsHttpClient`
 * maps each https origin — the public AppView, plc.directory, the PDS and
 * the AS — onto its own loopback stub, so the whole OAuth handshake,
 * DPoP nonce challenge and grant revocation run through real sockets.
 *
 * Limits of the stub, by design: DPoP JWT signatures are decoded but not
 * verified, consent is a JSON answer instead of a browser redirect, and no
 * real IdP crypto or TLS is exercised.
 */
final class DisposableOAuthTest extends TestCase
{
    private const BROWSER_SESSION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    private TestServer $server;

    private BlueskyAccounts $bluesky;

    private string $pdsBase;

    private string $asBase;

    private string $pdsStateFile;

    private string $asStateFile;

    /** @var resource|null */
    private mixed $pdsProcess = null;

    /** @var resource|null */
    private mixed $asProcess = null;

    protected function setUp(): void
    {
        parent::setUp();

        $pdsPort = $this->freePort();
        $asPort = $this->freePort();
        $this->pdsBase = 'http://127.0.0.1:' . $pdsPort;
        $this->asBase = 'http://127.0.0.1:' . $asPort;
        $this->pdsStateFile = (string) tempnam(sys_get_temp_dir(), 'disposable-pds-');
        $this->asStateFile = (string) tempnam(sys_get_temp_dir(), 'disposable-as-');

        $root = dirname(__DIR__);
        $this->pdsProcess = $this->startStub('tests/Support/disposable-pds.php', $pdsPort, $this->pdsStateFile, 'DISPOSABLE_PDS_STATE', $root);
        $this->asProcess = $this->startStub('tests/Support/disposable-oauth-as.php', $asPort, $this->asStateFile, 'DISPOSABLE_OAUTH_AS_STATE', $root);

        $this->waitForStub($this->pdsBase . '/__pds__/state');
        $this->waitForStub($this->asBase . '/__as__/state');

        // The production guard insists on public DNS answers; the resolver
        // port reports them while the loopback client pins each connection
        // to the stub serving that origin.
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'public.api.bsky.app', 'plc.directory', 'pds.example.test', 'as.example.test' => ['93.184.216.34'],
                    default => [],
                };
            }
        };

        $http = new LoopbackPdsHttpClient([
            'public.api.bsky.app' => $this->pdsBase,
            'plc.directory' => $this->pdsBase,
            'pds.example.test' => $this->pdsBase,
            'as.example.test' => $this->asBase,
        ]);

        $this->server = new TestServer([], $http, $resolver);
        $this->server->createAccount('alice', 'alice@example.test');
        $this->bluesky = $this->server->runtime->federation->blueskyAccounts;
        $this->pdsConfig(['oauthAs' => 'https://as.example.test']);
    }

    protected function tearDown(): void
    {
        foreach ([$this->pdsProcess, $this->asProcess] as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        $this->pdsProcess = null;
        $this->asProcess = null;
        foreach ([$this->pdsStateFile, $this->asStateFile] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testOAuthCodeFlowRefreshAndRevocationOverRealHttp(): void
    {
        $authorizationUrl = $this->server->runtime->federation->atprotoOAuth->begin(
            'alice',
            self::BROWSER_SESSION,
            'alice.bsky.social',
        );

        self::assertStringStartsWith('https://as.example.test/authorize?', $authorizationUrl);
        self::assertStringContainsString('request_uri=', $authorizationUrl);

        // Discovery ran against both stubs: the PDS advertised the AS and the
        // AS answered its metadata document.
        self::assertContains('/.well-known/oauth-protected-resource', $this->requestPaths('pds'));
        self::assertContains('/.well-known/oauth-authorization-server', $this->requestPaths('as'));
        self::assertCount(1, $this->asRequestsTo('/par'));

        // The member's browser would now show the AS consent screen; the
        // stub's /authorize plays that role and returns the callback values.
        $query = [];
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
        self::assertIsString($query['client_id'] ?? null);
        self::assertIsString($query['request_uri'] ?? null);

        $consent = $this->as('GET', '/authorize?' . http_build_query([
            'client_id' => $query['client_id'],
            'request_uri' => $query['request_uri'],
            'did' => 'did:plc:alice123',
        ]));
        self::assertIsString($consent['code'] ?? null);

        $this->server->runtime->federation->atprotoOAuth->complete(
            'alice',
            self::BROWSER_SESSION,
            (string) $consent['state'],
            (string) $consent['code'],
            (string) $consent['iss'],
        );

        $status = $this->bluesky->status('alice');
        self::assertTrue($status['connected']);
        self::assertSame('oauth', $status['auth_method']);
        self::assertSame('did:plc:alice123', $status['did']);
        self::assertSame(['atproto'], $status['scopes']);
        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM atproto_oauth_flow',
        ));

        // The code exchange hit the token endpoint exactly once, as
        // authorization_code, with a DPoP proof attached.
        $tokenRequests = $this->asRequestsTo('/token');
        self::assertCount(1, $tokenRequests);
        self::assertSame('authorization_code', $tokenRequests[0]['grant_type']);
        self::assertTrue($tokenRequests[0]['dpop']);

        // Expire the access token: resolving must refresh through the AS,
        // rotating the single-use refresh token.
        $this->expireAccessToken('alice');
        $account = $this->bluesky->resolve('alice');
        self::assertNotNull($account);
        $firstAccess = $account->accessToken;

        $tokenRequests = $this->asRequestsTo('/token');
        self::assertCount(2, $tokenRequests);
        self::assertSame('refresh_token', $tokenRequests[1]['grant_type']);
        self::assertTrue($tokenRequests[1]['dpop']);

        // A second rotation proves the refreshed token was stored: the
        // consumed refresh token would be refused with invalid_grant.
        $this->expireAccessToken('alice');
        $rotated = $this->bluesky->resolve('alice');
        self::assertNotNull($rotated);
        self::assertNotSame($firstAccess, $rotated->accessToken);
        self::assertCount(3, $this->asRequestsTo('/token'));

        // Disconnect revokes the grant at the AS revocation endpoint before
        // the local rows disappear.
        self::assertTrue($this->bluesky->disconnect('alice'));

        $revocations = $this->asRequestsTo('/revoke');
        self::assertCount(1, $revocations);
        self::assertSame('refresh_token', $revocations[0]['token_type_hint']);
        self::assertTrue($revocations[0]['dpop']);
        self::assertStringStartsWith('as-refresh-', (string) $revocations[0]['token']);

        self::assertFalse($this->bluesky->status('alice')['connected']);
        self::assertNull($this->server->runtime->database->fetchOne(
            'SELECT * FROM atproto_oauth_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testOAuthDpopNonceChallengeIsRetriedOverRealHttp(): void
    {
        $this->asConfig(['requireDpopNonce' => true]);

        $authorizationUrl = $this->server->runtime->federation->atprotoOAuth->begin(
            'alice',
            self::BROWSER_SESSION,
            'alice.bsky.social',
        );

        // The first PAR attempt carried no nonce and was refused; the client
        // retried once with the challenged nonce and succeeded.
        self::assertCount(2, $this->asRequestsTo('/par'));
        self::assertStringStartsWith('https://as.example.test/authorize?', $authorizationUrl);

        $query = [];
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
        $consent = $this->as('GET', '/authorize?' . http_build_query([
            'client_id' => $query['client_id'],
            'request_uri' => $query['request_uri'],
        ]));
        $this->server->runtime->federation->atprotoOAuth->complete(
            'alice',
            self::BROWSER_SESSION,
            (string) $consent['state'],
            (string) $consent['code'],
            (string) $consent['iss'],
        );

        self::assertSame('oauth', $this->bluesky->status('alice')['auth_method']);
        // The token request reused the PAR-issued nonce, so it passed first try.
        self::assertCount(1, $this->asRequestsTo('/token'));

        // Revocation starts without a nonce and takes the same 401 retry.
        self::assertTrue($this->bluesky->disconnect('alice'));
        self::assertCount(2, $this->asRequestsTo('/revoke'));
    }

    public function testOAuthInvalidGrantDeactivatesTheConnection(): void
    {
        $this->oauthConnect();
        $this->expireAccessToken('alice');
        $this->asConfig(['invalidGrant' => true]);

        self::assertNull($this->bluesky->resolve('alice'));
        self::assertFalse($this->bluesky->status('alice')['connected']);
        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            'SELECT active FROM atproto_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testOAuthTransientAsFailureKeepsTheConnection(): void
    {
        $this->oauthConnect();
        $this->expireAccessToken('alice');
        $this->asConfig(['failures' => ['/token' => 503]]);

        self::assertNull($this->bluesky->resolve('alice'));
        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            'SELECT active FROM atproto_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
        self::assertTrue($this->bluesky->status('alice')['connected']);

        // Once the AS recovers, the stored refresh token still rotates.
        $this->asConfig(['failures' => []]);
        self::assertNotNull($this->bluesky->resolve('alice'));
        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            'SELECT active FROM atproto_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testOAuthRevocationFailureDoesNotBlockDisconnect(): void
    {
        $this->oauthConnect();
        $this->asConfig(['failures' => ['/.well-known/oauth-authorization-server' => 503, '/revoke' => 500]]);

        self::assertTrue($this->bluesky->disconnect('alice'));
        self::assertFalse($this->bluesky->status('alice')['connected']);
        self::assertNull($this->server->runtime->database->fetchOne(
            'SELECT * FROM atproto_oauth_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    // --- helpers ---------------------------------------------------------

    /**
     * Runs begin → simulated consent → complete and returns nothing; the
     * account is left OAuth-linked.
     */
    private function oauthConnect(): void
    {
        $authorizationUrl = $this->server->runtime->federation->atprotoOAuth->begin(
            'alice',
            self::BROWSER_SESSION,
            'alice.bsky.social',
        );
        $query = [];
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
        $consent = $this->as('GET', '/authorize?' . http_build_query([
            'client_id' => $query['client_id'],
            'request_uri' => $query['request_uri'],
        ]));
        $this->server->runtime->federation->atprotoOAuth->complete(
            'alice',
            self::BROWSER_SESSION,
            (string) $consent['state'],
            (string) $consent['code'],
            (string) $consent['iss'],
        );
    }

    private function startStub(string $router, int $port, string $stateFile, string $envName, string $root)
    {
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            array_merge((array) getenv(), [$envName => $stateFile]),
        );
        self::assertIsResource($process);

        return $process;
    }

    private function waitForStub(string $url): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $context = stream_context_create(['http' => ['timeout' => 1]]);
            $body = @file_get_contents($url, false, $context);
            if (is_string($body) && $body !== '') {
                return;
            }
            usleep(50_000);
        }
        self::fail('A disposable stub did not start: ' . $url);
    }

    private function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertNotFalse($server, $errorMessage);
        $name = stream_socket_get_name($server, false);
        self::assertIsString($name);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($server);

        return $port;
    }

    /** @param array<string, mixed> $config */
    private function pdsConfig(array $config): void
    {
        $this->pds('POST', '/__pds__/config', $config);
    }

    /** @param array<string, mixed> $config */
    private function asConfig(array $config): void
    {
        $this->as('POST', '/__as__/config', $config);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function pds(string $method, string $path, array $payload = []): array
    {
        return $this->control($this->pdsBase, $method, $path, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function as(string $method, string $path, array $payload = []): array
    {
        return $this->control($this->asBase, $method, $path, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function control(string $base, string $method, string $path, array $payload = []): array
    {
        $handle = curl_init($base . $path);
        self::assertNotFalse($handle);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $payload === [] ? null : json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        self::assertIsString($body);
        self::assertSame(200, $status, 'Stub control call failed: ' . $body);

        return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> */
    private function asRequests(): array
    {
        $data = $this->as('GET', '/__as__/requests');

        return $data['requests'];
    }

    /** @return list<string> */
    private function requestPaths(string $which): array
    {
        $requests = $which === 'as' ? $this->asRequests() : $this->pdsRequests();

        return array_map(
            static fn (array $entry): string => (string) ($entry['path'] ?? ''),
            $requests,
        );
    }

    /** @return list<array<string, mixed>> */
    private function asRequestsTo(string $needle): array
    {
        return array_values(array_filter(
            $this->asRequests(),
            static fn (array $entry): bool => str_contains((string) ($entry['path'] ?? ''), $needle),
        ));
    }

    /** @return list<array<string, mixed>> */
    private function pdsRequests(): array
    {
        $data = $this->pds('GET', '/__pds__/requests');

        return $data['requests'];
    }

    private function expireAccessToken(string $accountId): void
    {
        $this->server->runtime->database->execute(
            'UPDATE atproto_account SET expires_at = :expires_at WHERE account_id = :account_id',
            ['expires_at' => 1, 'account_id' => $accountId],
        );
    }
}
