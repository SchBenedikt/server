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
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Config\HostConfig;
use Closure;

/**
 * Moderation report queue: intake, resolution, assignment, reopening and
 * reporter appeals.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to); audit recording stays centralized in the facade via the
 * injected recorder.
 */
final class AdminReportsService
{
    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly AccountRepository $accounts,
        private readonly HostConfig $config,
        private readonly Closure $record,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function reports(string $state = 'open', int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $parameters = [];
        $where = '';
        if ($state !== 'all') {
            if (!in_array($state, AdminService::REPORT_STATES, true)) {
                $state = 'open';
            }
            $where = ' WHERE r.state = :state';
            $parameters['state'] = $state;
        }

        $rows = $this->db->fetchAll(
            'SELECT r.*, a.display_name AS reporter_name, a.handle AS reporter_handle,'
            . ' a.disabled_at AS reporter_disabled_at,'
            . ' admin.display_name AS assignee_name, admin.handle AS assignee_handle'
            . ' FROM moderation_report r'
            . ' LEFT JOIN account a ON a.id = r.reporter_id'
            . ' LEFT JOIN account admin ON admin.id = r.assigned_to'
            . $where . ' ORDER BY r.created_at DESC LIMIT ' . $limit,
            $parameters,
        );

        $counts = [];
        foreach (AdminService::REPORT_STATES as $known) {
            $counts[$known] = $this->intValue(
                'SELECT COUNT(*) FROM moderation_report WHERE state = :state',
                ['state' => $known],
            );
        }

        return [
            'reports' => array_map(fn (array $row): array => $this->reportRow($row), $rows),
            'counts' => $counts,
            'state' => $state,
        ];
    }

    /**
     * The report reasons this instance accepts. Operators can replace the
     * built-in five with `report_categories` /
     * `ALOHASOCIAL_REPORT_CATEGORIES`; an empty setting keeps the default.
     *
     * @return list<string>
     */
    public function reportCategories(): array
    {
        return $this->config->reportCategories !== []
            ? $this->config->reportCategories
            : AdminService::REPORT_CATEGORIES;
    }

