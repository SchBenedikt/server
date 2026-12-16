<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Support\LogRedactor;
use Closure;
use Throwable;

/**
 * Queue administration: listing/inspecting jobs, retrying or deleting dead
 * jobs, purging old dead jobs and running one worker tick on demand.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to) so the job-queue surface can evolve independently. Audit
 * recording stays with the facade via the injected recorder, keeping one
 * audit writer for the whole admin API.
 */
final class AdminJobsService
{
    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Application $app,
        private readonly Closure $record,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function jobs(string $state = 'all', int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $where = '';
        if ($state === 'pending') {
            $where = ' WHERE dead_at IS NULL AND reserved_at IS NULL';
        } elseif ($state === 'running') {
            $where = ' WHERE dead_at IS NULL AND reserved_at IS NOT NULL';
        } elseif ($state === 'dead') {
            $where = ' WHERE dead_at IS NOT NULL';
        } else {
            $state = 'all';
        }

        $rows = $this->db->fetchAll(
            'SELECT * FROM social_job' . $where . ' ORDER BY available_at ASC, id ASC LIMIT ' . $limit,
        );

        return [
            'jobs' => array_map(fn (array $row): array => $this->jobRow($row), $rows),
            'counts' => $this->queueCounts(),
            'state' => $state,
            'error_classes' => $this->errorClasses($rows),
        ];
    }

    /**
     * Failure classification for the listed dead jobs: the exception class
     * prefix of each sanitized last_error, counted so an operator can see
     * at a glance whether deaths cluster on one cause (for example a remote
     * rejection) instead of reading every row.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, int>
     */
    private function errorClasses(array $rows): array
    {
        $classes = [];
        foreach ($rows as $row) {
            if ($row['dead_at'] === null || !is_string($row['last_error'] ?? null) || $row['last_error'] === '') {
                continue;
            }

            $class = strstr((string) $row['last_error'], ':', true);
            $class = is_string($class) && $class !== '' ? $class : 'unknown';
            $classes[$class] = ($classes[$class] ?? 0) + 1;
        }
        arsort($classes);

        return array_slice($classes, 0, 10, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function retryJob(string $adminId, string $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM social_job WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            throw AdminException::notFound('This job does not exist.');
        }
        if ($row['dead_at'] === null) {
            throw AdminException::conflict('Only dead jobs can be retried; pending and running jobs need no intervention.');
        }

        $now = Time::format($this->clock->now());
        // Mirror the core queue's retryDeadLetter stamps so the revived
        // row reads like a queue-driven retry (previous failure cleared,
        // retried_at/by recorded) instead of a stale last_error.
        $this->db->execute(
            'UPDATE social_job SET attempts = 0, dead_at = NULL, reserved_at = NULL, available_at = :now,'
            . ' last_error = NULL, retried_at = :now, retried_by = :admin WHERE id = :id',
            ['now' => $now, 'admin' => $adminId, 'id' => $id],
        );
        ($this->record)($adminId, 'job.retry', 'job', $id, ['type' => (string) $row['type']]);

        return $this->job($id);
    }

    public function deleteJob(string $adminId, string $id): void
    {
        $row = $this->db->fetchOne('SELECT type FROM social_job WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            throw AdminException::notFound('This job does not exist.');
        }

        $this->db->execute('DELETE FROM social_job WHERE id = :id', ['id' => $id]);
        ($this->record)($adminId, 'job.delete', 'job', $id, ['type' => (string) $row['type']]);
    }

    public function retryDeadJobs(string $adminId): int
    {
        $now = Time::format($this->clock->now());
        $count = $this->db->execute(
            'UPDATE social_job SET attempts = 0, dead_at = NULL, reserved_at = NULL, available_at = :now,'
            . ' last_error = NULL, retried_at = :now, retried_by = :admin WHERE dead_at IS NOT NULL',
            ['now' => $now, 'admin' => $adminId],
        );
        ($this->record)($adminId, 'job.retry_all', 'job', null, ['count' => $count]);

        return $count;
    }

    public function purgeDeadJobs(string $adminId, int $olderThanDays = 7): int
    {
        $olderThanDays = max(1, min(365, $olderThanDays));
        $cutoff = Time::format($this->clock->now()->modify('-' . $olderThanDays . ' days'));
        $count = $this->db->execute(
            'DELETE FROM social_job WHERE dead_at IS NOT NULL AND dead_at <= :cutoff',
            ['cutoff' => $cutoff],
        );
        ($this->record)($adminId, 'job.purge', 'job', null, ['count' => $count, 'older_than_days' => $olderThanDays]);

        return $count;
    }

    public function runQueue(string $adminId): int
    {
        $handled = $this->app->worker->runOnce(20);
        ($this->record)($adminId, 'queue.run', null, null, ['handled' => $handled]);

        return $handled;
    }

    /**
     * Public row shape for a job (also used by the communications view).
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function jobRow(array $row): array
    {
        $state = 'pending';
        if ($row['dead_at'] !== null) {
            $state = 'dead';
        } elseif ($row['reserved_at'] !== null) {
            $state = 'running';
        }

        return [
            'id' => (string) $row['id'],
            'type' => (string) $row['type'],
            'state' => $state,
            'attempts' => (int) $row['attempts'],
            'available_at' => (string) $row['available_at'],
            'reserved_at' => $row['reserved_at'] === null ? null : (string) $row['reserved_at'],
            'dead_at' => $row['dead_at'] === null ? null : (string) $row['dead_at'],
            // Legacy rows written before queue-side redaction are scrubbed
            // again on read so their secrets cannot surface here either.
            'last_error' => ($row['last_error'] ?? null) === null ? null : LogRedactor::text((string) $row['last_error'], 200),
            'retryable' => $row['dead_at'] !== null,
            'payload' => $this->decodeDetails($row['payload']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function job(string $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM social_job WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            throw AdminException::notFound('This job does not exist.');
        }

        return $this->jobRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function queueCounts(): array
    {
        try {
            $oldest = $this->db->fetchValue(
                'SELECT MIN(available_at) FROM social_job WHERE dead_at IS NULL AND reserved_at IS NULL',
            );
        } catch (Throwable) {
            $oldest = null;
        }

        return [
            'pending' => $this->intValue('SELECT COUNT(*) FROM social_job WHERE dead_at IS NULL AND reserved_at IS NULL'),
            'running' => $this->intValue('SELECT COUNT(*) FROM social_job WHERE dead_at IS NULL AND reserved_at IS NOT NULL'),
            'dead' => $this->intValue('SELECT COUNT(*) FROM social_job WHERE dead_at IS NOT NULL'),
            'total' => $this->intValue('SELECT COUNT(*) FROM social_job'),
            'oldest_pending' => $oldest === null ? null : (string) $oldest,
        ];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    /**
     * Null means the probe failed (unknown), never a silent zero count.
     *
     * @param array<string, mixed> $parameters
     */
    private function intValue(string $sql, array $parameters = []): ?int
    {
        try {
            $value = $this->db->fetchValue($sql, $parameters);
        } catch (Throwable) {
            return null;
        }

        return $value === null ? null : (int) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeDetails(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : ['raw' => mb_substr($value, 0, 500)];
    }
}
