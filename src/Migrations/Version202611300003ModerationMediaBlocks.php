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
 * Host-owned remote-media domain block list.
 *
 * `moderation_media_block` lists hosts whose media bytes the instance
 * refuses to download; enforcement lives in the host's bounded-HTTP
 * decorator, so no core schema is involved.
 */
final class Version202611300003ModerationMediaBlocks implements Migration
{
    public function version(): string
    {
        return '202611300003';
    }

    public function description(): string
    {
        return 'Create the remote media domain block list.';
    }

    public function up(Connection $connection): void
    {
        if (!SchemaUpgrade::tableExists($connection, 'moderation_media_block')) {
            $connection->execute(
                'CREATE TABLE moderation_media_block ('
                . ' domain VARCHAR(253) NOT NULL PRIMARY KEY,'
                . ' note TEXT NULL,'
                . ' created_by VARCHAR(64) NOT NULL,'
                . ' created_at VARCHAR(20) NOT NULL'
                . ')',
            );
        }
    }

    public function down(Connection $connection): void
    {
        // Policy state; dropping it silently would resume blocked downloads.
    }
}