    /**
     * A user-submitted report. The target must exist when it is reported, so
     * an admin never opens an empty case.
     * @return array<string, mixed>
     */
    public function createReport(
        string $reporterId,
        string $targetType,
        string $targetId,
        string $category,
        ?string $comment,
    ): array {
        $targetType = strtolower(trim($targetType));
        $targetId = trim($targetId);
        $category = strtolower(trim($category));
        $comment = $comment === null ? null : trim($comment);

        if (!in_array($targetType, ['post', 'account'], true)) {
            throw AdminException::invalid('Unknown target.', ['target_type' => 'post or account.']);
        }
        if ($targetId === '' || mb_strlen($targetId) > 512) {
            throw AdminException::invalid('The target is missing.', ['target_id' => 'Please provide a target.']);
        }
        if (!in_array($category, $this->reportCategories(), true)) {
            throw AdminException::invalid('Unknown report reason.', ['category' => 'Please choose a reason.']);
        }
        if ($comment !== null && mb_strlen($comment) > 1000) {
            throw AdminException::invalid('The comment is too long.', ['comment' => 'At most 1000 characters.']);
        }
        if ($targetType === 'post' && !$this->postExists($targetId) && !$this->isRemoteReference($targetId)) {
            throw AdminException::notFound('This post is not available.');
        }
        if ($targetType === 'account' && !$this->accountTargetExists($targetId) && !$this->isRemoteReference($targetId)) {
            throw AdminException::notFound('This account is not available.');
        }

        $existing = $this->db->fetchValue(
            "SELECT COUNT(*) FROM moderation_report WHERE reporter_id = :reporter AND target_type = :type"
            . " AND target_id = :target AND state = 'open'",
            ['reporter' => $reporterId, 'type' => $targetType, 'target' => $targetId],
        );
        if ((int) ($existing ?? 0) > 0) {
            throw AdminException::conflict('You have already reported this target. The report is still open.');
        }

        $now = Time::format($this->clock->now());
        $id = bin2hex(random_bytes(16));

        $this->db->execute(
            'INSERT INTO moderation_report'
            . ' (id, reporter_id, target_type, target_id, category, comment, state, resolution_note, created_at, updated_at, resolved_at, resolved_by)'
            . ' VALUES (:id, :reporter, :type, :target, :category, :comment, :state, NULL, :created, :updated, NULL, NULL)',
            [
                'id' => $id,
                'reporter' => $reporterId,
                'type' => $targetType,
                'target' => $targetId,
                'category' => $category,
                'comment' => $comment === '' ? null : $comment,
                'state' => 'open',
                'created' => $now,
                'updated' => $now,
            ],
        );

        ($this->record)($reporterId, 'report.create', $targetType, $targetId, ['category' => $category]);

        return $this->report($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveReport(string $adminId, string $id, string $state, ?string $note): array
    {
        $state = strtolower(trim($state));
        if (!in_array($state, ['resolved', 'dismissed'], true)) {
            throw AdminException::invalid('Unknown status.', ['state' => 'resolved or dismissed.']);
        }

        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > 500) {
            throw AdminException::invalid('The note is too long.', ['note' => 'At most 500 characters.']);
        }

        $row = $this->db->fetchOne('SELECT * FROM moderation_report WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            throw AdminException::notFound('This report does not exist.');
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            'UPDATE moderation_report SET state = :state, resolution_note = :note, updated_at = :updated,'
            . ' resolved_at = :resolved, resolved_by = :admin WHERE id = :id',
            [
                'state' => $state,
                'note' => $note === '' ? null : $note,
                'updated' => $now,
                'resolved' => $now,
                'admin' => $adminId,
                'id' => $id,
            ],
        );

        ($this->record)($adminId, 'report.' . $state, (string) $row['target_type'], (string) $row['target_id'], [
            'report_id' => $id,
            'note' => $note,
        ]);

        return $this->report($id);
    }

    /**
     * Assigns an open report to an administrator (or clears the assignment
     * with null) so the review queue has a named owner. Only open reports can
     * change hands; a resolved case is history.
     *
     * @return array<string, mixed>
     */
    public function assignReport(string $adminId, string $id, ?string $assigneeId): array
    {
        $assigneeId = $assigneeId === null ? null : trim($assigneeId);
        if ($assigneeId === '') {
            $assigneeId = null;
        }

        if ($assigneeId !== null) {
            $assignee = $this->accounts->find($assigneeId);
            if ($assignee === null || !$assignee->isAdmin() || $assignee->isDisabled()) {
                throw AdminException::invalid(
                    'Unknown assignee.',
                    ['assigned_to' => 'Choose an active administrator account.'],
                );
            }
        }

        $row = $this->db->fetchOne('SELECT * FROM moderation_report WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            throw AdminException::notFound('This report does not exist.');
        }
        if ((string) $row['state'] !== 'open') {
            throw AdminException::conflict('Only an open report can be assigned.');
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            'UPDATE moderation_report SET assigned_to = :assignee, assigned_at = :assigned_at,'
            . ' updated_at = :updated WHERE id = :id',
            [
                'assignee' => $assigneeId,
                'assigned_at' => $assigneeId === null ? null : $now,
                'updated' => $now,
                'id' => $id,
            ],
        );

        ($this->record)(
            $adminId,
            $assigneeId === null ? 'report.unassign' : 'report.assign',
            (string) $row['target_type'],
            (string) $row['target_id'],
            ['report_id' => $id, 'assigned_to' => $assigneeId],
        );

        return $this->report($id);
    }

    /**
     * Reopens a resolved or dismissed report. The resolution fields are
     * cleared — the audit trail keeps who resolved it and why — and the
     * report returns to the open queue, keeping its assignee.
     *
     * @return array<string, mixed>
     */
    public function reopenReport(string $adminId, string $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM moderation_report WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            throw AdminException::notFound('This report does not exist.');
        }
        if ((string) $row['state'] === 'open') {
            throw AdminException::conflict('This report is already open.');
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            "UPDATE moderation_report SET state = 'open', resolution_note = NULL, resolved_at = NULL,"
            . ' resolved_by = NULL, updated_at = :updated WHERE id = :id',
            ['updated' => $now, 'id' => $id],
        );

        ($this->record)($adminId, 'report.reopen', (string) $row['target_type'], (string) $row['target_id'], [
            'report_id' => $id,
            'previous_state' => (string) $row['state'],
        ]);

        return $this->report($id);
    }

    /**
     * The signed-in reporter's own reports, safe fields only: the resolution
     * note and the moderator's identity stay on the admin surface, so a
     * private note can never leak through this listing.
     *
     * @return array<string, mixed>
     */
    public function myReports(string $userId, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->fetchAll(
            'SELECT id, target_type, target_id, category, comment, state, appeal_count,'
            . ' created_at, updated_at, resolved_at FROM moderation_report'
            . ' WHERE reporter_id = :reporter ORDER BY created_at DESC LIMIT ' . $limit,
            ['reporter' => $userId],
        );

        return [
            'reports' => array_map(static fn (array $row): array => [
                'id' => (string) $row['id'],
                'target_type' => (string) $row['target_type'],
                'target_id' => (string) $row['target_id'],
                'category' => (string) $row['category'],
                'comment' => $row['comment'] === null ? null : (string) $row['comment'],
                'state' => (string) $row['state'],
                'appeal_count' => (int) ($row['appeal_count'] ?? 0),
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
                'resolved_at' => $row['resolved_at'] === null ? null : (string) $row['resolved_at'],
            ], $rows),
        ];
    }

