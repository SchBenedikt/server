<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Support\DatabaseBackup;
use AlohaSocial\Server\Tests\Support\TestServer;
use PDO;
use PHPUnit\Framework\TestCase;

final class DatabaseBackupTest extends TestCase
{
    /**
     * The backup transport must be the connection PDO actually used: a
     * hand-rebuilt host/port/dbname dropped DSN-embedded credentials and
     * sslmode, so pg_dump failed against databases the app connected to
     * fine — and every boot looped on it.
     */
    public function testPostgresConnInfoPreservesTheConfiguredDsn(): void
    {
        // Embedded credentials and sslmode survive verbatim; config values
        // only fill gaps.
        self::assertSame(
            'host=db.internal port=5433 dbname=aloha user=aloha password=s3cr3t sslmode=require',
            DatabaseBackup::postgresConnInfo(
                'pgsql:host=db.internal;port=5433;dbname=aloha;user=aloha;password=s3cr3t;sslmode=require',
                'ignored-user',
                'ignored-pass',
            ),
        );

        // Semicolon DSN without credentials gains them from the config.
        self::assertSame(
            'host=db.internal dbname=aloha user=aloha password=s3cr3t',
            DatabaseBackup::postgresConnInfo('pgsql:host=db.internal;dbname=aloha', 'aloha', 's3cr3t'),
        );

        // URI form passes through, with config credentials injected only
        // when the URI carries none.
        self::assertSame(
            'postgresql://aloha:s3cr3t@db.internal:5432/aloha?sslmode=require',
            DatabaseBackup::postgresConnInfo('postgresql://db.internal:5432/aloha?sslmode=require', 'aloha', 's3cr3t'),
        );
        self::assertSame(
            'postgres://aloha:s3cr3t@db.internal/aloha',
            DatabaseBackup::postgresConnInfo('postgres://aloha:s3cr3t@db.internal/aloha', 'other', 'ignored'),
        );

        // A URI user without a password gains the configured password.
        self::assertSame(
            'postgres://aloha:s3cr3t@db.internal/aloha',
            DatabaseBackup::postgresConnInfo('postgres://aloha@db.internal/aloha', 'other', 's3cr3t'),
        );

        // Credentials needing quoting are escaped as libpq conninfo values.
        self::assertSame(
            "host=db.internal dbname=aloha user='alo ha' password='s3cr\\'et'",
            DatabaseBackup::postgresConnInfo('pgsql:host=db.internal;dbname=aloha', 'alo ha', "s3cr'et"),
        );
    }

