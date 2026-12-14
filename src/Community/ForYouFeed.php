<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use JsonException;

use function array_column;
use function array_count_values;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_splice;
use function array_unique;
use function array_values;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function count;
use function hash;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function log;
use function max;
use function mb_strtolower;
use function min;
use function preg_match;
use function preg_match_all;
use function random_bytes;
use function str_repeat;
use function str_starts_with;
use function strcmp;
use function strtr;
use function strlen;
use function strtolower;
use function substr;
use function usort;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * The instance-wide trending page.
 *
 * The personal For You feed moved to the core `RecommendationService`; this
 * class only keeps the anonymous trending ranking, which has no core
 * equivalent. It ranks the last week of local public posts by engagement and
 * freshness. Cached federated posts are included by recency because this host
 * has no reliable global engagement counts for them. Repeat authors are
 * damped so one account cannot fill the page.
 *
 * The rank is deterministic for a given database state, which keeps cursor
 * paging stable within one session. No remote call is made, so the feed still
 * works when a discovery instance is unavailable.
 */
final class ForYouFeed
{
    public const MAX_LIMIT = 40;

    /**
     * The pool one snapshot ranks. It is deliberately larger than what one
     * page shows, so scrolling does not hit the end of the feed after a few
     * pages on an instance with a long archive.
     */
    private const CANDIDATE_LIMIT = 800;

    private const SNAPSHOT_TTL_SECONDS = 1800;

    private const MAX_SNAPSHOTS_PER_SCOPE = 10;

    private const AUTHOR_DIVERSITY_WINDOW = 20;

    private const AUTHOR_DIVERSITY_LIMIT = 2;

    private const TAG_DIVERSITY_WINDOW = 20;

    private const TAG_DIVERSITY_LIMIT = 8;

    private const TAG_SNAPSHOT_LIMIT = 10;

    /**
     * Snapshot kinds carry a version suffix so a ranking change orphans the
     * stored pages instead of serving ids ranked under the old rules. Rows
     * under the old kinds are unreachable and expire on their own TTL.
     */
    private const KIND_TRENDING = 'trending.v2';

    /**
     * How many older archive slices one scroll session may continue into.
     * Each round ranks the posts older than the previous round's oldest post,
     * so the feed keeps producing material instead of ending.
     */
    private const MAX_ROUNDS = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{
     *     posts: list<string>,
     *     reasons: array<string, string>,
     *     next: string|int|null,
     *     total: int
     * }
     */
    public function trending(
        int $limit = 20,
        int $offset = 0,
        ?string $cursor = null,
        int $round = 0,
        ?string $olderThan = null,
    ): array {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);

        if ($cursor !== null) {
            return $this->continueSnapshot(self::KIND_TRENDING, null, $cursor, $limit);
        }
        $now = $this->clock->now();
        $since = Time::format($now->modify('-7 days'));

        $localWindow = $olderThan === null
            ? ' AND p.published_at >= :since'
            : ' AND p.published_at < :older_local';
        $remoteWindow = $olderThan === null
            ? ' AND r.published_at >= :since'
            : ' AND r.published_at < :older_remote';
        $localParameters = $olderThan === null ? ['since' => $since] : ['older_local' => $olderThan];
        $remoteParameters = $olderThan === null ? ['since' => $since] : ['older_remote' => $olderThan];

        $local = $this->db->fetchAll(
            'SELECT p.id, p.author_id, p.published_at, 0 AS remote,'
            . ' (SELECT COUNT(*) FROM social_favourite f WHERE f.post_id = p.id) AS favourites,'
            . ' (SELECT COUNT(*) FROM social_boost b WHERE b.post_id = p.id) AS boosts,'
            . ' (SELECT COUNT(*) FROM social_post r WHERE r.in_reply_to_id = p.id AND r.deleted_at IS NULL) AS replies'
            . ' FROM social_post p'
            . " WHERE p.deleted_at IS NULL AND p.visibility = 'public' AND p.in_reply_to_id IS NULL"
            . $localWindow
            // Trending is anonymous and instance-wide, so a non-discoverable
            // author never appears here at all.
            . ' AND NOT EXISTS ('
            . ' SELECT 1 FROM account_preference ap'
            . ' WHERE ap.account_id = p.author_id AND ap.discoverable = 0)'
            . ' ORDER BY p.published_at DESC LIMIT ' . self::CANDIDATE_LIMIT,
            $localParameters,
        );