    /**
     * The reporter sends a resolved or dismissed report back to the open
     * queue. Only the reporter may appeal their own report; each appeal is
     * audited and counted so moderators see repeated appeals.
     *
     * @return array<string, mixed>
     */
    public function appealReport(string $userId, string $id, ?string $note): array
    {
        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > 1000) {
            throw AdminException::invalid('The appeal is too long.', ['note' => 'At most 1000 characters.']);
        }

        $row = $this->db->fetchOne('SELECT * FROM moderation_report WHERE id = :id', ['id' => $id]);
        if ($row === null || (string) $row['reporter_id'] !== $userId) {
            throw AdminException::notFound('This report does not exist.');
        }
        if (!in_array((string) $row['state'], ['resolved', 'dismissed'], true)) {
            throw AdminException::conflict('Only a resolved or dismissed report can be appealed.');
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            "UPDATE moderation_report SET state = 'open', resolution_note = NULL, resolved_at = NULL,"
            . ' resolved_by = NULL, appeal_count = appeal_count + 1, updated_at = :updated WHERE id = :id',
            ['updated' => $now, 'id' => $id],
        );

        ($this->record)($userId, 'report.appeal', (string) $row['target_type'], (string) $row['target_id'], [
            'report_id' => $id,
            'previous_state' => (string) $row['state'],
            'note' => $note,
        ]);

