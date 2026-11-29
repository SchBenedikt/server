<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The `--digest-out` document is the differential contract for #187: the
 * same seed parameters must produce the same semantic graph on any host.
 * These tests run the real `bin/seed-fixture.php` in subprocesses against
 * throwaway instances and compare digests.
 */
final class SeedFixtureDigestTest extends TestCase
{
    private string $root;

    /** @var list<string> */
    private array $directories = [];

    /** @var array<string, true> */
    private array $migrated = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            $this->removeDirectory($directory);
        }
    }

    public function testSameSeedProducesIdenticalDigestsOnIndependentInstances(): void
    {
        $first = $this->seedInstance('first');
        $second = $this->seedInstance('second');

        $a = $this->digest($first);
        $b = $this->digest($second);

        self::assertSame($a['dataset'], $b['dataset']);
        self::assertSame($a['actors'], $b['actors']);
        self::assertSame($a['posts'], $b['posts']);
        self::assertSame($a['follows'], $b['follows']);
        self::assertSame($a['core'], $b['core']);
        self::assertSame($a['database'], $b['database']);
    }

    public function testRerunningInTheSameInstanceIsIdempotent(): void
    {
        $directory = $this->seedInstance('idem');
        $before = $this->digest($directory);

        $this->runSeed($directory, 'digest-rerun.json');
        $after = $this->digest($directory, 'digest-rerun.json');

        self::assertSame($before['dataset'], $after['dataset']);
        self::assertSame($before['posts'], $after['posts']);
        self::assertSame($before['follows'], $after['follows']);
    }

    public function testADifferentSeedProducesADifferentGraph(): void
    {
        $directory = $this->freshDirectory('other');
        $this->runSeed($directory, 'digest-a.json');
        $this->runSeed($directory, 'digest-b.json', 188);

        $a = $this->digest($directory, 'digest-a.json');
        $b = $this->digest($directory, 'digest-b.json');

        self::assertNotSame($a['posts'], $b['posts']);
    }

    private function seedInstance(string $name): string
    {
        $directory = $this->freshDirectory($name);
        $this->runSeed($directory, 'digest.json');

        return $directory;
    }

    private function freshDirectory(string $name): string
    {
        $directory = sys_get_temp_dir() . '/alohasocial-seed-' . $name . '-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o770, true);
        $this->directories[] = $directory;

        return $directory;
    }

    /**
     * @return array<string, mixed>
     */
    private function digest(string $directory, string $file = 'digest.json'): array
    {
        $path = $directory . '/' . $file;
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);
        // The wall-clock stamp is the only field allowed to differ.
        unset($decoded['created_at']);

        return $decoded;
    }

    private function ensureMigrated(string $directory): void
    {
        if (isset($this->migrated[$directory])) {
            return;
        }

        $this->runCommand($directory, [
            PHP_BINARY,
            $this->root . '/bin/update.php',
            '--no-backup',
        ]);
        $this->migrated[$directory] = true;
    }

    /**
     * @param list<string> $command
     */
    private function runCommand(string $directory, array $command): void
    {
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $this->environment($directory),
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        self::assertSame(0, $status, implode(' ', $command) . ' failed: ' . $output . $error);
    }

    private function runSeed(string $directory, string $digestFile, int $seed = 187): void
    {
        $this->ensureMigrated($directory);

        $this->runCommand($directory, [
            PHP_BINARY,
            $this->root . '/bin/seed-fixture.php',
            '--accounts=5',
            '--posts=12',
            '--follows=2',
            '--likes',
            '--boosts',
            '--seed=' . $seed,
            '--digest-out=' . $directory . '/' . $digestFile,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function environment(string $directory): array
    {
        $environment = getenv();
        if (!is_array($environment)) {
            $environment = [];
        }

        return array_merge($environment, [
            'ALOHASOCIAL_VAR_DIRECTORY' => $directory,
            'ALOHASOCIAL_DB_DSN' => 'sqlite:' . $directory . '/server.sqlite',
            'ALOHASOCIAL_BLOB_DIRECTORY' => $directory . '/blobs',
            'ALOHASOCIAL_SECRET_KEY_FILE' => $directory . '/secret.key',
            'ALOHASOCIAL_MAIL_LOG_DIR' => $directory . '/mail',
            'ALOHASOCIAL_INSTANCE_URL' => 'http://localhost:3000',
        ]);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
