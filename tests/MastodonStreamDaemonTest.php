<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Platform\Events\StreamSubscription;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Auth\MastodonOAuthRepository;
use AlohaSocial\Server\Federation\Mastodon\MastodonStreamDaemon;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * Drives the real WebSocket daemon over loopback sockets: the test plays the
 * client, so masked frames, the upgrade handshake and the JSON subscribe
 * protocol are all exercised end to end.
 */
final class MastodonStreamDaemonTest extends TestCase
{
    private const OPCODE_TEXT = 0x1;

    private const OPCODE_CLOSE = 0x8;

    private const OPCODE_PING = 0x9;

    private const OPCODE_PONG = 0xA;

    /** @var array<int, string> */
    private array $buffers = [];

    /** @var list<resource> */
    private array $sockets = [];

    /** @var list<\Socket> */
    private array $importedSockets = [];

    protected function tearDown(): void
    {
        foreach ($this->importedSockets as $socket) {
            try {
                socket_close($socket);
            } catch (\Throwable) {
            }
        }
        $this->importedSockets = [];
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
        $this->sockets = [];
        $this->buffers = [];
    }

    public function testUpgradeRequiresTokenAndKnownStreamingPath(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice');

        // No credentials at all.
        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming?stream=user', null);
        self::assertSame(401, $status);

        // A valid token on a path outside the streaming surface.
        [$socket, $status] = $this->connect($daemon, '/api/v1/statuses', $token);
        self::assertSame(404, $status);

        // A plain GET without Upgrade headers is not a WebSocket request.
        $socket = $this->rawConnect($daemon);
        @fwrite($socket, "GET /api/v1/streaming HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer {$token}\r\n\r\n");
        $status = $this->readHttpStatus($socket, $daemon);
        self::assertSame(426, $status);
    }