        $remote = $this->db->fetchAll(
            'SELECT r.activity_id AS id, r.actor_id AS author_id, r.content, r.published_at,'
            . ' 0 AS favourites, 0 AS boosts, 0 AS replies, 1 AS remote'
            . ' FROM social_remote_post r'
            . " WHERE r.deleted_at IS NULL AND r.kind = 'post' AND r.in_reply_to_id IS NULL"
            . " AND r.audience = 'public'"
            . $remoteWindow
            . ' ORDER BY r.published_at DESC LIMIT ' . self::CANDIDATE_LIMIT,
            $remoteParameters,
        );

        $tagsByPost = $this->postTagsForPosts(array_map(
            static fn (array $candidate): string => (string) $candidate['id'],
            $local,
        ));

        $scored = [];
        foreach (array_merge($local, $remote) as $candidate) {
            $postId = (string) $candidate['id'];
            $remotePost = (int) ($candidate['remote'] ?? 0) === 1;
            $published = Time::parse((string) $candidate['published_at'])->getTimestamp();
            $ageHours = max(0, ($now->getTimestamp() - $published) / 3600);
            $engagement = $remotePost ? 0 : (int) $candidate['favourites'] * 2
                + (int) $candidate['boosts'] * 3
                + (int) $candidate['replies'] * 1.5;
            $tags = $remotePost
                ? $this->tagsFromText((string) ($candidate['content'] ?? ''))
                : ($tagsByPost[$postId] ?? []);

            $scored[] = [
                'id' => $postId,
                'author_id' => (string) $candidate['author_id'],
                'tags' => $tags,
                'score' => log(1 + $engagement) * 4.0 + max(0, 4.0 * (1 - $ageHours / 168)),
                'reason' => $remotePost
                    ? 'Recent from federated networks'
                    : ($engagement > 0 ? 'Popular on this instance' : 'Recent on this instance'),
            ];
        }

