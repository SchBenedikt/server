<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\PdoBookmarkRepository;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPoll;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ScheduledPostService;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountRepository;

use function array_key_exists;
use function array_chunk;
use function array_fill_keys;
use function array_map;
use function array_slice;
use function bin2hex;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function preg_match;
use function random_bytes;
use function rawurldecode;
use function rawurlencode;
use function sprintf;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strtotime;
use function substr;
use function trim;

/**
 * Post-bound sections of an account import: favourites, bookmarks, pins,
 * archives, drafts and scheduled posts. Extracted verbatim from Imports;
 * post references resolve through ImportPostReferences.
 */

final class ImportPostSections
{
    public function __construct(
        private readonly Connection $db,
        private readonly PdoFavouriteRepository $favourites,
        private readonly PdoBookmarkRepository $bookmarks,
        private readonly PinnedPosts $pinnedPosts,
        private readonly PdoPostRepository $postReads,
        private readonly PostService $postService,
        private readonly Drafts $drafts,
        private readonly ScheduledPostService $scheduledPosts,

        private readonly AccountRepository $accounts,
        private readonly ImportPostReferences $references,
    ) {
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyFavourites(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->references->localPostId($row, $sourceInstance);
            if ($postId === null || $this->favourites->exists($account->id, $postId)) {
                ++$skipped;

                continue;
            }
            try {
                $this->favourites->insert(new Favourite(
                    $account->id,
                    $postId,
                    $this->references->rowTime($row['created_at'] ?? null),
                ));
                ++$created;
                $undo[] = ['op' => 'favourite.remove', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d favourite(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyBookmarks(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->references->localPostId($row, $sourceInstance);
            if ($postId === null || $this->bookmarks->exists($account->id, $postId)) {
                ++$skipped;

                continue;
            }
            try {
                $this->bookmarks->insert(new Bookmark(
                    $account->id,
                    $postId,
                    $this->references->rowTime($row['created_at'] ?? null),
                ));
                ++$created;
                $undo[] = ['op' => 'bookmark.remove', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d bookmark(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Pins keep the export's position order; the core service enforces the
     * five-pin cap and own-public-post rule, so rows beyond either are
     * reported as skipped rather than stored.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Pins keep the export's position order; the core service enforces the
     * five-pin cap and own-public-post rule, so rows beyond either are
     * reported as skipped rather than stored.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyPinnedPosts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->references->localPostId($row, $sourceInstance);
            if ($postId === null || $this->pinnedPosts->isPinned($account->id, $postId)) {
                ++$skipped;

                continue;
            }
            try {
                $this->pinnedPosts->pin($account->id, $postId);
                ++$created;
                $undo[] = ['op' => 'pin.remove', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d pin(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Only posts this account still authors can be archived; a resolved post
     * that is already archived counts as skipped so a replayed import does
     * not claim it again.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Only posts this account still authors can be archived; a resolved post
     * that is already archived counts as skipped so a replayed import does
     * not claim it again.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyArchivedPosts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->references->localPostId($row, $sourceInstance);
            if ($postId === null) {
                ++$skipped;

                continue;
            }
            $post = $this->postReads->find($postId);
            if ($post === null || $post->isDeleted() || $post->isArchived() || $post->authorId !== $account->id) {
                ++$skipped;

                continue;
            }
            try {
                $this->postService->archive($account->id, $postId);
                ++$created;
                $undo[] = ['op' => 'archive.revert', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d post(s) archived, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Drafts dedupe on (account, context): a context the account already has
     * a draft for is skipped rather than overwritten, and reply/quote targets
     * that do not resolve locally are dropped from the restored draft instead
     * of pointing at a post this instance does not have. Attachment ids are
     * always dropped — media never crosses the import boundary.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Drafts dedupe on (account, context): a context the account already has
     * a draft for is skipped rather than overwritten, and reply/quote targets
     * that do not resolve locally are dropped from the restored draft instead
     * of pointing at a post this instance does not have. Attachment ids are
     * always dropped — media never crosses the import boundary.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyDrafts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $taken = [];
        foreach ($this->drafts->forAccount($account->id) as $draft) {
            $taken[(string) ($draft['context'] ?? '')] = true;
        }

        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            // The empty context is the main composer draft, not a missing
            // one: (account, context) is the dedupe key and '' is valid.
            $context = is_string($row['context'] ?? null) ? trim($row['context']) : '';
            if (isset($taken[$context])) {
                ++$skipped;

                continue;
            }

            $payload = [
                'context' => $context,
                'content' => is_string($row['content'] ?? null) ? $row['content'] : '',
                'content_warning' => is_string($row['content_warning'] ?? null) ? $row['content_warning'] : null,
                'visibility' => is_string($row['visibility'] ?? null) ? $row['visibility'] : 'public',
                'language' => is_string($row['language'] ?? null) ? $row['language'] : null,
                'attachment_ids' => [],
                'in_reply_to_id' => $this->references->draftPostReference($row['in_reply_to_id'] ?? null, $sourceInstance),
                'quoted_post_id' => $this->references->draftPostReference($row['quoted_post_id'] ?? null, $sourceInstance),
                'poll' => $this->draftPoll($row),
            ];

            try {
                $saved = $this->drafts->save($account->id, $payload);
                $taken[$context] = true;
                ++$created;
                $undo[] = ['op' => 'draft.remove', 'draft_id' => (string) $saved['id']];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d draft(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * A draft's reply/quote target is a bare source-local post id; it is kept
     * only when the canonical object resolves to a post this instance hosts.
     */

    /**
     * The export stores a draft poll as columns (`poll_options` JSON plus the
     * flags); a foreign document may carry the `poll` object directly. Both
     * are normalised to the shape {@see Drafts::save()} accepts.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private function draftPoll(array $row): ?array
    {
        $poll = $row['poll'] ?? null;
        if (is_string($poll) && trim($poll) !== '') {
            $decoded = json_decode($poll, true);
            $poll = is_array($decoded) ? $decoded : null;
        }
        if (is_array($poll) && $poll !== []) {
            return $poll;
        }

        $options = $row['poll_options'] ?? null;
        if (is_string($options) && trim($options) !== '') {
            $decoded = json_decode($options, true);
            $options = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($options) || $options === []) {
            return null;
        }

        return [
            'options' => $options,
            'multiple' => ($row['poll_multiple'] ?? false) === true || (int) ($row['poll_multiple'] ?? 0) === 1,
            'hide_totals' => ($row['poll_hide_totals'] ?? false) === true || (int) ($row['poll_hide_totals'] ?? 0) === 1,
            'expires_in' => is_int($row['poll_expires_in'] ?? null) ? $row['poll_expires_in'] : 86_400,
        ];
    }

    /**
     * Only rows still `scheduled` are queued again; published, cancelled and
     * failed history stays behind. Attachment ids are dropped (media never
     * crosses the boundary) and reply targets must resolve locally, because a
     * scheduled post that cannot find its parent would publish wrong.
     * Recipient ids are source-local account ids: only ones that exist here
     * are kept. A row whose content+time+visibility already exists is a
     * replay and counts as skipped.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Only rows still `scheduled` are queued again; published, cancelled and
     * failed history stays behind. Attachment ids are dropped (media never
     * crosses the boundary) and reply targets must resolve locally, because a
     * scheduled post that cannot find its parent would publish wrong.
     * Recipient ids are source-local account ids: only ones that exist here
     * are kept. A row whose content+time+visibility already exists is a
     * replay and counts as skipped.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyScheduledPosts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $existing = [];
        foreach ($this->db->fetchAll(
            'SELECT content, visibility, scheduled_at FROM ' . ScheduledPostSchema::TABLE
            . " WHERE author_id = :author AND state = 'scheduled'",
            ['author' => $account->id],
        ) as $row) {
            $existing[$this->scheduleFingerprint(
                (string) $row['content'],
                (string) $row['visibility'],
                (string) $row['scheduled_at'],
            )] = true;
        }

        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $state = is_string($row['state'] ?? null) ? $row['state'] : 'scheduled';
            if ($state !== 'scheduled') {
                ++$skipped;

                continue;
            }

            try {
                $content = is_string($row['content'] ?? null) ? trim($row['content']) : '';
                $scheduledAt = $this->references->rowTime($row['scheduled_at'] ?? null);
                $visibility = Visibility::fromString(is_string($row['visibility'] ?? null) ? $row['visibility'] : 'public');
                $inReplyToId = $this->references->draftPostReference($row['in_reply_to_id'] ?? null, $sourceInstance);
                if (is_string($row['in_reply_to_id'] ?? null) && trim((string) $row['in_reply_to_id']) !== '' && $inReplyToId === null) {
                    ++$skipped;

                    continue;
                }
                $recipients = $this->localRecipientIds($row['recipient_ids'] ?? null);
                $rawPoll = $row['poll'] ?? null;
                $poll = $this->scheduledPoll($rawPoll);
                if ($rawPoll !== null && $rawPoll !== '' && $poll === null) {
                    ++$skipped;

                    continue;
                }

                $fingerprint = $this->scheduleFingerprint($content, $visibility->value, $scheduledAt->format('Y-m-d H:i:s'));
                if ($content === '' || isset($existing[$fingerprint])) {
                    ++$skipped;

                    continue;
                }

                $scheduled = $this->scheduledPosts->schedule(
                    $account->id,
                    new CreatePost(
                        authorId: $account->id,
                        content: $content,
                        visibility: $visibility,
                        contentWarning: is_string($row['content_warning'] ?? null) ? $row['content_warning'] : null,
                        attachmentIds: [],
                        recipientIds: $recipients,
                        inReplyToId: $inReplyToId,
                        language: is_string($row['language'] ?? null) ? $row['language'] : null,
                    ),
                    $scheduledAt,
                    poll: $poll,
                );
                $existing[$fingerprint] = true;
                ++$created;
                $undo[] = ['op' => 'scheduled.remove', 'scheduled_id' => $scheduled->id];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d schedule(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    private function scheduleFingerprint(string $content, string $visibility, string $scheduledAt): string
    {
        return $content . '|' . $visibility . '|' . strtotime($scheduledAt);
    }

    /**
     * @return list<string>
     */

    /**
     * @return list<string>
     */
    private function localRecipientIds(mixed $value): array
    {
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            return [];
        }

        $recipients = [];
        foreach ($value as $recipient) {
            if (!is_string($recipient) || trim($recipient) === '') {
                continue;
            }
            $account = $this->accounts->find(trim($recipient));
            if ($account !== null && !$account->isDisabled()) {
                $recipients[] = $account->id;
            }
        }

        return $recipients;
    }

    private function scheduledPoll(mixed $value): ?ScheduledPoll
    {
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($value) || $value === []) {
            return null;
        }

        return ScheduledPoll::fromArray($value);
    }

    /**
     * Follower edges are recreated only for actors that resolve to a
     * target-local account; remote followers arrive through the ActivityPub
     * Move handshake and are never fabricated here. Local edges auto-accept,
     * matching {@see \AlohaSocial\Core\Service\LocalRelationshipService}.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

}
