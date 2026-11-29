<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Support\UpgradeReport;
use PHPUnit\Framework\TestCase;

final class UpgradeReportTest extends TestCase
{
    public function testWriteStoresTimestampedJsonAndLastPointer(): void
    {
        $directory = sys_get_temp_dir() . '/upgrade-report-' . bin2hex(random_bytes(6));
        $report = [
            'outcome' => 'success',
            'server_version' => '1.2.3',
            'applied' => ['202611290008'],
        ];

        $path = UpgradeReport::write($directory, $report);

        self::assertNotNull($path);
        self::assertFileExists($path);
        self::assertStringStartsWith($directory . '/upgrade-', $path);
        self::assertStringEndsWith('.json', $path);

        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertSame('success', $decoded['outcome']);
        self::assertSame(['202611290008'], $decoded['applied']);

        // `last.json` mirrors the newest report for tooling that does not
        // want to list the directory.
        self::assertFileExists($directory . '/last.json');
        self::assertSame(
            json_decode((string) file_get_contents($path), true),
            json_decode((string) file_get_contents($directory . '/last.json'), true),
        );

        $this->removeTree($directory);
    }

    public function testWriteReturnsNullForUnwritableDirectory(): void
    {
        // A path inside a regular file can never become a directory.
        $blocker = sys_get_temp_dir() . '/upgrade-report-blocker-' . bin2hex(random_bytes(6));
        file_put_contents($blocker, 'not a directory');

        self::assertNull(UpgradeReport::write($blocker . '/upgrades', ['outcome' => 'success']));

        unlink($blocker);
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($directory);
    }
}
