<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Recommendation;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationItem;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSnapshot;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSnapshotCache;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use JsonException;
use Throwable;

use function array_map;
use function array_values;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * PDO-backed `RecommendationSnapshotCache` for PHP-FPM.
 *
 * Core's default cache is process-local, so a cursor minted on one request
 * would be rejected on the next. This store keeps the ranked snapshot in
 * `core_recommendation_snapshot` for its 300-second TTL; an expired or
 * undecodable row reads as a miss, which the service answers with
 * `invalid_cursor` rather than a silently different ranking.
 */
final class PdoRecommendationSnapshotCache implements RecommendationSnapshotCache
{
    private const TABLE = 'core_recommendation_snapshot';

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function put(RecommendationSnapshot $snapshot): void
    {
        // The table only holds 300-second rows; sweeping on write keeps it
        // bounded without a scheduled job.
        $this->db->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE expires_at <= :now',
            ['now' => Time::format($snapshot->createdAt)],
        );

        try {
            $payload = json_encode(
                ['items' => array_map(self::encodeItem(...), $snapshot->items)],
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            // A snapshot that cannot be encoded is not worth serving later.
            return;
        }

        $this->db->execute(
            'INSERT INTO ' . self::TABLE
            . ' (id, user_id, payload, created_at, expires_at, algorithm_version)'
            . ' VALUES (:id, :user_id, :payload, :created_at, :expires_at, :algorithm_version)'
            . ' ON CONFLICT (id) DO UPDATE SET'
            . ' user_id = excluded.user_id,'
            . ' payload = excluded.payload,'
            . ' created_at = excluded.created_at,'
            . ' expires_at = excluded.expires_at,'
            . ' algorithm_version = excluded.algorithm_version',
            [
                'id' => $snapshot->id,
                'user_id' => $snapshot->userId,
                'payload' => $payload,
                'created_at' => Time::format($snapshot->createdAt),
                'expires_at' => Time::format($snapshot->expiresAt),
                'algorithm_version' => $snapshot->algorithmVersion,
            ],
        );
    }

    public function get(string $id, DateTimeImmutable $now): ?RecommendationSnapshot
    {
        $row = $this->db->fetchOne(
            'SELECT user_id, payload, created_at, expires_at, algorithm_version'
            . ' FROM ' . self::TABLE . ' WHERE id = :id',
            ['id' => $id],
        );

        if ($row === null) {
            return null;
        }

        $expiresAt = (string) ($row['expires_at'] ?? '');
        if ($expiresAt !== '' && $expiresAt <= Time::format($now)) {
            $this->db->execute('DELETE FROM ' . self::TABLE . ' WHERE id = :id', ['id' => $id]);

            return null;
        }

        try {
            $decoded = json_decode((string) ($row['payload'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !is_array($decoded['items'] ?? null)) {
                return null;
            }

            $items = [];
            foreach ($decoded['items'] as $item) {
                $items[] = self::decodeItem($item);
            }

            return new RecommendationSnapshot(
                $id,
                (string) ($row['user_id'] ?? ''),
                $items,
                Time::parse((string) ($row['created_at'] ?? '')),
                Time::parse($expiresAt),
                (string) ($row['algorithm_version'] ?? ''),
            );
        } catch (Throwable) {
            // A corrupt or schema-drifted cache row is a miss, never a 500.
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeItem(RecommendationItem $item): array
    {
        $candidate = $item->candidate;

        return [
            'candidate_id' => $candidate->id,
            'target_id' => $candidate->targetId,
            'kind' => $candidate->kind->value,
            'author_id' => $candidate->authorId,
            'object_author_id' => $candidate->objectAuthorId,
            'content' => $candidate->content,
            'content_warning' => $candidate->contentWarning,
            'published_at' => Time::format($candidate->publishedAt),
            'visibility' => $candidate->visibility->value,
            'languages' => $candidate->languages,
            'engagement' => $candidate->engagement,
            'score' => $item->score,
            'reasons' => $item->reasons,
            'algorithm_version' => $item->algorithmVersion,
        ];
    }

    /**
     * @param mixed $data
     */
    private static function decodeItem(mixed $data): RecommendationItem
    {
        if (!is_array($data)) {
            throw new \UnexpectedValueException('A stored recommendation item is not an object.');
        }

        $candidate = new RecommendationCandidate(
            (string) ($data['candidate_id'] ?? ''),
            (string) ($data['target_id'] ?? ''),
            RecommendationCandidateKind::from((string) ($data['kind'] ?? '')),
            (string) ($data['author_id'] ?? ''),
            isset($data['object_author_id']) && is_string($data['object_author_id'])
                ? $data['object_author_id']
                : null,
            (string) ($data['content'] ?? ''),
            isset($data['content_warning']) && is_string($data['content_warning'])
                ? $data['content_warning']
                : null,
            Time::parse((string) ($data['published_at'] ?? '')),
            Visibility::from((string) ($data['visibility'] ?? '')),
            self::stringList($data['languages'] ?? []),
            is_int($data['engagement'] ?? null) ? $data['engagement'] : 0,
        );

        return new RecommendationItem(
            $candidate,
            is_int($data['score'] ?? null) ? $data['score'] : 0,
            self::stringList($data['reasons'] ?? []),
            (string) ($data['algorithm_version'] ?? ''),
        );
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $entry) {
            if (is_string($entry)) {
                $list[] = $entry;
            }
        }

        return array_values($list);
    }
}
