<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * Host-owned domain allow list and report appeal counter.
 *
 * `moderation_domain_allow` is the federation allow list: while it holds at
 * least one entry, remote actors and content from every other domain are
 * refused by the moderation policy. `moderation_report.appeal_count` lets a
 * reporter send a resolved or dismissed report back to the open queue; the
 * audit trail keeps each appeal.
 */
final class Version202611290009ModerationAllowAndAppeals implements Migration
{
    public function version(): string
    {
        return '202611290009';
    }

    public function description(): string
    {
        return 'Create the domain allow list and count report appeals.';
    }

    public function up(Connection $connection): void
    {
        if (!SchemaUpgrade::tableExists($connection, 'moderation_domain_allow')) {
            $connection->execute(
                'CREATE TABLE moderation_domain_allow ('
                . ' domain VARCHAR(253) NOT NULL PRIMARY KEY,'
                . ' note TEXT NULL,'
                . ' created_by VARCHAR(64) NOT NULL,'
                . ' created_at VARCHAR(20) NOT NULL'
                . ')',
            );
        }

        SchemaUpgrade::addColumnIfMissing(
            $connection,
            'moderation_report',
            'appeal_count',
            'INTEGER NOT NULL DEFAULT 0',
        );
    }

    public function down(Connection $connection): void
    {
        // The allow list is policy state; dropping it silently would reopen
        // federation to every domain. The column is additive and harmless.
    }
}
