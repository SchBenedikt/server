<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function array_chunk;
use function array_keys;
use function hash;
use function implode;
use function is_string;
use function substr;

/**
 * Unifies the legacy For You stores onto the core recommendation tables.
 *
 * - `account_preference.recommendations_opt_out` is copied into
 *   `social_recommendation_preference`: opted-out accounts get
 *   `enabled = 0` + `behavioral_consent = 0`, everyone else gets the implicit
 *   consent the legacy feed implied (both flags on). Accounts that already
 *   have a core row keep it; the opt-out sweep below still disables the ones
 *   the host flag covers.
 * - `recommendation_feedback` rows move to `social_recommendation_feedback`
 *   under the `local:<post id>` / `remote:<activity id>` candidate ids the
 *   core ranker matches. The legacy "less" verdict removed the post from the
 *   feed entirely, so it maps to the core `hide` action; "more" maps to
 *   `more`. Rows whose post no longer exists are dropped — they could never
 *   match a candidate again.
 * - `recommendation_impression` rows become `impression` signals in
 *   `social_recommendation_signal`. The core signal has no dwell field, so
 *   `dwell_ms`/`times`/`author_id` are not carried over; `seen_at` becomes
 *   `created_at`. Dwell still lives in the legacy table, which the host
 *   keeps writing for the interest model and the account export.
 * - `recommendation_snapshot` rows are a short-lived ranking cache and are
 *   not migrated; they expire on their own TTL.
 *
 * Opted-out accounts additionally have their core feedback, signals and
 * snapshot-cache rows deleted, mirroring the cleanup the legacy opt-out
 * performed when it was set.
 */
final class Version202611300002CoreRecommendationConsent implements Migration
{
    private const OPTED_OUT = 'SELECT account_id FROM account_preference WHERE recommendations_opt_out = 1';

    public function version(): string
    {
        return '202611300002';
    }

    public function description(): string
    {
        return 'Backfill core recommendation consent and migrate legacy feedback and impressions.';
    }

    public function up(Connection $connection): void
    {
        $now = Time::format(new DateTimeImmutable());

        // Every account gets a core preference row. Opted-out accounts are
        // disabled; everyone else keeps the implicit consent the legacy feed
        // had (it learned from impressions unless the reader opted out).
        // Existing core rows win: a reader who already set interests or
        // withdrew behavioral consent through the core API keeps that choice.
        $connection->execute(
            'INSERT INTO social_recommendation_preference'
            . ' (user_id, enabled, behavioral_consent, interests_json, languages_json, updated_at)'
            . ' SELECT a.id,'
            . ' CASE WHEN ap.recommendations_opt_out = 1 THEN 0 ELSE 1 END,'
            . ' CASE WHEN ap.recommendations_opt_out = 1 THEN 0 ELSE 1 END,'
            . " '[]', '[]', :now"
            . ' FROM account a'
            . ' LEFT JOIN account_preference ap ON ap.account_id = a.id'
            . ' ON CONFLICT (user_id) DO NOTHING',
            ['now' => $now],
        );

        // Feedback: local posts first, then remote posts whose activity id is
        // not shadowed by a local post id.
        $connection->execute(
            'INSERT INTO social_recommendation_feedback (user_id, candidate_id, action, created_at)'
            . " SELECT fb.account_id, 'local:' || fb.post_id,"
            . " CASE fb.kind WHEN 'less' THEN 'hide' ELSE 'more' END, fb.created_at"
            . ' FROM recommendation_feedback fb'
            . " WHERE fb.kind IN ('less', 'more')"
            . ' AND EXISTS (SELECT 1 FROM social_post p WHERE p.id = fb.post_id)'
            . ' ON CONFLICT (user_id, candidate_id) DO NOTHING',
        );
        $connection->execute(
            'INSERT INTO social_recommendation_feedback (user_id, candidate_id, action, created_at)'
            . " SELECT fb.account_id, 'remote:' || fb.post_id,"
            . " CASE fb.kind WHEN 'less' THEN 'hide' ELSE 'more' END, fb.created_at"
            . ' FROM recommendation_feedback fb'
            . " WHERE fb.kind IN ('less', 'more')"
            . ' AND EXISTS (SELECT 1 FROM social_remote_post r WHERE r.activity_id = fb.post_id)'
            . ' AND NOT EXISTS (SELECT 1 FROM social_post p WHERE p.id = fb.post_id)'
            . ' ON CONFLICT (user_id, candidate_id) DO NOTHING',
        );

        $this->migrateImpressions($connection);

        // Opted-out accounts: the host flag wins over any pre-existing core
        // row, and the derived state the legacy cleanup used to delete goes
        // with it.
        $connection->execute(
            'UPDATE social_recommendation_preference'
            . ' SET enabled = 0, behavioral_consent = 0, updated_at = :now'
            . ' WHERE user_id IN (' . self::OPTED_OUT . ')',
            ['now' => $now],
        );
        $connection->execute('DELETE FROM social_recommendation_signal WHERE user_id IN (' . self::OPTED_OUT . ')');
        $connection->execute('DELETE FROM social_recommendation_feedback WHERE user_id IN (' . self::OPTED_OUT . ')');
        $connection->execute('DELETE FROM core_recommendation_snapshot WHERE user_id IN (' . self::OPTED_OUT . ')');
    }

