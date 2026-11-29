<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Support;

use Throwable;

/**
 * Persists the explicit upgrade report `bin/update.php` prints (#193).
 *
 * Operators and automation can diff `var/upgrades/*.json` across releases
 * without scraping logs: each file records the outcome, the builds involved,
 * the schema versions before and after, the applied migrations, the safety
 * backup and the invariant row counts that were verified.
 *
 * Writing is best-effort: a report failure must never fail an upgrade that
 * already succeeded, so problems surface as `null` instead of exceptions.
 */
final class UpgradeReport
{
    /**
     * Write `report` as `upgrade-<UTC timestamp>-<suffix>.json` plus a
     * `last.json` pointer copy inside `directory`.
     *
     * @param array<string, mixed> $report
     */
    public static function write(string $directory, array $report): ?string
    {
        try {
            if (!is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
                return null;
            }

            $finishedAt = $report['finished_at'] ?? gmdate('Y-m-d\TH:i:s\Z');
            $stamp = str_replace([':', '.'], '-', (string) $finishedAt);
            $path = $directory . '/upgrade-' . $stamp . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.json';

            $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                return null;
            }

            $temporary = $path . '.tmp';
            if (file_put_contents($temporary, $json . "\n") === false) {
                return null;
            }
            if (!rename($temporary, $path)) {
                @unlink($temporary);

                return null;
            }

            // `last.json` lets tooling find the newest report without listing
            // the directory; a failed copy must not lose the timestamped file.
            @copy($path, $directory . '/last.json');

            return $path;
        } catch (Throwable) {
            return null;
        }
    }
}
