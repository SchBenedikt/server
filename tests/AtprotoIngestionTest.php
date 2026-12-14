<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollow;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoSyncCheckpoint;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The host side of AT Protocol ingestion.
 *
 * The core stores raw records and tombstones; the reconciler is what makes
 * them visible as posts, reply counts and likes. These tests drive that
 * projection against the real schema, so a broken column or upsert fails here
 * instead of silently dropping a member's Bluesky interactions.
 */
final class AtprotoIngestionTest extends TestCase
{
    private TestServer $server;

    private Connection $db;

    private string $localDid;

    private string $localPostId;

    private string $localPostUri;

    private string $localUserId;

    protected function setUp(): void
    {
        $this->server = new TestServer(['atproto_jetstream' => 'wss://relay.example/subscribe']);
        $this->db = $this->server->runtime->database;

        $alice = $this->server->createAccount('alice');
        $this->localUserId = $alice->id;
        $post = $this->server->runtime->app->posts->create(
            new CreatePost($alice->id, 'A local post', Visibility::Public),
        );

        $this->localPostId = $post->id;
        $this->localDid = 'did:plc:localalice';
        $this->localPostUri = 'at://' . $this->localDid . '/app.bsky.feed.post/3klocalrecord';

        $now = Time::format($this->server->runtime->clock->now());
        $this->db->execute(
            'INSERT INTO social_following'
            . ' (id, local_user_id, actor_id, inbox_url, followed_at, state, follow_activity_id)'
            . " VALUES ('follow-1', :local, 'did:plc:followed', 'https://remote.example/inbox', :now, 'accepted', NULL)",
            ['local' => $alice->id, 'now' => $now],
        );
        $this->db->execute(
            'INSERT INTO social_atproto_publication (local_user_id, account_did, post_id, rkey, uri, published_at)'
            . ' VALUES (:local, :did, :post, :rkey, :uri, :now)',
            [
                'local' => $alice->id,
                'did' => 'did:plc:local',
                'post' => $post->id,
                'rkey' => '3klocalrecord',
                'uri' => $this->localPostUri,
                'now' => $now,
            ],
        );
    }

