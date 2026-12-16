<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Atproto\AllowAllAtprotoContent;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventKind;
use AlohaSocial\Core\Domain\Atproto\AtprotoRecordOperation;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollow;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Service\Atproto\AtprotoSyncService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Federation\Atproto\JetstreamEventSource;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

use function fclose;
use function fgets;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function stream_set_timeout;
use function strrpos;
use function substr;

/**
 * The Jetstream transport against a local relay fixture.
 *
 * A real public relay would make the test slow and flaky, so the fixture
 * implements the same WebSocket handshake and sends the same message shape.
 * That still covers the socket, the frame parser and the event normalizer.
 */
final class JetstreamEventSourceTest extends TestCase
{
    public function testPullReadsFilteredRelayMessagesAndAdvancesTheCursor(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $alice = $server->createAccount('alice');
        $now = Time::format($server->runtime->clock->now());

        $database->execute(
            'INSERT INTO social_following'
            . ' (id, local_user_id, actor_id, inbox_url, followed_at, state, follow_activity_id)'
            . " VALUES ('follow-1', :local, 'did:plc:ap-followed', 'https://remote.example/inbox', :now, 'accepted', NULL)",
            ['local' => $alice->id, 'now' => $now],
        );
        (new PdoAtprotoFollowRepository($database))->save(new AtprotoFollow(
            localUserId: $alice->id,
            accountDid: 'did:plc:localalice',
            subjectDid: 'did:plc:followed',
            rkey: '3kfollow',
            uri: 'at://did:plc:localalice/app.bsky.graph.follow/3kfollow',
            cid: 'bafyfollow',
            state: AtprotoFollow::ACTIVE,
            followedAt: $server->runtime->clock->now(),
        ));
        $database->execute(
            'INSERT INTO social_atproto_publication (local_user_id, account_did, post_id, rkey, uri, published_at)'
            . ' VALUES (:local, :did, :post, :rkey, :uri, :now)',
            [
                'local' => $alice->id,
                'did' => 'did:plc:local',
                'post' => 'post-1',
                'rkey' => '3klocal',
                'uri' => 'at://did:plc:local/app.bsky.feed.post/3klocal',
                'now' => $now,
            ],
        );

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '3', 'v2', '903'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);

            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );
            $page = $source->pull(null, 10);

            self::assertCount(3, $page->events);
            self::assertSame('903', $page->cursor);

            $post = null;
            $like = null;
            $identity = null;
            foreach ($page->events as $event) {
                if (($event->record['text'] ?? null) === 'Hello from Jetstream') {
                    $post = $event;
                }
                if ($event->collection === 'app.bsky.feed.like') {
                    $like = $event;
                }
                if ($event->kind === AtprotoEventKind::Account) {
                    $identity = $event;
                }
            }

            self::assertNotNull($post, 'The followed post was not delivered.');
            self::assertSame('did:plc:followed', $post->did);
            self::assertSame(900, $post->sequence);
            self::assertSame(intdiv(1_790_000_000_000_001, 1_000_000), $post->receivedAt->getTimestamp());
            self::assertSame(AtprotoRecordOperation::Create, $post->operation);
            self::assertSame('bafypost', $post->cid);
            self::assertSame('app.bsky.feed.post', $post->collection);

            self::assertNotNull($like, 'The like on a local record was not delivered.');
            self::assertSame(901, $like->sequence);
            self::assertSame('at://did:plc:local/app.bsky.feed.post/3klocal', $like->record['subject']['uri'] ?? null);

            self::assertNotNull($identity, 'The identity event was not delivered.');
            self::assertSame(903, $identity->sequence);
            self::assertSame('followed.test', $identity->handle);

            foreach ($page->events as $event) {
                self::assertNotSame('Spam from a stranger', $event->record['text'] ?? null);
            }

            // A replay after a reconnect must not create a second row and must
            // advance the same durable cursor instead of restarting.
            $sync = new AtprotoSyncService(
                $source,
                new PdoAtprotoInboundRepository($database),
                new AllowAllAtprotoContent(),
                $server->runtime->clock,
            );
            $first = $sync->sync(10);
            self::assertSame(3, $first->applied);
            self::assertFalse($first->reconcileRequired(), 'Filtered relay events must not look like missing source events.');

            $second = $sync->sync(10);
            self::assertLessThanOrEqual(1, $second->applied);
            self::assertGreaterThanOrEqual(2, $second->skipped);
            self::assertSame($first->checkpoint->cursor, $second->checkpoint->cursor);

            self::assertSame(1, (int) $database->fetchValue(
                'SELECT COUNT(*) FROM social_atproto_remote_record WHERE uri = :uri',
                ['uri' => 'at://did:plc:followed/app.bsky.feed.post/3kpost'],
            ));
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    public function testSilentRelayReturnsAtTheIdleDeadline(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $this->seedWatchedInstance($server);

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '1', 'silent'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);
            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );

            $started = microtime(true);
            $page = $source->pull('555', 10);
            $elapsed = microtime(true) - $started;

            // The two-second idle deadline ends the pull; returning only
            // after the old 15 s socket timeout would stall every worker
            // tick for the whole pull window on a silent relay.
            self::assertGreaterThanOrEqual(1.5, $elapsed, 'the pull must wait out the idle deadline');
            self::assertLessThan(8.0, $elapsed, 'the pull must not wait for the socket timeout');
            self::assertSame([], $page->events);
            self::assertSame('555', $page->cursor, 'a silent pull must not advance the cursor');
            self::assertFalse($page->hasMore);
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    public function testFrameDribbledAcrossSocketTimeoutsStillDelivers(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $this->seedWatchedInstance($server);

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '1', 'dribble'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);
            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );
            $page = $source->pull(null, 10);

            // The first frame pauses 1.5 s mid-payload (past a one-second
            // socket timeout); the drain must retry within its deadline
            // instead of aborting the pull at the first idle second.
            self::assertCount(3, $page->events, 'a dribbled frame must still complete and deliver');
            self::assertSame('903', $page->cursor);
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    /**
     * The follow/publication rows that make the fixture's messages wanted:
     * an AT-native follow of did:plc:followed plus a local publication the
     * fixture's like references.
     */
    private function seedWatchedInstance(TestServer $server): void
    {
        $database = $server->runtime->database;
        $alice = $server->createAccount('alice');
        $now = Time::format($server->runtime->clock->now());
        (new PdoAtprotoFollowRepository($database))->save(new AtprotoFollow(
            localUserId: $alice->id,
            accountDid: 'did:plc:localalice',
            subjectDid: 'did:plc:followed',
            rkey: '3kfollow',
            uri: 'at://did:plc:localalice/app.bsky.graph.follow/3kfollow',
            cid: 'bafyfollow',
            state: AtprotoFollow::ACTIVE,
            followedAt: $server->runtime->clock->now(),
        ));
        $database->execute(
            'INSERT INTO social_atproto_publication (local_user_id, account_did, post_id, rkey, uri, published_at)'
            . ' VALUES (:local, :did, :post, :rkey, :uri, :now)',
            [
                'local' => $alice->id,
                'did' => 'did:plc:local',
                'post' => 'post-1',
                'rkey' => '3klocal',
                'uri' => 'at://did:plc:local/app.bsky.feed.post/3klocal',
                'now' => $now,
            ],
        );
    }

    public function testOutdatedCursorInfoMarksThePageForReconciliation(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $alice = $server->createAccount('alice');
        (new PdoAtprotoFollowRepository($database))->save(new AtprotoFollow(
            localUserId: $alice->id,
            accountDid: 'did:plc:localalice',
            subjectDid: 'did:plc:followed',
            rkey: '3kfollow',
            uri: 'at://did:plc:localalice/app.bsky.graph.follow/3kfollow',
            cid: 'bafyfollow',
            state: AtprotoFollow::ACTIVE,
            followedAt: $server->runtime->clock->now(),
        ));

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '1', 'info'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);
            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );
            $page = $source->pull(null, 10);

            self::assertTrue($page->gapDetected);
            self::assertSame('903', $page->cursor);
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    public function testLikeOnPublicationOlderThanTheOldWatchCapIsDelivered(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $alice = $server->createAccount('alice');
        $now = Time::format($server->runtime->clock->now());

        // The fixture's like references this URI; bury it under 5,001 newer
        // publications so it fell outside the old LIMIT 5000 watch map.
        $database->transaction(function () use ($database, $alice, $now): void {
            $database->execute(
                'INSERT INTO social_atproto_publication (local_user_id, account_did, post_id, rkey, uri, published_at)'
                . ' VALUES (:local, :did, :post, :rkey, :uri, :now)',
                [
                    'local' => $alice->id,
                    'did' => 'did:plc:local',
                    'post' => 'post-old',
                    'rkey' => '3klocal',
                    'uri' => 'at://did:plc:local/app.bsky.feed.post/3klocal',
                    'now' => '2020-01-01T00:00:00Z',
                ],
            );
            for ($i = 0; $i < 5001; $i++) {
                $database->execute(
                    'INSERT INTO social_atproto_publication (local_user_id, account_did, post_id, rkey, uri, published_at)'
                    . ' VALUES (:local, :did, :post, :rkey, :uri, :now)',
                    [
                        'local' => $alice->id,
                        'did' => 'did:plc:local',
                        'post' => 'filler-' . $i,
                        'rkey' => sprintf('3k%011d', $i),
                        'uri' => 'at://did:plc:local/app.bsky.feed.post/' . sprintf('3k%011d', $i),
                        'now' => $now,
                    ],
                );
            }
        });

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '3', 'v2', '903'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);
            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );
            $page = $source->pull(null, 10);

            $like = null;
            foreach ($page->events as $event) {
                if ($event->collection === 'app.bsky.feed.like') {
                    $like = $event;
                }
            }
            self::assertNotNull($like, 'A like on an old local publication must not be filtered out by a watch cap.');
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    public function testTrickledHandshakeTimesOutInsteadOfHangingThePull(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $alice = $server->createAccount('alice');
        $now = Time::format($server->runtime->clock->now());
        $database->execute(
            'INSERT INTO social_following'
            . ' (id, local_user_id, actor_id, inbox_url, followed_at, state, follow_activity_id)'
            . " VALUES ('follow-1', :local, 'did:plc:followed', 'https://remote.example/inbox', :now, 'accepted', NULL)",
            ['local' => $alice->id, 'now' => $now],
        );

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '1', 'trickle'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);
            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );

            $started = microtime(true);
            try {
                $source->pull(null, 10);
                self::fail('A trickled handshake must time out, not hang the pull.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('handshake timed out', $exception->getMessage());
            }
            self::assertLessThan(20.0, microtime(true) - $started);
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    public function testFutureDatedRelayEventsAreDropped(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $alice = $server->createAccount('alice');
        $now = Time::format($server->runtime->clock->now());
        $database->execute(
            'INSERT INTO social_following'
            . ' (id, local_user_id, actor_id, inbox_url, followed_at, state, follow_activity_id)'
            . " VALUES ('follow-1', :local, 'did:plc:followed', 'https://remote.example/inbox', :now, 'accepted', NULL)",
            ['local' => $alice->id, 'now' => $now],
        );

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '1', 'future'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);
            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );
            $page = $source->pull(null, 10);

            // Every fixture message carries a year-9999 timestamp: all are
            // dropped at the source instead of poisoning the checkpoint.
            self::assertSame([], $page->events);
            self::assertSame('903', $page->cursor);
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    public function testPullFallsBackToLegacyTimestampWhenSequenceCursorIsMissing(): void
    {
        $server = new TestServer();
        $database = $server->runtime->database;
        $alice = $server->createAccount('alice');
        $now = Time::format($server->runtime->clock->now());
        $database->execute(
            'INSERT INTO social_following'
            . ' (id, local_user_id, actor_id, inbox_url, followed_at, state, follow_activity_id)'
            . " VALUES ('follow-1', :local, 'did:plc:ap-followed', 'https://remote.example/inbox', :now, 'accepted', NULL)",
            ['local' => $alice->id, 'now' => $now],
        );
        (new PdoAtprotoFollowRepository($database))->save(new AtprotoFollow(
            localUserId: $alice->id,
            accountDid: 'did:plc:localalice',
            subjectDid: 'did:plc:followed',
            rkey: '3kfollow',
            uri: 'at://did:plc:localalice/app.bsky.graph.follow/3kfollow',
            cid: 'bafyfollow',
            state: AtprotoFollow::ACTIVE,
            followedAt: $server->runtime->clock->now(),
        ));

        $port = $this->freePort();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/jetstream-server.php', (string) $port, '1', 'legacy'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $this->waitForFixture($pipes);
            $source = new JetstreamEventSource(
                'ws://127.0.0.1:' . $port . '/subscribe',
                $database,
                $server->runtime->clock,
            );
            $page = $source->pull(null, 10);

            self::assertSame('1700000000000004', $page->cursor);
            self::assertCount(2, $page->events);
            self::assertNull($page->events[0]->sequence);
            self::assertSame(1_700_000_000, $page->events[0]->receivedAt->getTimestamp());
        } finally {
            proc_terminate($process);
            @proc_close($process);
        }
    }

    /**
     * The fixture prints `ready` after binding, so the test never races the
     * process startup on a busy full-suite run.
     *
     * @param array<int, resource> $pipes
     */
    private function waitForFixture(array $pipes): void
    {
        self::assertArrayHasKey(1, $pipes);
        stream_set_timeout($pipes[1], 5);
        self::assertSame("ready\n", fgets($pipes[1]), 'The Jetstream fixture did not become ready.');
    }

    private function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
        self::assertIsResource($socket);

        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
