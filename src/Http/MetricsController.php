<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Support\Metrics;
use Throwable;

use function is_string;
use function trim;

/**
 * Prometheus-compatible scrape endpoint, extracted from the front
 * controller so the god class only routes to it.
 *
 * Enabled for bearer-token scrapers when ALOHASOCIAL_METRICS_TOKEN is
 * configured, and for admin sessions either way; without either it is a
 * plain 404 so the surface stays hidden. Scrape-time gauges are a handful
 * of COUNT queries — no remote calls, no per-request work.
 */
final class MetricsController
{
    public function __construct(
        private readonly Runtime $runtime,
    ) {
    }

    public function handle(Request $request, ?AuthenticatedSession $session): Response
    {
        $token = $this->runtime->config->metricsToken;
        $hasToken = is_string($token) && $token !== '';

        $authorized = false;
        if ($hasToken) {
            $header = $request->header('Authorization');
            $authorized = is_string($header)
                && str_starts_with($header, 'Bearer ')
                && hash_equals($token, substr($header, 7));
        }
        $isAdmin = $session?->account?->isAdmin() === true;

        if (!$authorized && !$isAdmin) {
            if (!$hasToken) {
                return Response::empty(404);
            }

            return Response::json(
                ['error' => ['code' => 'unauthorized', 'message' => 'Metrics require the configured bearer token or an admin session.']],
                401,
                ['WWW-Authenticate' => 'Bearer'],
            );
        }

        $gauges = [];
        $seriesGauges = [];
        $collectionErrors = 0;
        $db = $this->runtime->database;

        try {
            $gauges['aloha_queue_jobs_pending'] = (float) $db->fetchValue(
                'SELECT COUNT(*) FROM social_job WHERE dead_at IS NULL AND reserved_at IS NULL',
            );
            $gauges['aloha_queue_jobs_running'] = (float) $db->fetchValue(
                'SELECT COUNT(*) FROM social_job WHERE dead_at IS NULL AND reserved_at IS NOT NULL',
            );
            $gauges['aloha_queue_jobs_dead'] = (float) $db->fetchValue(
                'SELECT COUNT(*) FROM social_job WHERE dead_at IS NOT NULL',
            );
            $gauges['aloha_mail_outbox_pending'] = (float) $db->fetchValue(
                "SELECT COUNT(*) FROM mail_outbox WHERE status = 'pending'",
            );
            $gauges['aloha_mail_outbox_failed'] = (float) $db->fetchValue(
                "SELECT COUNT(*) FROM mail_outbox WHERE status = 'failed'",
            );
            $gauges['aloha_push_delivery_pending'] = (float) $db->fetchValue(
                'SELECT COUNT(*) FROM push_delivery',
            );
            $gauges['aloha_engagement_refresh_pending'] = (float) $db->fetchValue(
                'SELECT COUNT(*) FROM remote_engagement_request',
            );

            // Job outcomes by coarse class: dead-lettered jobs name the
            // failing pipeline (federation delivery, AT Protocol publish,
            // mail) and pending-by-type shows which backlog is growing.
            // Type names are a bounded set of job handlers, never payload
            // data, so the label cardinality stays small.
            foreach ($db->fetchAll(
                'SELECT type, COUNT(*) AS n FROM social_job WHERE dead_at IS NOT NULL GROUP BY type',
            ) as $row) {
                $type = Metrics::sanitizeLabelValue(
                    is_string($row['type'] ?? null) ? $row['type'] : 'unknown',
                );
                $seriesGauges['aloha_queue_jobs_dead_by_type']['type=' . $type] = (float) $row['n'];
            }
            foreach ($db->fetchAll(
                'SELECT type, COUNT(*) AS n FROM social_job'
                . ' WHERE dead_at IS NULL AND reserved_at IS NULL GROUP BY type',
            ) as $row) {
                $type = Metrics::sanitizeLabelValue(
                    is_string($row['type'] ?? null) ? $row['type'] : 'unknown',
                );
                $seriesGauges['aloha_queue_jobs_pending_by_type']['type=' . $type] = (float) $row['n'];
            }

            // Per-source inbound sync health (#170): how stale each AT
            // Protocol source's checkpoint is, whether the last attempt
            // failed, and whether the core marked cached content stale.
            $now = time();
            foreach ($db->fetchAll(
                'SELECT source, last_attempt_at, last_error, stale'
                . ' FROM social_atproto_sync_checkpoint',
            ) as $row) {
                $source = Metrics::sanitizeLabelValue(
                    is_string($row['source'] ?? null) ? $row['source'] : 'unknown',
                );
                $attempt = is_string($row['last_attempt_at'] ?? null)
                    ? strtotime($row['last_attempt_at'])
                    : false;
                $seriesGauges['aloha_atproto_sync_last_attempt_age_seconds']['source=' . $source]
                    = $attempt === false ? -1.0 : max(0.0, (float) ($now - $attempt));
                $seriesGauges['aloha_atproto_sync_stale']['source=' . $source]
                    = ($row['stale'] ?? 0) ? 1.0 : 0.0;
                $seriesGauges['aloha_atproto_sync_error']['source=' . $source]
                    = trim((string) ($row['last_error'] ?? '')) !== '' ? 1.0 : 0.0;
            }

            $beat = $db->fetchValue("SELECT value FROM runtime_state WHERE name = 'worker'");
            if (is_numeric($beat)) {
                $gauges['aloha_worker_heartbeat_age_seconds'] = max(0.0, (float) (time() - (int) $beat));
            }

            // Per-pipeline worker health: the same runtime_state rows the
            // admin "Background tasks" card reads, so a stalled atproto-sync,
            // mail or queue drain is visible per task instead of only as a
            // single worker heartbeat. Task names are a bounded set written
            // by bin/worker.php; the LIKE prefix keeps the scrape to one
            // indexed read of a tiny table.
            $taskNow = time();
            foreach ($db->fetchAll(
                "SELECT name, value FROM runtime_state WHERE name LIKE 'worker_task.%'",
            ) as $row) {
                $task = Metrics::sanitizeLabelValue(
                    substr((string) $row['name'], strlen('worker_task.')),
                );
                $data = json_decode((string) $row['value'], true);
                if (!is_array($data)) {
                    continue;
                }

                $ok = isset($data['ok']) && is_numeric($data['ok']) ? (int) $data['ok'] : null;
                $fail = isset($data['fail']) && is_numeric($data['fail']) ? (int) $data['fail'] : null;
                if ($ok !== null) {
                    $seriesGauges['aloha_worker_task_last_ok_age_seconds']['task=' . $task]
                        = max(0.0, (float) ($taskNow - $ok));
                }
                if ($fail !== null) {
                    $seriesGauges['aloha_worker_task_last_failure_age_seconds']['task=' . $task]
                        = max(0.0, (float) ($taskNow - $fail));
                }
                $seriesGauges['aloha_worker_task_failing']['task=' . $task]
                    = $fail !== null && ($ok === null || $fail > $ok) ? 1.0 : 0.0;
            }

            // Oldest job already due but not yet picked up — a stalled or
            // backlogged worker shows up here before the dead count moves.
            $oldest = $db->fetchValue(
                'SELECT MIN(available_at) FROM social_job'
                . ' WHERE dead_at IS NULL AND reserved_at IS NULL AND available_at <= :now',
                ['now' => Time::format(new \DateTimeImmutable())],
            );
            if (is_string($oldest) && $oldest !== '') {
                $due = strtotime($oldest);
                if ($due !== false) {
                    $gauges['aloha_queue_oldest_pending_age_seconds'] = max(0.0, (float) (time() - $due));
                }
            }

            // Local blob storage headroom; S3 reports its own metrics.
            if ($this->runtime->config->storageDriver === 'local') {
                $free = @disk_free_space($this->runtime->config->blobDirectory);
                $total = @disk_total_space($this->runtime->config->blobDirectory);
                if ($free !== false) {
                    $gauges['aloha_storage_free_bytes'] = (float) $free;
                }
                if ($total !== false && $total > 0) {
                    $gauges['aloha_storage_total_bytes'] = (float) $total;
                }
            }
        } catch (Throwable) {
            $collectionErrors = 1;
        }
        $gauges['aloha_metrics_collection_errors'] = (float) $collectionErrors;

        return new Response(
            200,
            ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8'],
            $this->runtime->metrics->render($gauges, $seriesGauges),
        );
    }
}
