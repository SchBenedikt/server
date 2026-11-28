<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The `show_boosts` account preference must reach the home timeline query;
 * before it was stored but never honored.
 */
final class HomeTimelineBoostPreferenceTest extends TestCase
{
    private TestServer $server;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount('alice', 'alice@example.test');
        $this->server->createAccount('bob', 'bob@example.test');
        $this->server->createAccount('carol', 'carol@example.test');
    }

    public function testShowBoostsPreferenceFiltersBoostsFromTheHomeTimeline(): void
    {
        $postId = $this->post('bob', 'boost me');
        $carol = $this->server->signIn('carol');
        $boost = $this->server->json(
            'POST',
            '/api/v1/posts/' . rawurlencode($postId) . '/boost',
            [],
            $carol['cookies'],
            $carol['csrf'],
        );
        self::assertSame(200, $boost->status, $boost->body);

        $alice = $this->server->signIn('alice');
        $follow = $this->server->json(
            'POST',
            '/api/v1/accounts/carol/follow',
            [],
            $alice['cookies'],
            $alice['csrf'],
        );
        self::assertSame(200, $follow->status, $follow->body);

        $home = $this->server->send('GET', '/api/v1/timelines/home', [
            'cookies' => $alice['cookies'],
        ]);
        self::assertSame(200, $home->status, $home->body);
        self::assertNotEmpty(array_filter(
            $this->decoded($home)['posts'],
            static fn (array $post): bool => ($post['kind'] ?? null) === 'boost',
        ));

        $saved = $this->server->json('PATCH', '/api/v1/host/preferences', [
            'show_boosts' => false,
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $saved->status, $saved->body);

        $filtered = $this->server->send('GET', '/api/v1/timelines/home', [
            'cookies' => $alice['cookies'],
        ]);
        self::assertSame(200, $filtered->status, $filtered->body);
        self::assertSame([], array_filter(
            $this->decoded($filtered)['posts'],
            static fn (array $post): bool => ($post['kind'] ?? null) === 'boost'
                || ($post['object_id'] ?? null) === $postId,
        ));
    }

    private function post(string $authorId, string $content): string
    {
        return $this->server->runtime->app->posts
            ->create(new CreatePost($authorId, $content, Visibility::Public))
            ->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(\AlohaSocial\Core\Http\Response $response): array
    {
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }
}