    public function down(Connection $connection): void
    {
        // Consent and signal history cannot be un-migrated safely; the
        // legacy tables are left untouched, so re-running is a no-op.
    }

    /**
     * Copies `recommendation_impression` rows into
     * `social_recommendation_signal` as `impression` events. The signal id is
     * a stable hash of the owner and candidate pair, which is unique because
     * the legacy table keys on (account_id, post_id).
     */
    private function migrateImpressions(Connection $connection): void
    {
        $impressions = $connection->fetchAll(
            'SELECT account_id, post_id, seen_at FROM recommendation_impression',
        );
        if ($impressions === []) {
            return;
        }

        $postIds = [];
        foreach ($impressions as $row) {
            $postIds[(string) $row['post_id']] = true;
        }
        $postIds = array_keys($postIds);

        $local = $this->existingIds($connection, 'social_post', 'id', $postIds);
        $remote = $this->existingIds($connection, 'social_remote_post', 'activity_id', $postIds);

        foreach ($impressions as $row) {
            $postId = (string) $row['post_id'];
            if (isset($local[$postId])) {
                $candidateId = RecommendationCandidate::localId($postId);
            } elseif (isset($remote[$postId])) {
                $candidateId = RecommendationCandidate::remoteId($postId);
            } else {
                continue;
            }

            $accountId = (string) $row['account_id'];
            $connection->execute(
                'INSERT INTO social_recommendation_signal (id, user_id, kind, candidate_id, created_at)'
                . ' VALUES (:id, :user_id, :kind, :candidate_id, :created_at)'
                . ' ON CONFLICT (id) DO NOTHING',
                [
                    'id' => 'legacy-' . substr(hash('sha256', $accountId . '|' . $candidateId), 0, 56),
                    'user_id' => $accountId,
                    'kind' => 'impression',
                    'candidate_id' => $candidateId,
                    'created_at' => (string) $row['seen_at'],
                ],
            );
        }
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, true>
     */
    private function existingIds(Connection $connection, string $table, string $column, array $ids): array
    {
        $found = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $parameters = [];
            $placeholders = [];
            foreach ($chunk as $index => $id) {
                $placeholder = 'id_' . $index;
                $placeholders[] = ':' . $placeholder;
                $parameters[$placeholder] = $id;
            }
            foreach ($connection->fetchAll(
                'SELECT ' . $column . ' AS id FROM ' . $table . ' WHERE ' . $column . ' IN (' . implode(', ', $placeholders) . ')',
                $parameters,
            ) as $row) {
                $value = $row['id'] ?? null;
                if (is_string($value) && $value !== '') {
                    $found[$value] = true;
                }
            }
        }

        return $found;
    }
}