        $compare = static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return $b['id'] <=> $a['id'];
            }

            return $b['score'] <=> $a['score'];
        };

        usort($scored, $compare);

        $seenAuthors = [];
        foreach ($scored as $index => $entry) {
            $author = $entry['author_id'];
            $repeat = $seenAuthors[$author] ?? 0;
            $scored[$index]['score'] -= $repeat * 1.6;
            $seenAuthors[$author] = $repeat + 1;
        }
        usort($scored, $compare);

        $scored = $this->spreadAuthorsAndTags($scored);

        return $this->rankedPage(
            self::KIND_TRENDING,
            null,
            $scored,
            $limit,
            $offset,
            $round,
            $this->oldestPublished(array_merge($local, $remote), $olderThan),
        );
    }

    /**
     * @param list<array{id:string,author_id:string,tags?:list<string>,score:float,reason:string}> $scored
     * @return list<array{id:string,author_id:string,tags?:list<string>,score:float,reason:string}>
     */
    private function spreadAuthorsAndTags(array $scored): array
    {
        $spread = [];
        while ($scored !== []) {
            $recent = array_slice($spread, -(self::AUTHOR_DIVERSITY_WINDOW - 1));
            $authorCounts = array_count_values(array_column($recent, 'author_id'));
            $recentTags = array_filter(array_map(
                static fn (array $entry): string => (string) (($entry['tags'][0] ?? '')),
                array_slice($spread, -(self::TAG_DIVERSITY_WINDOW - 1)),
            ));
            $tagCounts = array_count_values($recentTags);
            $snapshotTagCounts = array_count_values(array_filter(array_map(
                static fn (array $entry): string => (string) (($entry['tags'][0] ?? '')),
                $spread,
            )));
            $hasAuthorAlternative = false;
            $hasTagAlternative = false;
            foreach ($scored as $entry) {
                if (($authorCounts[$entry['author_id']] ?? 0) < self::AUTHOR_DIVERSITY_LIMIT) {
                    $hasAuthorAlternative = true;
                }
                $tag = (string) ($entry['tags'][0] ?? '');
                if ($tag === ''
                    || (($tagCounts[$tag] ?? 0) < self::TAG_DIVERSITY_LIMIT
                        && ($snapshotTagCounts[$tag] ?? 0) < self::TAG_SNAPSHOT_LIMIT)
                ) {
                    $hasTagAlternative = true;
                }
            }

            $pick = null;
            foreach ($scored as $index => $entry) {
                $authorAvailable = !$hasAuthorAlternative
                    || ($authorCounts[$entry['author_id']] ?? 0) < self::AUTHOR_DIVERSITY_LIMIT;
                $tag = (string) ($entry['tags'][0] ?? '');
                $tagAvailable = !$hasTagAlternative || $tag === ''
                    || (($tagCounts[$tag] ?? 0) < self::TAG_DIVERSITY_LIMIT
                        && ($snapshotTagCounts[$tag] ?? 0) < self::TAG_SNAPSHOT_LIMIT);
                if ($authorAvailable && $tagAvailable) {
                    $pick = $index;
                    break;
                }
            }

            // Preserve author diversity when the two limits cannot both be
            // satisfied; every candidate remains in the ranked result.
            if ($pick === null && $hasAuthorAlternative) {
                foreach ($scored as $index => $entry) {
                    if (($authorCounts[$entry['author_id']] ?? 0) < self::AUTHOR_DIVERSITY_LIMIT) {
                        $pick = $index;
                        break;
                    }
                }
            }
            if ($pick === null && $hasTagAlternative) {
                foreach ($scored as $index => $entry) {
                    $tag = (string) ($entry['tags'][0] ?? '');
                    if ($tag === '' || (($tagCounts[$tag] ?? 0) < self::TAG_DIVERSITY_LIMIT
                        && ($snapshotTagCounts[$tag] ?? 0) < self::TAG_SNAPSHOT_LIMIT)) {
                        $pick = $index;
                        break;
                    }
                }
            }

            // Keep all eligible posts when the remaining feed has no other
            // author to choose from; the cap applies while alternatives exist.
            $pick ??= 0;
            $spread[] = $scored[$pick];
            array_splice($scored, $pick, 1);
        }

        return $spread;
    }

    /** @param list<array{id:string, author_id?:string, score?:float, reason:string}> $scored
     *  @return array{posts:list<string>, reasons:array<string,string>, next:string|int|null, total:int}
     */
    private function rankedPage(
        string $kind,
        ?string $accountId,
        array $scored,
        int $limit,
        int $offset,
        int $round = 0,
        ?string $oldest = null,
    ): array {
        $entries = array_map(
            static fn (array $entry): array => ['id' => (string) $entry['id'], 'reason' => (string) $entry['reason']],
            array_slice($scored, 0, self::CANDIDATE_LIMIT),
        );

        return $this->pageEntries($entries, $kind, $accountId, $limit, $offset, $offset > 0, null, $round, $oldest);
    }

    /**
     * @param list<array{id:string,reason:string}> $entries
     * @return array{posts:list<string>, reasons:array<string,string>, next:string|int|null, total:int}
     */
    private function pageEntries(
        array $entries,
        string $kind,
        ?string $accountId,
        int $limit,
        int $offset,
        bool $legacyOffset,
        ?string $snapshotToken = null,
        int $round = 0,
        ?string $oldest = null,
    ): array {
        $total = count($entries);
        $window = array_slice($entries, $offset, $limit);
        $posts = array_column($window, 'id');
        $reasons = [];
        foreach ($window as $entry) {
            $reasons[$entry['id']] = $entry['reason'];
        }

        $nextOffset = $offset + count($window);
        $next = null;
        if ($nextOffset < $total) {
            $next = $legacyOffset
                ? $nextOffset
                : ($snapshotToken === null
                    ? $this->storeSnapshot($kind, $accountId, $entries, $nextOffset, $round, $oldest)
                    : $this->encodeCursor($snapshotToken, $nextOffset, $round, $oldest));
        }

        return [
            'posts' => array_values($posts),
            'reasons' => $reasons,
            'next' => $next,
            'total' => $total,
            'interests' => [],
        ];
    }

    /** @param list<array{id:string,reason:string}> $entries */
    private function storeSnapshot(
        string $kind,
        ?string $accountId,
        array $entries,
        int $offset,
        int $round = 0,
        ?string $oldest = null,
    ): string {
        $now = $this->clock->now();
        $createdAt = Time::format($now);
        $expiresAt = Time::format($now->modify('+' . self::SNAPSHOT_TTL_SECONDS . ' seconds'));
        $token = bin2hex(random_bytes(32));

        try {
            $payload = json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new \RuntimeException('The ranked feed snapshot could not be encoded.', 0, $exception);
        }

        $this->db->transaction(function (Connection $db) use ($kind, $accountId, $createdAt, $expiresAt, $token, $payload): void {
            $db->execute('DELETE FROM recommendation_snapshot WHERE expires_at <= :now', ['now' => $createdAt]);

            $outerScope = $accountId === null ? 'account_id IS NULL' : 'account_id = :outer_account_id';
            $innerScope = $accountId === null ? 'account_id IS NULL' : 'account_id = :inner_account_id';
            $parameters = ['outer_kind' => $kind, 'inner_kind' => $kind];
            if ($accountId !== null) {
                $parameters['outer_account_id'] = $accountId;
                $parameters['inner_account_id'] = $accountId;
            }
            $db->execute(
                'DELETE FROM recommendation_snapshot WHERE feed_kind = :outer_kind AND ' . $outerScope
                . ' AND id_hash NOT IN (SELECT id_hash FROM recommendation_snapshot WHERE feed_kind = :inner_kind'
                . ' AND ' . $innerScope . ' ORDER BY created_at DESC, id_hash DESC LIMIT '
                . (self::MAX_SNAPSHOTS_PER_SCOPE - 1) . ')',
                $parameters,
            );

            $db->execute(
                'INSERT INTO recommendation_snapshot (id_hash, account_id, feed_kind, payload, created_at, expires_at)'
                . ' VALUES (:id_hash, :account_id, :kind, :payload, :created_at, :expires_at)',
                [
                    'id_hash' => hash('sha256', $token),
                    'account_id' => $accountId,
                    'kind' => $kind,
                    'payload' => $payload,
                    'created_at' => $createdAt,
                    'expires_at' => $expiresAt,
                ],
            );
        });

        return $this->encodeCursor($token, $offset, $round, $oldest);
    }

    private function encodeCursor(string $token, int $offset, int $round = 0, ?string $oldest = null): string
    {
        $payload = ['snapshot' => $token, 'offset' => $offset];
        if ($round > 0) {
            $payload['round'] = $round;
        }
        if ($oldest !== null && $oldest !== '') {
            $payload['oldest'] = $oldest;
        }

        $cursor = json_encode($payload, JSON_THROW_ON_ERROR);

        return 'r1.' . rtrim(strtr(base64_encode($cursor), '+/', '-_'), '=');
    }

    /** @return array{posts:list<string>, reasons:array<string,string>, next:string|int|null, total:int} */
    private function continueSnapshot(string $kind, ?string $accountId, string $cursor, int $limit): array
    {
        $decoded = $this->decodeCursor($cursor);
        $now = Time::format($this->clock->now());
        $scope = $accountId === null ? 'account_id IS NULL' : 'account_id = :account_id';
        $parameters = ['id_hash' => hash('sha256', $decoded['snapshot']), 'kind' => $kind, 'now' => $now];
        if ($accountId !== null) {
            $parameters['account_id'] = $accountId;
        }

        $row = $this->db->fetchOne(
            'SELECT payload FROM recommendation_snapshot WHERE id_hash = :id_hash AND feed_kind = :kind'
            . ' AND ' . $scope . ' AND expires_at > :now',
            $parameters,
        );
        if ($row === null) {
            throw new CommunityException(410, 'timeline_cursor_expired', 'This ranked feed page expired. Refresh the feed to continue.');
        }

        try {
            $entries = json_decode((string) $row['payload'], true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CommunityException(410, 'timeline_cursor_expired', 'This ranked feed page is no longer available. Refresh the feed to continue.');
        }
        if (!is_array($entries) || count($entries) > self::CANDIDATE_LIMIT) {
            throw new CommunityException(410, 'timeline_cursor_expired', 'This ranked feed page is no longer available. Refresh the feed to continue.');
        }

        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || !is_string($entry['reason'] ?? null)) {
                throw new CommunityException(410, 'timeline_cursor_expired', 'This ranked feed page is no longer available. Refresh the feed to continue.');
            }
        }

        $page = $this->pageEntries(
            $entries,
            $kind,
            $accountId,
            $limit,
            $decoded['offset'],
            false,
            $decoded['snapshot'],
            $decoded['round'],
            $decoded['oldest'],
        );

        if ($page['next'] !== null
            || $decoded['round'] >= self::MAX_ROUNDS
            || $decoded['oldest'] === null
        ) {
            return $page;
        }

        // This ranking snapshot is used up. Rank an older slice of the archive
        // and return it as the next page, so scrolling continues with older
        // posts instead of stopping at "You're all caught up".
        $next = $this->trending($limit, 0, null, $decoded['round'] + 1, $decoded['oldest']);

        // An empty older slice means the archive really is exhausted; keep the
        // last page's own counters and end state.
        return $next['posts'] === [] ? $page : $next;
    }

    /** @return array{snapshot:string,offset:int} */
    private function decodeCursor(string $cursor): array
    {
        if (strlen($cursor) > 512 || !str_starts_with($cursor, 'r1.')) {
            throw new CommunityException(400, 'invalid_cursor', 'The ranked feed cursor is malformed.');
        }

        $encoded = substr($cursor, 3);
        $json = base64_decode(strtr($encoded, '-_', '+/') . str_repeat('=', (4 - strlen($encoded) % 4) % 4), true);
        if ($json === false) {
            throw new CommunityException(400, 'invalid_cursor', 'The ranked feed cursor is malformed.');
        }

        try {
            $value = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CommunityException(400, 'invalid_cursor', 'The ranked feed cursor is malformed.');
        }
        if (!is_array($value)
            || !is_string($value['snapshot'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $value['snapshot']) !== 1
            || !is_int($value['offset'] ?? null)
            || $value['offset'] < 1
            || $value['offset'] >= self::CANDIDATE_LIMIT
        ) {
            throw CommunityException::invalid('The ranked feed cursor is malformed.');
        }

        $round = $value['round'] ?? 0;
        $oldest = $value['oldest'] ?? null;
        if (!is_int($round)
            || $round < 0
            || $round > self::MAX_ROUNDS
            || ($oldest !== null && (!is_string($oldest) || strlen($oldest) > 32))
        ) {
            throw CommunityException::invalid('The ranked feed cursor is malformed.');
        }

        return ['snapshot' => $value['snapshot'], 'offset' => $value['offset'], 'round' => $round, 'oldest' => $oldest];
    }

    /**
     * @param list<string> $postIds
     *
     * @return array<string, list<string>>
     */
    private function postTagsForPosts(array $postIds): array
    {
        $postIds = array_values(array_unique(array_filter($postIds, static fn (string $id): bool => $id !== '')));
        if ($postIds === []) {
            return [];
        }

        $parameters = [];
        $placeholders = [];
        foreach ($postIds as $index => $postId) {
            $placeholder = 'post_id_' . $index;
            $placeholders[] = ':' . $placeholder;
            $parameters[$placeholder] = $postId;
        }
        $rows = $this->db->fetchAll(
            'SELECT post_id, hashtag FROM social_post_hashtag WHERE post_id IN ('
            . implode(', ', $placeholders) . ') ORDER BY post_id, hashtag',
            $parameters,
        );

        $tagsByPost = [];
        foreach ($rows as $row) {
            $postId = (string) ($row['post_id'] ?? '');
            $tag = strtolower((string) ($row['hashtag'] ?? ''));
            if ($postId !== '' && $tag !== '') {
                $tagsByPost[$postId][] = $tag;
            }
        }

        return $tagsByPost;
    }

    /**
     * Remote posts arrive as text, not as a local hashtag index. Extracting the
     * tags here keeps the follow signal working without a second write path.
     *
     * @return list<string>
     */
    private function tagsFromText(string $text): array
    {
        if ($text === '') {
            return [];
        }

        preg_match_all('/(?<![\p{L}\p{N}_])#([\p{L}\p{N}_]{1,100})/u', $text, $matches);
        $tags = [];
        foreach ($matches[1] ?? [] as $tag) {
            $normalized = mb_strtolower((string) $tag);
            if ($normalized !== '') {
                $tags[$normalized] = true;
            }
        }

        return array_keys($tags);
    }

    /**
     * The oldest publish timestamp in a candidate set, used as the boundary of
     * the next archive round.
     *
     * @param list<array<string, mixed>> $candidates
     */
    private function oldestPublished(array $candidates, ?string $fallback = null): ?string
    {
        $oldest = $fallback;
        foreach ($candidates as $candidate) {
            $published = (string) ($candidate['published_at'] ?? '');
            if ($published === '') {
                continue;
            }
            if ($oldest === null || strcmp($published, $oldest) < 0) {
                $oldest = $published;
            }
        }

        return $oldest;
    }
}
