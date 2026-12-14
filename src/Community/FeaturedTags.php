<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Account\FeaturedTag;
use AlohaSocial\Core\Domain\Account\FeaturedTagRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function array_slice;
use function array_unique;
use function array_values;
use function mb_strlen;
use function preg_replace;
use function strtolower;
use function trim;

/**
 * Hashtags an account pins to its profile.
 *
 * This is a profile decoration, not a follow: the tag is only a link to the
 * existing hashtag timeline. Featured tags are public and capped so a profile
 * stays readable.
 *
 * One table, one truth: this host store also implements the core's
 * {@see FeaturedTagRepository} port, and the factory hands this instance to
 * `Application::forHost()`. The host UI order (`position`) is the profile
 * order both surfaces read; the core port's tie-break on equal timestamps
 * differs (tag ascending), which is the documented host deviation — a
 * profile's pinned order is the feature, not an accident of timestamps.
 * Featuring through the core appends at the next position; featuring an
 * already featured tag keeps its position and original timestamp.
 */
final class FeaturedTags implements FeaturedTagRepository
{
    public const MAX_TAGS = 10;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return list<array{tag: string, position: int}>
     */
    public function forAccount(string $accountId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT tag, position FROM featured_tag WHERE account_id = :account_id ORDER BY position ASC, tag ASC',
            ['account_id' => $accountId],
        );

        return array_map(
            static fn (array $row): array => [
                'tag' => (string) $row['tag'],
                'position' => (int) $row['position'],
            ],
            $rows,
        );
    }

    /**
     * Replaces the complete list, preserving the submitted order.
     *
     * Sending an empty list clears the profile. Unknown characters are
     * stripped instead of rejecting the whole request, which matches how a
     * hashtag is tokenised in a post.
     *
     * @param list<mixed> $tags
     *
     * @return list<array{tag: string, position: int}>
     */
    public function replace(string $accountId, array $tags): array
    {
        $normalized = [];
        foreach ($tags as $value) {
            $tag = $this->normalize($value);
            if ($tag === '' || isset($normalized[$tag])) {
                continue;
            }
            $normalized[$tag] = true;
            if (count($normalized) >= self::MAX_TAGS) {
                break;
            }
        }

        $this->db->transaction(function () use ($accountId, $normalized): void {
            // Surviving tags keep their original featured-at: a reorder must
            // not rewrite when they were pinned (the core port promises the
            // same idempotence for a repeated feature()).
            $existing = [];
            foreach ($this->db->fetchAll(
                'SELECT tag, created_at FROM featured_tag WHERE account_id = :account_id',
                ['account_id' => $accountId],
            ) as $row) {
                $existing[(string) $row['tag']] = (string) $row['created_at'];
            }

            $this->db->execute('DELETE FROM featured_tag WHERE account_id = :account_id', ['account_id' => $accountId]);

            $now = Time::format($this->clock->now());
            $position = 0;
            foreach (array_keys($normalized) as $tag) {
                $this->db->execute(
                    'INSERT INTO featured_tag (account_id, tag, position, created_at)'
                    . ' VALUES (:account_id, :tag, :position, :created_at)',
                    [
                        'account_id' => $accountId,
                        'tag' => $tag,
                        'position' => $position,
                        'created_at' => $existing[$tag] ?? $now,
                    ],
                );
                $position++;
            }
        });

        return $this->forAccount($accountId);
    }

    /**
     * Core port: pins one already-normalized tag at the end of the list.
     * An already featured tag is a successful no-op and keeps its position
     * and original timestamp. The cap is the service layer's job, as in the
     * core's PDO repository.
     */
    public function feature(string $accountId, string $tag, DateTimeImmutable $featuredAt): bool
    {
        return $this->db->transaction(function () use ($accountId, $tag, $featuredAt): bool {
            if ($this->find($accountId, $tag) !== null) {
                return false;
            }

            $next = (int) ($this->db->fetchValue(
                'SELECT COALESCE(MAX(position), -1) + 1 FROM featured_tag WHERE account_id = :account_id',
                ['account_id' => $accountId],
            ) ?? 0);
            $this->db->execute(
                'INSERT INTO featured_tag (account_id, tag, position, created_at)'
                . ' VALUES (:account_id, :tag, :position, :created_at)',
                [
                    'account_id' => $accountId,
                    'tag' => $tag,
                    'position' => $next,
                    'created_at' => Time::format($featuredAt),
                ],
            );

            return true;
        });
    }

    public function unfeature(string $accountId, string $tag): bool
    {
        return $this->db->execute(
            'DELETE FROM featured_tag WHERE account_id = :account_id AND tag = :tag',
            ['account_id' => $accountId, 'tag' => $tag],
        ) > 0;
    }

    public function find(string $accountId, string $tag): ?FeaturedTag
    {
        $row = $this->db->fetchOne(
            'SELECT created_at FROM featured_tag WHERE account_id = :account_id AND tag = :tag',
            ['account_id' => $accountId, 'tag' => $tag],
        );

        return $row === null ? null : new FeaturedTag($accountId, $tag, Time::parse((string) $row['created_at']));
    }

    public function count(string $accountId): int
    {
        return (int) ($this->db->fetchValue(
            'SELECT COUNT(*) FROM featured_tag WHERE account_id = :account_id',
            ['account_id' => $accountId],
        ) ?? 0);
    }

    public function list(string $accountId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT tag, created_at FROM featured_tag WHERE account_id = :account_id ORDER BY position ASC, tag ASC',
            ['account_id' => $accountId],
        );

        return array_map(
            static fn (array $row): FeaturedTag => new FeaturedTag(
                $accountId,
                (string) $row['tag'],
                Time::parse((string) $row['created_at']),
            ),
            $rows,
        );
    }

    public function tags(string $accountId): array
    {
        return array_map(
            static fn (FeaturedTag $featured): string => $featured->tag,
            $this->list($accountId),
        );
    }

    public function normalize(mixed $value): string
    {
        $tag = is_string($value) ? trim($value) : '';
        $tag = ltrim($tag, '#');
        $tag = preg_replace('/[^\p{L}\p{N}_]+/u', '', $tag) ?? '';
        $tag = strtolower($tag);
        if (mb_strlen($tag) > 100) {
            return '';
        }

        return $tag;
    }
}
