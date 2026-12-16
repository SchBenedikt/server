<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Accounts\AccountProfileProvider;
use AlohaSocial\Server\Community\Preferences;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The batched profile read must agree with the singular profile() per
 * user — including the locked flag from preferences — and omit unknown
 * and disabled accounts exactly like the singular read does.
 */
final class AccountProfileProviderBatchTest extends TestCase
{
    public function testProfilesForUsersMatchesSingularProfileReads(): void
    {
        $server = new TestServer();
        $alice = $server->createAccount('alice');
        $bob = $server->createAccount('bob');
        $carol = $server->createAccount('carol');
        $preferences = new Preferences($server->runtime->database, $server->runtime->clock);
        $preferences->update($alice->id, ['locked' => true]);
        $server->runtime->accountsAuth->accounts->disable($carol->id);

        $provider = new AccountProfileProvider($server->runtime->accountsAuth->accounts, $preferences);
        $profiles = $provider->profilesForUsers([$alice->id, $bob->id, $carol->id, 'missing']);

        self::assertSame([$alice->id, $bob->id], array_keys($profiles), 'disabled and unknown accounts are omitted');
        foreach ([$alice->id, $bob->id] as $userId) {
            $singular = $provider->profile($userId);
            self::assertNotNull($singular);
            self::assertSame($singular->displayName, $profiles[$userId]->displayName);
            self::assertSame($singular->locked, $profiles[$userId]->locked);
            self::assertSame($singular->hideCollections, $profiles[$userId]->hideCollections);
            self::assertEquals($singular->createdAt, $profiles[$userId]->createdAt);
            self::assertEquals($singular->updatedAt, $profiles[$userId]->updatedAt);
        }
        self::assertTrue($profiles[$alice->id]->locked);
        self::assertFalse($profiles[$bob->id]->locked);
        self::assertNull($provider->profile($carol->id));
        self::assertSame([], $provider->profilesForUsers([]));
    }
}
