<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Server\Federation\BlueskyAccounts;
use AlohaSocial\Server\Federation\BlueskyException;
use AlohaSocial\Server\Tests\Support\LoopbackPdsHttpClient;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

use function count;
use function curl_exec;
use function curl_init;
use function curl_setopt_array;
use function file_get_contents;
use function filter_var;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function stream_socket_get_name;
use function stream_socket_server;
use function str_contains;
use function str_starts_with;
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
 * Feature tests for the Bluesky account legs that need a live PDS.
 *
 * `tests/Support/disposable-pds.php` runs under `php -S` as a real HTTP
 * peer implementing the XRPC endpoints `BlueskyAccounts` calls, and
 * `LoopbackPdsHttpClient` carries the mandatory-HTTPS AT Protocol URLs to it.
 * Unlike `BlueskyAccountTest`'s in-process fake, every assertion here goes
 * through an actual socket exchange, so request shape, auth headers and
 * error statuses are exercised end to end.
 */
final class DisposablePdsTest extends TestCase
{
    private const APP_PASSWORD = 'abcd-efgh-ijkl-mnop';

    private TestServer $server;

    private BlueskyAccounts $bluesky;

    private string $pdsBase;

    private string $stateFile;

    /** @var resource|null */
    private mixed $process = null;

    protected function setUp(): void
    {
        parent::setUp();

        $port = $this->freePort();
        $this->pdsBase = 'http://127.0.0.1:' . $port;
        $this->stateFile = (string) tempnam(sys_get_temp_dir(), 'disposable-pds-');

        $root = dirname(__DIR__);
        $this->process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, 'tests/Support/disposable-pds.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            array_merge((array) getenv(), ['DISPOSABLE_PDS_STATE' => $this->stateFile]),
        );
        self::assertIsResource($this->process);

        $this->waitForStub();