    public function testFollowedPostsRepliesAndLikesBecomeReadableSocialRows(): void
    {
        $this->record(
            'at://did:plc:followed/app.bsky.feed.post/3kpost',
            'did:plc:followed',
            'app.bsky.feed.post',
            '3kpost',
            ['text' => 'Hello from Bluesky', 'createdAt' => '2026-11-18T10:00:00.000Z'],
            1,
        );
        $unfollowedPostUri = 'at://did:plc:unfollowed/app.bsky.feed.post/3koriginal';
        $this->record(
            $unfollowedPostUri,
            'did:plc:unfollowed',
            'app.bsky.feed.post',
            '3koriginal',
            ['text' => 'An original from an unfollowed author', 'createdAt' => '2026-11-18T09:59:00.000Z'],
            0,
        );
        $this->record(
            'at://did:plc:fan/app.bsky.feed.like/3klike',
            'did:plc:fan',
            'app.bsky.feed.like',
            '3klike',
            [
                'subject' => ['uri' => $this->localPostUri, 'cid' => 'bafylocal'],
                'createdAt' => '2026-11-18T10:05:00.000Z',
            ],
            2,
        );
        $remoteRepostUri = 'at://did:plc:followed/app.bsky.feed.repost/3kboost';
        $this->record(
            $remoteRepostUri,
            'did:plc:followed',
            'app.bsky.feed.repost',
            '3kboost',
            [
                'subject' => ['uri' => $unfollowedPostUri, 'cid' => 'bafyoriginal'],
                'createdAt' => '2026-11-18T10:05:15.000Z',
            ],
            5,
        );
        $longReposterDid = 'did:web:' . str_repeat('a', 80);
        $this->record(
            'at://' . $longReposterDid . '/app.bsky.feed.repost/3krepost',
            $longReposterDid,
            'app.bsky.feed.repost',
            '3krepost',
            [
                'subject' => ['uri' => $this->localPostUri, 'cid' => 'bafylocal'],
                'createdAt' => '2026-11-18T10:05:30.000Z',
            ],
            3,
        );
        $this->record(
            'at://did:plc:fan/app.bsky.feed.post/3kreply',
            'did:plc:fan',
            'app.bsky.feed.post',
            '3kreply',
            [
                'text' => 'A reply from Bluesky',
                'createdAt' => '2026-11-18T10:06:00.000Z',
                'reply' => [
                    'parent' => ['uri' => $this->localPostUri, 'cid' => 'bafylocal'],
                    'root' => ['uri' => $this->localPostUri, 'cid' => 'bafylocal'],
                ],
            ],
            4,
        );

        $reconciler = $this->server->runtime->federation->atprotoReconciler;
        self::assertNotNull($reconciler);

        $result = $reconciler->run();
        self::assertGreaterThanOrEqual(3, $result['projected']);

        $post = $this->db->fetchOne(
            'SELECT content, deleted_at, actor_id FROM social_remote_post WHERE activity_id = :uri',
            ['uri' => 'at://did:plc:followed/app.bsky.feed.post/3kpost'],
        );
        self::assertNotNull($post);
        self::assertSame('Hello from Bluesky', $post['content']);
        self::assertNull($post['deleted_at']);
        self::assertSame('did:plc:followed', $post['actor_id']);

        $remoteBoost = $this->db->fetchOne(
            'SELECT object_id, object_author_id, actor_id, kind, content, deleted_at'
            . ' FROM social_remote_post WHERE activity_id = :uri',
            ['uri' => $remoteRepostUri],
        );
        self::assertNotNull($remoteBoost, 'A followed reposter makes an unfollowed author post visible in the home feed.');
        self::assertSame($unfollowedPostUri, $remoteBoost['object_id']);
        self::assertSame('did:plc:unfollowed', $remoteBoost['object_author_id']);
        self::assertSame('did:plc:followed', $remoteBoost['actor_id']);
        self::assertSame('boost', $remoteBoost['kind']);
        self::assertSame('An original from an unfollowed author', $remoteBoost['content']);
        self::assertNull($remoteBoost['deleted_at']);

        $home = $this->server->runtime->app->timelines->home($this->localUserId, 20);
        $boostEntries = array_values(array_filter($home, static fn ($entry): bool => $entry->id === $remoteRepostUri));
        self::assertCount(1, $boostEntries);
        self::assertSame('did:plc:followed', $boostEntries[0]->boostedBy);

        $interactions = $this->server->runtime->interactions->forPosts([$this->localPostId], null)[$this->localPostId];
        self::assertSame(1, $interactions['favourites_count']);
        self::assertSame(1, $interactions['reblogs_count']);
        self::assertSame(1, $interactions['replies_count']);

        $reconciler->run();
        $replayed = $this->server->runtime->interactions->forPosts([$this->localPostId], null)[$this->localPostId];
        self::assertSame(1, $replayed['favourites_count'], 'Replaying an AT record must not inflate the like count.');
        self::assertSame(1, $replayed['reblogs_count'], 'Replaying an AT record must not inflate the repost count.');

        // The same rows the timeline hydrator reads.
        $response = $this->server->send('GET', '/api/v1/host/posts', [
            'query' => ['ids' => 'at://did:plc:followed/app.bsky.feed.post/3kpost'],
        ]);
        self::assertSame(200, $response->status);
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Hello from Bluesky', $body['posts']['at://did:plc:followed/app.bsky.feed.post/3kpost']['content'] ?? null);
        self::assertTrue($body['posts']['at://did:plc:followed/app.bsky.feed.post/3kpost']['is_remote'] ?? false);

        // A tombstone removes exactly what its record created. The core
        // inbound store re-saves the row with the delete event's (higher)
        // sequence, which is what advances the reconciler past it — mirror
        // that here instead of flipping `deleted` in place.
        $this->db->execute(
            "UPDATE social_atproto_remote_record SET deleted = 1, sequence = sequence + 100000 WHERE collection IN ('app.bsky.feed.like', 'app.bsky.feed.repost', 'app.bsky.feed.post')",
        );
        $removed = $reconciler->run();
        self::assertGreaterThanOrEqual(2, $removed['removed']);

        $interactions = $this->server->runtime->interactions->forPosts([$this->localPostId], null)[$this->localPostId];
        self::assertSame(0, $interactions['favourites_count']);
        self::assertSame(0, $interactions['reblogs_count']);
        self::assertSame(0, $interactions['replies_count']);

        $deleted = $this->db->fetchValue(
            'SELECT deleted_at FROM social_remote_post WHERE activity_id = :uri',
            ['uri' => 'at://did:plc:followed/app.bsky.feed.post/3kpost'],
        );
        self::assertNotNull($deleted);
        $deletedRepost = $this->db->fetchValue(
            'SELECT deleted_at FROM social_remote_post WHERE activity_id = :uri',
            ['uri' => $remoteRepostUri],
        );
        self::assertNotNull($deletedRepost);
    }

