<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The `notify_*` toggles promise "which events create an entry in your
 * notifications"; before the core type policy existed they only muted Web
 * Push while the in-app notification was still recorded.
 */
final class NotificationTypePolicyTest extends TestCase
{
    private TestServer $server;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount('alice');
        $this->server->createAccount('bob');
    }

    public function testMutedFollowTypeCreatesNoNotification(): void
    {
        $bob = $this->server->signIn('bob');
        $saved = $this->server->json('PATCH', '/api/v1/host/preferences', [
            'notify_follows' => false,
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(200, $saved->status, $saved->body);

        $alice = $this->server->signIn('alice');
        $follow = $this->server->json('POST', '/api/v1/accounts/bob/follow', [], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $follow->status, $follow->body);

        $notifications = $this->server->send('GET', '/api/v1/notifications', [
            'cookies' => $bob['cookies'],
        ]);
        self::assertSame(200, $notifications->status, $notifications->body);
        $body = json_decode($notifications->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $body['unread_count']);
        self::assertSame([], $body['notifications']);
    }

    public function testMutedFavouriteTypeCreatesNoNotification(): void
    {
        $bob = $this->server->signIn('bob');
        $post = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'like me if you can',
            'visibility' => 'public',
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(201, $post->status, $post->body);
        $postId = json_decode($post->body, true, 512, JSON_THROW_ON_ERROR)['post']['id'];

        $saved = $this->server->json('PATCH', '/api/v1/host/preferences', [
            'notify_favourites' => false,
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(200, $saved->status, $saved->body);

        $alice = $this->server->signIn('alice');
        $like = $this->server->json('POST', '/api/v1/posts/' . rawurlencode($postId) . '/like', [], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $like->status, $like->body);

        $notifications = $this->server->send('GET', '/api/v1/notifications', [
            'cookies' => $bob['cookies'],
        ]);
        self::assertSame(200, $notifications->status, $notifications->body);
        $body = json_decode($notifications->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], array_filter(
            $body['notifications'],
            static fn (array $notification): bool => ($notification['type'] ?? null) === 'favourite',
        ));
    }
}
