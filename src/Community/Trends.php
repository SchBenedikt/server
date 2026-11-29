<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;

use function arsort;
use function array_keys;
use function array_map;
use function array_slice;
use function count;
use function implode;
use function max;
use function min;
use function parse_url;
use function preg_match_all;
use function rtrim;
use function strtolower;

/**
 * Local trends: hashtags and links used in recent public posts.
 *
 * The core already indexes hashtags per post; aggregating them needs no
 * second index and no remote call. Links are extracted from the post text at
 * read time because a link preview is cosmetic, not a stored relation.
 *
 * Posts by actors the moderation policy refuses — suspended, silenced or
 * behind a blocked domain — never reach the aggregates, matching how the
 * core timelines hide the same content.
 */
final class Trends
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly ?ModerationPolicy $moderation = null,
        private readonly ?SocialGraph $graph = null,
    ) {
    }

    /**
     * @return array{
     *     tags: list<array{tag: string, posts: int, accounts: int}>,
     *     links: list<array{url: string, host: string, posts: int}>
     * }
     */
    public function trends(int $days = 7, int $limit = 10): array
    {
        $days = max(1, min(30, $days));
        $limit = max(1, min(25, $limit));

        return [
            'tags' => $this->hashtags($days, $limit),
            'links' => $this->links($days, $limit),
        ];
    }

    /**
     * @return list<array{tag: string, posts: int, accounts: int}>
     */
    public function hashtags(int $days = 7, int $limit = 10): array
    {
        $days = max(1, min(30, $days));
        $limit = max(1, min(25, $limit));

        $since = $this->since($days);
        [$authorExclusion, $exclusionParams] = $this->authorExclusion($since);

        $rows = $this->db->fetchAll(
            'SELECT h.hashtag AS tag, COUNT(DISTINCT p.id) AS posts, COUNT(DISTINCT p.author_id) AS accounts'
            . ' FROM social_post_hashtag h'
            . ' JOIN social_post p ON p.id = h.post_id'
            . " WHERE p.deleted_at IS NULL AND p.visibility = 'public' AND p.published_at >= :since"
            . $authorExclusion
            . ' AND NOT EXISTS ('
            . ' SELECT 1 FROM account_preference ap'
            . ' WHERE ap.account_id = p.author_id AND ap.discoverable = 0)'
            . ' GROUP BY h.hashtag'
            . ' ORDER BY posts DESC, accounts DESC, h.hashtag ASC LIMIT ' . $limit,
            ['since' => $since] + $exclusionParams,
        );

        return array_map(
            static fn (array $row): array => [
                'tag' => (string) $row['tag'],
                'posts' => (int) $row['posts'],
                'accounts' => (int) $row['accounts'],
            ],
            $rows,
        );
    }

    /**
     * @return list<array{url: string, host: string, posts: int}>
     */
    public function links(int $days = 7, int $limit = 10): array
    {
        $days = max(1, min(30, $days));
        $limit = max(1, min(25, $limit));

        $since = $this->since($days);
        [$authorExclusion, $exclusionParams] = $this->authorExclusion($since);

        $rows = $this->db->fetchAll(
            'SELECT p.content FROM social_post p'
            . " WHERE p.deleted_at IS NULL AND p.visibility = 'public' AND p.published_at >= :since"
            . $authorExclusion
            . ' AND NOT EXISTS ('
            . ' SELECT 1 FROM account_preference ap'
            . ' WHERE ap.account_id = p.author_id AND ap.discoverable = 0)'
            . ' ORDER BY p.published_at DESC LIMIT 500',
            ['since' => $since] + $exclusionParams,
        );

        $counts = [];
        foreach ($rows as $row) {
            $content = (string) ($row['content'] ?? '');
            if ($content === '' || preg_match_all('#https?://[^\s<>"\']+#iu', $content, $matches) === 0) {
                continue;
            }

            foreach ($matches[0] as $url) {
                $url = rtrim($url, '.,;:!?)]}');
                $host = parse_url($url, PHP_URL_HOST);
                if (!is_string($host) || $host === '') {
                    continue;
                }

                $key = strtolower($url);
                $counts[$key] ??= ['url' => $url, 'host' => strtolower($host), 'posts' => 0];
                $counts[$key]['posts']++;
            }
        }

        arsort($counts);

        return array_slice(array_values($counts), 0, $limit);
    }

    private function since(int $days): string
    {
        return Time::format($this->clock->now()->modify('-' . $days . ' days'));
    }

    /**
     * SQL fragment and bound parameters excluding posts by actors the
     * moderation policy refuses, mirroring how core timelines filter entries
     * through `ModerationPolicy::allowsActor()`.
     *
     * Post rows store the local account id (the handle), while suspend and
     * silence actions target the canonical actor URL, so each author is
     * checked in both forms when the social graph can resolve it.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function authorExclusion(string $since): array
    {
        if ($this->moderation === null) {
            return ['', []];
        }

        $rows = $this->db->fetchAll(
            'SELECT DISTINCT p.author_id FROM social_post p'
            . " WHERE p.deleted_at IS NULL AND p.visibility = 'public' AND p.published_at >= :since",
            ['since' => $since],
        );

        $denied = [];
        foreach ($rows as $row) {
            $author = (string) $row['author_id'];
            if ($this->moderation->allowsActor($author)) {
                $actorId = $this->graph?->actorId($author) ?? '';
                if ($actorId === '' || $actorId === $author || $this->moderation->allowsActor($actorId)) {
                    continue;
                }
            }
            $denied[] = $author;
        }

        if ($denied === []) {
            return ['', []];
        }

        $placeholders = implode(', ', array_map(
            static fn (int $index): string => ':excluded_author_' . $index,
            array_keys($denied),
        ));
        $params = [];
        foreach ($denied as $index => $author) {
            $params['excluded_author_' . $index] = $author;
        }

        return [' AND p.author_id NOT IN (' . $placeholders . ')', $params];
    }
}
