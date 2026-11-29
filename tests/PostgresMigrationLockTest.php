<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Server\Migrations\MigrationLock;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * The advisory-lock migration serializer on PostgreSQL.
 *
 * Unlike SQLite's fail-fast writer lock, `pg_advisory_lock` waits, so the
 * contract here is serialization: a second migrator waits for the holder
 * and then proceeds — never interleaves. CI runs this against PostgreSQL
 * 17; without `ALOHASOCIAL_TEST_PG_DSN` the class skips.
 */
final class PostgresMigrationLockTest extends TestCase
{
    private const LOCK_KEY = 727201;

    private ?PDO $admin = null;

    private string $schema;

    private string $dsn;

    private ?string $user;

    private ?string $password;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('pdo_pgsql is not installed.');
        }

        $dsn = getenv('ALOHASOCIAL_TEST_PG_DSN');
        if (!is_string($dsn) || trim($dsn) === '') {
            self::markTestSkipped('Set ALOHASOCIAL_TEST_PG_DSN to run the PostgreSQL migration-lock tests.');
        }

        $this->dsn = $dsn;
        $user = getenv('ALOHASOCIAL_TEST_PG_USER');
        $password = getenv('ALOHASOCIAL_TEST_PG_PASSWORD');
        $this->user = is_string($user) && $user !== '' ? $user : null;
        $this->password = is_string($password) && $password !== '' ? $password : null;

        $this->admin = $this->adminConnection();
        $this->schema = 'miglock_' . bin2hex(random_bytes(6));
        $this->admin->exec('CREATE SCHEMA "' . $this->schema . '"');
    }

    protected function tearDown(): void
    {
        if ($this->admin !== null && isset($this->schema)) {
            $this->admin->exec('DROP SCHEMA IF EXISTS "' . $this->schema . '" CASCADE');
        }
    }

    public function testSecondMigratorWaitsForTheLockHolderThenRuns(): void
    {
        $holder = $this->connect();
        $waiter = $this->connect();

        // Session A holds the same advisory key MigrationLock uses.
        $holder->fetchValue('SELECT pg_advisory_lock(:key)', ['key' => self::LOCK_KEY]);

        // Without a timeout the waiter would block forever in a test; the
        // lock manager honours lock_timeout for advisory locks, so a short
        // budget proves the second migrator cannot interleave.
        $waiter->execute("SET lock_timeout = '400ms'");

        $blocked = null;
        try {
            (new MigrationLock($waiter))->run(
                static fn (): bool => true,
            );
        } catch (PDOException $exception) {
            $blocked = $exception;
        }

        self::assertNotNull($blocked, 'The second migrator ran while the advisory lock was held.');
        self::assertStringContainsString('lock timeout', strtolower($blocked->getMessage()));

        $holder->fetchValue('SELECT pg_advisory_unlock(:key)', ['key' => self::LOCK_KEY]);
        $waiter->execute('SET lock_timeout = 0');

        $ran = false;
        (new MigrationLock($waiter))->run(function () use (&$ran, $waiter): void {
            $waiter->execute('CREATE TABLE migration_lock_probe (id INTEGER)');
            $ran = true;
        });

        self::assertTrue($ran, 'The waiter never acquired the lock after release.');
        self::assertSame(1, (int) $waiter->fetchValue(
            "SELECT COUNT(*) FROM information_schema.tables"
            . " WHERE table_schema = current_schema() AND table_name = 'migration_lock_probe'",
        ));
    }

    private function adminConnection(): PDO
    {
        return new PDO($this->dsn, $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private function connect(): PdoConnection
    {
        $pdo = $this->adminConnection();
        $pdo->exec("SET TIME ZONE 'UTC'");
        $pdo->exec('SET search_path TO "' . $this->schema . '"');

        return new PdoConnection($pdo);
    }
}