    public function testPostgresConnInfoRequiresADatabaseName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The PostgreSQL DSN has no dbname.');
        DatabaseBackup::postgresConnInfo('pgsql:host=db.internal', null, null);
    }

    public function testSqliteBackupIsVerifiedAndRecordsTheAccountCount(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');
        $server->createAccount('bob');

        $backup = (new DatabaseBackup($server->runtime->database, $server->config))->create(
            $server->config->varDirectory . '/backups',
        );

        self::assertFileExists($backup['path']);
        self::assertFileExists($backup['metadata_path']);
        self::assertSame('sqlite', $backup['driver']);
        self::assertSame(2, $backup['accounts']);
        self::assertGreaterThan(0, $backup['bytes']);

        $metadata = json_decode((string) file_get_contents($backup['metadata_path']), true);
        self::assertIsArray($metadata);
        self::assertSame('alohasocial.database-backup', $metadata['format']);
        self::assertSame(2, $metadata['accounts']);
        self::assertIsString($metadata['sha256']);
        self::assertSame(hash_file('sha256', $backup['path']), $metadata['sha256']);
        self::assertIsString($metadata['core_version']);
        self::assertIsString($metadata['key_fingerprint']);

        $copy = new PDO('sqlite:' . $backup['path'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame(2, (int) $copy->query('SELECT COUNT(*) FROM account')->fetchColumn());
        self::assertSame('ok', $copy->query('PRAGMA quick_check')->fetchColumn());
    }

    public function testRetentionKeepsOnlyTheNewestBackups(): void
    {
        $server = new TestServer();
        $service = new DatabaseBackup($server->runtime->database, $server->config);
        $directory = $server->config->varDirectory . '/backups';

        for ($i = 0; $i < 3; $i++) {
            $service->create($directory, 2);
            usleep(10_000);
        }

        $files = glob($directory . '/alohasocial-*.sqlite');
        self::assertIsArray($files);
        self::assertCount(2, $files);
        self::assertCount(2, glob($directory . '/alohasocial-*.json') ?: []);
    }

    public function testPruneFailuresAreLoggedInsteadOfSwallowed(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');
        $service = new DatabaseBackup($server->runtime->database, $server->config);
        $directory = $server->config->varDirectory . '/backups';
        mkdir($directory, 0o770, true);

        // A directory where an aged backup file belongs: unlink() must fail
        // on it, and the failure has to reach the log instead of vanishing.
        $stuck = $directory . '/alohasocial-20260101-000000-abcdef.sqlite';
        mkdir($stuck);
        touch($stuck, time() - 3600);

        $log = tempnam(sys_get_temp_dir(), 'backup-prune-');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);
        try {
            $backup = $service->create($directory, 1);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        try {
            self::assertFileExists($backup['path'], 'the new backup itself must succeed');
            self::assertDirectoryExists($stuck);
            $contents = (string) file_get_contents($log);
            self::assertStringContainsString('Backup retention could not remove alohasocial-20260101-000000-abcdef.sqlite', $contents);
        } finally {
            @rmdir($stuck);
            @unlink($log);
        }
    }

    public function testVerifyAcceptsAnIntactBackupAndRejectsCorruption(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');

        $service = new DatabaseBackup($server->runtime->database, $server->config);
        $backup = $service->create($server->config->varDirectory . '/backups');

        $result = $service->verify($backup['path']);
        self::assertTrue($result['ok'], implode('; ', $result['problems']));
        self::assertSame('sqlite', $result['metadata']['driver']);

        $corrupt = $backup['path'] . '.copy';
        copy($backup['path'], $corrupt);
        copy($backup['metadata_path'], $corrupt . 'x');
        rename($corrupt . 'x', substr($corrupt, 0, (int) strrpos($corrupt, '.')) . '.json');
        file_put_contents($corrupt, 'x', FILE_APPEND);

        $failed = $service->verify($corrupt);
        self::assertFalse($failed['ok']);
        self::assertNotEmpty($failed['problems']);

        @unlink($corrupt);
        @unlink(substr($corrupt, 0, (int) strrpos($corrupt, '.')) . '.json');
    }

    public function testVerifyReportsABackupThatPredatesIntegrityTracking(): void
    {
        $server = new TestServer();
        $service = new DatabaseBackup($server->runtime->database, $server->config);
        $backup = $service->create($server->config->varDirectory . '/backups');

        $metadataPath = $backup['metadata_path'];
        $metadata = json_decode((string) file_get_contents($metadataPath), true);
        unset($metadata['sha256']);
        file_put_contents($metadataPath, json_encode($metadata));

        $result = $service->verify($backup['path']);
        self::assertFalse($result['ok']);
    }

    public function testVerifyFailsWhenTheMetadataIsMissing(): void
    {
        $server = new TestServer();
        $service = new DatabaseBackup($server->runtime->database, $server->config);
        $backup = $service->create($server->config->varDirectory . '/backups');

        unlink($backup['metadata_path']);

        $result = $service->verify($backup['path']);
        self::assertFalse($result['ok']);
        self::assertStringContainsString('metadata', implode(' ', $result['problems']));
    }

    public function testAccountCountIsNullBeforeTheSchemaExists(): void
    {
        $server = new TestServer();
        $server->runtime->database->execute('DROP TABLE account');

        self::assertNull((new DatabaseBackup($server->runtime->database, $server->config))->accountCount());
    }

    public function testInvariantCountsCoverTheContentTablesAndSkipMissingOnes(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');
        $counts = (new DatabaseBackup($server->runtime->database, $server->config))->invariantCounts();

        self::assertSame(1, $counts['account']);
        self::assertArrayHasKey('social_post', $counts);
        self::assertArrayHasKey('social_follower', $counts);
        self::assertArrayHasKey('social_following', $counts);
        self::assertArrayHasKey('social_attachment', $counts);
        self::assertArrayNotHasKey('social_job', $counts);

        $server->runtime->database->execute('DROP TABLE social_post');
        $counts = (new DatabaseBackup($server->runtime->database, $server->config))->invariantCounts();
        self::assertArrayNotHasKey('social_post', $counts);
        self::assertSame(1, $counts['account']);
    }
}
