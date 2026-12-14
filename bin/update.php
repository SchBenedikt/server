<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Db\PdoFactory;
use AlohaSocial\Server\Migrations\MigrationRunner;
use AlohaSocial\Server\Migrations\Migrations;
use AlohaSocial\Server\Support\CoreVersion;
use AlohaSocial\Server\Support\DatabaseBackup;
use AlohaSocial\Server\Support\ServerVersion;
use AlohaSocial\Server\Support\UpgradePreflight;
use AlohaSocial\Server\Support\UpgradeReport;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// $argv is unset when register_argc_argv=Off; do not depend on that ini.
$argv ??= [];

$dryRun = false;
$quiet = false;
$noBackup = false;
$allowUnbacked = false;
$backupDirectory = null;
$keep = 10;

foreach (array_slice($argv, 1) as $option) {
    if ($option === '--dry-run') {
        $dryRun = true;
        continue;
    }

    if ($option === '--quiet' || $option === '-q') {
        $quiet = true;
        continue;
    }

    if ($option === '--no-backup') {
        $noBackup = true;
        continue;
    }

    if ($option === '--allow-unbacked') {
        $allowUnbacked = true;
        continue;
    }

    if (str_starts_with($option, '--backup-dir=')) {
        $backupDirectory = substr($option, 13);
        continue;
    }

    if (str_starts_with($option, '--keep=')) {
        $keep = max(1, (int) substr($option, 7));
        continue;
    }

    if ($option === '--help' || $option === '-h') {
        fwrite(STDOUT, <<<TEXT
Usage: php bin/update.php [options]

Applies pending migrations. When accounts exist, a verified database backup
is created first and the account count is compared before and after.

Options:
  --dry-run           Show pending migrations without changing anything
  --quiet             Only print warnings and errors
  --no-backup         Do not create a backup (not recommended)
  --allow-unbacked    Continue when a backup cannot be created
  --backup-dir=DIR    Backup directory (default: var/backups)
  --keep=N            Keep the newest N backups (default: 10)

TEXT);
        exit(0);
    }

    fwrite(STDERR, 'Unknown option: ' . $option . "\n");
    exit(2);
}

$say = static function (string $message) use ($quiet): void {
    if (!$quiet) {
        fwrite(STDOUT, $message . "\n");
    }
};

$startedAt = microtime(true);