        // The production guard insists on public DNS answers; the resolver
        // port reports them while the loopback client pins the connection to
        // the stub, mirroring what a real deployment resolves to.
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'public.api.bsky.app', 'plc.directory', 'pds.example.test', 'pds-alt.example.test', 'carol.example.test' => ['93.184.216.34'],
                    default => [],
                };
            }
        };

        $this->server = new TestServer([], new LoopbackPdsHttpClient($this->pdsBase), $resolver);
        $this->server->createAccount('alice', 'alice@example.test');
        $this->server->createAccount('bob', 'bob@example.test');
        $this->bluesky = $this->server->runtime->federation->blueskyAccounts;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        if ($this->stateFile !== '' && is_file($this->stateFile)) {
            unlink($this->stateFile);
        }

        parent::tearDown();
    }

    public function testConnectRefreshAndDisconnectOverRealHttp(): void
    {
        $status = $this->bluesky->connect('alice', '@Alice.BSky.Social', self::APP_PASSWORD);

        self::assertTrue($status['connected']);
        self::assertSame('did:plc:alice123', $status['did']);
        self::assertSame('alice.bsky.social', $status['handle']);
        self::assertSame('https://pds.example.test', $status['pds_url']);

        // The stub saw the whole handshake: public AppView handle lookup, PLC
        // DID document and the PDS session creation.
        $paths = $this->requestPaths();
        self::assertContains('/xrpc/com.atproto.identity.resolveHandle', $paths);
        self::assertContains('/did:plc:alice123', $paths);
        self::assertContains('/xrpc/com.atproto.server.createSession', $paths);

        // Force the stored access token to look expired, then resolve: the
        // service must exchange the refresh token over HTTP and store the
        // rotated pair.
        $this->expireAccessToken('alice');
        $account = $this->bluesky->resolve('alice');
        self::assertNotNull($account);

        $refreshRequests = $this->requestsTo('refreshSession');
        self::assertCount(1, $refreshRequests);
        self::assertStringStartsWith('Bearer ', (string) $refreshRequests[0]['authorization']);

        // Refresh tokens are single-use on a real PDS: expiring again must
        // succeed with the rotated token, proving the new one was stored.
        $this->expireAccessToken('alice');
        self::assertNotNull($this->bluesky->resolve('alice'));
        self::assertCount(2, $this->requestsTo('refreshSession'));

        // Disconnect revokes the session server-side with the refresh token
        // before the local row disappears.
        self::assertTrue($this->bluesky->disconnect('alice'));
        $deletes = $this->requestsTo('deleteSession');
        self::assertCount(1, $deletes);
        self::assertStringStartsWith('Bearer ', (string) $deletes[0]['authorization']);
        self::assertNull($this->bluesky->resolve('alice'));
    }

    public function testRejectedRefreshDeactivatesTheConnection(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
        $this->expireAccessToken('alice');
        $this->pdsConfig(['failures' => ['com.atproto.server.refreshSession' => 401]]);

        self::assertNull($this->bluesky->resolve('alice'));
        self::assertFalse($this->bluesky->status('alice')['connected']);
        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            'SELECT active FROM atproto_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testTransientRefreshFailureKeepsTheConnection(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
        $this->expireAccessToken('alice');
        $this->pdsConfig(['failures' => ['com.atproto.server.refreshSession' => 503]]);

        self::assertNull($this->bluesky->resolve('alice'));
        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            'SELECT active FROM atproto_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
        self::assertTrue($this->bluesky->status('alice')['connected']);

        // Once the PDS recovers, the same stored refresh token still works.
        $this->pdsConfig(['failures' => []]);
        self::assertNotNull($this->bluesky->resolve('alice'));
        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            'SELECT active FROM atproto_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testAppPasswordCreateListAndRevoke(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);

        $created = $this->bluesky->createAppPassword('alice', 'phone');
        self::assertSame('phone', $created['name']);
        self::assertNotSame('', $created['password']);
        self::assertFalse($created['privileged']);

        $listed = $this->bluesky->appPasswords('alice');
        self::assertTrue($listed['supported']);
        self::assertCount(1, $listed['passwords']);
        self::assertSame('phone', $listed['passwords'][0]['name']);
        // The secret is only ever returned by create; listings carry metadata.
        self::assertArrayNotHasKey('password', $listed['passwords'][0]);

        $after = $this->bluesky->revokeAppPassword('alice', 'phone');
        self::assertTrue($after['supported']);
        self::assertSame([], $after['passwords']);
    }

    public function testPdsSessionsListsAndMarksTheCurrentSession(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
        // A second Bluesky identity on the same stub: DIDs are unique across
        // local accounts, so bob cannot share alice's.
        $this->pdsConfig([
            'users' => ['bob.bsky.social' => [
                'password' => self::APP_PASSWORD,
                'did' => 'did:plc:bob456',
                'handle' => 'bob.bsky.social',
            ]],
            'handles' => ['bob.bsky.social' => 'did:plc:bob456'],
        ]);
        $this->bluesky->connect('bob', 'bob.bsky.social', self::APP_PASSWORD);

        $sessions = $this->bluesky->pdsSessions('alice');
        self::assertTrue($sessions['supported']);
        self::assertCount(2, $sessions['sessions']);
        self::assertSame(1, count(array_filter(
            $sessions['sessions'],
            static fn (array $session): bool => $session['current'] === true,
        )));
        // Token material the PDS echoes back is used for marking only and is
        // never forwarded into the result.
        foreach ($sessions['sessions'] as $session) {
            self::assertArrayNotHasKey('accessJwt', $session);
            self::assertArrayNotHasKey('refreshJwt', $session);
        }
    }

    public function testUnsupportedPdsEndpointsReportUnsupported(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
        $this->pdsConfig(['failures' => [
            'com.atproto.server.listAppPasswords' => 501,
            'com.atproto.server.listSessions' => 404,
        ]]);

        self::assertSame(['supported' => false, 'passwords' => []], $this->bluesky->appPasswords('alice'));
        self::assertSame(['supported' => false, 'sessions' => []], $this->bluesky->pdsSessions('alice'));
    }

    public function testDiagnoseReportsHandleAndPdsDrift(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);

        $healthy = $this->bluesky->diagnose('alice');
        self::assertTrue($healthy['healthy']);
        self::assertTrue($healthy['handle_verified']);

        // The handle now resolves to a different DID: the stored connection
        // must be flagged, not silently trusted.
        $this->pdsConfig(['handles' => ['alice.bsky.social' => 'did:plc:someoneelse']]);
        $drifted = $this->bluesky->diagnose('alice');
        self::assertFalse($drifted['healthy']);
        self::assertFalse($drifted['handle_verified']);
        self::assertSame('bluesky_did_mismatch', $drifted['checks']['handle']['code']);

        // A handle the public AppView cannot resolve surfaces its own code.
        $this->pdsConfig(['failures' => ['com.atproto.identity.resolveHandle' => 400]]);
        $unknown = $this->bluesky->diagnose('alice');
        self::assertSame('bluesky_handle_unknown', $unknown['checks']['handle']['code']);
    }

    public function testConnectRejectsSessionForAnotherDid(): void
    {
        $this->pdsConfig(['sessionDidOverride' => 'did:plc:someoneelse']);

        try {
            $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
            self::fail('Expected a BlueskyException.');
        } catch (BlueskyException $exception) {
            self::assertSame('bluesky_identity_mismatch', $exception->errorCode);
        }
    }

    public function testConnectResolvesDidWebIdentityDocument(): void
    {
        $this->server->createAccount('carol', 'carol@example.test');
        $this->pdsConfig([
            'handles' => ['carol.example.test' => 'did:web:carol.example.test'],
            'didWebDoc' => [
                '@context' => ['https://www.w3.org/ns/did/v1'],
                'id' => 'did:web:carol.example.test',
                'service' => [[
                    'id' => '#atproto_pds',
                    'type' => 'AtprotoPersonalDataServer',
                    'serviceEndpoint' => 'https://pds.example.test',
                ]],
            ],
            'users' => ['carol.example.test' => [
                'password' => self::APP_PASSWORD,
                'did' => 'did:web:carol.example.test',
                'handle' => 'carol.example.test',
            ]],
        ]);

        $status = $this->bluesky->connect('carol', 'carol.example.test', self::APP_PASSWORD);

        self::assertTrue($status['connected']);
        self::assertSame('did:web:carol.example.test', $status['did']);
        self::assertSame('https://pds.example.test', $status['pds_url']);
        // The PDS was discovered through the did:web well-known document,
        // not through plc.directory.
        self::assertContains('/.well-known/did.json', $this->requestPaths());

        // Diagnostics re-resolve the same did:web document, so the PDS check
        // stays green while the handle keeps resolving.
        $diagnosis = $this->bluesky->diagnose('carol');
        self::assertTrue($diagnosis['healthy']);
        self::assertTrue($diagnosis['checks']['pds']['ok']);
    }

    public function testConnectRejectsDidWebIdentityWithoutDocument(): void
    {
        $this->server->createAccount('carol', 'carol@example.test');
        $this->pdsConfig([
            'handles' => ['carol.example.test' => 'did:web:carol.example.test'],
            'users' => ['carol.example.test' => [
                'password' => self::APP_PASSWORD,
                'did' => 'did:web:carol.example.test',
                'handle' => 'carol.example.test',
            ]],
        ]);

        try {
            $this->bluesky->connect('carol', 'carol.example.test', self::APP_PASSWORD);
            self::fail('Expected a BlueskyException.');
        } catch (BlueskyException $exception) {
            self::assertSame('bluesky_identity_unavailable', $exception->errorCode);
        }
    }

    public function testConnectRejectsBadCredentialsAndUnknownHandles(): void
    {
        try {
            $this->bluesky->connect('alice', 'alice.bsky.social', 'wrong-password');
            self::fail('Expected a BlueskyException.');
        } catch (BlueskyException $exception) {
            self::assertSame('bluesky_credentials_invalid', $exception->errorCode);
        }

        try {
            $this->bluesky->connect('alice', 'nobody.example.test', self::APP_PASSWORD);
            self::fail('Expected a BlueskyException.');
        } catch (BlueskyException $exception) {
            self::assertSame('bluesky_handle_unknown', $exception->errorCode);
        }
    }

    public function testSwitchingAccountsCleansUpThePreviousDidState(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
        $this->insertFollow('did:plc:alice123');
        $this->insertInteraction('did:plc:alice123', 'connected-like');
        $this->insertInteraction('did:plc:native', 'native-like');

        // The same handle now belongs to a different DID on a different PDS.
        $this->pdsConfig([
            'handles' => ['alice.bsky.social' => 'did:plc:alice456'],
            'didPds' => ['did:plc:alice456' => 'https://pds-alt.example.test'],
            'users' => ['alice.bsky.social' => [
                'password' => self::APP_PASSWORD,
                'did' => 'did:plc:alice456',
                'handle' => 'alice.bsky.social',
            ]],
        ]);

        $status = $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
        self::assertSame('did:plc:alice456', $status['did']);
        self::assertSame('https://pds-alt.example.test', $status['pds_url']);

        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            "SELECT COUNT(*) FROM social_atproto_follow WHERE local_user_id = 'alice' AND account_did = 'did:plc:alice123'",
        ));
        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            "SELECT COUNT(*) FROM social_atproto_interaction WHERE local_user_id = 'alice' AND account_did = 'did:plc:alice123'",
        ));
        // Rows belonging to identities that were never the connected Bluesky
        // account are untouched.
        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            "SELECT COUNT(*) FROM social_atproto_interaction WHERE local_user_id = 'alice' AND account_did = 'did:plc:native'",
        ));
    }

    public function testPds401DeactivatesTheConnection(): void
    {
        $this->bluesky->connect('alice', 'alice.bsky.social', self::APP_PASSWORD);
        $this->pdsConfig(['rejectAuth' => true]);

        try {
            $this->bluesky->appPasswords('alice');
            self::fail('Expected a BlueskyException.');
        } catch (BlueskyException $exception) {
            self::assertSame(409, $exception->status);
            self::assertSame('bluesky_session_expired', $exception->errorCode);
        }

        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            'SELECT active FROM atproto_account WHERE account_id = :id',
            ['id' => 'alice'],
        ));
    }

    // --- helpers ---------------------------------------------------------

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

    private function waitForStub(): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $context = stream_context_create(['http' => ['timeout' => 1]]);
            $body = @file_get_contents($this->pdsBase . '/__pds__/state', false, $context);
            if (is_string($body) && $body !== '') {
                return;
            }
            usleep(50_000);
        }
        self::fail('The disposable PDS did not start.');
    }

    /** @param array<string, mixed> $config */
    private function pdsConfig(array $config): void
    {
        $this->pds('POST', '/__pds__/config', $config);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function pds(string $method, string $path, array $payload = []): array
    {
        $handle = curl_init($this->pdsBase . $path);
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
        self::assertSame(200, $status, 'PDS control call failed: ' . $body);

        return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    }

    /** @return list<array{method: string, path: string, authorization: ?string}> */
    private function pdsRequests(): array
    {
        $data = $this->pds('GET', '/__pds__/requests');

        return $data['requests'];
    }

    /** @return list<string> */
    private function requestPaths(): array
    {
        return array_map(
            static fn (array $entry): string => $entry['path'],
            $this->pdsRequests(),
        );
    }

    /** @return list<array{method: string, path: string, authorization: ?string}> */
    private function requestsTo(string $needle): array
    {
        return array_values(array_filter(
            $this->pdsRequests(),
            static fn (array $entry): bool => str_contains($entry['path'], $needle),
        ));
    }

    private function expireAccessToken(string $accountId): void
    {
        $this->server->runtime->database->execute(
            'UPDATE atproto_account SET expires_at = :expires_at WHERE account_id = :account_id',
            ['expires_at' => 1, 'account_id' => $accountId],
        );
    }

    private function insertFollow(string $accountDid): void
    {
        $this->server->runtime->database->execute(
            'INSERT INTO social_atproto_follow'
            . ' (local_user_id, account_did, subject_did, rkey, uri, cid, state, followed_at)'
            . " VALUES ('alice', :did, 'did:plc:followed', '3kfollow',"
            . " 'at://" . $accountDid . "/app.bsky.graph.follow/3kfollow', 'bafyfollow', 'active', '2026-11-20T10:00:00Z')",
            ['did' => $accountDid],
        );
    }

    private function insertInteraction(string $accountDid, string $rkey): void
    {
        $this->server->runtime->database->execute(
            'INSERT INTO social_atproto_interaction'
            . ' (local_user_id, account_did, post_id, kind, rkey, uri, created_at)'
            . ' VALUES (:user, :did, :post, :kind, :rkey, :uri, :created)',
            [
                'user' => 'alice',
                'did' => $accountDid,
                'post' => hash('sha256', 'at://did:plc:remote/app.bsky.feed.post/post1'),
                'kind' => 'like',
                'rkey' => $rkey,
                'uri' => 'at://' . $accountDid . '/app.bsky.feed.like/' . $rkey,
                'created' => '2026-11-24T10:00:00Z',
            ],
        );
    }
}
