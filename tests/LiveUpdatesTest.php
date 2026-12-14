<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Community\LiveUpdates;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The live cursor must report counter refreshes the viewer can see, and only
 * those: another instance's posts that this account does not follow are not
 * part of its page.
 */
final class LiveUpdatesTest extends TestCase
{
    public function testEngagementRefreshReachesOnlyFollowedRemotePosts(): void
    {
        $server = new TestServer();
        $server->createAccount('alice', 'alice@example.test');
        $session = $server->signIn('alice');
        $database = $server->runtime->database;

        $followed = 'https://remote.example/@bob';
        $unfollowed = 'https://remote.example/@carol';
        $database->execute(
            'INSERT INTO social_following (id, local_user_id, actor_id, inbox_url, followed_at, state)'
            . " VALUES ('f-live', 'alice', :actor, 'https://remote.example/inbox', '2026-11-20T10:00:00Z', 'accepted')",
            ['actor' => $followed],
        );
        foreach ([
            ['https://remote.example/activities/1', 'https://remote.example/objects/1', $followed],
            ['https://remote.example/activities/2', 'https://remote.example/objects/2', $unfollowed],
            ] as [$activityId, $objectId, $actorId]) {
            $database->execute(
                'INSERT INTO social_remote_post'
                . ' (activity_id, object_id, object_author_id, actor_id, kind, content, published_at)'
                . ' VALUES (:activity_id, :object_id, :author, :actor, :kind, :content, :published)',
                [
                    'activity_id' => $activityId,
                    'object_id' => $objectId,
                    'author' => $actorId,
                    'actor' => $actorId,
                    'kind' => 'post',
                    'content' => 'Federated post',
                    'published' => '2026-11-20T10:00:00Z',
                ],
            );
        }

        $server->runtime->federation->remoteEngagement->rememberCounts(
            'https://remote.example/objects/1',
            ['likes' => 5, 'boosts' => 1, 'replies' => 2],
        );
        $server->runtime->federation->remoteEngagement->rememberCounts(
            'https://remote.example/objects/2',
            ['likes' => 9, 'boosts' => 4, 'replies' => 3],
        );

        $response = $server->send('GET', '/api/v1/host/updates', [
            'query' => ['since' => '2026-11-01T00:00:00Z'],
            'cookies' => $session['cookies'],
        ]);

        self::assertSame(200, $response->status);
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $body['engagement'], 'Only followed actors may appear in the cursor.');

        $update = $body['engagement'][0];
        self::assertSame('https://remote.example/activities/1', $update['id']);
        self::assertSame('https://remote.example/objects/1', $update['object_id']);
        self::assertSame(5, $update['likes_count']);
        self::assertSame(1, $update['boosts_count']);
        self::assertSame(2, $update['replies_count']);
    }

    public function testPostsStampedInTheCursorSecondAreNotLost(): void
    {
        $server = new TestServer();
        $alice = $server->createAccount('alice', 'alice@example.test');
        $database = $server->runtime->database;

        $post = $server->runtime->app->posts->create(
            new CreatePost($alice->id, 'Published in the cursor second', Visibility::Public),
        );

        // Timestamps are stored at second precision, so a post published
        // during the same second the previous poll returned as its cursor
        // must still be reported — a strict `>` comparison would drop it
        // forever.
        $stamp = Time::format($server->runtime->clock->now()->modify('-60 seconds'));
        $database->execute(
            'UPDATE social_post SET published_at = :stamp WHERE id = :id',
            ['stamp' => $stamp, 'id' => $post->id],
        );

        $changes = $server->runtime->community->liveUpdates->changes('alice', $stamp);

        self::assertContains($post->id, $changes['created']);
    }

    /**
     * Regression: more than MAX_ITEMS changes inside one second must drain
     * across polls via the composite (timestamp, id) cursor instead of the
     * tail being silently skipped when the plain-timestamp cursor advanced.
     */
    public function testSameSecondOverflowDrainsAcrossPolls(): void
    {
        $server = new TestServer();
        $alice = $server->createAccount('alice', 'alice@example.test');
        $database = $server->runtime->database;

        $stamp = Time::format($server->runtime->clock->now()->modify('-60 seconds'));
        $ids = [];
        for ($i = 0; $i < 45; $i++) {
            $post = $server->runtime->app->posts->create(
                new CreatePost($alice->id, 'Burst post ' . $i, Visibility::Public),
            );
            $database->execute(
                'UPDATE social_post SET published_at = :stamp WHERE id = :id',
                ['stamp' => $stamp, 'id' => $post->id],
            );
            $ids[] = $post->id;
        }

        $before = Time::format($server->runtime->clock->now()->modify('-120 seconds'));
        $first = $server->runtime->community->liveUpdates->changes('alice', $before);
        self::assertCount(LiveUpdates::MAX_ITEMS, $first['created']);
        self::assertStringContainsString('~', $first['cursor'], 'Overflow must pin a composite cursor.');

        $second = $server->runtime->community->liveUpdates->changes('alice', $first['cursor']);
        $reported = array_values(array_unique(array_merge($first['created'], $second['created'])));
        sort($reported);
        $expected = $ids;
        sort($expected);
        self::assertSame($expected, $reported, 'Every burst post must be reported exactly once across polls.');
    }

    public function testEditedPostsAreReportedWithoutBeingRecreated(): void
    {
        $server = new TestServer();
        $alice = $server->createAccount('alice', 'alice@example.test');
        $database = $server->runtime->database;

        $post = $server->runtime->app->posts->create(
            new CreatePost($alice->id, 'Original body', Visibility::Public),
        );

        // The edit marker lives in edited_at, not published_at: a cursor
        // poll must surface the id under `edited` so open pages can refresh
        // the card instead of showing the stale body forever.
        $published = Time::format($server->runtime->clock->now()->modify('-120 seconds'));
        $stamp = Time::format($server->runtime->clock->now()->modify('-60 seconds'));
        $database->execute(
            'UPDATE social_post SET published_at = :published, edited_at = :stamp WHERE id = :id',
            ['published' => $published, 'stamp' => $stamp, 'id' => $post->id],
        );

        $changes = $server->runtime->community->liveUpdates->changes('alice', $stamp);

        self::assertContains($post->id, $changes['edited']);
        self::assertNotContains($post->id, $changes['created']);
        self::assertNotContains($post->id, $changes['deleted']);

        // A post created *and* edited inside one window appears in both
        // lists: the created announcement alone cannot repaint a card that
        // is already on screen.
        $fresh = $server->runtime->app->posts->create(
            new CreatePost($alice->id, 'Created then edited', Visibility::Public),
        );
        $database->execute(
            'UPDATE social_post SET published_at = :stamp, edited_at = :stamp WHERE id = :id',
            ['stamp' => $stamp, 'id' => $fresh->id],
        );

        $changes = $server->runtime->community->liveUpdates->changes('alice', $stamp);

        self::assertContains($fresh->id, $changes['created']);
        self::assertContains($fresh->id, $changes['edited']);
    }
}
