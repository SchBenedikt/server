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
 * The quoted author's `default_quote_policy` preference must gate local
 * quotes; before the core policy port existed the setting was stored but
 * never enforced.
 */
final class QuotePolicyTest extends TestCase
{
    private TestServer $server;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount('alice');
        $this->server->createAccount('bob');
        $this->server->createAccount('carol');
    }

    public function testNobodyPolicyRefusesQuotesOfMyPosts(): void
    {
        $alice = $this->server->signIn('alice');
        $post = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'do not quote me',
            'visibility' => 'public',
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(201, $post->status, $post->body);
        $postId = json_decode($post->body, true, 512, JSON_THROW_ON_ERROR)['post']['id'];

        $saved = $this->server->json('PATCH', '/api/v1/host/preferences', [
            'default_quote_policy' => 'nobody',
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $saved->status, $saved->body);

        $bob = $this->server->signIn('bob');
        $refused = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'quoting anyway',
            'visibility' => 'public',
            'quoted_post_id' => $postId,
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(422, $refused->status, $refused->body);

        // A different author's post is unaffected.
        $carol = $this->server->signIn('carol');
        $carolPost = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'quote me freely',
            'visibility' => 'public',
        ], $carol['cookies'], $carol['csrf']);
        $carolPostId = json_decode($carolPost->body, true, 512, JSON_THROW_ON_ERROR)['post']['id'];
        $allowed = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'a quote',
            'visibility' => 'public',
            'quoted_post_id' => $carolPostId,
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(201, $allowed->status, $allowed->body);
    }

    public function testFollowersPolicyRequiresTheQuoterToFollowTheAuthor(): void
    {
        $alice = $this->server->signIn('alice');
        $saved = $this->server->json('PATCH', '/api/v1/host/preferences', [
            'default_quote_policy' => 'followers',
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $saved->status, $saved->body);

        $post = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'followers may quote',
            'visibility' => 'public',
        ], $alice['cookies'], $alice['csrf']);
        $postId = json_decode($post->body, true, 512, JSON_THROW_ON_ERROR)['post']['id'];

        $bob = $this->server->signIn('bob');
        $refused = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'quoting anyway',
            'visibility' => 'public',
            'quoted_post_id' => $postId,
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(422, $refused->status, $refused->body);

        $follow = $this->server->json('POST', '/api/v1/accounts/alice/follow', [], $bob['cookies'], $bob['csrf']);
        self::assertSame(200, $follow->status, $follow->body);

        $allowed = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'quoting as a follower',
            'visibility' => 'public',
            'quoted_post_id' => $postId,
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(201, $allowed->status, $allowed->body);
    }
}
