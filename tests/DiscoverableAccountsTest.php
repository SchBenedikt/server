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
 * The host directory source projects opted-in local accounts into the core
 * directory/suggestions surfaces; opt-outs and disabled accounts stay out,
 * and the capability manifest reports discovery as configured.
 */
final class DiscoverableAccountsTest extends TestCase
{
    public function testDirectoryListsOptedInAccountsAndCapabilityIsEnabled(): void
    {
        $server = $this->serverWithAccounts();

        $directory = $server->send('GET', '/api/v1/directory');
        self::assertSame(200, $directory->status, $directory->body);
        $body = json_decode($directory->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $body['total']);
        self::assertSame(
            ['alice', 'bob', 'dave'],
            array_column($body['accounts'], 'id'),
        );

        $capabilities = $server->send('GET', '/api/v1/capabilities');
        self::assertSame(200, $capabilities->status, $capabilities->body);
        $features = json_decode($capabilities->body, true, 512, JSON_THROW_ON_ERROR)['capabilities']['features'];
        self::assertTrue($features['discovery']['enabled']);
        self::assertNull($features['discovery']['reason']);
    }

    public function testSuggestionsExcludeSelfOptOutsAndDismissedAccounts(): void
    {
        $server = $this->serverWithAccounts();
        $session = $server->signIn('alice', TestServer::PASSWORD);

        $suggestions = $server->send('GET', '/api/v1/suggestions', ['cookies' => $session['cookies']]);
        self::assertSame(200, $suggestions->status, $suggestions->body);
        $entries = json_decode($suggestions->body, true, 512, JSON_THROW_ON_ERROR)['suggestions'];
        $ids = array_map(static fn (array $entry): string => (string) $entry['account']['id'], $entries);
        self::assertSame(['bob', 'dave'], $ids);

        $dismiss = $server->send('DELETE', '/api/v1/suggestions/bob', [
            'cookies' => $session['cookies'],
            'headers' => ['X-CSRF-Token' => $session['csrf']],
        ]);
        self::assertSame(200, $dismiss->status, $dismiss->body);
        self::assertTrue(json_decode($dismiss->body, true, 512, JSON_THROW_ON_ERROR)['dismissed']);

        $after = $server->send('GET', '/api/v1/suggestions', ['cookies' => $session['cookies']]);
        $idsAfter = array_map(
            static fn (array $entry): string => (string) $entry['account']['id'],
            json_decode($after->body, true, 512, JSON_THROW_ON_ERROR)['suggestions'],
        );
        self::assertSame(['dave'], $idsAfter);

        // Dismissal is per-reader: the directory itself is unchanged.
        $directory = $server->send('GET', '/api/v1/directory');
        self::assertSame(3, json_decode($directory->body, true, 512, JSON_THROW_ON_ERROR)['total']);
    }

    private function serverWithAccounts(): TestServer
    {
        $server = new TestServer();
        $server->createAccount('alice');
        $server->createAccount('bob');
        $server->createAccount('carol');
        $server->createAccount('dave');
        $server->createAccount('erin');

        // carol opts out; erin is disabled (pending/suspended accounts never
        // appear in discovery).
        $server->runtime->community->preferences->update('carol', ['discoverable' => false]);
        $server->runtime->accountsAuth->accounts->disable('erin');

        return $server;
    }
}
