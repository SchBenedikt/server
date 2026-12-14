<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use PHPUnit\Framework\TestCase;

use function fclose;
use function fwrite;
use function is_array;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function stream_get_contents;

/**
 * `bin/feed-debug.php` must run its For You probe with a type-correct
 * start cursor. Regression: it passed integer 0 to
 * ForYouAdapter::page(?string $cursor), which strict_types turns into a
 * TypeError that the script swallowed as a generic query problem.
 */
final class FeedDebugScriptTest extends TestCase
{
    private string $directory;

    private string $root;

    /** @var array<string, string> */
    private array $environment;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
        $this->directory = sys_get_temp_dir() . '/alohasocial-feed-debug-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o770, true);

        $environment = getenv();
        if (!is_array($environment)) {
            $environment = [];
        }
        foreach (array_keys($environment) as $key) {
            if (str_starts_with($key, 'ALOHASOCIAL_')) {
                unset($environment[$key]);
            }
        }
        $this->environment = array_merge($environment, [
            'ALOHASOCIAL_INSTANCE_URL' => 'http://127.0.0.1:4173',
            'ALOHASOCIAL_INSTANCE_NAME' => 'Feed Debug Test',
            'ALOHASOCIAL_DB_DSN' => 'sqlite:' . $this->directory . '/server.sqlite',
            'ALOHASOCIAL_VAR_DIRECTORY' => $this->directory,
            'ALOHASOCIAL_BLOB_DIRECTORY' => $this->directory . '/blobs',
            'ALOHASOCIAL_SECRET_KEY_FILE' => $this->directory . '/secret.key',
            'ALOHASOCIAL_MAIL_TRANSPORT' => 'log',
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testFeedDebugProbesForYouWithATypeCorrectCursor(): void
    {
        [$updateStatus, , $updateError] = $this->runScript(['bin/update.php']);
        self::assertSame(0, $updateStatus, $updateError);

        [$createStatus, , $createError] = $this->runScript([
            'bin/create-account.php',
            'alice',
            'alice@example.test',
            '--password=correct-horse-battery',
        ]);
        self::assertSame(0, $createStatus, $createError);

        [$status, $output, $error] = $this->runScript(['bin/feed-debug.php', '--json']);
        self::assertSame(0, $status, $error . $output);

        $report = json_decode($output, true);
        self::assertIsArray($report, $output);
        self::assertSame('alice', $report['feed']['account'] ?? null, $output);
        $problems = implode("\n", is_array($report['problems'] ?? null) ? $report['problems'] : []);
        self::assertStringNotContainsString('must be of type', $problems);
        self::assertStringNotContainsString('Argument #3', $problems);
    }

    /**
     * @param list<string> $command script path relative to the repository root, plus arguments
     *
     * @return array{int, string, string}
     */
    private function runScript(array $command): array
    {
        $full = [PHP_BINARY, $this->root . '/' . $command[0], ...array_slice($command, 1)];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($full, $descriptors, $pipes, $this->root, $this->environment);
        self::assertIsResource($process);

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        return [$status, (string) $output, (string) $error];
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
