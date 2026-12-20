<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Support\EnvFile;
use AlohaSocial\Server\Support\SecretKeyFile;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Temporary files holding secret material (key files, env contents) must
 * be removed reliably: when the first unlink fails the helper zeroes the
 * file and retries, and when removal still fails it throws instead of
 * leaving secret debris behind silently. Exercised through a directory
 * path, which unlink() can never remove — the deterministic failure the
 * production race (permissions flipping mid-write) would produce.
 */
final class TempFileCleanupTest extends TestCase
{
    public function testSecretKeyTempCleanupRemovesFilesAndFailsLoudlyOtherwise(): void
    {
        $directory = sys_get_temp_dir() . '/aloha-temp-cleanup-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0o700));

        try {
            $removeTemp = new ReflectionMethod(SecretKeyFile::class, 'removeTemp');

            $file = $directory . '/.secret-key-debris';
            file_put_contents($file, "key-material\n");
            $removeTemp->invoke(null, $file);
            self::assertFileDoesNotExist($file);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot remove the temporary secret key file');
            $removeTemp->invoke(null, $directory);
        } finally {
            @rmdir($directory);
        }
    }

    public function testEnvTempCleanupRemovesFilesAndFailsLoudlyOtherwise(): void
    {
        $directory = sys_get_temp_dir() . '/aloha-temp-cleanup-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0o700));

        try {
            $removeTemp = new ReflectionMethod(EnvFile::class, 'removeTemp');

            $file = $directory . '/.env-debris';
            file_put_contents($file, "SECRET=hunter2\n");
            $removeTemp->invoke(null, $file);
            self::assertFileDoesNotExist($file);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cannot remove the temporary configuration file');
            $removeTemp->invoke(null, $directory);
        } finally {
            @rmdir($directory);
        }
    }
}
