<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Per-directory line-coverage gate over PHPUnit Clover reports.
 *
 * Usage: php tools/coverage-gate.php build/coverage.xml [more.xml ...]
 *
 * Multiple reports are merged by per-line maximum hit count (the same
 * semantics as running the batches separately and combining). Thresholds
 * are a ratchet: they sit a few points below the measured baseline and
 * may only move up (when coverage improves) — never down to make a red
 * build pass. Measured baseline at introduction (full suite, pcov):
 * Auth 90.5%, Accounts 92.0%, Federation 80.9%, Http 82.4%, total 83.7%.
 *
 * @var array<string, float> directory => minimum line coverage percent
 */
$thresholds = [
    'src/Auth' => 85.0,
    'src/Accounts' => 87.0,
    'src/Federation' => 75.0,
    'src/Http' => 77.0,
    'src' => 78.0,
];

$files = array_slice($argv, 1);
if ($files === []) {
    fwrite(STDERR, "Usage: php tools/coverage-gate.php <coverage.xml> [...]\n");
    exit(2);
}

/** @var array<string, array<int, int>> $merged file => line => hits */
$merged = [];
foreach ($files as $file) {
    if (!is_file($file)) {
        fwrite(STDERR, 'Coverage report not found: ' . $file . "\n");
        exit(2);
    }
    $xml = simplexml_load_file($file);
    if ($xml === false) {
        fwrite(STDERR, 'Cannot parse coverage report: ' . $file . "\n");
        exit(2);
    }
    foreach ($xml->xpath('//file') ?: [] as $node) {
        $name = (string) $node['name'];
        $merged[$name] ??= [];
        foreach ($node->xpath('line') ?: [] as $line) {
            $num = (int) $line['num'];
            $count = (int) $line['count'];
            $merged[$name][$num] = max($merged[$name][$num] ?? 0, $count);
        }
    }
}

/** @var array<string, array{0: int, 1: int}> $perDirectory covered/total */
$perDirectory = [];
$root = dirname(__DIR__);
foreach ($merged as $name => $lines) {
    $relative = str_starts_with($name, $root . '/') ? substr($name, strlen($root) + 1) : $name;
    if (!str_starts_with($relative, 'src/')) {
        continue;
    }
    $parts = explode('/', $relative);
    $directory = count($parts) >= 2 ? $parts[0] . '/' . $parts[1] : $parts[0];
    foreach ([$directory, 'src'] as $bucket) {
        $perDirectory[$bucket] ??= [0, 0];
        $perDirectory[$bucket][1] += count($lines);
        foreach ($lines as $count) {
            if ($count > 0) {
                $perDirectory[$bucket][0]++;
            }
        }
    }
}

$failed = false;
foreach ($thresholds as $directory => $minimum) {
    [$covered, $total] = $perDirectory[$directory] ?? [0, 0];
    $percent = $total === 0 ? 100.0 : $covered / $total * 100;
    $status = $percent + 1e-9 >= $minimum ? 'PASS' : 'FAIL';
    if ($status === 'FAIL') {
        $failed = true;
    }
    printf("%s %s: %.2f%% (%d/%d lines, minimum %.1f%%)\n", $status, $directory, $percent, $covered, $total, $minimum);
}

exit($failed ? 1 : 0);