    public function testOriginMustMatchTheInstanceOrigin(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice');

        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token, [
            'Origin: https://evil.example',
        ]);
        self::assertSame(403, $status);

        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token, [
            'Origin: http://localhost:3000',
        ]);
        self::assertSame(101, $status);
    }

    public function testSubscribeReceivesUpdateEnvelope(): void
    {
        [$server, $daemon] = $this->boot();
        $server->createAccount('bob');
        $token = $this->issueToken($server, 'alice', ['read', 'read:notifications']);

        [$socket] = $this->connect($daemon, '/api/v1/streaming', $token);
        $this->sendJson($socket, ['type' => 'subscribe', 'stream' => 'user']);
        $this->settle($daemon, 5);

        $post = $server->runtime->app->posts->create(new CreatePost('alice', 'streamed hello'));
        $frames = $this->collect($daemon, $socket, 1.5);
        $updates = array_values(array_filter($frames, static fn (string $frame): bool => str_contains($frame, '"event":"update"')));
        self::assertNotEmpty($updates, 'expected an update envelope, got: ' . implode(' | ', $frames));
        $envelope = json_decode($updates[0], true);
        self::assertSame(['user'], $envelope['stream']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $envelope['id']);
        $payload = json_decode((string) $envelope['payload'], true);
        self::assertSame($post->id, $payload['id']);
    }

    public function testLocalHashtagSubscriptionCanBeUnsubscribed(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice');

        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming', $token);
        self::assertSame(101, $status);
        $this->sendJson($socket, ['type' => 'subscribe', 'stream' => 'hashtag:local', 'tag' => '#Cats']);
        $this->settle($daemon, 5);

        $first = $server->runtime->app->posts->create(new CreatePost('alice', 'streamed #cats'));
        $frames = $this->collect($daemon, $socket, 1.0);
        $updates = array_values(array_filter($frames, static fn (string $frame): bool => str_contains($frame, '"event":"update"')));
        self::assertNotEmpty($updates, 'expected a local hashtag update, got: ' . implode(' | ', $frames));
        $envelope = json_decode($updates[0], true);
        self::assertSame(['hashtag:local'], $envelope['stream']);
        $payload = json_decode((string) $envelope['payload'], true);
        self::assertSame($first->id, $payload['id']);

        $server->runtime->app->posts->delete('alice', $first->id);
        $deleted = $this->collect($daemon, $socket, 1.0);
        self::assertNotEmpty(array_filter(
            $deleted,
            static fn (string $frame): bool => str_contains($frame, '"event":"delete"')
                && str_contains($frame, $first->id),
        ));

        $this->sendJson($socket, ['type' => 'unsubscribe', 'stream' => 'hashtag:local', 'tag' => 'cats']);
        $this->settle($daemon, 5);
        $server->runtime->app->posts->create(new CreatePost('alice', 'another #cats status'));
        $afterUnsubscribe = $this->collect($daemon, $socket, 0.1);
        self::assertSame([], array_values(array_filter(
            $afterUnsubscribe,
            static fn (string $frame): bool => str_contains($frame, '"event":"update"'),
        )));
    }

    public function testCursorReplaysOnlyEventsAfterTheCursor(): void
    {
        $server = new TestServer(['mastodon_api' => true]);
        $server->createAccount('alice');
        $first = $server->runtime->app->posts->create(new CreatePost('alice', 'first'));
        $broker = $server->runtime->app->eventBroker;
        self::assertNotNull($broker);
        $cursor = null;
        foreach ($broker->read(new StreamSubscription('alice', ['user']), null, 10) as $event) {
            if (($event->payload['status_id'] ?? null) === $first->id) {
                $cursor = $event->id;
            }
        }
        self::assertNotNull($cursor, 'the first post must have a stored stream event');
        $second = $server->runtime->app->posts->create(new CreatePost('alice', 'second'));

        $daemon = $this->makeDaemon($server);
        $token = $this->issueToken($server, 'alice');
        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming?stream=user&cursor=' . $cursor, $token);
        self::assertSame(101, $status);
        $frames = $this->collect($daemon, $socket, 1.5);
        $body = implode('', $frames);
        self::assertStringContainsString((string) $second->id, $body);
        self::assertStringNotContainsString((string) $first->id, $body);
    }

    public function testUnknownCursorProducesErrorEnvelope(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice');
        [$socket] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token);
        $this->sendJson($socket, [
            'type' => 'subscribe',
            'stream' => 'user',
            'cursor' => str_repeat('a', 24),
        ]);
        $frames = $this->collect($daemon, $socket, 1.0);
        $errors = array_values(array_filter($frames, static fn (string $frame): bool => str_contains($frame, '"event":"error"')));
        self::assertNotEmpty($errors, 'expected a cursor_expired error envelope');
        self::assertStringContainsString('cursor_expired', $errors[0]);
    }

    public function testRevokedTokenClosesTheConnection(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice');
        [$socket] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token);
        $this->settle($daemon, 3);
        self::assertTrue(is_resource($socket));

        $server->runtime->database->execute(
            'UPDATE mastodon_oauth_token SET revoked_at = :revoked_at WHERE access_hash = :access_hash',
            [
                'revoked_at' => Time::format($server->runtime->clock->now()),
                'access_hash' => hash('sha256', $token),
            ],
        );

        // The pump re-checks the grant on every drain, so the next poll closes.
        $closed = false;
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline && !$closed) {
            $daemon->tick(0.01);
            $closed = $this->socketClosed($socket);
            usleep(5_000);
        }
        self::assertTrue($closed, 'expected the daemon to close the revoked connection');
    }

    public function testHandshakeDatabaseFailureRefuses503AndDaemonSurvives(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice');
        $server->runtime->database->execute('DROP TABLE mastodon_oauth_token');

        // The auth lookup behind the handshake fails: refuse this client
        // fail-closed (503) instead of letting the exception kill tick()
        // and with it every other subscriber.
        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token);
        self::assertSame(503, $status);
        fclose($socket);

        // The daemon is still alive and ticking after the failure.
        $daemon->tick(0.01);
        [$socket2, $status2] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token);
        self::assertSame(503, $status2);
        fclose($socket2);
    }

    public function testFragmentedSubscribeMessageIsReassembled(): void
    {
        [$server, $daemon] = $this->boot();
        $server->createAccount('bob');
        $token = $this->issueToken($server, 'alice', ['read', 'read:notifications']);

        [$socket] = $this->connect($daemon, '/api/v1/streaming', $token);
        $this->sendFragmentedJson($socket, ['type' => 'subscribe', 'stream' => 'user']);
        $this->settle($daemon, 5);

        $server->runtime->app->posts->create(new CreatePost('alice', 'fragmented hello'));
        $frames = $this->collect($daemon, $socket, 1.5);
        $updates = array_values(array_filter($frames, static fn (string $frame): bool => str_contains($frame, '"event":"update"')));
        self::assertNotEmpty($updates, 'a fragmented subscribe must take effect like a single-frame one');
    }

    public function testPrivatePostNeverLeaksToAnotherAccountsStream(): void
    {
        [$server, $daemon] = $this->boot();
        $server->createAccount('bob');
        $aliceToken = $this->issueToken($server, 'alice');
        [$socket] = $this->connect($daemon, '/api/v1/streaming?stream=user', $aliceToken);
        $this->settle($daemon, 3);

        $server->runtime->app->posts->create(new CreatePost('bob', 'bob private stream'));
        $frames = $this->collect($daemon, $socket, 1.0);
        self::assertSame([], $frames, 'alice user stream must not see bob posts');
    }

    public function testUnsubscribeAndPingPong(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice');
        [$socket] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token);
        $this->settle($daemon, 3);

        $this->sendFrame($socket, self::OPCODE_PING, 'probe');
        $this->sendJson($socket, ['type' => 'ping']);
        $this->settle($daemon, 5);
        $frames = $this->collect($daemon, $socket, 0.5);
        $pongs = array_values(array_filter($frames, static fn (string $frame): bool => str_contains($frame, '"type":"pong"')));
        self::assertNotEmpty($pongs, 'expected a text pong');

        // WS-level ping must be answered with a pong frame.
        $this->sendFrame($socket, self::OPCODE_PING, '');
        $this->settle($daemon, 3);
        $opcode = $this->nextFrameOpcode($daemon, $socket, 1.0);
        self::assertSame(self::OPCODE_PONG, $opcode);

        $this->sendJson($socket, ['type' => 'unsubscribe', 'stream' => 'user']);
        $this->settle($daemon, 3);
        $server->runtime->app->posts->create(new CreatePost('alice', 'after unsubscribe'));
        $frames = $this->collect($daemon, $socket, 0.8);
        self::assertSame([], $frames, 'unsubscribed stream must stay silent');
    }

    public function testSlowConsumerIsDisconnected(): void
    {
        $server = new TestServer(['mastodon_api' => true]);
        $server->createAccount('alice');
        $daemon = $this->makeDaemon($server, outputLimitBytes: 1024, sendBufferBytes: 4096);
        $token = $this->issueToken($server, 'alice');
        [$socket] = $this->connect($daemon, '/api/v1/streaming?stream=public', $token);
        $this->shrinkReceiveBuffer($socket);
        $this->settle($daemon, 3);

        // Fill the tiny kernel buffers without the client ever reading; the
        // userspace output then grows past the cap and the daemon drops it.
        // Nothing may read the socket during this phase — reading is what a
        // consumer does, and it would relieve the backpressure being tested.
        for ($index = 0; $index < 150; ++$index) {
            $server->runtime->app->posts->create(new CreatePost('alice', 'filler ' . $index . ' ' . str_repeat('x', 300)));
            for ($tick = 0; $tick < 2; ++$tick) {
                $daemon->tick(0.01);
            }
        }
        $closed = false;
        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline && !$closed) {
            $daemon->tick(0.01);
            $closed = $this->socketClosed($socket);
            usleep(5_000);
        }
        self::assertTrue($closed, 'expected the daemon to drop the slow consumer');
    }

    public function testStopClosesClientsWithGoingAwayAndReleasesThePort(): void
    {
        [$server, $daemon] = $this->boot();
        $token = $this->issueToken($server, 'alice', ['read', 'read:notifications']);
        [$socket] = $this->connect($daemon, '/api/v1/streaming', $token);
        $this->sendJson($socket, ['type' => 'subscribe', 'stream' => 'user']);
        $this->settle($daemon, 3);
        $port = $daemon->port();

        // Signal-driven shutdown (bin/mastodon-stream.php wires SIGTERM and
        // SIGINT to stop()): run() must close clients with a 1001 frame and
        // release the listening socket instead of dying mid-frame.
        $daemon->stop();
        $daemon->run();

        $this->drainSocket($socket);
        $frame = $this->nextFrame($socket);
        self::assertNotNull($frame, 'client received no close frame on shutdown');
        self::assertSame(self::OPCODE_CLOSE, $frame[0]);
        self::assertStringContainsString('server shutting down', $frame[1]);

        $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
        self::assertFalse($probe, 'listening port was not released on shutdown');
    }

    public function testPerAddressConnectionLimit(): void
    {
        $server = new TestServer(['mastodon_api' => true]);
        $server->createAccount('alice');
        $daemon = $this->makeDaemon($server, maxPerAddress: 1);
        $token = $this->issueToken($server, 'alice');

        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token);
        self::assertSame(101, $status);
        [$socket, $status] = $this->connect($daemon, '/api/v1/streaming?stream=user', $token);
        self::assertSame(503, $status);
    }

    /** @return array{0: TestServer, 1: MastodonStreamDaemon} */
    private function boot(array $daemonOptions = []): array
    {
        $server = new TestServer(['mastodon_api' => true]);
        $server->createAccount('alice');

        return [$server, $this->makeDaemon($server, ...$daemonOptions)];
    }

    /** @param array<string, mixed> $options */
    private function makeDaemon(TestServer $server, ...$options): MastodonStreamDaemon
    {
        $options += ['pollIntervalMicroseconds' => 0];

        return new MastodonStreamDaemon($server->runtime, '127.0.0.1:0', ...$options);
    }

    private function issueToken(TestServer $server, string $accountId, array $scopes = ['read:statuses']): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $server->runtime->clock->now();
        (new MastodonOAuthRepository($server->runtime->database))->createToken(
            hash('sha256', $token),
            hash('sha256', bin2hex(random_bytes(32))),
            str_repeat('c', 64),
            $accountId,
            $scopes,
            Time::format($now),
            Time::format($now->modify('+1 hour')),
            Time::format($now->modify('+2 hours')),
        );

        return $token;
    }

    /**
     * Open a TCP connection and perform the WebSocket upgrade.
     *
     * @param list<string> $extraHeaders
     * @return array{0: resource, 1: int} socket and HTTP status (101 on success)
     */
    private function connect(MastodonStreamDaemon $daemon, string $path, ?string $token, array $extraHeaders = []): array
    {
        $socket = $this->rawConnect($daemon);
        $key = base64_encode(random_bytes(16));
        $request = "GET {$path} HTTP/1.1\r\n"
            . "Host: localhost:{$daemon->port()}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . ($token !== null ? "Authorization: Bearer {$token}\r\n" : '')
            . implode('', array_map(static fn (string $header): string => $header . "\r\n", $extraHeaders))
            . "\r\n";
        @fwrite($socket, $request);
        $status = $this->readHttpStatus($socket, $daemon);
        // Keep only bytes past the response head; anything already buffered
        // after it is the start of the WebSocket frame stream.
        $buffer = $this->buffers[(int) $socket] ?? '';
        $headEnd = strpos($buffer, "\r\n\r\n");
        if ($headEnd !== false) {
            $this->buffers[(int) $socket] = substr($buffer, $headEnd + 4);
        }

        return [$socket, $status];
    }

    private function rawConnect(MastodonStreamDaemon $daemon)
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $daemon->port(), $errno, $errorMessage, 5);
        self::assertIsResource($socket, 'cannot connect: ' . $errorMessage);
        // Back-to-back small frames (fragmented messages) would otherwise
        // stall ~40 ms on Nagle + delayed ACK and blur the test's timing.
        if (function_exists('socket_import_stream') && defined('IPPROTO_TCP') && defined('TCP_NODELAY')) {
            $native = @socket_import_stream($socket);
            if ($native !== false) {
                @socket_set_option($native, \IPPROTO_TCP, \TCP_NODELAY, true);
            }
        }
        stream_set_blocking($socket, false);
        $this->sockets[] = $socket;
        $this->buffers[(int) $socket] = '';

        return $socket;
    }

    /** Pump the daemon until the buffered HTTP response is complete. */
    private function readHttpStatus($socket, MastodonStreamDaemon $daemon): int
    {
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $daemon->tick(0.01);
            $this->drainSocket($socket);
            $buffer = $this->buffers[(int) $socket];
            if (preg_match('/^HTTP\/1\.1 (\d{3})/m', $buffer, $match) === 1) {
                return (int) $match[1];
            }
            usleep(2_000);
        }
        self::fail('timed out waiting for the WebSocket handshake response');
    }

    /** Run the daemon for a few ticks so queued work settles. */
    private function settle(MastodonStreamDaemon $daemon, int $ticks = 5): void
    {
        for ($index = 0; $index < $ticks; ++$index) {
            $daemon->tick(0.01);
            usleep(2_000);
        }
    }

    /**
     * Collect text frames for $seconds while pumping the daemon.
     *
     * @return list<string>
     */
    private function collect(MastodonStreamDaemon $daemon, $socket, float $seconds): array
    {
        $frames = [];
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $daemon->tick(0.01);
            $this->drainSocket($socket);
            while (($frame = $this->nextFrame($socket)) !== null) {
                if ($frame[0] === self::OPCODE_TEXT) {
                    $frames[] = $frame[1];
                }
            }
            usleep(2_000);
        }

        return $frames;
    }

    /** Opcode of the next complete frame, or null on timeout. */
    private function nextFrameOpcode(MastodonStreamDaemon $daemon, $socket, float $seconds): ?int
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $daemon->tick(0.01);
            $this->drainSocket($socket);
            $frame = $this->nextFrame($socket);
            if ($frame !== null) {
                return $frame[0];
            }
            usleep(2_000);
        }

        return null;
    }

    private function socketClosed($socket): bool
    {
        if (!is_resource($socket)) {
            return true;
        }
        $read = [$socket];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 200_000);
        if ($ready === false || $ready === 0) {
            return false;
        }
        $data = @fread($socket, 65_536);

        return $data === false || $data === '';
    }

    /** @param resource $socket */
    private function drainSocket($socket): void
    {
        $id = (int) $socket;
        while (is_resource($socket)) {
            $read = [$socket];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 0);
            if ($ready === false || $ready === 0) {
                break;
            }
            $data = @fread($socket, 65_536);
            if ($data === false || $data === '') {
                break;
            }
            $this->buffers[$id] = ($this->buffers[$id] ?? '') . $data;
        }
    }

    /**
     * Pop one complete server frame (server frames are unmasked).
     *
     * @param resource $socket
     * @return array{0: int, 1: string}|null
     */
    private function nextFrame($socket): ?array
    {
        $id = (int) $socket;
        $buffer = $this->buffers[$id] ?? '';
        if (strlen($buffer) < 2) {
            return null;
        }
        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        $opcode = $first & 0x0f;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7f;
        $offset = 2;
        if ($length === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }
            $length = (int) unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buffer) < 10) {
                return null;
            }
            $length = (int) unpack('J', substr($buffer, 2, 8))[1];
            $offset = 10;
        }
        if ($masked || strlen($buffer) < $offset + $length) {
            return null;
        }
        $payload = substr($buffer, $offset, $length);
        $this->buffers[$id] = substr($buffer, $offset + $length);

        return [$opcode, $payload];
    }

    /** Shrink the client kernel receive window so backpressure arrives fast. */
    private function shrinkReceiveBuffer($socket): void
    {
        $imported = @socket_import_stream($socket);
        if ($imported === false) {
            return;
        }
        @socket_set_option($imported, SOL_SOCKET, SO_RCVBUF, 4096);
        $this->importedSockets[] = $imported;
    }

    /** @param resource $socket */
    private function sendFrame($socket, int $opcode, string $payload, bool $fin = true): void
    {
        $mask = random_bytes(4);
        $length = strlen($payload);
        $first = ($fin ? 0x80 : 0) | $opcode;
        if ($length < 126) {
            $header = chr($first) . chr(0x80 | $length);
        } elseif ($length <= 65_535) {
            $header = chr($first) . chr(0x80 | 126) . pack('n', $length);
        } else {
            $header = chr($first) . chr(0x80 | 127) . pack('J', $length);
        }
        $masked = '';
        for ($index = 0; $index < $length; ++$index) {
            $masked .= $payload[$index] ^ $mask[$index % 4];
        }
        @fwrite($socket, $header . $mask . $masked);
    }

    /** @param resource $socket @param array<string, mixed> $message */
    private function sendJson($socket, array $message): void
    {
        $this->sendFrame($socket, self::OPCODE_TEXT, json_encode($message, JSON_THROW_ON_ERROR));
    }

    /** Sends one message as a fragmented TEXT + CONTINUATION pair. */
    private function sendFragmentedJson($socket, array $message): void
    {
        $payload = json_encode($message, JSON_THROW_ON_ERROR);
        $half = intdiv(strlen($payload), 2);
        $this->sendFrame($socket, self::OPCODE_TEXT, substr($payload, 0, $half), fin: false);
        $this->sendFrame($socket, 0x0, substr($payload, $half), fin: true);
    }
}
