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
 * TOTP replay guard: the highest accepted 30-second step per account.
 *
 * Verification of a TOTP code now claims its step with a conditional
 * UPDATE, so a code can be accepted at most once and only in increasing
 * step order. NULL means "no code accepted yet" (pre-migration enrollments
 * accept their first code normally).
 */
final class Version202612010001TotpReplayGuard implements Migration
{
    public function version(): string
    {
        return '202612010001';
    }

    public function description(): string
    {
        return 'Add the TOTP replay guard (highest accepted step per account).';
    }

    public function up(Connection $connection): void
    {
        SchemaUpgrade::addColumnIfMissing($connection, 'account', 'totp_last_step', 'INTEGER NULL');
    }

    public function down(Connection $connection): void
    {
        // Forward-only by design (see the migration history notes): dropping
        // the column would silently re-open the replay window on rollback.
    }
}