try {
    $config = HostConfig::load($root);
    $database = PdoFactory::connect($config);
    $runner = new MigrationRunner($database, new SystemClock(), Migrations::all());
    $backups = new DatabaseBackup($database, $config);

    $installed = $runner->isInstalled();
    $applied = $installed ? $runner->applied() : [];
    $pending = [];
    foreach (Migrations::all() as $migration) {
        if (!isset($applied[$migration->version()])) {
            $pending[] = $migration->version();
        }
    }

    if ($pending === []) {
        $say('Nothing to migrate.');
        $say('Accounts: ' . ($backups->accountCount() ?? 'unknown'));
        exit(0);
    }

    $before = $backups->accountCount();

    if ($dryRun) {
        fwrite(STDOUT, "Pending migrations:\n");
        foreach ($pending as $version) {
            fwrite(STDOUT, '  - ' . $version . "\n");
        }
        fwrite(STDOUT, 'Accounts before: ' . ($before ?? 'not installed') . "\n");
        exit(0);
    }

    $preflight = UpgradePreflight::check($config, $before);
    foreach ($preflight['warnings'] as $warning) {
        fwrite(STDERR, 'Warning: ' . $warning . "\n");
    }
    if ($preflight['problems'] !== []) {
        fwrite(STDERR, "Migration stopped: preflight checks failed.\n");
        foreach ($preflight['problems'] as $problem) {
            fwrite(STDERR, '  - ' . $problem . "\n");
        }
        exit(1);
    }

    $backup = null;
    $backupError = null;

    if (!$noBackup && ($before ?? 0) > 0) {
        try {
            $backup = $backups->create($backupDirectory ?? $config->varDirectory . '/backups', $keep);
            $say('Backup: ' . $backup['path'] . ' (' . ($backup['accounts'] ?? '?') . ' accounts)');
        } catch (Throwable $exception) {
            $backupError = $exception->getMessage();
        }
    }

    if ($backupError !== null) {
        if (!$allowUnbacked) {
            fwrite(STDERR, "Migration stopped: the safety backup could not be created.\n");
            fwrite(STDERR, 'Reason: ' . $backupError . "\n");
            fwrite(STDERR, "Fix the backup problem, run php bin/backup.php manually, or pass --allow-unbacked.\n");
            exit(1);
        }

        fwrite(STDERR, 'Warning: continuing without a database backup: ' . $backupError . "\n");
    }

    $countsBefore = $backups->invariantCounts();
    $schemaBefore = $backups->schemaVersion();
    $core = CoreVersion::details();

    // The persisted upgrade report (#193): written on success and on every
    // failure past this point so operators can audit what a release did.
    $report = [
        'outcome' => 'failed',
        'started_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $startedAt),
        'server_version' => ServerVersion::current(),
        'core_version' => $core['version'],
        'core_reference' => $core['reference'],
        'schema_version_before' => $schemaBefore,
        'schema_version_after' => null,
        'pending' => $pending,
        'applied' => [],
        'accounts_before' => $before,
        'accounts_after' => null,
        'invariants_before' => $countsBefore,
        'invariants_after' => null,
        'backup' => $backup['path'] ?? null,
        'backup_error' => $backupError,
        'error' => null,
    ];
    $persistReport = static function (array $extra = []) use (&$report, $config, $startedAt): void {
        $report['finished_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $report['duration_seconds'] = round(microtime(true) - $startedAt, 3);
        $report = array_merge($report, $extra);
        $path = UpgradeReport::write($config->varDirectory . '/upgrades', $report);
        if ($path !== null) {
            fwrite(STDOUT, 'Upgrade report: ' . $path . "\n");
        } else {
            fwrite(STDERR, 'Warning: the upgrade report could not be written.' . "\n");
        }
    };

    $say('Applying ' . count($pending) . ' migration(s)...');

    try {
        $done = $runner->migrate();
    } catch (Throwable $exception) {
        $persistReport(['error' => $exception->getMessage()]);
        fwrite(STDERR, 'Migration failed: ' . $exception->getMessage() . "\n");
        if ($backup !== null) {
            fwrite(STDERR, 'The database backup is at ' . $backup['path'] . "\n");
        }
        fwrite(STDERR, "Nothing was intentionally deleted, but stop the worker and inspect the database.\n");
        exit(1);
    }

    foreach ($done as $version) {
        $say('  - ' . $version);
    }

    $after = $backups->accountCount();
    $countsAfter = $backups->invariantCounts();

    // A migration must never shrink the content tables; the worker and
    // retention cleanup may legitimately change other tables, so only the
    // invariant set is gated. Accounts keep their dedicated message.
    $shrunk = [];
    foreach ($countsBefore as $table => $count) {
        $now = $countsAfter[$table] ?? 0;
        if ($now < $count) {
            $shrunk[$table] = $count . ' -> ' . $now;
        }
    }
    unset($shrunk['account']);

    if ($before !== null && ($after === null || $after < $before)) {
        $shrunk['account'] = $before . ' -> ' . ($after ?? 'missing');
    }

    if ($shrunk !== []) {
        $persistReport([
            'error' => 'content verification failed: ' . implode(', ', array_keys($shrunk)),
            'accounts_after' => $after,
            'invariants_after' => $countsAfter,
            'schema_version_after' => $backups->schemaVersion(),
        ]);
        fwrite(STDERR, "Content verification failed; rows were lost:\n");
        foreach ($shrunk as $table => $change) {
            fwrite(STDERR, '  - ' . $table . ': ' . $change . "\n");
        }
        if ($backup !== null) {
            fwrite(STDERR, 'Restore the verified backup before serving requests: ' . $backup['path'] . "\n");
            if ($backup['driver'] === 'sqlite') {
                fwrite(STDERR, "  1. stop the web server and worker\n");
                fwrite(STDERR, "  2. cp '" . $backup['path'] . "' '" . substr($config->databaseDsn, 7) . "'\n");
                fwrite(STDERR, "  3. remove stale -wal/-shm files next to the database\n");
                fwrite(STDERR, "  4. start the services and run php bin/doctor.php\n");
            } else {
                fwrite(STDERR, "  pg_restore --clean --if-exists --dbname='" . $backups->databaseLabel() . "' '" . $backup['path'] . "'\n");
            }
        }
        exit(2);
    }

    $say('Accounts preserved: ' . ($after ?? 'unknown'));

    $preserved = [];
    foreach ($countsBefore as $table => $count) {
        $preserved[] = $table . '=' . ($countsAfter[$table] ?? 'missing');
    }
    if ($preserved !== []) {
        $say('Content preserved: ' . implode(', ', $preserved));
    }

    $say('Schema version: ' . ($backups->schemaVersion() ?? 'unknown'));

    // The explicit upgrade report (#193): an operator or automation can
    // record exactly which builds produced this schema without reading logs.
    // The same payload is persisted under var/upgrades for later audits.
    $say('Build: server ' . ServerVersion::current()
        . ' · core ' . $core['version']
        . ($core['reference'] !== null ? ' (' . $core['reference'] . ')' : ''));
    $persistReport([
        'outcome' => 'success',
        'applied' => $done,
        'accounts_after' => $after,
        'invariants_after' => $countsAfter,
        'schema_version_after' => $backups->schemaVersion(),
    ]);
    $say(count($done) . ' migration(s) applied in '
        . round(microtime(true) - $startedAt, 1) . 's'
        . ($backup !== null ? ' · backup ' . $backup['path'] : ' · no backup'));
} catch (Throwable $exception) {
    if (isset($persistReport)) {
        $persistReport(['error' => $exception->getMessage()]);
    }
    fwrite(STDERR, 'Update failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
