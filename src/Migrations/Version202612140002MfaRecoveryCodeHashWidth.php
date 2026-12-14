<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Recovery codes are no longer stored as unsalted SHA-256 digests: the
 * host now keeps the same slow password hashes (argon2id/bcrypt) it uses
 * for account passwords, so a leaked table cannot be brute-forced at
 * SHA-256 speed. Those hashes are longer than the original CHAR(64);
 * SQLite does not enforce the declared length, PostgreSQL does, so the
 * column is widened there. Legacy 64-hex SHA-256 rows keep verifying
 * until they are consumed or replaced by a re-enrollment.
 */
final class Version202612140002MfaRecoveryCodeHashWidth implements Migration
{
    public function version(): string
    {
        return '202612140002';
    }

    public function description(): string
    {
        return 'Store MFA recovery codes as slow password hashes.';
    }

    public function up(Connection $connection): void
    {
        if ($connection->driver() === 'pgsql') {
            $connection->execute(
                'ALTER TABLE mfa_recovery_code ALTER COLUMN code_hash TYPE VARCHAR(255)',
            );
        }
    }

    public function down(Connection $connection): void
    {
        // Narrowing again would truncate the slow password hashes, so the
        // widened column stays.
    }
}
