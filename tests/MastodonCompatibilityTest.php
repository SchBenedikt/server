<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Auth\MastodonOAuthRepository;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class MastodonCompatibilityTest extends TestCase
{
    /** @param list<string> $scopes */
    private function issueToken(TestServer $server, string $accountId, array $scopes): string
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

    public function testFavouritesTimelineIsOwnerScopedAndSupportsStandardAlias(): void
    {
        $server = new TestServer(['mastodon_api' => true]);
        $server->createAccount('alice');
        $server->createAccount('bob');
        $alice = $server->signIn('alice');
        $post = $server->runtime->app->posts->create(new CreatePost('bob', 'A favourited status'));
        $favourited = $server->json(
            'POST',
            '/api/v1/posts/' . rawurlencode($post->id) . '/favourite',
            [],
            $alice['cookies'],
            $alice['csrf'],
        );
        self::assertSame(200, $favourited->status, $favourited->body);

        $anonymous = $server->send('GET', '/api/mastodon/v1/favourites');
        self::assertSame(401, $anonymous->status);

        $wrongScope = $this->issueToken($server, 'alice', ['read:statuses']);
        $forbidden = $server->send('GET', '/api/mastodon/v1/favourites', [
            'headers' => ['Authorization' => 'Bearer ' . $wrongScope],
        ]);
        self::assertSame(403, $forbidden->status);

        $readFavourites = $this->issueToken($server, 'alice', ['read:favourites']);
        $response = $server->send('GET', '/api/mastodon/v1/favourites', [
            'headers' => ['Authorization' => 'Bearer ' . $readFavourites],
        ]);
        self::assertSame(200, $response->status, $response->body);
        $statuses = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(1, $statuses);
        self::assertSame($post->id, $statuses[0]['id']);
        self::assertStringContainsString('max_id=' . rawurlencode($post->id), (string) $response->header('Link'));

        $alias = $server->send('GET', '/api/v1/favourites', ['cookies' => $alice['cookies']]);
        self::assertSame(200, $alias->status, $alias->body);
        self::assertSame($post->id, json_decode($alias->body, true, 32, JSON_THROW_ON_ERROR)[0]['id']);
    }

    public function testV2SearchAliasUsesTheMastodonOAuthToken(): void
    {
        $server = new TestServer(['mastodon_api' => true]);
        $server->createAccount('alice');
        $token = $this->issueToken($server, 'alice', ['read:search']);

        $response = $server->send('GET', '/api/v2/search', [
            'query' => ['q' => 'alice', 'type' => 'accounts'],
            'headers' => ['Authorization' => 'Bearer ' . $token],
        ]);
        self::assertSame(200, $response->status, $response->body);
        $result = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('accounts', $result);
        self::assertSame('alice', $result['accounts'][0]['username']);
    }
}
