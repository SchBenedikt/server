<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateSource;
use AlohaSocial\Core\Platform\Db\Connection;
use DateTimeImmutable;

use function array_chunk;
use function array_values;
use function implode;
use function is_string;

/**
 * Keeps replies out of the recommendation candidate pool.
 *
 * The legacy For You feed only ranked top-level posts (`in_reply_to_id IS
 * NULL`); the core source enumerates every public row, replies included.
 * This decorator restores the host rule with two bounded batch lookups —
 * one per store — so a reply never reaches the ranker on either the core
 * `/api/v1/recommendations` feed or the host `/for-you` adapter. Filtering
 * here rather than in eligibility keeps the excluded rows out of the
 * snapshot entirely instead of paying to rank and drop them.
 */
final class TopLevelPostCandidateSource implements RecommendationCandidateSource
{
    public function __construct(
        private readonly RecommendationCandidateSource $inner,
        private readonly Connection $db,
    ) {
    }

    public function candidates(string $viewerId, int $limit, DateTimeImmutable $now): array
    {
        $candidates = $this->inner->candidates($viewerId, $limit, $now);
        if ($candidates === []) {
            return [];
        }

        $replies = $this->replyTargetIds($candidates);
        if ($replies === []) {
            return $candidates;
        }

        return array_values(array_filter(
            $candidates,
            static fn (RecommendationCandidate $candidate): bool => !isset($replies[$candidate->targetId]),
        ));
    }

    /**
     * Target ids (local post ids and remote activity ids) whose stored row
     * is a reply.
     *
     * @param list<RecommendationCandidate> $candidates
     *
     * @return array<string, true>
     */
    private function replyTargetIds(array $candidates): array
    {
        $localIds = [];
        $remoteIds = [];
        foreach ($candidates as $candidate) {
            if ($candidate->kind === RecommendationCandidateKind::Local) {
                $localIds[$candidate->targetId] = true;
            } else {
                $remoteIds[$candidate->targetId] = true;
            }
        }

        $replies = [];
        foreach ([['social_post', 'id', array_keys($localIds)], ['social_remote_post', 'activity_id', array_keys($remoteIds)]] as [$table, $column, $ids]) {
            foreach (array_chunk($ids, 200) as $chunk) {
                $parameters = [];
                $placeholders = [];
                foreach ($chunk as $index => $id) {
                    $placeholder = 'id_' . $index;
                    $placeholders[] = ':' . $placeholder;
                    $parameters[$placeholder] = $id;
                }
                foreach ($this->db->fetchAll(
                    'SELECT ' . $column . ' AS id FROM ' . $table
                    . ' WHERE ' . $column . ' IN (' . implode(', ', $placeholders) . ')'
                    . ' AND in_reply_to_id IS NOT NULL',
                    $parameters,
                ) as $row) {
                    $id = $row['id'] ?? null;
                    if (is_string($id) && $id !== '') {
                        $replies[$id] = true;
                    }
                }
            }
        }

        return $replies;
    }
}
