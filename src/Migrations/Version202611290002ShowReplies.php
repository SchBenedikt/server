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
 * Per-account "show replies" feed preference. Defaults to off, matching the
 * home timeline's long-standing reply-hiding behaviour.
 */
final class Version202611290002ShowReplies implements Migration
{
    public function version(): string
    {
        return '202611290002';
    }

    public function description(): string
    {
        return 'Add the per-account show-replies feed preference.';
    }

    public function up(Connection $connection): void
    {
        SchemaUpgrade::addColumnIfMissing(
            $connection,
            'account_preference',
            'show_replies',
            'INTEGER NOT NULL DEFAULT 0',
        );
    }

    public function down(Connection $connection): void
    {
        // Dropping the column would reset every account to the default;
        // keeping it is safer.
    }
}
