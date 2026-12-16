<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Cutover\CutoverRunnerFactory;
use AlohaSocial\Server\Db\PdoFactory;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// $argv is unset when register_argc_argv=Off; do not depend on that ini.
$argv ??= [];
$args = array_slice($argv, 1);
$command = $args[0] ?? '';

if ($command === '--help' || $command === '-h' || $command === 'help') {
    fwrite(STDOUT, "Usage:\n"
        . "  php bin/cutover.php export --output=FILE   write a validated cutover export (v25)\n"
        . "  php bin/cutover.php validate FILE          validate an export without importing\n"
        . "  php bin/cutover.php import FILE            validate-first import into this instance\n"
        . "  php bin/cutover.php verify                 export + validate + re-import (round trip)\n"
        . "\n"
        . "Sections the ports cannot enumerate (queue, activity log, account moves,\n"
        . "remote ATProto records/accounts) are reported as omitted on export and\n"
        . "deferred by absence on import; accounts are host-owned and never written\n"
        . "by the core importer.\n");
    exit(0);
}

$output = null;
$file = null;
foreach (array_slice($args, 1) as $option) {
    if (str_starts_with($option, '--output=')) {
        $output = substr($option, 9);
        continue;
    }
    if ($option === '--help' || $option === '-h') {
        fwrite(STDOUT, "Usage: php bin/cutover.php export|validate|import|verify\n");
        exit(0);
    }
    if (!str_starts_with($option, '-')) {
        $file = $option;
        continue;
    }
    fwrite(STDERR, 'Unknown option: ' . $option . "\n");
    exit(2);
}

if (!in_array($command, ['export', 'validate', 'import', 'verify'], true)) {
    fwrite(STDERR, "Unknown command: {$command}\n");
    exit(2);
}
if (($command === 'validate' || $command === 'import') && ($file === null || !is_file($file))) {
    fwrite(STDERR, "{$command} needs an existing export file.\n");
    exit(2);
}
if ($command === 'export' && $output === null) {
    fwrite(STDERR, "export needs --output=FILE.\n");
    exit(2);
}

try {
    $config = HostConfig::load($root);
    $database = PdoFactory::connect($config);
    $runner = CutoverRunnerFactory::create($database, $config, new AccountRepository($database, new SystemClock()), new SystemClock());

    if ($command === 'export') {
        $report = $runner->export(new \DateTimeImmutable());
        $json = json_encode($report->dataset, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($output, $json . "\n") === false) {
            fwrite(STDERR, "Cannot write {$output}\n");
            exit(1);
        }
        fwrite(STDOUT, "Wrote {$output} (format v25)\n");
        foreach ($report->counts() as $section => $count) {
            fwrite(STDOUT, "  {$section}: {$count}\n");
        }
        if ($report->omittedSections !== []) {
            fwrite(STDOUT, 'Omitted: ' . implode(', ', $report->omittedSections) . "\n");
        }
        exit(0);
    }

    if ($command === 'validate') {
        $report = $runner->validate((string) file_get_contents($file), basename($file));
        foreach ($report->violations() as $violation) {
            fwrite(STDOUT, $violation->record . ' [' . $violation->field . '] ' . $violation->message . "\n");
        }
        fwrite(STDOUT, 'Validation ' . $report->status() . ': ' . count($report->violations()) . " finding(s)\n");
        exit($report->exitCode());
    }

    if ($command === 'import') {
        $report = $runner->import((string) file_get_contents($file), basename($file));
        foreach ($report->conflicts as $conflict) {
            fwrite(STDOUT, 'Conflict: ' . $conflict . "\n");
        }
        if ($report->deferredSections !== []) {
            fwrite(STDOUT, 'Deferred: ' . implode(', ', $report->deferredSections) . "\n");
        }
        foreach ($report->imported as $section => $count) {
            if ($count > 0) {
                fwrite(STDOUT, "  imported {$section}: {$count}\n");
            }
        }
        fwrite(STDOUT, 'Import ' . $report->status() . "\n");
        exit($report->exitCode());
    }

    $roundTrip = $runner->verifyRoundTrip(new \DateTimeImmutable());
    foreach ($roundTrip->import->conflicts as $conflict) {
        fwrite(STDOUT, 'Conflict: ' . $conflict . "\n");
    }
    if ($roundTrip->export->omittedSections !== []) {
        fwrite(STDOUT, 'Omitted on export: ' . implode(', ', $roundTrip->export->omittedSections) . "\n");
    }
    if ($roundTrip->import->deferredSections !== []) {
        fwrite(STDOUT, 'Deferred on import: ' . implode(', ', $roundTrip->import->deferredSections) . "\n");
    }
    fwrite(STDOUT, 'Round trip ' . ($roundTrip->passed() ? 'passed' : 'FAILED')
        . ' (validation ' . $roundTrip->validation->status() . ', import ' . $roundTrip->import->status() . ")\n");
    exit($roundTrip->exitCode());
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cutover failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
