<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Service\Cleanup\CleanupOptions;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class WorkerTest extends TestCase
{
    public function testWorkerRunsAQueuedCleanupJob(): void
    {
        $server = new TestServer();

        $job = $server->runtime->app->queue->push(
            JobType::CLEANUP,
            CleanupOptions::fromArray(['kind' => 'all', 'limit' => 10])->toArray(),
        );

        self::assertNotEmpty($job->id);
        self::assertGreaterThanOrEqual(1, $server->runtime->app->queue->pendingCount());

        self::assertSame(1, $server->runtime->app->worker->runOnce(10));
        self::assertSame(0, $server->runtime->app->queue->pendingCount());
    }

    public function testWorkerLoopStopsOnSignalAndTheNextProcessDrainsTheQueue(): void
    {
        $server = new TestServer();
        $env = $this->workerEnvironment($server);
        $root = dirname(__DIR__);

        $process = proc_open(
            [PHP_BINARY, 'bin/worker.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process, 'could not start bin/worker.php');

        // Wait for the live loop to write its heartbeat, so the signal below
        // stops a worker that is actually running, not one still booting.
        $deadline = microtime(true) + 15.0;
        $heartbeat = null;
        do {
            $heartbeat = $server->runtime->database->fetchOne(
                "SELECT value FROM runtime_state WHERE name = 'worker'",
            );
            if (is_array($heartbeat)) {
                break;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
        self::assertIsArray($heartbeat, 'the worker loop never wrote a heartbeat');

        // While the loop holds the single-instance lock, a second invocation
        // skips instead of ticking in parallel.
        $overlap = $this->runWorkerOnce($env, $root);
        self::assertSame(0, $overlap['exit']);
        self::assertStringContainsString('Another worker instance is already running', $overlap['stdout'] . $overlap['stderr']);

        // SIGTERM must be a clean shutdown: the loop acknowledges, exits 0 and
        // releases worker.lock.
        proc_terminate($process, 15);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(0, $exit, 'worker exited with ' . $exit . ': ' . $stdout . $stderr);
        self::assertStringContainsString('Worker stopped.', (string) $stdout);

        // A queued job written after the restart lives in the shared database;
        // a fresh process must see it, drain it and report the handled count.
        $job = $server->runtime->app->queue->push(
            JobType::CLEANUP,
            CleanupOptions::fromArray(['kind' => 'all', 'limit' => 10])->toArray(),
        );
        self::assertNotEmpty($job->id);

        $restarted = $this->runWorkerOnce($env, $root);
        self::assertSame(0, $restarted['exit'], $restarted['stdout'] . $restarted['stderr']);
        self::assertStringContainsString('handled=1', $restarted['stdout']);
        self::assertSame(0, $server->runtime->app->queue->pendingCount());
    }

    /**
     * @return array<string, string>
     */
    private function workerEnvironment(TestServer $server): array
    {
        $config = $server->config;

        return array_merge(getenv(), [
            'ALOHASOCIAL_INSTANCE_URL' => $config->instanceUrl,
            'ALOHASOCIAL_INSTANCE_NAME' => $config->instanceName,
            'ALOHASOCIAL_DESCRIPTION' => $config->instanceDescription,
            'ALOHASOCIAL_CONTACT_EMAIL' => $config->contactEmail,
            'ALOHASOCIAL_DB_DSN' => $config->databaseDsn,
            'ALOHASOCIAL_VAR_DIRECTORY' => $config->varDirectory,
            'ALOHASOCIAL_BLOB_DIRECTORY' => $config->blobDirectory,
            'ALOHASOCIAL_SECRET_KEY_FILE' => $config->secretKeyFile,
            'ALOHASOCIAL_DEBUG' => $config->debug ? 'true' : 'false',
            'ALOHASOCIAL_SECURE_COOKIES' => $config->secureCookies ? 'true' : 'false',
            'ALOHASOCIAL_MAIL_TRANSPORT' => $config->mailTransport,
            'ALOHASOCIAL_MAIL_FROM' => $config->mailFrom,
            'ALOHASOCIAL_MAIL_LOG_DIR' => $config->mailLogDirectory,
            'ALOHASOCIAL_ENV_FILE' => $config->envFile,
        ]);
    }

    /**
     * @param array<string, string> $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runWorkerOnce(array $env, string $root): array
    {
        $process = proc_open(
            [PHP_BINARY, 'bin/worker.php', '--once'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
