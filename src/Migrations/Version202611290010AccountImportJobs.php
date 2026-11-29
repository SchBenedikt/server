<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Durable account-import jobs.
 *
 * A portable `aloha-account-export` document can be large and its apply is
 * not instant, so the import runs as a checkpointed job the worker drains:
 * each finished section is recorded before the next starts, which makes a
 * crashed or cancelled run resumable instead of all-or-nothing. The export
 * document holds the account's own archive — including the profile email —
 * so it is stored sealed with the instance secret box rather than in clear.
 */
final class Version202611290010AccountImportJobs implements Migration
{
    public function version(): string
    {
        return '202611290010';
    }

    public function description(): string
    {
        return 'Create the checkpointed account import job table.';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE account_import_job ('
            . ' id CHAR(32) NOT NULL PRIMARY KEY,'
            . ' account_id VARCHAR(64) NOT NULL,'
            . ' status VARCHAR(24) NOT NULL,'
            . ' format VARCHAR(64) NOT NULL,'
            . ' version INTEGER NOT NULL,'
            . ' document TEXT NOT NULL,'
            . ' sections TEXT NULL,'
            . ' checkpoint TEXT NOT NULL,'
            . ' error VARCHAR(200) NULL,'
            . ' created_at VARCHAR(20) NOT NULL,'
            . ' updated_at VARCHAR(20) NOT NULL,'
            . ' started_at VARCHAR(20) NULL,'
            . ' finished_at VARCHAR(20) NULL'
            . ')',
        );
        $connection->execute(
            'CREATE INDEX account_import_job_account ON account_import_job (account_id, created_at)',
        );
        $connection->execute(
            'CREATE INDEX account_import_job_status ON account_import_job (status, created_at)',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE account_import_job');
    }
}
