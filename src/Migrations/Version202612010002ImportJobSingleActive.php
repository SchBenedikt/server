<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Throwable;

/**
 * Enforces "one active import job per account" in the schema instead of a
 * check-then-insert in `ImportJobs::create()`, which two concurrent
 * requests could both pass. The partial unique index covers exactly the
 * active statuses; finished jobs are unaffected. Both supported dialects
 * (PostgreSQL, SQLite) accept this partial-index syntax.
 *
 * Pre-existing duplicate active rows (created by the old race) are first
 * cancelled — the newest active job per account wins — so index creation
 * cannot fail on a live installation.
 */
final class Version202612010002ImportJobSingleActive implements Migration
{
    public function version(): string
    {
        return '202612010002';
    }

    public function description(): string
    {
        return 'Enforce one active import job per account with a partial unique index.';
    }

    public function up(Connection $connection): void
    {
        if (!SchemaUpgrade::tableExists($connection, 'account_import_job')) {
            return;
        }

        $now = Time::format(new DateTimeImmutable());
        $seen = [];
        $rows = $connection->fetchAll(
            "SELECT id, account_id FROM account_import_job"
            . " WHERE status IN ('queued', 'running', 'cancel_requested')"
            . ' ORDER BY account_id, created_at DESC, id DESC',
        );
        foreach ($rows as $row) {
            $accountId = (string) ($row['account_id'] ?? '');
            if ($accountId === '' || !isset($seen[$accountId])) {
                $seen[$accountId] = true;

                continue;
            }

            $connection->execute(
                "UPDATE account_import_job SET status = 'cancelled', updated_at = :now WHERE id = :id",
                ['now' => $now, 'id' => (string) $row['id']],
            );
        }

        try {
            $connection->execute(
                "CREATE UNIQUE INDEX account_import_job_one_active ON account_import_job (account_id)"
                . " WHERE status IN ('queued', 'running', 'cancel_requested')",
            );
        } catch (Throwable $exception) {
            // Already applied (e.g. retried migration): only swallow when
            // the index verifiably exists now.
            $exists = $connection->driver() === 'pgsql'
                ? $connection->fetchValue(
                    "SELECT 1 FROM pg_indexes WHERE indexname = 'account_import_job_one_active'",
                )
                : $connection->fetchValue(
                    "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'account_import_job_one_active'",
                );
            if ($exists === null) {
                throw $exception;
            }
        }
    }

    public function down(Connection $connection): void
    {
        // Forward-only: dropping the guard would re-open the double-create race.
    }
}
