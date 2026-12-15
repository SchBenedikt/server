<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Atproto;

use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Config\HostConfig;
use Throwable;

use function is_array;
use function is_string;
use function json_decode;
use function max;
use function mb_substr;
use function trim;

/**
 * Collects the operational state of every AT Protocol subsystem.
 *
 * Used by the admin API and `bin/atproto-status.php` so both answer with
 * the same numbers and warnings. Only counts, timestamps and sanitized job
 * errors leave this class — never access tokens, sealed payloads or raw
 * provider responses.
 */
final class AtprotoStatusReport
{
    public function __construct(
        private readonly Connection $db,
        private readonly HostConfig $config,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $now = $this->clock->now();
        $nowFormatted = Time::format($now);
        $readiness = (new AtprotoReadiness($this->config))->report();
        $issues = is_array($readiness['issues'] ?? null) ? $readiness['issues'] : [];

        $nativeIdentities = $this->count('SELECT COUNT(*) FROM social_pds_identity');
        $linkedTotal = $this->count('SELECT COUNT(*) FROM atproto_account');
        $linkedActive = $this->count('SELECT COUNT(*) FROM atproto_account WHERE active = 1');
        $linkedOauth = $this->count(
            'SELECT COUNT(*) FROM atproto_account AS a'
            . ' INNER JOIN atproto_oauth_account AS o ON o.account_id = a.account_id',
        );
        $linkedAppPassword = $this->count(
            'SELECT COUNT(*) FROM atproto_account AS a'
            . ' LEFT JOIN atproto_oauth_account AS o ON o.account_id = a.account_id'
            . ' WHERE o.account_id IS NULL',
        );
        $nativeSessionsActive = $this->count(
            'SELECT COUNT(*) FROM atproto_session WHERE refresh_expires_at > :now',
            ['now' => $nowFormatted],
        );
        $nativeOauthFlows = $this->count(
            'SELECT COUNT(*) FROM atproto_oauth_flow WHERE expires_at > :now',
            ['now' => $nowFormatted],
        );

        $publicationsTotal = $this->count('SELECT COUNT(*) FROM social_atproto_publication');
        $publications24h = $this->count(
            'SELECT COUNT(*) FROM social_atproto_publication WHERE published_at >= :since',
            ['since' => Time::format($now->modify('-24 hours'))],
        );
        $latestPublished = $this->value('SELECT MAX(published_at) FROM social_atproto_publication');

        $jobTypes = [JobType::ATPROTO_PUBLISH, JobType::ATPROTO_DELETE];
        $jobs = [];
        $deadTotal = 0;
        foreach ($jobTypes as $type) {
            $pending = $this->count(
                'SELECT COUNT(*) FROM social_job WHERE type = :type AND dead_at IS NULL AND reserved_at IS NULL',
                ['type' => $type],
            );
            $running = $this->count(
                'SELECT COUNT(*) FROM social_job WHERE type = :type AND dead_at IS NULL AND reserved_at IS NOT NULL',
                ['type' => $type],
            );
            $dead = $this->count(
                'SELECT COUNT(*) FROM social_job WHERE type = :type AND dead_at IS NOT NULL',
                ['type' => $type],
            );
            $deadTotal += $dead;
            $jobs[$type] = [
                'pending' => $pending,
                'running' => $running,
                'dead' => $dead,
            ];
        }

        $failures = [];
        foreach ($this->rows(
            'SELECT id, type, payload, attempts, last_error, dead_at FROM social_job'
            . ' WHERE dead_at IS NOT NULL AND type IN (:publish, :delete)'
            . ' ORDER BY dead_at DESC, id DESC LIMIT 5',
            ['publish' => JobType::ATPROTO_PUBLISH, 'delete' => JobType::ATPROTO_DELETE],
        ) as $row) {
            $payload = json_decode((string) ($row['payload'] ?? ''), true);
            $payload = is_array($payload) ? $payload : [];
            $error = is_string($row['last_error'] ?? null) ? trim((string) $row['last_error']) : '';
            $failures[] = [
                'id' => (string) ($row['id'] ?? ''),
                'type' => (string) ($row['type'] ?? ''),
                'post_id' => is_string($payload['post_id'] ?? null) ? (string) $payload['post_id'] : null,
                'account_did' => is_string($payload['account_did'] ?? null) ? (string) $payload['account_did'] : null,
                'attempts' => max(0, (int) ($row['attempts'] ?? 0)),
                'last_error' => $error === '' ? null : mb_substr($error, 0, 300),
                'dead_at' => is_string($row['dead_at'] ?? null) ? (string) $row['dead_at'] : null,
            ];
        }

        $checkpoint = $this->checkpoint();
        $cursorState = [
            'configured' => $readiness['jetstream']['configured'] ?? false,
            'relay' => $readiness['jetstream']['url'] ?? '',
            'cursor' => $checkpoint?->cursor,
            'last_sequence' => $checkpoint?->lastSequence,
            'last_event_at' => $checkpoint?->lastEventAt?->format(DATE_ATOM),
            'last_attempt_at' => $checkpoint?->lastAttemptAt?->format(DATE_ATOM),
            'lag_seconds' => $checkpoint?->lastEventAt === null
                ? null
                : max(0, $now->getTimestamp() - $checkpoint->lastEventAt->getTimestamp()),
            'stale' => $checkpoint !== null && $checkpoint->stale,
            'reconcile_required' => $checkpoint !== null && $checkpoint->reconcileRequired,
            'last_error' => $checkpoint?->lastError,
            'records' => $this->recordsByCollection(),
        ];

        if ($deadTotal > 0) {
            $issues[] = [
                'code' => 'atproto_jobs_dead',
                'severity' => 'warning',
                'message' => $deadTotal . ' AT Protocol delivery job(s) are dead-lettered and need a retry or review.',
            ];
        }
        if ($checkpoint !== null && $checkpoint->stale) {
            $issues[] = [
                'code' => 'atproto_jetstream_stale',
                'severity' => 'warning',
                'message' => 'The Jetstream cursor is stale. The next successful pull will reconcile the stream.',
            ];
        }
        if ($checkpoint !== null && $checkpoint->reconcileRequired) {
            $issues[] = [
                'code' => 'atproto_reconcile_required',
                'severity' => 'warning',
                'message' => 'A full AT Protocol reconciliation pass is required before new events are projected.',
            ];
        }
        if (is_string($checkpoint?->lastError) && $checkpoint->lastError !== '') {
            $issues[] = [
                'code' => 'atproto_jetstream_error',
                'severity' => 'warning',
                'message' => 'The last Jetstream attempt failed: ' . mb_substr($checkpoint->lastError, 0, 200),
            ];
        }

        $hasErrors = false;
        foreach ($issues as $issue) {
            if (($issue['severity'] ?? '') === 'error') {
                $hasErrors = true;
                break;
            }
        }

        return [
            'generated_at' => $nowFormatted,
            'healthy' => !$hasErrors && $deadTotal === 0 && ($checkpoint === null || !$checkpoint->stale),
            'readiness' => $readiness,
            'identities' => [
                'native' => $nativeIdentities,
                'linked_bluesky_total' => $linkedTotal,
                'linked_bluesky_active' => $linkedActive,
                'linked_bluesky_oauth' => $linkedOauth,
                'linked_bluesky_app_password' => $linkedAppPassword,
            ],
            'sessions' => [
                'native_active' => $nativeSessionsActive,
                'oauth_flows_pending' => $nativeOauthFlows,
            ],
            'publications' => [
                'total' => $publicationsTotal,
                'last_24h' => $publications24h,
                'latest_published_at' => is_string($latestPublished) ? $latestPublished : null,
            ],
            'jobs' => $jobs,
            'failures' => $failures,
            'jetstream' => $cursorState,
            'issues' => $issues,
        ];
    }

    private function checkpoint(): ?\AlohaSocial\Core\Domain\Atproto\AtprotoSyncCheckpoint
    {
        try {
            return (new PdoAtprotoInboundRepository($this->db))->checkpoint(JetstreamEventSource::NAME);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, int>
     */
    private function recordsByCollection(): array
    {
        $records = [];
        foreach ($this->rows(
            'SELECT collection, COUNT(*) AS total FROM social_atproto_remote_record'
            . ' WHERE source = :source GROUP BY collection ORDER BY collection',
            ['source' => JetstreamEventSource::NAME],
        ) as $row) {
            $records[(string) ($row['collection'] ?? '')] = (int) ($row['total'] ?? 0);
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function count(string $sql, array $parameters = []): int
    {
        $value = $this->value($sql, $parameters);

        return $value === null ? 0 : (int) $value;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function value(string $sql, array $parameters = []): mixed
    {
        try {
            return $this->db->fetchValue($sql, $parameters);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters = []): array
    {
        try {
            return $this->db->fetchAll($sql, $parameters);
        } catch (Throwable) {
            return [];
        }
    }
}
