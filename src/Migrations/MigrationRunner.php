<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;
use AlohaSocial\Server\Support\CoreVersion;
use ReflectionClass;
use Throwable;

/**
 * The server's migration mechanism.
 *
 * `schema_migration` records what ran, when and with which checksum. A changed
 * checksum on an applied migration is a hard error: editing history would make
 * two installations silently diverge. DDL runs inside a transaction where the
 * driver supports it (PostgreSQL and SQLite do; other drivers run
 * their statements without the wrapping transaction).
 */
final class MigrationRunner
{
    public const TABLE = 'schema_migration';

    /** @var list<Migration> */
    private readonly array $migrations;

    private readonly MigrationLock $lock;

    /**
     * @param list<Migration> $migrations
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Clock $clock,
        array $migrations,
    ) {
        $this->migrations = array_values($migrations);
        $this->lock = new MigrationLock($connection);
    }

    /**
     * @return list<string> the versions applied by this run
     */
    public function migrate(): array
    {
        /** @var list<string> $done */
        $done = $this->lock->run(function (Connection $connection): array {
            return $this->runMigrations();
        });

        return $done;
    }

    /** @return list<string> the versions applied by this run */
    private function runMigrations(): array
    {
        $this->ensureTable();

        $applied = $this->applied();
        $done = [];
        $provenance = CoreVersion::details();

        foreach ($this->migrations as $migration) {
            $version = $migration->version();
            $checksum = self::checksum($migration);

            if (isset($applied[$version])) {
                if (!hash_equals($applied[$version], $checksum)) {
                    throw new MigrationException(
                        'Migration ' . $version . ' changed after it was applied (checksum mismatch).'
                        . ' Add a new migration instead of editing this one.',
                    );
                }

                continue;
            }

            $run = function () use ($migration, $version, $checksum, $provenance): void {
                $this->prepare($migration);
                $migration->up($this->connection);

                // The provenance columns arrive with migration 202611280023;
                // rows applied before it keep NULL rather than a guessed
                // build, so the INSERT shape follows the live schema.
                $withProvenance = SchemaUpgrade::columnExists(
                    $this->connection,
                    self::TABLE,
                    'core_version',
                );
                if ($withProvenance) {
                    $this->connection->execute(
                        'INSERT INTO ' . self::TABLE
                        . ' (version, applied_at, checksum, core_version, core_reference)'
                        . ' VALUES (:version, :applied_at, :checksum, :core_version, :core_reference)',
                        [
                            'version' => $version,
                            'applied_at' => Time::format($this->clock->now()),
                            'checksum' => $checksum,
                            'core_version' => $provenance['version'],
                            'core_reference' => $provenance['reference'],
                        ],
                    );

                    return;
                }

                $this->connection->execute(
                    'INSERT INTO ' . self::TABLE . ' (version, applied_at, checksum) VALUES (:version, :applied_at, :checksum)',
                    [
                        'version' => $version,
                        'applied_at' => Time::format($this->clock->now()),
                        'checksum' => $checksum,
                    ],
                );
            };

            if (in_array($this->connection->driver(), ['sqlite', 'pgsql'], true)) {
                $this->connection->transaction($run);
            } else {
                $run();
            }

            $done[] = $version;
        }

        return $done;
    }

    /**
     * @return array<string, string> version => checksum
     */
    public function applied(): array
    {
        $rows = $this->connection->fetchAll('SELECT version, checksum FROM ' . self::TABLE . ' ORDER BY version ASC');

        $applied = [];
        foreach ($rows as $row) {
            $applied[(string) $row['version']] = (string) $row['checksum'];
        }

        return $applied;
    }

    /**
     * Verifies the applied set against this codebase: returns a human
     * readable drift description, or null when applied == expected with
     * matching checksums. Boot uses this because the migrate-time checksum
     * hard-error alone meant a edited migration file (or a database newer
     * than the code) booted cleanly on every install until someone ran the
     * updater — which then bricked.
     */
    public function drift(): ?string
    {
        $applied = $this->applied();
        $known = [];

        foreach ($this->migrations as $migration) {
            $known[$migration->version()] = self::checksum($migration);
        }

        foreach ($applied as $version => $checksum) {
            if (!isset($known[$version])) {
                return 'The database has applied migration ' . $version
                    . ', which this code does not know. The code is older than the database; deploy the matching release.';
            }

            if (!hash_equals($known[$version], $checksum)) {
                return 'Migration ' . $version . ' changed after it was applied (checksum mismatch).'
                    . ' Restore the original file or add a new migration instead of editing this one.';
            }
        }

        return null;
    }

    public function isInstalled(): bool
    {
        try {
            $this->connection->fetchValue('SELECT version FROM ' . self::TABLE . ' LIMIT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Version 008 is checksum-frozen and already applied on installations.
     * Its legacy view copy cannot be changed, so prepare its input in
     * application code instead of editing the migration.
     */
    private function prepare(Migration $migration): void
    {
        if ($migration->version() !== LegacyStoryViewCollisionGuard::MIGRATION_VERSION) {
            return;
        }

        (new LegacyStoryViewCollisionGuard($this->connection))->prepare();
    }

    public static function checksum(Migration $migration): string
    {
        $file = (new ReflectionClass($migration))->getFileName();
        if (!is_string($file) || !is_file($file)) {
            throw new MigrationException('Cannot checksum the migration ' . $migration::class . '.');
        }

        $hash = hash_file('sha256', $file);
        if (!is_string($hash)) {
            throw new MigrationException('Cannot read the migration file ' . $file . '.');
        }

        return $hash;
    }

    private function ensureTable(): void
    {
        $this->connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
            . ' version VARCHAR(64) NOT NULL PRIMARY KEY,'
            . ' applied_at VARCHAR(20) NOT NULL,'
            . ' checksum CHAR(64) NOT NULL'
            . ')',
        );
    }
}
