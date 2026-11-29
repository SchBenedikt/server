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
 * The recipient's `dm_policy` preference must gate direct posts; before the
 * core policy port existed the setting was stored but never enforced.
 */
final class DirectMessagePolicyTest extends TestCase
{
    private TestServer $server;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount('alice');
        $this->server->createAccount('bob');
        $this->server->createAccount('carol');
    }

    public function testNobodyPolicyRefusesDirectPosts(): void
    {
        $bob = $this->server->signIn('bob');
        $saved = $this->server->json('PATCH', '/api/v1/host/preferences', [
            'dm_policy' => 'nobody',
        ], $bob['cookies'], $bob['csrf']);
        self::assertSame(200, $saved->status, $saved->body);

        $alice = $this->server->signIn('alice');
        $refused = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'hello?',
            'visibility' => 'direct',
            'recipient_ids' => ['bob'],
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(422, $refused->status, $refused->body);

        $allowed = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'hello carol',
            'visibility' => 'direct',
            'recipient_ids' => ['carol'],
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(201, $allowed->status, $allowed->body);
    }

    public function testFollowersPolicyRequiresTheSenderToFollowTheRecipient(): void
    {
        $carol = $this->server->signIn('carol');
        $saved = $this->server->json('PATCH', '/api/v1/host/preferences', [
            'dm_policy' => 'followers',
        ], $carol['cookies'], $carol['csrf']);
        self::assertSame(200, $saved->status, $saved->body);

        $alice = $this->server->signIn('alice');
        $refused = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'hello?',
            'visibility' => 'direct',
            'recipient_ids' => ['carol'],
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(422, $refused->status, $refused->body);

        $follow = $this->server->json('POST', '/api/v1/accounts/carol/follow', [], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $follow->status, $follow->body);

        $allowed = $this->server->json('POST', '/api/v1/posts', [
            'content' => 'hello again',
            'visibility' => 'direct',
            'recipient_ids' => ['carol'],
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(201, $allowed->status, $allowed->body);
    }
}
