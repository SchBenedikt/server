<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedbackKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationItem;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignalKind;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Service\Recommendation\InvalidRecommendationCursorException;
use AlohaSocial\Core\Service\Recommendation\RecommendationConsentRequiredException;
use AlohaSocial\Core\Service\Recommendation\RecommendationDisabledException;
use AlohaSocial\Core\Service\Recommendation\RecommendationLimitException;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Community\CommunityException;
use AlohaSocial\Server\Community\FeedInterests;
use AlohaSocial\Server\Community\ForYouFeed;

use function array_chunk;
use function array_keys;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * Serves the legacy `/api/v1/host/for-you*` contract from the core
 * `RecommendationService`.
 *
 * The response keeps the `ForYouData` shape the UI already consumes: post ids
 * are the candidate target ids (a local post id or a remote activity id),
 * reasons are mapped from the core reason vocabulary back to the sentences
 * the feed used to show, and `next` is the core snapshot cursor. `total` is
 * the page size the core engine reports — it no longer knows the size of the
 * whole ranked pool — and `interests` still comes from the host learner,
 * which the impression endpoint keeps feeding.
 *
 * Writes are dual: feedback and impressions still land in the legacy
 * `recommendation_feedback` / `recommendation_impression` tables (the interest
 * model, the account export and the erasure coverage read them) and are
 * mirrored into the core feedback/signal stores under the
 * `local:<id>` / `remote:<activityId>` candidate ids the ranker matches on.
 * The host "less" marker maps to the core `hide` verdict because the legacy
 * feed removed those posts entirely; "more" maps to `more`.
 */
final class ForYouAdapter
{
    private const FEEDBACK_LEGACY_TABLE = 'recommendation_feedback';

