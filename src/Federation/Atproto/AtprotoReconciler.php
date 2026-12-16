<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoPostProjection;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteRecord;
use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Support\LogRedactor;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

use function error_log;
use function hash;
use function is_array;
use function is_string;
use function json_decode;
use function max;
use function mb_strlen;
use function min;
use function substr;
use function trim;

/**
 * Projects reconciled AT Protocol records into the readable social tables.
 *
 * The core's inbound store keeps every record it accepted; this host-side
 * reader turns the ones a member can actually see into rows the existing
 * timelines already understand:
 *
 *  - `app.bsky.feed.post` from a followed account becomes a cached remote post
 *  - a reply whose parent is one of this instance's published records is
 *    indexed for the reply counter
 *  - a like on one of this instance's published records becomes an inbound
 *    reaction, so the card counter includes Bluesky likes
 *  - a repost of one of this instance's published records contributes to its
 *    reblog counter
 *
 * Every step is an idempotent upsert keyed on the AT record URI, and a
 * tombstone removes exactly the rows that record created. That makes the pass
 * safe to repeat after a crash, a reconnect or a reconciliation request.
 */
final class AtprotoReconciler
{
    public const POST = 'app.bsky.feed.post';

    public const LIKE = 'app.bsky.feed.like';

    public const REPOST = 'app.bsky.feed.repost';

    public const MAX_LIMIT = 1000;

