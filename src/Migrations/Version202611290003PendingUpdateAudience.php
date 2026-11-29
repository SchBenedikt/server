<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Federation\PendingRemoteUpdateSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * Lets a held remote `Update` keep the audience it claims.
 *
 * Core now applies audience narrowing from inbound post edits; an edit that
 * arrives before its Create is buffered in `social_remote_pending_update`,
 * which gains the claim column so the narrowing survives out-of-order
 * delivery. The step is idempotent and refreshes the schema fingerprint
 * because the schema class joins the fingerprinted set.
 */
final class Version202611290003PendingUpdateAudience implements Migration
{
    public function version(): string
    {
        return '202611290003';
    }

    public function description(): string
    {
        return 'Add the audience claim column to the pending remote-update buffer.';
    }

    public function up(Connection $connection): void
    {
        SchemaUpgrade::addColumnIfMissing(
            $connection,
            PendingRemoteUpdateSchema::TABLE,
            'audience',
            'VARCHAR(16) NULL',
        );

        CoreSchemaFingerprint::store($connection);
    }

    public function down(Connection $connection): void
    {
        // Dropping the column would lose held audience claims; keeping it is
        // harmless because the core treats a missing value as "no claim".
    }
}
