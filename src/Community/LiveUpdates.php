<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollowSchema;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;

use function array_filter;
use function array_map;
use function array_merge;
use function array_values;
use function implode;
use function max;
use function min;
use function strcmp;

/**
 * A cheap change cursor for an open page, so a timeline can update itself
 * without reloading.
 *
 * The reader's browser asks every few seconds what appeared or disappeared
 * since the last cursor and receives only ids; the existing batch endpoint
 * hydrates them. The query is limited to the viewer's own posts and the
 * accounts they follow, so the poll never leaks another account's content and
 * never turns into a full timeline read.
 *
 * A cursor older than the window is clamped instead of answered with the whole
 * archive: an idle tab should resume, not flood the page with a backlog.
 *
 * Timestamp comparisons are inclusive (`>=`): stored times have only second
 * precision, so a strict `>` would permanently drop every post, deletion or
 * counter refresh stamped in the cursor's own second. A boundary item may be
 * reported twice; clients deduplicate by id.
 */
final class LiveUpdates
{
    public const MAX_ITEMS = 40;

    public const MAX_LOOKBACK_SECONDS = 1800;

    private readonly SocialGraph $graph;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        ?SocialGraph $graph = null,
    ) {
        $this->graph = $graph ?? new SocialGraph($db);
    }

    /**
     * @return array{
     *     since: string,
     *     cursor: string,
     *     created: list<string>,
     *     edited: list<string>,
     *     deleted: list<string>,
     *     engagement: list<array{id: string, object_id: string, likes_count: int, boosts_count: int, replies_count: int}>
     * }
     */
    public function changes(string $accountId, ?string $since): array
    {
        $now = $this->clock->now();
        $nowString = Time::format($now);
        $floor = Time::format($now->modify('-' . self::MAX_LOOKBACK_SECONDS . ' seconds'));

        // Composite cursor `ts~id`: the previous plain-timestamp cursor
        // advanced to "now" even when a list overflowed its LIMIT inside one
        // second, silently dropping the remainder. The composite form
        // resumes strictly after the last consumed (timestamp, id) pair;
        // the returned cursor is the minimum consumed position across all
        // lists (an exhausted list contributes +inf, i.e. "now"), so no
        // list can skip ahead of a lagging sibling. A plain timestamp (no
        // `~`) keeps the legacy inclusive `>=` semantics.
        $rawSince = $since === null ? '' : trim($since);
        $parts = explode('~', $rawSince, 2);
        $cursorTs = $parts[0];
        $cursorId = isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null;
        $clamped = false;
        if ($cursorTs === '' || strcmp($cursorTs, $floor) < 0) {
            $cursorTs = $floor;
            $cursorId = null;
            $clamped = true;
        }
        $composite = $cursorId !== null;
        $start = $cursorTs;

        $predicate = static fn (string $ts, string $id, string $base): string => $composite
            ? '(' . $ts . ' > :' . $base . '_after OR (' . $ts . ' = :' . $base . '_at AND ' . $id . ' > :' . $base . '_id))'
            : $ts . ' >= :' . $base;
        // Exactly the placeholders the active predicate form references:
        // PDO (native prepares) rejects parameter sets naming placeholders
        // the statement does not use, in either direction.
        $cursorParams = static fn (string $base): array => $composite
            ? [$base . '_after' => $cursorTs, $base . '_at' => $cursorTs, $base . '_id' => $cursorId]
            : [$base => $cursorTs];

        $localFollowed = $this->graph->localFollowingSubquery($accountId, 'actor_id', 'live_local');

        // Each statement gets exactly its own parameters: PDO rejects a
        // parameter set that names placeholders the statement does not use.
        $localParameters = array_merge([
            'viewer' => $accountId,
        ], $cursorParams('since'), $localFollowed['params']);
        $remoteParameters = array_merge([
            'remote_follower_main' => $accountId,
            'remote_follower_atproto' => $accountId,
            'live_author_viewer' => $accountId,
            'live_atproto_author_viewer' => $accountId,
        ], $cursorParams('remote_since'));
        $audienceClause = $this->remoteAudienceSql('r');
        $engagementAudienceClause = $this->remoteAudienceSql('remote');

        $local = $this->db->fetchAll(
            'SELECT id, published_at AS pos_ts, id AS pos_id FROM social_post'
            . ' WHERE ' . $predicate('published_at', 'id', 'since') . ' AND deleted_at IS NULL'
            . " AND visibility IN ('public', 'unlisted')"
            . ' AND (author_id = :viewer OR author_id IN (' . $localFollowed['sql'] . '))'
            . ' ORDER BY published_at ASC, id ASC LIMIT ' . self::MAX_ITEMS,
            $localParameters,
        );

        $remote = $this->db->fetchAll(
            'SELECT r.activity_id, r.published_at AS pos_ts, r.activity_id AS pos_id FROM social_remote_post r'
            . ' WHERE ' . $predicate('r.published_at', 'r.activity_id', 'remote_since') . ' AND r.deleted_at IS NULL AND r.kind = \'post\''
            . ' AND r.actor_id IN ('
            . ' SELECT actor_id FROM social_following'
            . " WHERE local_user_id = :remote_follower_main AND state = 'accepted'"
            . ' UNION SELECT subject_did FROM ' . AtprotoFollowSchema::TABLE
            . " WHERE local_user_id = :remote_follower_atproto AND state = 'active')"
            . $audienceClause
            . ' ORDER BY r.published_at ASC, r.activity_id ASC LIMIT ' . self::MAX_ITEMS,
            $remoteParameters,
        );

        // Edits change no created_at/deleted_at marker, so without this list
        // an open page keeps showing the pre-edit body until a manual refresh.
        $editedLocal = $this->db->fetchAll(
            'SELECT id, edited_at AS pos_ts, id AS pos_id FROM social_post'
            . ' WHERE ' . $predicate('edited_at', 'id', 'since') . ' AND deleted_at IS NULL'
            . " AND visibility IN ('public', 'unlisted')"
            . ' AND (author_id = :viewer OR author_id IN (' . $localFollowed['sql'] . '))'
            . ' ORDER BY edited_at ASC, id ASC LIMIT ' . self::MAX_ITEMS,
            $localParameters,
        );

        $editedRemote = $this->db->fetchAll(
            'SELECT r.activity_id, r.updated_at AS pos_ts, r.activity_id AS pos_id FROM social_remote_post r'
            . ' WHERE ' . $predicate('r.updated_at', 'r.activity_id', 'remote_since') . ' AND r.deleted_at IS NULL AND r.kind = \'post\''
            . ' AND r.actor_id IN ('
            . ' SELECT actor_id FROM social_following'
            . " WHERE local_user_id = :remote_follower_main AND state = 'accepted'"
            . ' UNION SELECT subject_did FROM ' . AtprotoFollowSchema::TABLE
            . " WHERE local_user_id = :remote_follower_atproto AND state = 'active')"
            . $audienceClause
            . ' ORDER BY r.updated_at ASC, r.activity_id ASC LIMIT ' . self::MAX_ITEMS,
            $remoteParameters,
        );

        $deletedLocal = $this->db->fetchAll(
            'SELECT id, deleted_at AS pos_ts, id AS pos_id FROM social_post'
            . ' WHERE ' . $predicate('deleted_at', 'id', 'since')
            . ' AND (author_id = :viewer OR author_id IN (' . $localFollowed['sql'] . '))'
            . ' ORDER BY deleted_at ASC, id ASC LIMIT ' . self::MAX_ITEMS,
            array_merge(['viewer' => $accountId], $cursorParams('since'), $localFollowed['params']),
        );
        $deletedRemote = $this->db->fetchAll(
            'SELECT activity_id, r.deleted_at AS pos_ts, r.activity_id AS pos_id FROM social_remote_post r'
            . ' WHERE ' . $predicate('r.deleted_at', 'r.activity_id', 'deleted_since') . ' AND r.kind = \'post\''
            . ' AND r.actor_id IN ('
            . ' SELECT actor_id FROM social_following'
            . " WHERE local_user_id = :deleted_follower_main AND state = 'accepted'"
            . ' UNION SELECT subject_did FROM ' . AtprotoFollowSchema::TABLE
            . " WHERE local_user_id = :deleted_follower_atproto AND state = 'active')"
            . $audienceClause
            . ' ORDER BY r.deleted_at ASC, r.activity_id ASC LIMIT ' . self::MAX_ITEMS,
            array_merge([
                'deleted_follower_main' => $accountId,
                'deleted_follower_atproto' => $accountId,
                'live_author_viewer' => $accountId,
                'live_atproto_author_viewer' => $accountId,
            ], $cursorParams('deleted_since')),
        );

        // A counter refresh changes no post row, so the page would otherwise
        // keep showing the numbers from its first load until a reload. The
        // cache timestamp is the change marker; only followed actors are
        // included, exactly like the created list above.
        $engagement = $this->db->fetchAll(
            'SELECT remote.activity_id, cache.object_id, cache.likes, cache.boosts, cache.replies,'
            . ' cache.fetched_at AS pos_ts, cache.object_id AS pos_id'
            . ' FROM social_remote_engagement cache'
            . ' INNER JOIN social_remote_post remote ON remote.object_id = cache.object_id'
            . ' WHERE ' . $predicate('cache.fetched_at', 'cache.object_id', 'engagement_since') . ' AND remote.deleted_at IS NULL'
            . ' AND remote.actor_id IN ('
            . ' SELECT actor_id FROM social_following'
            . " WHERE local_user_id = :engagement_follower_main AND state = 'accepted'"
            . ' UNION SELECT subject_did FROM ' . AtprotoFollowSchema::TABLE
            . " WHERE local_user_id = :engagement_follower_atproto AND state = 'active')"
            . $engagementAudienceClause
            . ' ORDER BY cache.fetched_at ASC, cache.object_id ASC LIMIT ' . self::MAX_ITEMS,
            array_merge([
                'engagement_follower_main' => $accountId,
                'engagement_follower_atproto' => $accountId,
                'live_author_viewer' => $accountId,
                'live_atproto_author_viewer' => $accountId,
            ], $cursorParams('engagement_since')),
        );

        $createdIds = array_values(array_filter(array_merge(
            array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $local),
            array_map(static fn (array $row): string => (string) ($row['activity_id'] ?? ''), $remote),
        ), static fn (string $id): bool => $id !== ''));
        $deletedIds = array_values(array_filter(array_merge(
            array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $deletedLocal),
            array_map(static fn (array $row): string => (string) ($row['activity_id'] ?? ''), $deletedRemote),
        ), static fn (string $id): bool => $id !== ''));

        // A post created *and* edited inside one window still needs the
        // update: the card may already be on screen from an earlier page,
        // and only the edited announcement repaints it. Deleted posts are
        // the exception — hydrating them would 404.
        $deletedSet = array_fill_keys($deletedIds, true);
        $edited = array_values(array_filter(
            array_merge(
                array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $editedLocal),
                array_map(static fn (array $row): string => (string) ($row['activity_id'] ?? ''), $editedRemote),
            ),
            static fn (string $id): bool => $id !== '' && !isset($deletedSet[$id]),
        ));

        // Next cursor = minimum consumed position across all six lists. An
        // exhausted list (< MAX_ITEMS rows) consumed everything up to now,
        // so its position is +inf (now, no id); an overflowing list pins
        // the cursor at its last returned (timestamp, id) so the next poll
        // drains the remainder of that second instead of skipping it.
        $positionOf = static function (array $rows) use ($nowString): array {
            if (count($rows) < self::MAX_ITEMS) {
                return [$nowString, null];
            }
            $last = $rows[array_key_last($rows)];

            return [(string) ($last['pos_ts'] ?? ''), (string) ($last['pos_id'] ?? '')];
        };
        $minPosition = [$nowString, null];
        foreach ([$local, $remote, $editedLocal, $editedRemote, $deletedLocal, $deletedRemote, $engagement] as $list) {
            [$posTs, $posId] = $positionOf($list);
            if ($posId === null) {
                continue;
            }
            if ($minPosition[1] === null
                || strcmp($posTs, $minPosition[0]) < 0
                || ($posTs === $minPosition[0] && strcmp($posId, $minPosition[1]) < 0)
            ) {
                $minPosition = [$posTs, $posId];
            }
        }
        $nextCursor = $minPosition[1] === null
            ? $nowString
            : $minPosition[0] . '~' . $minPosition[1];

        return [
            // Echo the effective input cursor when nothing was clamped, so
            // clients comparing `since` with what they sent do not mistake
            // a composite resume for a dropped window.
            'since' => $clamped ? $start : ($rawSince !== '' ? $rawSince : $start),
            'cursor' => $nextCursor,
            'created' => $createdIds,
            'edited' => $edited,
            'deleted' => $deletedIds,
            'engagement' => array_values(array_filter(array_map(
                static fn (array $row): array => [
                    'id' => (string) ($row['activity_id'] ?? ''),
                    'object_id' => (string) ($row['object_id'] ?? ''),
                    'likes_count' => max(0, (int) ($row['likes'] ?? 0)),
                    'boosts_count' => max(0, (int) ($row['boosts'] ?? 0)),
                    'replies_count' => max(0, (int) ($row['replies'] ?? 0)),
                ],
                $engagement,
            ), static fn (array $entry): bool => $entry['id'] !== '' && $entry['object_id'] !== '')),
        ];
    }

    /**
     * The audience half of the remote visibility rule, mirroring
     * RemotePostAccess: verified public posts pass once their deliverer is
     * followed (the caller's own clause); followers-only and unknown
     * audiences additionally need a follow of the content author —
     * object_author_id, falling back to the delivering actor. Unlisted stays
     * out of listings and direct is never stored, so both are excluded.
     * Expects :live_author_viewer and :live_atproto_author_viewer params.
     */
    private function remoteAudienceSql(string $alias): string
    {
        $author = 'COALESCE(NULLIF(' . $alias . '.object_author_id, \'\'), ' . $alias . '.actor_id)';

        return ' AND (' . $alias . ".audience = 'public' OR ((" . $alias . ".audience IS NULL OR "
            . $alias . ".audience = 'followers') AND ("
            . $author . ' IN (SELECT f.actor_id FROM social_following f'
            . " WHERE f.local_user_id = :live_author_viewer AND f.state = 'accepted')"
            . ' OR EXISTS (SELECT 1 FROM ' . AtprotoFollowSchema::TABLE . ' af'
            . ' WHERE af.local_user_id = :live_atproto_author_viewer'
            . ' AND af.subject_did = ' . $author
            . " AND af.state = 'active'))))";
    }
}
