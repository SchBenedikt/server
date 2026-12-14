<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Domain\Moderation\ModerationAction;
use AlohaSocial\Core\Domain\Moderation\ModerationActionKind;
use AlohaSocial\Core\Domain\Moderation\PdoModerationActionRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use Closure;

/**
 * Moderation actions and federation policy lists: actor/domain actions
 * and reversals, bulk actions with dry runs, domain-block import,
 * the domain allow list and the remote-media block list.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to); audit recording stays centralized in the facade via the
 * injected recorder.
 */
final class AdminModerationService
{
    private readonly DomainAllows $domainAllows;

    private readonly MediaBlocks $mediaBlocks;

    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Closure $record,
    ) {
        $this->domainAllows = new DomainAllows($db);
        $this->mediaBlocks = new MediaBlocks($db);
    }

    /**
     * Active actor/domain policies plus the history needed for an audit view.
     *
     * @return array<string, mixed>
     */
    public function moderation(int $limit = 100): array
    {
        $limit = max(1, min(250, $limit));
        $rows = $this->db->fetchAll(
            'SELECT id, kind, target, report_id, moderator_id, note, public_comment, created_at,'
            . ' reversed_at, reversed_by, reversal_note'
            . ' FROM social_moderation_action ORDER BY created_at DESC LIMIT ' . $limit,
        );

        $actions = array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'kind' => (string) $row['kind'],
            'target' => (string) $row['target'],
            'report_id' => $row['report_id'] === null ? null : (string) $row['report_id'],
            'moderator_id' => (string) $row['moderator_id'],
            'note' => $row['note'] === null ? null : (string) $row['note'],
            'public_comment' => $row['public_comment'] === null ? null : (string) $row['public_comment'],
            'created_at' => (string) $row['created_at'],
            'reversed_at' => $row['reversed_at'] === null ? null : (string) $row['reversed_at'],
            'reversed_by' => $row['reversed_by'] === null ? null : (string) $row['reversed_by'],
            'reversal_note' => $row['reversal_note'] === null ? null : (string) $row['reversal_note'],
        ], $rows);

        return ['actions' => $actions, 'active' => count(array_filter($actions, static fn (array $a): bool => $a['reversed_at'] === null))];
    }

    /**
     * @return array<string, mixed>
     */
    public function applyModeration(
        string $adminId,
        string $kind,
        string $target,
        ?string $note = null,
        ?string $publicComment = null,
    ): array {
        $actionKind = ModerationActionKind::tryFrom(strtolower(trim($kind)));
        if ($actionKind === null) {
            throw AdminException::invalid('Unknown moderation action.', [
                'kind' => 'silence_actor, suspend_actor or block_domain.',
            ]);
        }
        $target = trim($target);
        if ($actionKind === ModerationActionKind::BlockDomain) {
            $target = $this->normalizeDomain($target);
        } elseif (preg_match('#^https?://#i', $target) !== 1) {
            throw AdminException::invalid('Enter the actor URL to moderate.', [
                'target' => 'Use an absolute http(s) actor URL.',
            ]);
        }

        $existing = $this->db->fetchValue(
            'SELECT COUNT(*) FROM social_moderation_action WHERE kind = :kind AND target = :target AND reversed_at IS NULL',
            ['kind' => $actionKind->value, 'target' => $target],
        );
        if ((int) ($existing ?? 0) > 0) {
            throw AdminException::conflict('This target already has an active action.');
        }

        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > ModerationAction::MAX_NOTE_LENGTH) {
            throw AdminException::invalid('The note is too long.', ['note' => 'At most 2000 characters.']);
        }

        $publicComment = $publicComment === null ? null : trim($publicComment);
        if ($publicComment !== null && mb_strlen($publicComment) > ModerationAction::MAX_PUBLIC_COMMENT_LENGTH) {
            throw AdminException::invalid('The public comment is too long.', [
                'public_comment' => 'At most 500 characters; it may be published.',
            ]);
        }

        $action = new ModerationAction(
            id: $this->newId(),
            kind: $actionKind,
            target: $target,
            reportId: null,
            moderatorId: $adminId,
            note: $note === '' ? null : $note,
            createdAt: $this->clock->now(),
            publicComment: $publicComment === '' ? null : $publicComment,
        );
        (new PdoModerationActionRepository($this->db))->insert($action);
        ($this->record)(
            $adminId,
            'moderation.' . $actionKind->value,
            $actionKind === ModerationActionKind::BlockDomain ? 'domain' : 'actor',
            $target,
            ['note' => $note],
        );

        return $action->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function reverseModeration(string $adminId, string $id, ?string $note = null): array
    {
        $row = $this->db->fetchOne('SELECT * FROM social_moderation_action WHERE id = :id', ['id' => $id]);
        if ($row === null || $row['reversed_at'] !== null) {
            throw AdminException::notFound('This moderation action is not active.');
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            'UPDATE social_moderation_action SET reversed_at = :now, reversed_by = :admin, reversal_note = :note WHERE id = :id',
            ['now' => $now, 'admin' => $adminId, 'note' => $note === null || trim($note) === '' ? null : trim($note), 'id' => $id],
        );
        ($this->record)($adminId, 'moderation.reverse', 'moderation_action', $id, [
            'kind' => (string) $row['kind'],
            'target' => (string) $row['target'],
        ]);

        return [
            'id' => (string) $row['id'],
            'kind' => (string) $row['kind'],
            'target' => (string) $row['target'],
            'reversed_at' => $now,
        ];
    }

    /**
     * Active domain blocks projected for public listing. `note` never leaves
     * the admin surface; only `public_comment` — a reason the moderator
     * explicitly marked publishable — may appear.
     *
     * @return list<array{domain: string, digest: string, severity: string, comment: string}>
     */
    public function domainBlocks(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT target, public_comment FROM social_moderation_action"
            . " WHERE kind = 'block_domain' AND reversed_at IS NULL ORDER BY target",
        );

        return array_map(static fn (array $row): array => [
            'domain' => (string) $row['target'],
            'digest' => hash('sha256', (string) $row['target']),
            'severity' => 'suspend',
            'comment' => (string) ($row['public_comment'] ?? ''),
        ], $rows);
    }

    /**
     * Parses a pasted or uploaded import file into entry rows for
     * {@see importDomainBlocks()}. `lines` is the plain blocklist format —
     * one domain per line with an optional `# comment` suffix. `csv` accepts
     * `domain,comment` rows with an optional header line, quoted cells
     * included. `json` accepts a top-level array of domain strings or
     * `{domain, comment}` objects.
     *
     * @return list<mixed>
     */
    public static function parseDomainBlockImport(string $content, string $format): array
    {
        if (strlen($content) > 1024 * 1024) {
            throw AdminException::invalid('The import file is too large.', [
                'content' => 'Files are limited to 1 MB.',
            ]);
        }

        return match ($format) {
            'lines' => self::parseDomainBlockLines($content),
            'csv' => self::parseDomainBlockCsv($content),
            'json' => self::parseDomainBlockJson($content),
            default => throw AdminException::invalid('Unknown import format.', [
                'format' => 'Use lines, csv or json.',
            ]),
        };
    }

    /**
     * @return list<mixed>
     */
    private static function parseDomainBlockLines(string $content): array
    {
        $entries = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $hash = strpos($line, '#');
            if ($hash === false) {
                $entries[] = $line;

                continue;
            }
            $domain = trim(substr($line, 0, $hash));
            $comment = trim(substr($line, $hash + 1));
            $entries[] = $comment === '' ? $domain : ['domain' => $domain, 'comment' => $comment];
        }

        return $entries;
    }

    /**
     * @return list<mixed>
     */
    private static function parseDomainBlockCsv(string $content): array
    {
        $entries = [];
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $columns = null;
        $first = true;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '');
            if ($first) {
                $first = false;
                $header = array_map(
                    static fn (string $cell): string => strtolower(trim($cell)),
                    array_map('strval', $cells),
                );
                // Mastodon-style exports name their columns (`#domain`,
                // `#severity`, `#public_comment`, …); a bare `domain` header
                // keeps the historic domain,comment layout.
                if (in_array($header[0], ['#domain', 'domain', 'host', 'hostname'], true)) {
                    $columns = [
                        'domain' => self::csvColumnIndex($header, ['#domain', 'domain', 'host', 'hostname']),
                        'severity' => self::csvColumnIndex($header, ['#severity', 'severity']),
                        'comment' => self::csvColumnIndex($header, ['#public_comment', 'public_comment', '#comment', 'comment']),
                    ];
                    if ($columns['domain'] === null) {
                        $columns = null;
                    }
                }
                if ($columns !== null) {
                    continue;
                }
            }

            if ($columns !== null) {
                $domain = trim((string) ($cells[$columns['domain']] ?? ''));
                $comment = $columns['comment'] === null ? '' : trim((string) ($cells[$columns['comment']] ?? ''));
                $severity = $columns['severity'] === null ? '' : trim((string) ($cells[$columns['severity']] ?? ''));
                $row = ['domain' => $domain];
                if ($comment !== '') {
                    $row['comment'] = $comment;
                }
                if ($severity !== '') {
                    $row['severity'] = $severity;
                }
                $entries[] = $row;

                continue;
            }

            $domain = trim((string) ($cells[0] ?? ''));
            $comment = trim((string) ($cells[1] ?? ''));
            $entries[] = $comment === '' ? $domain : ['domain' => $domain, 'comment' => $comment];
        }

        return $entries;
    }

    /**
     * @param list<string> $header
     * @param list<string> $names
     */
    private static function csvColumnIndex(array $header, array $names): ?int
    {
        foreach ($header as $index => $name) {
            if (in_array($name, $names, true)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return list<mixed>
     */
    private static function parseDomainBlockJson(string $content): array
    {
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw AdminException::invalid('The JSON import must be a top-level array.', [
                'content' => 'Expected a list of domains or {domain, comment} objects.',
            ]);
        }

        return $decoded;
    }

    /**
     * Bulk domain-block import with a mandatory dry run. `apply` is false by
     * default: the caller gets a per-domain verdict first and only repeats
     * the call with apply=true to write. Entries may be bare domains or
     * `{domain, comment}` pairs; invalid, duplicate and already-blocked
     * domains are reported, never silently dropped.
     *
     * @param list<mixed> $entries
     *
     * @return array<string, mixed>
     */
    public function importDomainBlocks(string $adminId, array $entries, bool $apply): array
    {
        if (count($entries) === 0 || count($entries) > 5000) {
            throw AdminException::invalid('The import needs between 1 and 5000 entries.', [
                'entries' => 'Paste up to 5000 domains.',
            ]);
        }

        $seen = [];
        $verdicts = [];
        foreach ($entries as $entry) {
            $raw = is_array($entry) ? ($entry['domain'] ?? null) : $entry;
            $comment = is_array($entry) ? ($entry['comment'] ?? $entry['public_comment'] ?? null) : null;
            $severity = is_array($entry) && isset($entry['severity']) && is_scalar($entry['severity'])
                ? strtolower(trim((string) $entry['severity']))
                : '';
            $verdict = ['input' => is_scalar($raw) ? (string) $raw : '', 'status' => 'invalid', 'domain' => null];

            // Mastodon-style lists carry a severity per row: `noop` rows ask
            // for nothing and `silence` needs a domain-level silence the core
            // does not model — reporting either as invalid would mislead.
            if ($severity === 'noop') {
                $verdict['status'] = 'noop';
                $verdicts[] = $verdict;

                continue;
            }
            if ($severity !== '' && $severity !== 'suspend' && $severity !== 'silence') {
                $verdicts[] = $verdict;

                continue;
            }

            try {
                $domain = $this->normalizeDomain(is_scalar($raw) ? (string) $raw : '');
                $comment = is_string($comment) ? trim($comment) : null;
                if ($comment !== null && mb_strlen($comment) > ModerationAction::MAX_PUBLIC_COMMENT_LENGTH) {
                    throw AdminException::invalid('The public comment is too long.');
                }
            } catch (AdminException) {
                $verdicts[] = $verdict;

                continue;
            }

            $verdict['domain'] = $domain;
            if ($severity === 'silence') {
                $verdict['status'] = 'unsupported';
            } elseif (isset($seen[$domain])) {
                $verdict['status'] = 'duplicate';
            } elseif ($this->domainBlockActive($domain)) {
                $verdict['status'] = 'already_blocked';
            } else {
                $seen[$domain] = true;
                $verdict['status'] = 'new';
            }
            $verdict['comment'] = $comment === '' ? null : $comment;
            $verdicts[] = $verdict;
        }

        $counts = ['new' => 0, 'duplicate' => 0, 'already_blocked' => 0, 'invalid' => 0, 'noop' => 0, 'unsupported' => 0];
        foreach ($verdicts as $verdict) {
            ++$counts[$verdict['status']];
        }

        $applied = 0;
        if ($apply) {
            foreach ($verdicts as $verdict) {
                if ($verdict['status'] !== 'new' || empty($verdict['domain'])) {
                    continue;
                }
                $this->applyModeration(
                    $adminId,
                    ModerationActionKind::BlockDomain->value,
                    $verdict['domain'],
                    null,
                    $verdict['comment'] ?? null,
                );
                ++$applied;
            }
            ($this->record)($adminId, 'moderation.import', 'domain', null, [
                'entries' => count($entries),
                'applied' => $applied,
            ]);
        }

        return [
            'applied' => $apply,
            'counts' => $counts,
            'applied_count' => $applied,
            'entries' => $verdicts,
        ];
    }

    /**
     * Applies one moderation action to many targets with the same mandatory
     * dry run as the domain import: `apply` is false by default and the
     * caller gets a per-target verdict first. `duplicate` means an identical
     * active action already exists; `invalid` covers malformed targets.
     *
     * @param list<mixed> $targets non-string entries become `invalid` verdicts
     *
     * @return array<string, mixed>
     */
    public function bulkModeration(
        string $adminId,
        string $kind,
        array $targets,
        ?string $note = null,
        ?string $publicComment = null,
        bool $apply = false,
    ): array {
        $actionKind = ModerationActionKind::tryFrom(strtolower(trim($kind)));
        if ($actionKind === null) {
            throw AdminException::invalid('Unknown moderation action.', [
                'kind' => 'silence_actor, suspend_actor or block_domain.',
            ]);
        }
        if (count($targets) === 0 || count($targets) > 100) {
            throw AdminException::invalid('The bulk action needs between 1 and 100 targets.', [
                'targets' => 'List up to 100 actor URLs or domains.',
            ]);
        }

        $verdicts = [];
        $seen = [];
        foreach ($targets as $target) {
            $raw = is_string($target) ? trim($target) : '';
            $verdict = ['target' => $raw, 'status' => 'invalid', 'action_id' => null];

            try {
                $normalized = $actionKind === ModerationActionKind::BlockDomain
                    ? $this->normalizeDomain($raw)
                    : $this->normalizeActorTarget($raw);
            } catch (AdminException) {
                $verdicts[] = $verdict;

                continue;
            }

            $verdict['target'] = $normalized;
            $existing = $this->db->fetchValue(
                'SELECT COUNT(*) FROM social_moderation_action WHERE kind = :kind AND target = :target AND reversed_at IS NULL',
                ['kind' => $actionKind->value, 'target' => $normalized],
            );
            if (isset($seen[$normalized])) {
                $verdict['status'] = 'duplicate';
            } else {
                $seen[$normalized] = true;
                $verdict['status'] = (int) ($existing ?? 0) > 0 ? 'duplicate' : 'new';
            }
            $verdicts[] = $verdict;
        }

        $counts = ['new' => 0, 'duplicate' => 0, 'invalid' => 0];
        foreach ($verdicts as $verdict) {
            ++$counts[$verdict['status']];
        }

        $applied = 0;
        if ($apply) {
            foreach ($verdicts as $index => $verdict) {
                if ($verdict['status'] !== 'new') {
                    continue;
                }
                $action = $this->applyModeration(
                    $adminId,
                    $actionKind->value,
                    $verdict['target'],
                    $note,
                    $publicComment,
                );
                $verdicts[$index]['action_id'] = (string) ($action['id'] ?? '');
                ++$applied;
            }
            ($this->record)($adminId, 'moderation.bulk', 'actor', null, [
                'kind' => $actionKind->value,
                'targets' => count($targets),
                'applied' => $applied,
            ]);
        }

        return [
            'applied' => $apply,
            'kind' => $actionKind->value,
            'counts' => $counts,
            'applied_count' => $applied,
            'entries' => $verdicts,
        ];
    }

    /**
     * The federation allow list: while it holds entries, the moderation
     * policy refuses every remote domain that is not listed.
     *
     * @return array{domains: list<array<string, mixed>>, restricted: bool}
     */
    public function domainAllows(): array
    {
        return [
            'domains' => $this->domainAllows->all(),
            'restricted' => $this->domainAllows->restricted(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addDomainAllow(string $adminId, string $domain, ?string $note): array
    {
        // The allow list is enforced through the core policy's own domain
        // normalization, so entries must validate against that stricter form —
        // a trailing dot or port would otherwise never match.
        $normalized = DomainAllows::normalize($domain);
        if ($normalized === null) {
            throw AdminException::invalid('Enter a valid domain.', ['domain' => 'For example example.com.']);
        }
        $domain = $normalized;
        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > ModerationAction::MAX_NOTE_LENGTH) {
            throw AdminException::invalid('The note is too long.', ['note' => 'At most 2000 characters.']);
        }
        if ($this->domainAllows->has($domain)) {
            throw AdminException::conflict('This domain is already on the allow list.');
        }

        $this->domainAllows->add($domain, $note === '' ? null : $note, $adminId, Time::format($this->clock->now()));
        ($this->record)($adminId, 'domain_allow.add', 'domain', $domain, ['note' => $note]);

        return ['domain' => $domain, 'note' => $note === '' ? null : $note];
    }

    public function removeDomainAllow(string $adminId, string $domain): void
    {
        $normalized = DomainAllows::normalize($domain);
        if ($normalized === null || !$this->domainAllows->remove($normalized)) {
            throw AdminException::notFound('This domain is not on the allow list.');
        }

        ($this->record)($adminId, 'domain_allow.remove', 'domain', $domain, []);
    }

    /**
     * The remote-media block list: listed hosts have their media bytes
     * refused at fetch time while federation to them continues.
     *
     * @return array{domains: list<array<string, mixed>>}
     */
    public function mediaBlocks(): array
    {
        return ['domains' => $this->mediaBlocks->all()];
    }

    /**
     * @return array<string, mixed>
     */
    public function addMediaBlock(string $adminId, string $domain, ?string $note): array
    {
        $normalized = MediaBlocks::normalize($domain);
        if ($normalized === null) {
            throw AdminException::invalid('Enter a valid domain.', ['domain' => 'For example example.com.']);
        }
        $domain = $normalized;
        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > ModerationAction::MAX_NOTE_LENGTH) {
            throw AdminException::invalid('The note is too long.', ['note' => 'At most 2000 characters.']);
        }
        if ($this->mediaBlocks->has($domain)) {
            throw AdminException::conflict('This domain is already on the media block list.');
        }

        $this->mediaBlocks->add($domain, $note === '' ? null : $note, $adminId, Time::format($this->clock->now()));
        ($this->record)($adminId, 'media_block.add', 'domain', $domain, ['note' => $note]);

        return ['domain' => $domain, 'note' => $note === '' ? null : $note];
    }

    public function removeMediaBlock(string $adminId, string $domain): void
    {
        $normalized = MediaBlocks::normalize($domain);
        if ($normalized === null || !$this->mediaBlocks->remove($normalized)) {
            throw AdminException::notFound('This domain is not on the media block list.');
        }

        ($this->record)($adminId, 'media_block.remove', 'domain', $domain, []);
    }
    /**
     * Normalizes a domain-block target to a bare lowercase host. Throws the
     * same validation error applyModeration reports for a bad domain.
     */
    private function normalizeDomain(string $target): string
    {
        $host = parse_url(str_contains($target, '://') ? $target : 'https://' . $target, PHP_URL_HOST);
        $domain = is_string($host) ? strtolower($host) : '';
        if ($domain === '' || preg_match('/^[a-z0-9.-]+$/', $domain) !== 1) {
            throw AdminException::invalid('Enter a valid domain.', ['target' => 'For example example.com.']);
        }

        return $domain;
    }

    /**
     * Normalizes an actor target for a bulk action the same way
     * {@see applyModeration()} validates a single one.
     */
    private function normalizeActorTarget(string $target): string
    {
        $target = trim($target);
        if ($target === '' || mb_strlen($target) > ModerationAction::MAX_TARGET_LENGTH) {
            throw AdminException::invalid('Enter the actor URL to moderate.', [
                'target' => 'Use an absolute http(s) actor URL.',
            ]);
        }
        if (preg_match('#^https?://#i', $target) !== 1) {
            throw AdminException::invalid('Enter the actor URL to moderate.', [
                'target' => 'Use an absolute http(s) actor URL.',
            ]);
        }

        return $target;
    }

    private function domainBlockActive(string $domain): bool
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM social_moderation_action WHERE kind = 'block_domain'"
            . ' AND target = :target AND reversed_at IS NULL',
            ['target' => $domain],
        ) > 0;
    }

    private function newId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
