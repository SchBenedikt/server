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
 * Per-account "group conversations" feed preference. Defaults to off so the
 * home timeline keeps listing replies as individual rows unless the reader
 * opts into collapsed threads.
 */
final class Version202611290008GroupedConversations implements Migration
{
    public function version(): string
    {
        return '202611290008';
    }

    public function description(): string
    {
        return 'Add the per-account grouped-conversations feed preference.';
    }

    public function up(Connection $connection): void
    {
        SchemaUpgrade::addColumnIfMissing(
            $connection,
            'account_preference',
            'grouped_conversations',
            'INTEGER NOT NULL DEFAULT 0',
        );

        // Until now the grouped presentation rode on the show-replies
        // opt-in, so accounts that already see replies keep the collapsed
        // cards they are used to instead of silently switching to flat rows.
        $connection->execute(
            'UPDATE account_preference SET grouped_conversations = 1 WHERE show_replies = 1',
        );
    }

    public function down(Connection $connection): void
    {
        // Dropping the column would reset every account to the default;
        // keeping it is safer.
    }
}