    private const IMPRESSION_MAX_ITEMS = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly RecommendationService $recommendations,
        private readonly RecommendationConsent $consent,
        private readonly FeedInterests $interests,
        private readonly ForYouFeed $trending,
    ) {
    }

    /**
     * @return array{
     *     posts: list<string>,
     *     reasons: array<string, string>,
     *     next: string|null,
     *     total: int,
     *     interests?: list<array{kind: string, key: string, weight: float}>
     * }
     */
    public function page(string $accountId, int $limit = 20, ?string $cursor = null): array
    {
        if ($this->consent->optedOut($accountId)) {
            return ['posts' => [], 'reasons' => [], 'next' => null, 'total' => 0];
        }

        try {
            $page = $this->recommendations->feed($accountId, $limit, $cursor);
        } catch (RecommendationDisabledException) {
            return ['posts' => [], 'reasons' => [], 'next' => null, 'total' => 0];
        } catch (InvalidRecommendationCursorException) {
            throw new CommunityException(410, 'timeline_cursor_expired', 'This ranked feed page expired. Refresh the feed to continue.');
        }

        $posts = [];
        $reasons = [];
        foreach ($page->items as $item) {
            $postId = $item->candidate->targetId;
            $posts[] = $postId;
            $reasons[$postId] = $this->reason($item);
        }

        return [
            'posts' => $posts,
            'reasons' => $reasons,
            'next' => $page->nextCursor,
            'total' => count($page->items),
            'interests' => $this->interests->model($accountId)['top'],
        ];
    }

    /**
     * The anonymous trending page is unchanged: it stays on the host ranker.
     *
     * @return array{posts: list<string>, reasons: array<string, string>, next: string|int|null, total: int}
     */
    public function trending(
        int $limit = 20,
        int $offset = 0,
        ?string $cursor = null,
        int $round = 0,
        ?string $olderThan = null,
    ): array {
        return $this->trending->trending($limit, $offset, $cursor, $round, $olderThan);
    }

    /**
     * Records which posts the reader actually saw, with dwell time.
     *
     * The legacy impression row keeps feeding the interest model and the
     * export; the core `impression` signal feeds the ranker. Both are gated
     * on the effective behavioral consent so a withdrawn consent stops every
     * write, not just the core one.
     *
     * @param list<mixed> $items
     */
    public function recordImpressions(string $accountId, array $items): int
    {
        if ($this->consent->optedOut($accountId)) {
            return 0;
        }

        $preference = $this->consent->ensurePreference($accountId);
        if (!$preference->behavioralConsent) {
            return 0;
        }

        $recorded = $this->interests->record($accountId, $items);
        if ($recorded === 0) {
            return 0;
        }

        // Mirror the accepted posts as core impression signals. The service
        // dedupes inside its noise window and enforces the signal cap; a
        // refusal there must not lose the legacy row already written.
        $postIds = $this->acceptedPostIds($accountId, $items);
        $candidateIds = $this->candidateIds($postIds);
        foreach ($postIds as $postId) {
            $candidateId = $candidateIds[$postId] ?? null;
            if ($candidateId === null) {
                continue;
            }
            try {
                $this->recommendations->recordSignal($accountId, RecommendationSignalKind::Impression, $candidateId);
            } catch (RecommendationConsentRequiredException|RecommendationLimitException|RecommendationDisabledException) {
                // The legacy impression row stands on its own; further core
                // signals resume on the next batch.
                break;
            }
        }

        return $recorded;
    }

    /**
     * Stores a private "less/more of this" marker for the viewer.
     *
     * @return array{post_id: string, kind: string}
     */
    public function setFeedback(string $accountId, string $postId, string $kind): array
    {
        $postId = trim($postId);
        if ($postId === '') {
            throw CommunityException::invalid('The post is missing.', ['post_id' => 'Please choose a post.']);
        }
        if (!in_array($kind, ['less', 'more'], true)) {
            throw CommunityException::invalid(
                'This feedback is invalid.',
                ['kind' => 'Allowed values are "less" and "more".'],
            );
        }
        if ($this->consent->optedOut($accountId)) {
            throw CommunityException::invalid(
                'Personalized recommendations are turned off.',
                ['recommendations' => 'Enable personalized recommendations in Settings first.'],
            );
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            'INSERT INTO ' . self::FEEDBACK_LEGACY_TABLE . ' (account_id, post_id, kind, created_at)'
            . ' VALUES (:account_id, :post_id, :kind, :created_at)'
            . ' ON CONFLICT (account_id, post_id) DO UPDATE SET kind = excluded.kind, created_at = excluded.created_at',
            [
                'account_id' => $accountId,
                'post_id' => $postId,
                'kind' => $kind,
                'created_at' => $now,
            ],
        );

        // "less" removed the post from the legacy feed entirely, which is
        // the core `hide` verdict; "more" is a straight `more`.
        $candidateId = $this->candidateId($postId);
        try {
            $this->recommendations->recordFeedback(
                $accountId,
                $candidateId,
                $kind === 'more' ? RecommendationFeedbackKind::More : RecommendationFeedbackKind::Hide,
            );
        } catch (RecommendationDisabledException) {
            // The legacy marker is already stored; the core verdict is best-effort.
        }

        return ['post_id' => $postId, 'kind' => $kind];
    }

    /**
     * The post ids the legacy recorder accepted, in input order and bounded
     * like `FeedInterests::record`.
     *
     * @param list<mixed> $items
     *
     * @return list<string>
     */
    private function acceptedPostIds(string $accountId, array $items): array
    {
        $accepted = [];
        foreach (array_slice($items, 0, self::IMPRESSION_MAX_ITEMS) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $postId = is_string($item['post_id'] ?? null) ? trim($item['post_id']) : '';
            if ($postId !== '' && strlen($postId) <= 255) {
                $accepted[$postId] = true;
            }
        }

        if ($accepted === []) {
            return [];
        }

        // Only posts that still resolve to a local or remote row can become
        // core candidates; the same check `FeedInterests::authorsFor` does.
        $postIds = array_keys($accepted);
        $resolvable = $this->candidateIds($postIds);

        return array_values(array_filter(
            $postIds,
            static fn (string $postId): bool => isset($resolvable[$postId]),
        ));
    }

    /**
     * Maps UI post ids onto core candidate ids. Local posts win over remote
     * rows when an id exists in both tables, matching the feed's own
     * precedence.
     *
     * @param list<string> $postIds
     *
     * @return array<string, string> post id to `local:`/`remote:` candidate id
     */
    private function candidateIds(array $postIds): array
    {
        $postIds = array_values(array_unique(array_filter(
            $postIds,
            static fn (string $id): bool => $id !== '',
        )));
        if ($postIds === []) {
            return [];
        }

        $local = [];
        $remote = [];
        foreach (array_chunk($postIds, 200) as $chunk) {
            $parameters = [];
            $placeholders = [];
            foreach ($chunk as $index => $postId) {
                $placeholder = 'post_' . $index;
                $placeholders[] = ':' . $placeholder;
                $parameters[$placeholder] = $postId;
            }
            $in = implode(', ', $placeholders);

            foreach ($this->db->fetchAll('SELECT id FROM social_post WHERE id IN (' . $in . ')', $parameters) as $row) {
                $local[(string) $row['id']] = true;
            }
            foreach ($this->db->fetchAll('SELECT activity_id FROM social_remote_post WHERE activity_id IN (' . $in . ')', $parameters) as $row) {
                $remote[(string) $row['activity_id']] = true;
            }
        }

        $mapped = [];
        foreach ($postIds as $postId) {
            if (isset($local[$postId])) {
                $mapped[$postId] = RecommendationCandidate::localId($postId);
            } elseif (isset($remote[$postId])) {
                $mapped[$postId] = RecommendationCandidate::remoteId($postId);
            }
        }

        return $mapped;
    }

    /**
     * Single-id variant for feedback, where the post may already be gone:
     * unresolved ids still get a candidate id so the verdict is stored, the
     * `://` heuristic only decides the prefix for ids no table knows.
     */
    private function candidateId(string $postId): string
    {
        $mapped = $this->candidateIds([$postId]);
        if (isset($mapped[$postId])) {
            return $mapped[$postId];
        }

        return str_contains($postId, '://')
            ? RecommendationCandidate::remoteId($postId)
            : RecommendationCandidate::localId($postId);
    }

    /**
     * Picks the single most meaningful core reason and renders it with the
     * wording the legacy feed used, so the UI needs no changes.
     *
     * @return string
     */
    private function reason(RecommendationItem $item): string
    {
        $bestPriority = -1;
        $best = 'Recommended for you';

        foreach ($item->reasons as $reason) {
            [$priority, $text] = $this->reasonText($reason);
            if ($priority > $bestPriority) {
                $bestPriority = $priority;
                $best = $text;
            }
        }

        return $best;
    }

    /**
     * @return array{int, string}
     */
    private function reasonText(string $reason): array
    {
        return match (true) {
            $reason === 'feedback:more' => [100, 'Because you want to see more of this'],
            str_starts_with($reason, 'interest:') => [
                90,
                'Because it matches your interest in #' . substr($reason, strlen('interest:')),
            ],
            $reason === 'signal:like'
            || $reason === 'signal:repost'
            || $reason === 'signal:bookmark' => [80, 'Because you engaged with this post'],
            $reason === 'signal:reply' => [75, 'Because you replied to this post'],
            $reason === 'signal:click' => [70, 'Because you opened this post before'],
            str_starts_with($reason, 'language:') && $reason !== 'language:unknown' => [
                60,
                'Because it matches your language preference',
            ],
            $reason === 'engagement' => [50, 'Popular on this instance'],
            $reason === 'fresh' || $reason === 'recency' => [40, 'Recent'],
            $reason === 'feedback:less' || $reason === 'feedback:hide' => [30, 'Because you want to see less of this'],
            default => [0, 'Recommended for you'],
        };
    }
}
