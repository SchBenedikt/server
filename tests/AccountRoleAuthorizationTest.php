<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Service\Moderation\ModerationForbiddenException;
use AlohaSocial\Server\Admin\AccountRoleAuthorization;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The core's single-method moderator port maps to host roles: admins count
 * as moderators, plain (and disabled) users do not. Wired into forHost(),
 * the core moderation service accepts moderator-gated reads.
 */
final class AccountRoleAuthorizationTest extends TestCase
{
    public function testRoleMappingIsFailClosed(): void
    {
        $server = new TestServer();
        $server->createAccount('alice', 'alice@example.test', TestServer::PASSWORD, true);
        $server->createAccount('mod', 'mod@example.test', TestServer::PASSWORD, false, 'moderator');
        $server->createAccount('bob', 'bob@example.test');
        $server->runtime->accountsAuth->accounts->disable('mod');

        $authorization = new AccountRoleAuthorization($server->runtime->accountsAuth->accounts);

        self::assertTrue($authorization->isModerator('alice'));
        self::assertFalse($authorization->isModerator('mod'), 'A disabled moderator must not pass.');
        self::assertFalse($authorization->isModerator('bob'));
        self::assertFalse($authorization->isModerator('nobody'));
        self::assertFalse($authorization->isModerator(''));
        self::assertFalse($authorization->isModerator('https://remote.example/users/bob'));
    }

    public function testCoreModerationQueueAcceptsAdminsAndRefusesPlainUsers(): void
    {
        $server = new TestServer();
        $server->createAccount('alice', 'alice@example.test', TestServer::PASSWORD, true);
        $server->createAccount('bob', 'bob@example.test');

        $moderation = $server->runtime->app->moderation;
        self::assertNotNull($moderation);

        // The admin passes the gate (empty queue is a fine answer).
        self::assertSame([], $moderation->queue('alice'));

        try {
            $moderation->queue('bob');
            self::fail('A plain user reached the moderation queue.');
        } catch (ModerationForbiddenException) {
            self::assertTrue(true);
        }
    }
}
