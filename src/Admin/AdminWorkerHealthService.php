<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Migrations\CoreSchemaFingerprint;
use AlohaSocial\Server\Support\LogRedactor;
use Throwable;

/**
 * Worker health and public readiness: heartbeat/task-state writers the
 * worker loop calls, the per-task health listing, worker online status,
 * feed freshness, and the orchestrator readiness probe.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * and bin/worker.php talk to).
 */
final class AdminWorkerHealthService
{
    private const WORKER_HEARTBEAT = 'worker';

    private const TASK_HEARTBEAT_PREFIX = 'worker_task.';

    private const TASK_STALE_SECONDS = 600;

    /** Success writes are throttled; the worker loop runs several times a second. */
    private const TASK_WRITE_INTERVAL = 15;

    /** @var array<string, int> */
    private array $taskWriteThrottle = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly AdminJobsService $jobs,
    ) {
    }

    /**
     * Writes the worker heartbeat. Called once per loop by `bin/worker.php`.
     */
    public function heartbeat(): void
    {
        $now = Time::format($this->clock->now());

        $updated = $this->db->execute(
            'UPDATE runtime_state SET value = :value, updated_at = :updated_at WHERE name = :name',
            ['value' => (string) time(), 'updated_at' => $now, 'name' => self::WORKER_HEARTBEAT],
        );

        if ($updated === 0) {
            $this->db->execute(
                'INSERT INTO runtime_state (name, value, updated_at) VALUES (:name, :value, :updated_at)',
                ['name' => self::WORKER_HEARTBEAT, 'value' => (string) time(), 'updated_at' => $now],
            );
        }
    }

    /**
     * Records that a periodic worker task completed. Called by `bin/worker.php`
     * after each bounded step so diagnostics can distinguish a live worker
     * from one whose background pipelines silently stopped.
     */
    public function taskSuccess(string $task): void
    {
        $this->recordTask($task, 'ok');
    }

    /**
     * Records a failed worker task. The reason is truncated and never carries
     * request bodies, secrets or actor tokens.
     */
    public function taskFailure(string $task, string $reason): void
    {
        $this->recordTask($task, 'fail', $reason);
    }

    private function recordTask(string $task, string $outcome, ?string $reason = null): void
    {
        $task = (string) preg_replace('/[^a-z0-9-]/', '', strtolower($task));
        if ($task === '') {
            return;
        }

        $now = time();
        if ($outcome === 'ok') {
            if (isset($this->taskWriteThrottle[$task])
                && $now - $this->taskWriteThrottle[$task] < self::TASK_WRITE_INTERVAL) {
                return;
            }
            $this->taskWriteThrottle[$task] = $now;
        }

        $name = self::TASK_HEARTBEAT_PREFIX . $task;
        $row = $this->db->fetchOne(
            'SELECT value FROM runtime_state WHERE name = :name',
            ['name' => $name],
        );
        $data = is_array($row) ? json_decode((string) $row['value'], true) : null;
        $data = is_array($data) ? $data : [];

        if ($outcome === 'ok') {
            // The last failure reason stays visible until the next failure;
            // diagnostics benefit from knowing what broke even after recovery.
            $data['ok'] = $now;
        } else {
            $data['fail'] = $now;
            // Reasons are exception messages from the worker ticks; scrub
            // credential-shaped material before it is stored (and shown
            // in the admin overview) — truncation alone is not sanitization.
            $data['error'] = LogRedactor::text($reason ?? 'unknown', 200);
        }

        $value = json_encode($data, JSON_THROW_ON_ERROR);
        $updated = $this->db->execute(
            'UPDATE runtime_state SET value = :value, updated_at = :updated_at WHERE name = :name',
            ['value' => $value, 'updated_at' => Time::format($this->clock->now()), 'name' => $name],
        );
        if ($updated === 0) {
            $this->db->execute(
                'INSERT INTO runtime_state (name, value, updated_at) VALUES (:name, :value, :updated_at)',
                ['name' => $name, 'value' => $value, 'updated_at' => Time::format($this->clock->now())],
            );
        }
    }

    /**
     * Per-task worker health for the diagnostics surface. Only tasks that have
     * reported at least once are listed, so disabled pipelines (for example
     * AT Protocol sync without a relay) never warn.
     *
     * @return list<array<string, mixed>>
     */
    public function workerTasks(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT name, value FROM runtime_state WHERE name LIKE '" . self::TASK_HEARTBEAT_PREFIX . "%'",
        );

        $now = time();
        $tasks = [];
        foreach ($rows as $row) {
            $data = json_decode((string) $row['value'], true);
            if (!is_array($data)) {
                continue;
            }
            $ok = isset($data['ok']) ? (int) $data['ok'] : null;
            $age = $ok === null ? null : $now - $ok;
            $tasks[] = [
                'task' => substr((string) $row['name'], strlen(self::TASK_HEARTBEAT_PREFIX)),
                'last_ok_seconds_ago' => $age,
                'stale' => $age === null || $age > self::TASK_STALE_SECONDS,
                'last_failure_seconds_ago' => isset($data['fail']) ? $now - (int) $data['fail'] : null,
                // Rows written before write-side redaction are scrubbed
                // again on read so legacy secrets cannot surface either.
                'error' => isset($data['error']) ? LogRedactor::text((string) $data['error'], 200) : null,
            ];
        }
        usort($tasks, static fn (array $a, array $b): int => $a['task'] <=> $b['task']);

        return $tasks;
    }
    /**
     * Public readiness for orchestrators: HTTP liveness is the separate
     * `/healthz` route; this checks the state that actually serves requests.
     * No secret, DSN or raw exception text is returned.
     *
     * @return array<string, mixed>
     */
    public function readiness(): array
    {
        $database = false;
        try {
            $this->db->fetchValue('SELECT 1');
            CoreSchemaFingerprint::assertCurrent($this->db);
            $database = true;
        } catch (Throwable) {
            $database = false;
        }

        // Every probe below reads the database; during an outage the report
        // must still render `unavailable` instead of throwing a 500. The
        // initial SELECT 1 can pass while a later probe fails (table dropped
        // mid-request, connection lost between probes), so the whole probe
        // set runs under the same guard and falls back to unavailable.
        $worker = ['online' => false, 'last_beat' => null, 'updated_at' => null, 'age_seconds' => null];
        $queue = ['pending' => 0, 'running' => 0, 'dead' => 0, 'oldest_pending' => null];
        $feed = ['status' => 'unknown', 'detail' => 'Database unavailable'];
        if ($database) {
            try {
                $worker = $this->workerStatus();
                $queue = $this->jobs->queueCounts();
                $feed = $this->feedFreshness($queue);
            } catch (Throwable) {
                $database = false;
                $worker = ['online' => false, 'last_beat' => null, 'updated_at' => null, 'age_seconds' => null];
                $queue = ['pending' => 0, 'running' => 0, 'dead' => 0, 'oldest_pending' => null];
                $feed = ['status' => 'unknown', 'detail' => 'Database unavailable'];
            }
        }
        $ready = $database;

        // Readiness stays green while the app can serve; a stale feed or an
        // offline worker degrades the report instead of failing the probe,
        // so orchestrators can alert on freshness separately (#170).
        $status = !$ready ? 'unavailable' : (!$worker['online'] || $feed['status'] === 'warn' ? 'degraded' : 'ok');

        return [
            'status' => $status,
            'ready' => $ready,
            'checks' => [
                'database' => [
                    'status' => $database ? 'ok' : 'error',
                    'detail' => $database ? 'Reachable and schema current' : 'Unavailable, migration pending or schema drift',
                ],
                'worker' => [
                    'status' => $worker['online'] ? 'ok' : 'warn',
                    'last_beat' => $worker['last_beat'],
                ],
                'feed' => [
                    'status' => $feed['status'],
                    'detail' => $feed['detail'],
                ],
                'queue' => [
                    'status' => (int) ($queue['dead'] ?? 0) > 0 ? 'warn' : 'ok',
                    'pending' => (int) ($queue['pending'] ?? 0),
                    'running' => (int) ($queue['running'] ?? 0),
                    'dead' => (int) ($queue['dead'] ?? 0),
                    'oldest_pending' => $queue['oldest_pending'] ?? null,
                ],
            ],
        ];
    }
    /**
     * Feed catch-up signal for #170: app readiness alone does not prove fresh
     * federated content, so the card reports cache freshness and queue backlog
     * age. A quiet instance is healthy; a backed-up queue is not.
     *
     * @param array<string, mixed> $queue
     * @return array{status: string, detail: string}
     */
    public function feedFreshness(array $queue): array
    {
        $latest = $this->db->fetchValue(
            'SELECT MAX(published_at) FROM social_remote_post WHERE deleted_at IS NULL',
        );
        $latestAge = $this->ageOf(is_string($latest) ? $latest : null);

        $pending = (int) ($queue['pending'] ?? 0);
        $oldest = $queue['oldest_pending'] ?? null;
        $oldestAge = $this->ageOf(is_string($oldest) ? $oldest : null);

        $detail = ($latestAge === null
                ? 'No federated posts cached yet'
                : 'Latest remote post ' . $this->describeAge($latestAge) . ' ago')
            . ' · ' . ($pending === 0
                ? 'queue empty'
                : $pending . ' job(s) pending'
                    . ($oldestAge === null ? '' : ', oldest ' . $this->describeAge($oldestAge)));

        return [
            'status' => $pending > 0 && $oldestAge !== null && $oldestAge > 3600 ? 'warn' : 'ok',
            'detail' => $detail,
        ];
    }

    private function ageOf(?string $timestamp): ?int
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }

        try {
            return max(0, $this->clock->now()->getTimestamp() - Time::parse($timestamp)->getTimestamp());
        } catch (Throwable) {
            return null;
        }
    }

    private function describeAge(int $seconds): string
    {
        if ($seconds < 3600) {
            return max(1, (int) round($seconds / 60)) . ' min';
        }
        if ($seconds < 86400) {
            return (int) round($seconds / 3600) . ' h';
        }

        return (int) round($seconds / 86400) . ' d';
    }

    /**
     * @return array<string, mixed>
     */
    public function workerStatus(): array
    {
        try {
            $row = $this->db->fetchOne(
                'SELECT value, updated_at FROM runtime_state WHERE name = :name',
                ['name' => self::WORKER_HEARTBEAT],
            );
        } catch (Throwable) {
            // The heartbeat is advisory: a failing read reports "offline"
            // instead of failing every admin screen that embeds this probe.
            return ['online' => false, 'last_beat' => null, 'updated_at' => null, 'age_seconds' => null];
        }
        if ($row === null) {
            return ['online' => false, 'last_beat' => null, 'updated_at' => null, 'age_seconds' => null];
        }

        $timestamp = (int) $row['value'];
        $age = time() - $timestamp;

        return [
            'online' => $age <= 90,
            'last_beat' => $this->relativeSeconds($age),
            'updated_at' => (string) $row['updated_at'],
            'age_seconds' => $age,
        ];
    }
    private function relativeSeconds(int $age): string
    {
        if ($age < 5) {
            return 'just now';
        }
        if ($age < 60) {
            return $age . ' seconds ago';
        }
        if ($age < 3600) {
            return (int) floor($age / 60) . ' minutes ago';
        }

        return (int) floor($age / 3600) . ' hours ago';
    }
}
