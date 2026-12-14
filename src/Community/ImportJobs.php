<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Security\SecretBox;
use AlohaSocial\Core\Security\SecretBoxException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Config\HostConfig;

use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function bin2hex;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function random_bytes;
use function rawurlencode;
use function strlen;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * Checkpointed, resumable import jobs for `aloha-account-export` documents.
 *
 * The synchronous preview/apply pair stays for small one-shot imports; this
 * service is the durable half of the move-in workflow. A job stores the
 * sealed export document plus a checkpoint that records every finished
 * section, so the worker can run it section by section, honour a cancel
 * request between sections and resume a failed or cancelled run exactly
 * where it stopped. Section applies are idempotent (hashtags dedupe,
 * filters skip existing names, follows re-request rather than duplicate),
 * which is what makes replaying the interrupted section safe.
 *
 * The document is sealed with the instance secret box for the same reason
 * the mail outbox seals its payloads: an export carries the profile email
 * and the account's whole archive, and a database dump must not hand a
 * second copy of it out in clear.
 */
final class ImportJobs
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_CANCEL_REQUESTED = 'cancel_requested';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * A `running` or `cancel_requested` row older than this belongs to a
     * worker that died mid-job; it is requeued so the import is not stuck.
     */
    private const STALE_SECONDS = 900;

    /**
     * One active job per account at a time, like the reference importer's
     * one-running-import rule; a second upload waits for the first.
     */
    private const ACTIVE_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_CANCEL_REQUESTED,
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Imports $imports,
        private readonly AccountRepository $accounts,
        private readonly SecretBox $box,
        private readonly HostConfig $config,
    ) {
    }

    /**
     * Validates the export envelope (the same dry-run rules as preview),
     * then stores the document as a queued job.
     *
     * @param array<string, mixed> $document decoded export document
     * @param list<string>|null $sections restrict the import to these sections
     *
     * @return array<string, mixed> job summary
     */
    public function create(Account $account, array $document, ?array $sections = null): array
    {
        if ($account->isDisabled()) {
            throw new CommunityException(403, 'account_disabled', 'This account cannot run an import.');
        }

        $preview = $this->imports->preview($document);

        $order = [];
        foreach ($preview['sections'] as $section) {
            $order[] = (string) $section['name'];
        }

        if ($sections !== null) {
            foreach ($sections as $section) {
                if (!in_array($section, $order, true)) {
                    throw CommunityException::invalid('This section is not part of the export.', [
                        'section' => $section,
                    ]);
                }
            }
            $wanted = array_fill_keys($sections, true);
            $order = array_values(array_filter($order, static fn (string $name): bool => isset($wanted[$name])));
        }

        $encoded = json_encode($document, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > Imports::MAX_DOCUMENT_BYTES) {
            throw new CommunityException(413, 'import_too_large', 'The export is too large to import as a job.');
        }

        if ($this->activeCount($account->id) > 0) {
            throw new CommunityException(409, 'import_running', 'An import is already running for this account.');
        }

        $now = Time::format($this->clock->now());
        $id = bin2hex(random_bytes(16));
        $checkpoint = [
            'order' => $order,
            'results' => [],
            'source' => $preview['source'],
            'not_transferred' => $preview['not_transferred'],
        ];

        try {
            $this->db->execute(
                'INSERT INTO account_import_job'
                . ' (id, account_id, status, format, version, document, sections, checkpoint,'
                . ' error, created_at, updated_at, started_at, finished_at)'
                . ' VALUES (:id, :account, :status, :format, :version, :document, :sections,'
                . ' :checkpoint, NULL, :created, :updated, NULL, NULL)',
                [
                    'id' => $id,
                    'account' => $account->id,
                    'status' => self::STATUS_QUEUED,
                    'format' => Imports::FORMAT,
                    'version' => Imports::SUPPORTED_VERSION,
                    'document' => $this->box->seal($encoded),
                    'sections' => $sections === null ? null : json_encode(array_values($sections), JSON_THROW_ON_ERROR),
                    'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
                    'created' => $now,
                    'updated' => $now,
                ],
            );
        } catch (\AlohaSocial\Core\Platform\Db\DatabaseException $exception) {
            // The partial unique index (one active job per account) is the
            // atomic backstop for two concurrent creates that both passed
            // the activeCount() check above.
            if ($this->activeCount($account->id) > 0) {
                throw new CommunityException(409, 'import_running', 'An import is already running for this account.');
            }

            throw $exception;
        }

        $row = $this->findRow($account->id, $id);
        if ($row === null) {
            throw new \RuntimeException('The import job could not be read back.');
        }

        return $this->summary($row);
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function listFor(string $accountId, int $limit = 20): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM account_import_job WHERE account_id = :account'
            . ' ORDER BY created_at DESC, id DESC LIMIT :limit',
            ['account' => $accountId, 'limit' => $limit],
        );

        return array_map($this->summary(...), $rows);
    }

    /**
     * Full job state for its owner: summary plus the checkpointed per-section
     * results gathered so far and the final report once completed.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $accountId, string $jobId): ?array
    {
        $row = $this->findRow($accountId, $jobId);
        if ($row === null) {
            return null;
        }

        $checkpoint = $this->checkpoint($row);
        $detail = $this->summary($row);
        $detail['results'] = $checkpoint['results'];
        if (isset($checkpoint['report']) && is_array($checkpoint['report'])) {
            $detail['report'] = $checkpoint['report'];
        }

        return $detail;
    }

    /**
     * Cancel a queued or running job. A queued job is cancelled at once; a
     * running one is flagged and stops at the next section boundary, keeping
     * the sections it already finished.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $accountId, string $jobId): array
    {
        $row = $this->ownedRow($accountId, $jobId);
        $status = (string) $row['status'];

        if ($status === self::STATUS_QUEUED) {
            $this->finish($jobId, self::STATUS_CANCELLED);
        } elseif ($status === self::STATUS_RUNNING) {
            $this->db->execute(
                'UPDATE account_import_job SET status = :status, updated_at = :now'
                . ' WHERE id = :id AND status = :running',
                [
                    'status' => self::STATUS_CANCEL_REQUESTED,
                    'running' => self::STATUS_RUNNING,
                    'now' => Time::format($this->clock->now()),
                    'id' => $jobId,
                ],
            );
        } else {
            throw new CommunityException(409, 'import_not_cancellable', 'This import already finished.');
        }

        return $this->summary($this->ownedRow($accountId, $jobId));
    }

    /**
     * Requeue a failed or cancelled job. Completed sections in the checkpoint
     * are kept, so the run continues where it stopped instead of starting
     * over; section applies are idempotent, so replaying the section that
     * was interrupted is safe.
     *
     * @return array<string, mixed>
     */
    public function resume(string $accountId, string $jobId): array
    {
        $row = $this->ownedRow($accountId, $jobId);
        $status = (string) $row['status'];

        if ($status !== self::STATUS_FAILED && $status !== self::STATUS_CANCELLED) {
            throw new CommunityException(409, 'import_not_resumable', 'Only a failed or cancelled import can be resumed.');
        }

        $this->db->execute(
            'UPDATE account_import_job SET status = :status, error = NULL, updated_at = :now'
            . ' WHERE id = :id AND status IN (:failed, :cancelled)',
            [
                'status' => self::STATUS_QUEUED,
                'failed' => self::STATUS_FAILED,
                'cancelled' => self::STATUS_CANCELLED,
                'now' => Time::format($this->clock->now()),
                'id' => $jobId,
            ],
        );

        return $this->summary($this->ownedRow($accountId, $jobId));
    }

    /**
     * Job-level compensation for the mapped sections: every applied section
     * recorded the rows it created in its result's `undo` list, and this
     * walks those operations in reverse section order through
     * {@see Imports::undo()}. The outcome is stored on the checkpoint so the
     * report shows what was reversed; a second call is refused because the
     * first already consumed the recorded operations.
     *
     * Local graph sections carry no undo data on purpose — follows, blocks
     * and mutes federate signed activities whose Undo pair belongs to the
     * interactive paths — so this reverses the private markers only. That
     * limit is documented on {@see Imports} and echoed in the checkpoint.
     *
     * @return array<string, mixed>
     */
    public function rollback(string $accountId, string $jobId): array
    {
        $account = $this->accounts->find($accountId);
        if ($account === null) {
            throw CommunityException::notFound('This account no longer exists.');
        }
        $row = $this->ownedRow($accountId, $jobId);
        $status = (string) $row['status'];

        if (in_array($status, self::ACTIVE_STATUSES, true)) {
            throw new CommunityException(409, 'import_still_running', 'Wait for the import to finish before rolling it back.');
        }

        $checkpoint = $this->checkpoint($row);
        if (isset($checkpoint['rollback']) && is_array($checkpoint['rollback'])) {
            throw new CommunityException(409, 'import_already_rolled_back', 'This import was already rolled back.');
        }

        $order = is_array($checkpoint['order'] ?? null) ? $checkpoint['order'] : [];
        $results = is_array($checkpoint['results'] ?? null) ? $checkpoint['results'] : [];

        $operations = [];
        for ($index = count($order) - 1; $index >= 0; --$index) {
            $name = $order[$index];
            if (!is_string($name)) {
                continue;
            }
            $result = is_array($results[$name] ?? null) ? $results[$name] : [];
            $undo = is_array($result['undo'] ?? null) ? $result['undo'] : [];
            for ($op = count($undo) - 1; $op >= 0; --$op) {
                $operations[] = $undo[$op];
            }
        }

        $outcome = $operations === []
            ? ['undone' => 0, 'failed' => 0]
            : $this->imports->undo($account, $operations);
        $outcome['at'] = Time::format($this->clock->now());
        $outcome['note'] = 'Reversed the private markers recorded by mapped sections; local graph sections federate their own Undo activities and are not covered.';

        $checkpoint['rollback'] = $outcome;
        // Compare-and-swap on the status read at entry: if the job changed
        // state while the undo ran (claimed by a worker, resumed, ...),
        // this write must not silently overwrite the winner's checkpoint.
        $written = $this->db->execute(
            'UPDATE account_import_job SET checkpoint = :checkpoint, updated_at = :now'
            . ' WHERE id = :id AND status = :expected_status',
            [
                'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
                'now' => Time::format($this->clock->now()),
                'id' => $jobId,
                'expected_status' => $status,
            ],
        );
        if ($written !== 1) {
            throw new CommunityException(409, 'import_changed', 'The import changed state while rolling back; reload and retry.');
        }

        $detail = $this->summary($this->ownedRow($accountId, $jobId));
        $detail['rollback'] = $outcome;

        return $detail;
    }

    /**
     * Worker entry point: requeue stale running jobs, then drain up to
     * `$maxJobs` queued jobs to completion, cancellation or failure.
     *
     * @return int jobs processed this call
     */
    public function runBatch(int $maxJobs = 2): int
    {
        $this->requeueStale();

        $rows = $this->db->fetchAll(
            'SELECT id FROM account_import_job WHERE status = :status'
            . ' ORDER BY created_at LIMIT :limit',
            ['status' => self::STATUS_QUEUED, 'limit' => $maxJobs],
        );

        $processed = 0;
        foreach ($rows as $row) {
            $this->run((string) $row['id']);
            ++$processed;
        }

        return $processed;
    }

    /**
     * Run one queued job section by section. The checkpoint is rewritten
     * after every section, so a crash loses at most the section in flight —
     * and that section is idempotent, so resuming replays it safely.
     */
    private function run(string $jobId): void
    {
        $now = Time::format($this->clock->now());
        // The claim is conditional: a cancel that landed between the batch
        // select and here wins, and the job is never started.
        $claimed = $this->db->execute(
            'UPDATE account_import_job SET status = :running, started_at = COALESCE(started_at, :now),'
            . ' updated_at = :now WHERE id = :id AND status = :queued',
            [
                'running' => self::STATUS_RUNNING,
                'queued' => self::STATUS_QUEUED,
                'now' => $now,
                'id' => $jobId,
            ],
        );
        if ($claimed === 0) {
            return;
        }

        $row = $this->row($jobId);
        if ($row === null) {
            return;
        }

        try {
            $account = $this->accounts->find((string) $row['account_id']);
            if ($account === null || $account->isDisabled()) {
                $this->fail($jobId, 'account_unavailable');

                return;
            }

            $document = json_decode($this->open((string) $row['document']), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($document)) {
                $this->fail($jobId, 'document_unreadable');

                return;
            }
        } catch (SecretBoxException|\JsonException) {
            $this->fail($jobId, 'document_unreadable');

            return;
        }

        $checkpoint = $this->checkpoint($row);
        $order = is_array($checkpoint['order'] ?? null) ? $checkpoint['order'] : [];
        $results = is_array($checkpoint['results'] ?? null) ? $checkpoint['results'] : [];

        foreach ($order as $name) {
            if (!is_string($name) || array_key_exists($name, $results)) {
                continue;
            }

            // A cancel requested while the previous section ran is honoured
            // before the next one starts; finished sections stay recorded.
            $current = $this->row($jobId);
            if ($current !== null && (string) $current['status'] === self::STATUS_CANCEL_REQUESTED) {
                $this->finish($jobId, self::STATUS_CANCELLED);

                return;
            }

            try {
                $results[$name] = $this->imports->applyOne($account, $document, $name);
            } catch (\Throwable $caught) {
                // applyOne already converts section failures into a `failed`
                // result; reaching here means the document itself broke, so
                // the job fails instead of looping on the same section.
                $this->fail($jobId, substr($caught->getMessage(), 0, 200));

                return;
            }

            if (!$this->saveCheckpoint($jobId, [
                'order' => $order,
                'results' => $results,
                'source' => $checkpoint['source'] ?? null,
                'not_transferred' => $checkpoint['not_transferred'] ?? [],
            ])) {
                // Lost the claim (cancelled or requeued elsewhere under us):
                // stop instead of writing over the winning state.
                $current = $this->row($jobId);
                if ($current !== null && (string) $current['status'] === self::STATUS_CANCEL_REQUESTED) {
                    $this->finish($jobId, self::STATUS_CANCELLED);
                }

                return;
            }
        }

        $report = [
            'format' => Imports::FORMAT,
            'version' => Imports::SUPPORTED_VERSION,
            'job_id' => $jobId,
            'source' => $checkpoint['source'] ?? null,
            'target' => $this->target($account),
            'results' => array_values(array_map(
                static fn (string $name): array => $results[$name],
                array_values(array_filter($order, 'is_string')),
            )),
            'not_transferred' => $checkpoint['not_transferred'] ?? [],
        ];

        $checkpoint['results'] = $results;
        $checkpoint['report'] = $report;
        // Guarded by the running claim: a cancel that landed while the last
        // section ran must not be overwritten back to completed.
        $this->db->execute(
            'UPDATE account_import_job SET status = :status, checkpoint = :checkpoint,'
            . ' updated_at = :now, finished_at = :now WHERE id = :id AND status = :running',
            [
                'status' => self::STATUS_COMPLETED,
                'running' => self::STATUS_RUNNING,
                'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
                'now' => Time::format($this->clock->now()),
                'id' => $jobId,
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $jobId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM account_import_job WHERE id = :id',
            ['id' => $jobId],
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRow(string $accountId, string $jobId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM account_import_job WHERE id = :id AND account_id = :account',
            ['id' => $jobId, 'account' => $accountId],
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Owner-scoped lookup for mutations; an unknown or foreign id is a 404,
     * the same answer for both so job ids cannot be probed.
     *
     * @return array<string, mixed>
     */
    private function ownedRow(string $accountId, string $jobId): array
    {
        $row = $this->findRow($accountId, $jobId);
        if ($row === null) {
            throw CommunityException::notFound('This import job does not exist.');
        }

        return $row;
    }

    private function activeCount(string $accountId): int
    {
        $placeholders = [];
        $parameters = ['account' => $accountId];
        foreach (self::ACTIVE_STATUSES as $index => $status) {
            $placeholders[] = ':status' . $index;
            $parameters['status' . $index] = $status;
        }

        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM account_import_job WHERE account_id = :account'
            . ' AND status IN (' . implode(',', $placeholders) . ')',
            $parameters,
        );
    }

    private function requeueStale(): void
    {
        $stale = Time::format($this->clock->now()->modify('-' . self::STALE_SECONDS . ' seconds'));
        $now = Time::format($this->clock->now());
        // A stale cancel request is honoured rather than requeued: the
        // worker that would have stopped at the next section is gone, so
        // the job ends cancelled with its checkpoint intact for resume().
        $this->db->execute(
            'UPDATE account_import_job SET status = :cancelled, updated_at = :now, finished_at = :now'
            . ' WHERE status = :cancel_requested AND updated_at < :stale',
            [
                'cancelled' => self::STATUS_CANCELLED,
                'cancel_requested' => self::STATUS_CANCEL_REQUESTED,
                'now' => $now,
                'stale' => $stale,
            ],
        );
        $this->db->execute(
            'UPDATE account_import_job SET status = :queued, updated_at = :now'
            . ' WHERE status = :running AND updated_at < :stale',
            [
                'queued' => self::STATUS_QUEUED,
                'running' => self::STATUS_RUNNING,
                'now' => $now,
                'stale' => $stale,
            ],
        );
    }

    /**
     * Checkpoint write guarded by the running claim (compare-and-swap on
     * status). Returns false when the job is no longer running under this
     * worker — the caller must stop rather than overwrite the winner.
     * @param array<string, mixed> $checkpoint
     */
    private function saveCheckpoint(string $jobId, array $checkpoint): bool
    {
        return $this->db->execute(
            'UPDATE account_import_job SET checkpoint = :checkpoint, updated_at = :now'
            . ' WHERE id = :id AND status = :running',
            [
                'checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR),
                'now' => Time::format($this->clock->now()),
                'id' => $jobId,
                'running' => self::STATUS_RUNNING,
            ],
        ) === 1;
    }

    private function finish(string $jobId, string $status): void
    {
        $this->db->execute(
            'UPDATE account_import_job SET status = :status, updated_at = :now, finished_at = :now'
            . ' WHERE id = :id AND status IN (:running, :cancel_requested, :queued)',
            [
                'status' => $status,
                'now' => Time::format($this->clock->now()),
                'id' => $jobId,
                'running' => self::STATUS_RUNNING,
                'cancel_requested' => self::STATUS_CANCEL_REQUESTED,
                'queued' => self::STATUS_QUEUED,
            ],
        );
    }

    private function fail(string $jobId, string $error): void
    {
        $this->db->execute(
            'UPDATE account_import_job SET status = :status, error = :error,'
            . ' updated_at = :now, finished_at = :now WHERE id = :id AND status = :running',
            [
                'status' => self::STATUS_FAILED,
                'running' => self::STATUS_RUNNING,
                'error' => substr($error, 0, 200),
                'now' => Time::format($this->clock->now()),
                'id' => $jobId,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     * @param array<string, mixed> $row
     */
    private function checkpoint(array $row): array
    {
        $decoded = json_decode((string) ($row['checkpoint'] ?? ''), true);

        return is_array($decoded) ? $decoded : ['order' => [], 'results' => []];
    }

    private function open(string $sealed): string
    {
        return $this->box->open($sealed);
    }

    /**
     * @return array<string, mixed>
     */
    private function target(Account $account): array
    {
        return [
            'account_id' => $account->id,
            'actor_id' => $this->actorId($account->id),
        ];
    }

    private function actorId(string $accountId): string
    {
        return $this->config->instanceUrl . '/@' . rawurlencode($accountId);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function summary(array $row): array
    {
        $checkpoint = $this->checkpoint($row);
        $order = is_array($checkpoint['order'] ?? null) ? $checkpoint['order'] : [];
        $results = is_array($checkpoint['results'] ?? null) ? $checkpoint['results'] : [];
        $sections = $row['sections'] ?? null;
        $selected = is_string($sections) ? json_decode($sections, true) : null;

        return [
            'id' => (string) $row['id'],
            'status' => (string) $row['status'],
            'format' => (string) $row['format'],
            'version' => (int) $row['version'],
            'sections' => is_array($selected) ? array_values($selected) : null,
            'progress' => [
                'total' => count($order),
                'done' => count($results),
            ],
            'error' => is_string($row['error'] ?? null) ? $row['error'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'started_at' => is_string($row['started_at'] ?? null) ? $row['started_at'] : null,
            'finished_at' => is_string($row['finished_at'] ?? null) ? $row['finished_at'] : null,
        ];
    }
}