    private const MAX_DID_LENGTH = 255;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly string $source = JetstreamEventSource::NAME,
    ) {
    }

    /**
     * @return array{projected: int, removed: int, skipped: int}
     */
    public function run(int $limit = 300): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        // Progress cursor instead of "newest N": the previous DESC+LIMIT
        // re-projected the same newest 300 rows every tick, so a backlog
        // larger than the limit starved every older record forever
        // (including deletes — a removed post stayed visible). Now each run
        // advances a persistent sequence cursor in runtime_state and
        // processes the next oldest batch; projections are idempotent
        // upserts, so a crash before the cursor write simply replays.
        $cursorKey = 'atproto_reconciler_cursor:' . $this->source;
        $cursor = $this->cursorValue($cursorKey);

        $rows = $this->pendingRows($cursor, $limit);
        if ($rows === [] && $cursor !== null) {
            // Cursor past the end of the store (reset/replay): rewind once
            // instead of idling forever.
            $max = $this->db->fetchValue(
                'SELECT MAX(sequence) FROM social_atproto_remote_record WHERE source = :source',
                ['source' => $this->source],
            );
            if ($max === null || (int) $max < $cursor) {
                $this->storeCursor($cursorKey, null);
                $rows = $this->pendingRows(null, $limit);
            }
        }

        $maxSequence = $cursor;
        foreach ($rows as $row) {
            if (($row['sequence'] ?? null) !== null) {
                $maxSequence = max($maxSequence ?? 0, (int) $row['sequence']);
            }
        }

        // Load the follow/local sets before projecting anything: if a load
        // fails, the exception aborts this run before the cursor below is
        // stored, so the batch replays next tick instead of being skipped
        // permanently. Projections are idempotent upserts.
        $followed = $this->followedDids();
        $localDids = $this->localDids();
        $projected = 0;
        $removed = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            try {
                $collection = (string) ($row['collection'] ?? '');
                $uri = (string) ($row['uri'] ?? '');
                if ($uri === '') {
                    ++$skipped;
                    continue;
                }

                if ((int) ($row['deleted'] ?? 0) === 1) {
                    $removed += $this->remove($uri);
                    continue;
                }

                if ($collection === self::POST) {
                    $projected += $this->projectPost($row, $followed);
                    continue;
                }

                if ($collection === self::LIKE) {
                    $projected += $this->projectLike($row, $localDids);
                    continue;
                }

                if ($collection === self::REPOST) {
                    $projected += $this->projectRepost($row, $localDids, $followed);
                    continue;
                }

                ++$skipped;
            } catch (InvalidArgumentException $exception) {
                // A stored row the domain rejects (invalid DID/URI/CID
                // identifiers) is poison for this row only: log it and
                // let the cursor advance past the batch. Letting it throw
                // would replay the same batch — and starve every later
                // record, deletes included — forever. Infrastructure
                // failures (PDO) are deliberately not caught here: they
                // abort the run before the cursor is stored, so the
                // batch replays next tick.
                error_log('AT Protocol reconciliation skipped an invalid stored record: ' . LogRedactor::text($exception->getMessage(), 300));
                ++$skipped;
            }
        }

        if ($maxSequence !== null && $maxSequence !== $cursor) {
            $this->storeCursor($cursorKey, $maxSequence);
        }

        return ['projected' => $projected, 'removed' => $removed, 'skipped' => $skipped];
    }

    /**
     * The next batch after the cursor: legacy NULL-sequence rows first
     * (dialect-independent, fetched without a sequence ORDER BY), then the
     * oldest sequenced rows strictly past the cursor.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingRows(?int $cursor, int $limit): array
    {
        $base = 'SELECT uri, did, collection, rkey, cid, rev, deleted, record_json, sequence, received_at'
            . ' FROM social_atproto_remote_record'
            . ' WHERE source = :source AND collection IN (:post, :like, :repost)';
        $params = [
            'source' => $this->source,
            'post' => self::POST,
            'like' => self::LIKE,
            'repost' => self::REPOST,
        ];

        if ($cursor === null) {
            return $this->db->fetchAll(
                $base . ' ORDER BY sequence ASC LIMIT ' . $limit,
                $params,
            );
        }

        $sequenced = $this->db->fetchAll(
            $base . ' AND sequence > :cursor ORDER BY sequence ASC LIMIT ' . $limit,
            $params + ['cursor' => $cursor],
        );
        if ($sequenced !== []) {
            return $sequenced;
        }

        // Legacy NULL-sequence rows have no cursor axis; they are drained
        // once the sequenced backlog is exhausted (idempotent replays).
        return $this->db->fetchAll(
            $base . ' AND sequence IS NULL ORDER BY received_at ASC LIMIT ' . $limit,
            $params,
        );
    }

    private function cursorValue(string $key): ?int
    {
        try {
            $value = $this->db->fetchValue(
                'SELECT value FROM runtime_state WHERE name = :name',
                ['name' => $key],
            );
        } catch (Throwable) {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function storeCursor(string $key, ?int $cursor): void
    {
        try {
            if ($cursor === null) {
                $this->db->execute('DELETE FROM runtime_state WHERE name = :name', ['name' => $key]);

                return;
            }

            $updated = $this->db->execute(
                'UPDATE runtime_state SET value = :value, updated_at = :updated_at WHERE name = :name',
                ['value' => (string) $cursor, 'updated_at' => Time::format($this->clock->now()), 'name' => $key],
            );
            if ($updated === 0) {
                $this->db->execute(
                    'INSERT INTO runtime_state (name, value, updated_at) VALUES (:name, :value, :updated_at)',
                    ['name' => $key, 'value' => (string) $cursor, 'updated_at' => Time::format($this->clock->now())],
                );
            }
        } catch (Throwable) {
            // A lost cursor write replays idempotent projections next tick.
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, true> $followed
     */
    private function projectPost(array $row, array $followed): int
    {
        $record = $this->recordBody($row);
        if ($record === null) {
            return 0;
        }

        $projection = AtprotoPostProjection::fromRecord($this->record($row, $record));
        if ($projection === null) {
            return 0;
        }

        $projected = 0;
        $did = $projection->did;

        // A reply to one of this instance's posts is readable even when the
        // author is not followed: it is part of a local conversation.
        $parentId = null;
        if ($projection->replyToUri !== null) {
            $parentId = $this->publicationPostId($projection->replyToUri);
        }

        if ($parentId !== null) {
            $this->indexReply($projection->uri, $parentId, $did, $projection->createdAt);
            ++$projected;
        }

        if (isset($followed[$did])) {
            $this->storeRemotePost($projection);
            ++$projected;
        } elseif ($parentId !== null) {
            // Keep the reply readable in the thread even though its author is
            // not followed; it is not added to any timeline.
            $this->storeRemotePost($projection);
            ++$projected;
        }

        return $projected;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, true> $localDids
     */
    private function projectLike(array $row, array $localDids): int
    {
        $record = $this->recordBody($row);
        if ($record === null) {
            return 0;
        }

        $subject = $record['subject'] ?? null;
        if (!is_array($subject) || !is_string($subject['uri'] ?? null)) {
            return 0;
        }

        $parentId = $this->publicationPostId(trim($subject['uri']));
        if ($parentId === null) {
            return 0;
        }

        $uri = (string) ($row['uri'] ?? '');
        $did = (string) ($row['did'] ?? '');
        if ($uri === '' || $did === '' || mb_strlen($did) > self::MAX_DID_LENGTH) {
            return 0;
        }

        // A mirrored local favourite already contributes to the local count;
        // its Jetstream echo must not appear as a second inbound reaction.
        if (isset($localDids[$did])) {
            $this->db->execute('DELETE FROM social_reaction WHERE activity_id = :activity_id', ['activity_id' => $uri]);

            return 0;
        }

        $createdAt = $this->timestamp($record['createdAt'] ?? null) ?? $this->clock->now();
        $id = 'atp_' . substr(hash('sha256', $uri), 0, 32);

        $this->db->execute(
            'INSERT INTO social_reaction'
            . ' (id, direction, subject_id, object_id, local_post_id, kind, emoji, icon_url, activity_id, created_at)'
            . " VALUES (:id, 'in', :subject, :object, :local_post_id, 'like', '', NULL, :activity_id, :created_at)"
            . ' ON CONFLICT DO NOTHING',
            [
                'id' => $id,
                'subject' => $did,
                'object' => trim($subject['uri']),
                'local_post_id' => $parentId,
                'activity_id' => $uri,
                'created_at' => Time::format($createdAt),
            ],
        );

        return 1;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, true> $localDids
     * @param array<string, true> $followed
     */
    private function projectRepost(array $row, array $localDids, array $followed): int
    {
        $record = $this->recordBody($row);
        if ($record === null) {
            return 0;
        }

        $subject = $record['subject'] ?? null;
        if (!is_array($subject)
            || !is_string($subject['uri'] ?? null)
            || !is_string($subject['cid'] ?? null)
            || trim($subject['cid']) === ''
        ) {
            return 0;
        }

        $parentId = $this->publicationPostId(trim($subject['uri']));
        $uri = (string) ($row['uri'] ?? '');
        $did = (string) ($row['did'] ?? '');
        if ($uri === '' || !AtprotoIdentifiers::isDid($did)
            || mb_strlen($did) > self::MAX_DID_LENGTH
        ) {
            return 0;
        }

        $id = 'atp_' . substr(hash('sha256', $uri), 0, 32);
        if (isset($localDids[$did])) {
            $this->db->execute('DELETE FROM social_boost WHERE id = :id', ['id' => $id]);
            $this->db->execute('DELETE FROM social_remote_post WHERE activity_id = :activity_id', ['activity_id' => $uri]);

            return 0;
        }

        $createdAt = $this->timestamp($record['createdAt'] ?? null) ?? $this->clock->now();
        if ($parentId === null) {
            return $this->projectRemoteRepost(trim($subject['uri']), $did, $uri, $createdAt, $followed);
        }

        $this->db->execute(
            'INSERT INTO social_boost (id, user_id, post_id, created_at)'
            . ' VALUES (:id, :user_id, :post_id, :created_at) ON CONFLICT DO NOTHING',
            [
                'id' => $id,
                'user_id' => $this->remoteBoostActorKey($did),
                'post_id' => $parentId,
                'created_at' => Time::format($createdAt),
            ],
        );

        return 1;
    }

    /**
     * Project a followed account's repost of an imported ATProto post into
     * the home timeline. The original subject is fetched only from the
     * already validated inbound-record store.
     *
     * @param array<string, true> $followed
     */
    private function projectRemoteRepost(
        string $subjectUri,
        string $reposterDid,
        string $repostUri,
        DateTimeImmutable $createdAt,
        array $followed,
    ): int {
        if (!isset($followed[$reposterDid])) {
            return 0;
        }

        $subjectRow = $this->db->fetchOne(
            'SELECT uri, did, collection, rkey, cid, rev, deleted, record_json, sequence, received_at'
            . ' FROM social_atproto_remote_record'
            . ' WHERE source = :source AND uri = :uri AND collection = :collection AND deleted = 0',
            ['source' => $this->source, 'uri' => $subjectUri, 'collection' => self::POST],
        );
        if ($subjectRow === null) {
            return 0;
        }

        $subjectBody = $this->recordBody($subjectRow);
        if ($subjectBody === null) {
            return 0;
        }

        $subject = AtprotoPostProjection::fromRecord($this->record($subjectRow, $subjectBody));
        if ($subject === null) {
            return 0;
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            'INSERT INTO social_remote_post'
            . ' (activity_id, object_id, object_author_id, actor_id, kind, object_type, object_metadata,'
            . ' quoted_object_id, content, content_warning, published_at, updated_at, deleted_at, audience)'
            . ' VALUES (:activity_id, :object_id, :object_author, :actor, :kind, :object_type, NULL,'
            . ' NULL, :content, NULL, :published_at, :updated_at, NULL, \'public\')'
            . ' ON CONFLICT (activity_id) DO UPDATE SET object_id = excluded.object_id,'
            . ' object_author_id = excluded.object_author_id, actor_id = excluded.actor_id,'
            . ' kind = excluded.kind, object_type = excluded.object_type, content = excluded.content,'
            . ' published_at = excluded.published_at, updated_at = excluded.updated_at, deleted_at = NULL, audience = \'public\'',
            [
                'activity_id' => $repostUri,
                'object_id' => $subjectUri,
                'object_author' => $subject->did,
                'actor' => $reposterDid,
                'kind' => 'boost',
                'object_type' => RemoteObjectType::Note->value,
                'content' => $subject->text,
                'published_at' => Time::format($createdAt),
                'updated_at' => $now,
            ],
        );

        return 1;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function storeRemotePost(AtprotoPostProjection $projection): void
    {
        $now = Time::format($this->clock->now());
        $existing = $this->db->fetchOne(
            'SELECT activity_id FROM social_remote_post WHERE activity_id = :activity_id',
            ['activity_id' => $projection->uri],
        );

        if ($existing === null) {
            $this->db->execute(
                'INSERT INTO social_remote_post'
                . ' (activity_id, object_id, object_author_id, actor_id, kind, object_type, object_metadata,'
                . ' quoted_object_id, content, content_warning, published_at, updated_at, deleted_at, audience)'
                . " VALUES (:activity_id, :object_id, :author, :actor, 'post', 'note', NULL, NULL,"
                . ' :content, NULL, :published_at, :updated_at, NULL, \'public\')',
                [
                    'activity_id' => $projection->uri,
                    'object_id' => $projection->uri,
                    'author' => $projection->did,
                    'actor' => $projection->did,
                    'content' => $projection->text,
                    'published_at' => Time::format($projection->createdAt),
                    'updated_at' => $now,
                ],
            );

            return;
        }

        $this->db->execute(
            'UPDATE social_remote_post SET content = :content, object_author_id = :author,'
            . ' published_at = :published_at, updated_at = :updated_at, deleted_at = NULL, audience = \'public\''
            . ' WHERE activity_id = :activity_id',
            [
                'content' => $projection->text,
                'author' => $projection->did,
                'published_at' => Time::format($projection->createdAt),
                'updated_at' => $now,
                'activity_id' => $projection->uri,
            ],
        );
    }

    private function indexReply(string $uri, string $parentId, string $did, DateTimeImmutable $createdAt): void
    {
        if (mb_strlen($did) > self::MAX_DID_LENGTH) {
            return;
        }

        $this->db->execute(
            'INSERT INTO social_remote_reply (activity_id, object_id, in_reply_to_id, actor_id, created_at)'
            . ' VALUES (:activity_id, :object_id, :in_reply_to_id, :actor_id, :created_at)'
            . ' ON CONFLICT DO NOTHING',
            [
                'activity_id' => $uri,
                'object_id' => $uri,
                'in_reply_to_id' => $parentId,
                'actor_id' => $did,
                'created_at' => Time::format($createdAt),
            ],
        );
    }

    /**
     * A tombstone removes the projection of exactly that record.
     */
    private function remove(string $uri): int
    {
        $removed = 0;
        $now = Time::format($this->clock->now());

        $removed += $this->db->execute(
            'UPDATE social_remote_post SET deleted_at = :deleted_at'
            . ' WHERE activity_id = :activity_id AND deleted_at IS NULL',
            ['deleted_at' => $now, 'activity_id' => $uri],
        );

        $removed += $this->db->execute(
            'DELETE FROM social_reaction WHERE activity_id = :activity_id',
            ['activity_id' => $uri],
        );

        $removed += $this->db->execute(
            'DELETE FROM social_boost WHERE id = :id',
            ['id' => 'atp_' . substr(hash('sha256', $uri), 0, 32)],
        );

        $removed += $this->db->execute(
            'DELETE FROM social_remote_reply WHERE activity_id = :activity_id',
            ['activity_id' => $uri],
        );

        return $removed;
    }

    /**
     * The local post a publication URI belongs to, resolved through the
     * publication URI index instead of loading the whole publication
     * table: the previous LIMIT 10000 map silently dropped every older
     * publication, so its replies/likes/reposts were never projected.
     * A database failure throws, which aborts the run before the cursor
     * advances (see run()).
     */
    private function publicationPostId(string $uri): ?string
    {
        $value = $this->db->fetchValue(
            'SELECT post_id FROM social_atproto_publication WHERE uri = :uri',
            ['uri' => $uri],
        );

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string, true>
     */
    private function followedDids(): array
    {
        $result = [];
        $rows = $this->db->fetchAll(
            "SELECT actor_id FROM social_following WHERE state = 'accepted'",
        );

        foreach ($rows as $row) {
            $actor = is_string($row['actor_id'] ?? null) ? trim($row['actor_id']) : '';
            if ($actor !== '') {
                $result[$actor] = true;
            }
        }

        // AT Protocol follows are stored separately from ActivityPub follows.
        // Include active graph edges so Jetstream records from a Bluesky
        // follow can be projected into the shared remote-post cache.
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT subject_did FROM social_atproto_follow WHERE state = 'active'",
        );

        foreach ($rows as $row) {
            $actor = is_string($row['subject_did'] ?? null) ? trim($row['subject_did']) : '';
            if ($actor !== '') {
                $result[$actor] = true;
            }
        }

        return $result;
    }

    /** @return array<string, true> */
    private function localDids(): array
    {
        $result = [];
        foreach ([
            'SELECT did FROM atproto_account',
            'SELECT did FROM social_pds_identity',
            // Keep echo suppression after an external account is disconnected;
            // its durable interaction ledger retains the identity that wrote it.
            'SELECT DISTINCT account_did AS did FROM social_atproto_interaction',
        ] as $query) {
            $rows = $this->db->fetchAll($query);

            foreach ($rows as $row) {
                $did = is_string($row['did'] ?? null) ? trim($row['did']) : '';
                if (AtprotoIdentifiers::isDid($did)) {
                    $result[$did] = true;
                }
            }
        }

        return $result;
    }

    private function remoteBoostActorKey(string $did): string
    {
        // social_boost.user_id is limited to 64 characters; keep arbitrary
        // valid DIDs collision-resistant without truncating or invalidating them.
        return 'atp_' . substr(hash('sha256', 'atproto-did|' . $did), 0, 56);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $body
     */
    private function record(array $row, array $body): AtprotoRemoteRecord
    {
        $receivedAt = $this->timestamp($row['received_at'] ?? null) ?? $this->clock->now();
        $sequence = $row['sequence'] === null ? null : (int) $row['sequence'];

        return new AtprotoRemoteRecord(
            (string) $this->source,
            (string) $row['did'],
            (string) $row['collection'],
            (string) $row['rkey'],
            (string) $row['uri'],
            is_string($row['cid'] ?? null) ? $row['cid'] : null,
            is_string($row['rev'] ?? null) ? $row['rev'] : null,
            $sequence,
            $body,
            false,
            null,
            $receivedAt,
            $receivedAt,
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private function recordBody(array $row): ?array
    {
        $raw = $row['record_json'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function timestamp(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Time::parse(trim($value));
        } catch (Throwable) {
            return null;
        }
    }
}
