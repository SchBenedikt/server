<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Cutover\ServerAccountSource;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * Conformance mirror of the core {@see \AlohaSocial\Core\Migration\CutoverAccountSource}
 * contract (CutoverAccountSourceContractTestCase in the core test
 * suite): the standalone projection must satisfy the same
 * identity-mapping invariants the validator enforces — legacy id
 * equals local id, actor_url/key_id follow the ActivityFactory
 * derivation, ids unique, disabled accounts excluded.
 */
final class CutoverAccountSourceTest extends TestCase
{
    public function testStandaloneProjectionSatisfiesTheContract(): void
    {
        $server = new TestServer();
        $server->createAccount('bob');
        $alice = $server->createAccount('alice');
        $carol = $server->createAccount('carol');
        $server->runtime->accountsAuth->accounts->disable($carol->id);

        $source = new ServerAccountSource(
            new AccountRepository($server->runtime->database, $server->runtime->clock),
            $server->config->instanceUrl,
        );
        $activities = new ActivityFactory(new ArrayConfig([
            'social' => [ActivityFactory::CONFIG_URL => $server->config->instanceUrl],
        ]));

        $rows = $source->accountRows();
        self::assertCount(2, $rows, 'disabled accounts stay out of the cutover projection');

        $seen = [];
        foreach ($rows as $row) {
            self::assertSame(['legacy_user_id', 'local_user_id', 'actor_url', 'key_id'], array_keys($row));
            self::assertSame($row['legacy_user_id'], $row['local_user_id']);
            self::assertSame($activities->actorId($row['local_user_id']), $row['actor_url']);
            self::assertSame($activities->keyId($row['local_user_id']), $row['key_id']);
            self::assertArrayNotHasKey($row['local_user_id'], $seen);
            $seen[$row['local_user_id']] = true;
        }

        self::assertSame(array_column($rows, 'local_user_id'), $source->localUserIds());
        self::assertSame($alice->id, $rows[0]['local_user_id']);
    }
}