    public function testMirroredLocalLikeAndRepostEchoesDoNotDoubleLocalCounts(): void
    {
        $this->server->runtime->interactions->like($this->localUserId, $this->localPostId);
        $this->server->runtime->app->boosts?->boost($this->localUserId, $this->localPostId);
        $now = Time::format($this->server->runtime->clock->now());
        $this->db->execute(
            'INSERT INTO atproto_account'
            . ' (account_id, did, handle, pds_url, access_token, refresh_token, expires_at, active, created_at, updated_at)'
            . ' VALUES (:account_id, :did, :handle, :pds_url, :access_token, :refresh_token, 0, 1, :created_at, :updated_at)',
            [
                'account_id' => $this->localUserId,
                'did' => $this->localDid,
                'handle' => 'localalice.example',
                'pds_url' => 'https://pds.example',
                'access_token' => 'sealed-access-token',
                'refresh_token' => 'sealed-refresh-token',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
        $this->record(
            'at://' . $this->localDid . '/app.bsky.feed.like/3klikeecho',
            $this->localDid,
            'app.bsky.feed.like',
            '3klikeecho',
            [
                'subject' => ['uri' => $this->localPostUri, 'cid' => 'bafylocal'],
                'createdAt' => '2026-11-18T10:05:00.000Z',
            ],
            1,
        );
        $this->record(
            'at://' . $this->localDid . '/app.bsky.feed.repost/3krepostecho',
            $this->localDid,
            'app.bsky.feed.repost',
            '3krepostecho',
            [
                'subject' => ['uri' => $this->localPostUri, 'cid' => 'bafylocal'],
                'createdAt' => '2026-11-18T10:05:00.000Z',
            ],
            2,
        );
        // The account may be disconnected after it wrote the records. The
        // interaction ledger remains the durable association with this DID.
        $this->db->execute('DELETE FROM atproto_account WHERE account_id = :account_id', [
            'account_id' => $this->localUserId,
        ]);
        $this->db->execute(
            'INSERT INTO social_atproto_interaction'
            . ' (local_user_id, account_did, post_id, kind, rkey, uri, created_at)'
            . ' VALUES (:user_id, :did, :post_id, :kind, :rkey, :uri, :created_at)',
            [
                'user_id' => $this->localUserId,
                'did' => $this->localDid,
                'post_id' => $this->localPostId,
                'kind' => 'like',
                'rkey' => '3klikeecho',
                'uri' => 'at://' . $this->localDid . '/app.bsky.feed.like/3klikeecho',
                'created_at' => $now,
            ],
        );

        $this->server->runtime->federation->atprotoReconciler?->run();

        $interactions = $this->server->runtime->interactions->forPosts([$this->localPostId], null)[$this->localPostId];
        self::assertSame(1, $interactions['favourites_count']);
        self::assertSame(1, $interactions['reblogs_count']);
        self::assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM social_reaction WHERE activity_id = :uri',
            ['uri' => 'at://' . $this->localDid . '/app.bsky.feed.like/3klikeecho'],
        ));
        self::assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM social_boost WHERE id = :id',
            ['id' => 'atp_' . substr(hash('sha256', 'at://' . $this->localDid . '/app.bsky.feed.repost/3krepostecho'), 0, 32)],
        ));
    }

    public function testAtprotoFeedInteractionsRequireAValidFollowAndUnblockedRecord(): void
    {
        $session = $this->server->signIn('alice');
        $uri = 'at://did:plc:followed/app.bsky.feed.post/3kinteract';
        $this->record(
            $uri,
            'did:plc:followed',
            'app.bsky.feed.post',
            '3kinteract',
            ['text' => 'A valid synced post', 'createdAt' => '2026-11-18T10:00:00.000Z'],
            20,
        );
        $now = $this->server->runtime->clock->now();
        (new PdoAtprotoInboundRepository($this->db))->saveAccount(new AtprotoRemoteAccount(
            source: 'jetstream',
            did: 'did:plc:followed',
            handle: 'followed.example',
            status: AtprotoAccountStatus::Active,
            active: true,
            updatedAt: $now,
        ));
        (new PdoAtprotoFollowRepository($this->db))->save(new AtprotoFollow(
            localUserId: $this->localUserId,
            accountDid: 'did:plc:localalice',
            subjectDid: 'did:plc:followed',
            rkey: '3kfollow',
            uri: 'at://did:plc:localalice/app.bsky.graph.follow/3kfollow',
            cid: 'bafyfollow',
            state: AtprotoFollow::ACTIVE,
            followedAt: $now,
        ));

        $response = $this->server->send('GET', '/api/v1/host/interactions', [
            'cookies' => $session['cookies'],
            'query' => ['ids' => $uri],
        ]);
        self::assertSame(200, $response->status);
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey($uri, $body['interactions']);

        $this->db->execute(
            'INSERT INTO social_block (id, local_user_id, actor_id, blocked_at)'
            . ' VALUES (:id, :user, :actor, :at)',
            [
                'id' => 'block-followed',
                'user' => $this->localUserId,
                'actor' => 'https://bsky.app/profile/did:plc:followed',
                'at' => Time::format($now),
            ],
        );
        $blocked = $this->server->send('GET', '/api/v1/host/interactions', [
            'cookies' => $session['cookies'],
            'query' => ['ids' => $uri],
        ]);
        $blockedBody = json_decode($blocked->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey($uri, $blockedBody['interactions']);
    }

    public function testUnrelatedRecordsAreNotStoredAsPosts(): void
    {
        $this->record(
            'at://did:plc:stranger/app.bsky.feed.post/3kother',
            'did:plc:stranger',
            'app.bsky.feed.post',
            '3kother',
            ['text' => 'Not followed', 'createdAt' => '2026-11-18T10:00:00.000Z'],
            1,
        );

        $this->server->runtime->federation->atprotoReconciler?->run();

        self::assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM social_remote_post WHERE activity_id = :uri',
            ['uri' => 'at://did:plc:stranger/app.bsky.feed.post/3kother'],
        ));
    }

    public function testActiveAtprotoFollowProjectsPostsIntoTheHomeFeed(): void
    {
        $alice = $this->server->runtime->accountsAuth->accounts->findByHandle('alice');
        self::assertNotNull($alice);
        $now = Time::format($this->server->runtime->clock->now());
        $this->db->execute(
            'INSERT INTO social_atproto_follow'
            . ' (local_user_id, account_did, subject_did, rkey, uri, cid, state, followed_at)'
            . ' VALUES (:local, :account, :subject, :rkey, :uri, :cid, :state, :followed_at)',
            [
                'local' => $alice->id,
                'account' => $this->localDid,
                'subject' => 'did:plc:followed',
                'rkey' => '3kfollowrecord',
                'uri' => 'at://' . $this->localDid . '/app.bsky.graph.follow/3kfollowrecord',
                'cid' => 'bafyfollow',
                'state' => 'active',
                'followed_at' => $now,
            ],
        );
        $uri = 'at://did:plc:followed/app.bsky.feed.post/3kpost';
        $this->record(
            $uri,
            'did:plc:followed',
            'app.bsky.feed.post',
            '3kpost',
            ['text' => 'Visible in home', 'createdAt' => '2026-11-18T10:00:00.000Z'],
            1,
        );
        $unfollowedUri = 'at://did:plc:other/app.bsky.feed.post/3kother';
        $this->record(
            $unfollowedUri,
            'did:plc:other',
            'app.bsky.feed.post',
            '3kother',
            ['text' => 'Visible because a followed account reposted it', 'createdAt' => '2026-11-18T09:59:00.000Z'],
            0,
        );
        $repostUri = 'at://did:plc:followed/app.bsky.feed.repost/3krepost';
        $this->record(
            $repostUri,
            'did:plc:followed',
            'app.bsky.feed.repost',
            '3krepost',
            [
                'subject' => ['uri' => $unfollowedUri, 'cid' => 'bafyother'],
                'createdAt' => '2026-11-18T10:01:00.000Z',
            ],
            2,
        );

        $this->server->runtime->federation->atprotoReconciler?->run();
        $entries = $this->server->runtime->app->timelines->home($alice->id, 20);
        $ids = array_map(static fn ($entry): string => $entry->id, $entries);

        self::assertContains($uri, $ids);
        self::assertContains($repostUri, $ids);
        $reposts = array_values(array_filter($entries, static fn ($entry): bool => $entry->id === $repostUri));
        self::assertCount(1, $reposts);
        self::assertSame('did:plc:followed', $reposts[0]->boostedBy);
        self::assertSame('Visible because a followed account reposted it', $reposts[0]->content);
        self::assertNotContains($uri, array_map(
            static fn ($entry): string => $entry->id,
            $this->server->runtime->app->timelines->home('another-user', 20),
        ));
    }

    public function testSyncCheckpointSurvivesAWorkerRestart(): void
    {
        $now = $this->server->runtime->clock->now();
        (new PdoAtprotoInboundRepository($this->db))->saveCheckpoint(new AtprotoSyncCheckpoint(
            source: 'jetstream',
            cursor: 'cursor-123',
            lastSequence: 42,
            lastEventAt: $now,
            lastAttemptAt: $now,
            lastError: 'timeout',
            stale: true,
            reconcileRequired: false,
        ));

        // A restarted worker builds a fresh repository on the same database;
        // the cursor and the health flags the metrics read must come back
        // intact, or every deploy would replay or skip the firehose.
        $checkpoint = (new PdoAtprotoInboundRepository($this->db))->checkpoint('jetstream');

        self::assertNotNull($checkpoint);
        self::assertSame('cursor-123', $checkpoint->cursor);
        self::assertSame(42, $checkpoint->lastSequence);
        self::assertSame('timeout', $checkpoint->lastError);
        self::assertTrue($checkpoint->stale);
        self::assertFalse($checkpoint->reconcileRequired);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function record(
        string $uri,
        string $did,
        string $collection,
        string $rkey,
        array $body,
        int $sequence,
    ): void {
        $now = Time::format($this->server->runtime->clock->now());
        $this->db->execute(
            'INSERT INTO social_atproto_remote_record'
            . ' (source, uri, did, collection, rkey, cid, rev, sequence, record_json, deleted,'
            . ' published_at, received_at, updated_at)'
            . " VALUES ('jetstream', :uri, :did, :collection, :rkey, 'bafyrecord', NULL, :sequence,"
            . ' :record_json, 0, NULL, :now, :now)',
            [
                'uri' => $uri,
                'did' => $did,
                'collection' => $collection,
                'rkey' => $rkey,
                'sequence' => $sequence,
                'record_json' => json_encode($body, JSON_THROW_ON_ERROR),
                'now' => $now,
            ],
        );
    }
}
