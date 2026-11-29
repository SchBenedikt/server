<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationEligibility;
use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Platform\Db\Connection;

use function array_filter;
use function array_keys;
use function array_values;
use function implode;
use function is_string;
use function strlen;

/**
 * Host eligibility on top of core's `StoredRecommendationEligibility`.
 *
 * The host's "Profile discoverable" switch (`account_preference.discoverable`)
 * removes an author's posts from every recommendation surface for other
 * readers, exactly as the legacy For You feed does. The decorator composes
 * with the core filter rather than replacing it, so blocks, mutes, the
 * instance moderation policy, hidden domains, content warnings and the
 * language preference keep their fail-closed behavior. The check is keyed on
 * the candidate's author id; local accounts are keyed by their account id,
 * which remote actor URLs can never collide with, so federated candidates
 * are unaffected.
 */
final class DiscoverableRecommendationEligibility implements RecommendationEligibility
{
    public function __construct(
        private readonly RecommendationEligibility $inner,
        private readonly Connection $db,
    ) {
    }

    public function filter(
        string $viewerId,
        array $candidates,
        RecommendationPreference $preference,
    ): array {
        $allowed = $this->inner->filter($viewerId, $candidates, $preference);
        if ($allowed === []) {
            return [];
        }

        $hidden = $this->undiscoverableAuthors($allowed);
        if ($hidden === []) {
            return $allowed;
        }

        return array_values(array_filter(
            $allowed,
            static fn (RecommendationCandidate $candidate): bool => !isset($hidden[$candidate->authorId])
                && ($candidate->objectAuthorId === null || !isset($hidden[$candidate->objectAuthorId])),
        ));
    }

    /**
     * Account ids whose owner turned "Profile discoverable" off. Account ids
     * are bounded handles; longer author ids are remote actors and cannot
     * match, so they are not worth a lookup.
     *
     * @param list<RecommendationCandidate> $candidates
     *
     * @return array<string, true>
     */
    private function undiscoverableAuthors(array $candidates): array
    {
        $ids = [];
        foreach ($candidates as $candidate) {
            foreach ([$candidate->authorId, $candidate->objectAuthorId] as $authorId) {
                if (is_string($authorId) && $authorId !== '' && strlen($authorId) <= 64) {
                    $ids[$authorId] = true;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $names = [];
        $parameters = [];
        foreach (array_keys($ids) as $index => $authorId) {
            $name = 'author_' . $index;
            $names[] = ':' . $name;
            $parameters[$name] = $authorId;
        }

        $rows = $this->db->fetchAll(
            'SELECT account_id FROM account_preference'
            . ' WHERE discoverable = 0 AND account_id IN (' . implode(', ', $names) . ')',
            $parameters,
        );

        $hidden = [];
        foreach ($rows as $row) {
            $accountId = $row['account_id'] ?? null;
            if (is_string($accountId) && $accountId !== '') {
                $hidden[$accountId] = true;
            }
        }

        return $hidden;
    }
}