        return $this->myReport($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function myReport(string $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, target_type, target_id, category, comment, state, appeal_count,'
            . ' created_at, updated_at, resolved_at FROM moderation_report WHERE id = :id',
            ['id' => $id],
        );
        if ($row === null) {
            throw AdminException::notFound('This report does not exist.');
        }

        return [
            'id' => (string) $row['id'],
            'target_type' => (string) $row['target_type'],
            'target_id' => (string) $row['target_id'],
            'category' => (string) $row['category'],
            'comment' => $row['comment'] === null ? null : (string) $row['comment'],
            'state' => (string) $row['state'],
            'appeal_count' => (int) ($row['appeal_count'] ?? 0),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'resolved_at' => $row['resolved_at'] === null ? null : (string) $row['resolved_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function reportRow(array $row): array
    {
        $target = $this->reportTarget((string) $row['target_type'], (string) $row['target_id']);

        return [
            'id' => (string) $row['id'],
            'reporter_id' => (string) $row['reporter_id'],
            'reporter_name' => $row['reporter_name'] === null ? (string) $row['reporter_id'] : (string) $row['reporter_name'],
            'reporter_handle' => $row['reporter_handle'] === null ? (string) $row['reporter_id'] : (string) $row['reporter_handle'],
            'target_type' => (string) $row['target_type'],
            'target_id' => (string) $row['target_id'],
            'target' => $target,
            'category' => (string) $row['category'],
            'comment' => $row['comment'] === null ? null : (string) $row['comment'],
            'state' => (string) $row['state'],
            'resolution_note' => $row['resolution_note'] === null ? null : (string) $row['resolution_note'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'resolved_at' => $row['resolved_at'] === null ? null : (string) $row['resolved_at'],
            'resolved_by' => $row['resolved_by'] === null ? null : (string) $row['resolved_by'],
            'assigned_to' => $row['assigned_to'] === null ? null : (string) $row['assigned_to'],
            'assigned_at' => $row['assigned_at'] === null ? null : (string) $row['assigned_at'],
            'assignee_name' => $row['assignee_name'] === null ? null : (string) $row['assignee_name'],
            'assignee_handle' => $row['assignee_handle'] === null ? null : (string) $row['assignee_handle'],
            'appeal_count' => (int) ($row['appeal_count'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT r.*, a.display_name AS reporter_name, a.handle AS reporter_handle,'
            . ' a.disabled_at AS reporter_disabled_at,'
            . ' admin.display_name AS assignee_name, admin.handle AS assignee_handle'
            . ' FROM moderation_report r'
            . ' LEFT JOIN account a ON a.id = r.reporter_id'
            . ' LEFT JOIN account admin ON admin.id = r.assigned_to WHERE r.id = :id',
            ['id' => $id],
        );
        if ($row === null) {
            throw AdminException::notFound('This report does not exist.');
        }

        return $this->reportRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function reportTarget(string $type, string $id): array
    {
        if ($type === 'post') {
            $local = $this->db->fetchOne(
                'SELECT id, author_id, content, visibility, published_at FROM social_post'
                . ' WHERE id = :id AND deleted_at IS NULL',
                ['id' => $id],
            );
            if ($local !== null) {
                return [
                    'type' => 'post',
                    'id' => (string) $local['id'],
                    'exists' => true,
                    'scope' => 'local',
                    'author' => (string) $local['author_id'],
                    'author_name' => $this->localName((string) $local['author_id']),
                    'content' => $this->excerpt((string) $local['content'], 400),
                    'published_at' => (string) $local['published_at'],
                    'href' => '#/p/' . rawurlencode((string) $local['id']),
                ];
            }

            $remote = $this->db->fetchOne(
                'SELECT object_id, object_author_id, actor_id, content, published_at FROM social_remote_post'
                . ' WHERE object_id = :id AND deleted_at IS NULL LIMIT 1',
                ['id' => $id],
            );
            if ($remote !== null) {
                return [
                    'type' => 'post',
                    'id' => (string) $remote['object_id'],
                    'exists' => true,
                    'scope' => 'remote',
                    'author' => (string) ($remote['object_author_id'] ?? $remote['actor_id']),
                    'author_name' => (string) ($remote['object_author_id'] ?? $remote['actor_id']),
                    'content' => $this->excerpt((string) $remote['content'], 400),
                    'published_at' => (string) $remote['published_at'],
                    'href' => (string) $remote['object_id'],
                ];
            }

            return $this->isRemoteReference($id)
                ? [
                    'type' => 'post',
                    'id' => $id,
                    'exists' => true,
                    'scope' => 'remote',
                    'author' => $id,
                    'author_name' => $id,
                    'content' => null,
                    'published_at' => null,
                    'href' => str_starts_with($id, 'http') ? $id : null,
                ]
                : ['type' => 'post', 'id' => $id, 'exists' => false, 'scope' => 'unknown'];
        }

        $local = $this->accounts->find($id);
        if ($local !== null) {
            return [
                'type' => 'account',
                'id' => $local->id,
                'exists' => true,
                'scope' => 'local',
                'author' => $local->id,
                'author_name' => $local->name(),
                'content' => null,
                'published_at' => $local->createdAt,
                'href' => '#/u/' . rawurlencode($local->id),
                'disabled' => $local->isDisabled(),
            ];
        }

        return [
            'type' => 'account',
            'id' => $id,
            'exists' => $this->isRemoteReference($id),
            'scope' => $this->isRemoteReference($id) ? 'remote' : 'unknown',
            'author' => $id,
            'author_name' => $id,
            'content' => null,
            'published_at' => null,
            'href' => str_starts_with($id, 'http') ? $id : null,
        ];
    }

    /**
     * Remote posts and profiles are read live and may not be in the cache yet.
     * A report about one is still valid: it names the remote object by its
     * canonical URL or AT URI, and the moderator can open it in place.
     */
    private function isRemoteReference(string $id): bool
    {
        return str_starts_with($id, 'http://')
            || str_starts_with($id, 'https://')
            || str_starts_with($id, 'at://')
            || str_starts_with($id, 'did:');
    }

    private function postExists(string $id): bool
    {
        $local = $this->db->fetchValue(
            'SELECT COUNT(*) FROM social_post WHERE id = :id AND deleted_at IS NULL',
            ['id' => $id],
        );
        if ((int) ($local ?? 0) > 0) {
            return true;
        }

        $remote = $this->db->fetchValue(
            'SELECT COUNT(*) FROM social_remote_post WHERE object_id = :id AND deleted_at IS NULL',
            ['id' => $id],
        );

        return (int) ($remote ?? 0) > 0;
    }

    private function accountTargetExists(string $id): bool
    {
        return $this->accounts->find($id) !== null || str_starts_with($id, 'http');
    }

    private function localName(string $id): string
    {
        $account = $this->accounts->find($id);

        return $account?->name() ?? $id;
    }

    private function excerpt(string $value, int $length): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return mb_strlen($value) <= $length ? $value : mb_substr($value, 0, $length - 1) . '…';
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function intValue(string $sql, array $parameters = []): int
    {
        $value = $this->db->fetchValue($sql, $parameters);

        return $value === null ? 0 : (int) $value;
    }
}
