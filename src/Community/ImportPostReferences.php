<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Config\HostConfig;

use function array_key_exists;
use function array_chunk;
use function array_fill_keys;
use function array_map;
use function array_slice;
use function bin2hex;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function preg_match;
use function random_bytes;
use function rawurldecode;
use function rawurlencode;
use function sprintf;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strtotime;
use function substr;
use function trim;

/**
 * Shared reference resolution for account imports: source-instance actor
 * URLs to local accounts/posts, and the row-time fallback.
 *
 * Extracted from Imports (2588 lines) so the section appliers share one
 * implementation instead of reaching into the orchestrator. Bodies are
 * moved verbatim; only visibility changed where another section class
 * now calls them.
 */

final class ImportPostReferences
{
    public function __construct(
        private readonly Connection $db,
        private readonly HostConfig $config,
        private readonly AccountRepository $accounts,
        private readonly Clock $clock,
    ) {
    }

    public function actorId(string $accountId): string
    {
        return $this->config->instanceUrl . '/@' . rawurlencode($accountId);
    }

    /**
     * Validates the envelope and classifies every top-level member.
     *
     * @param array<string, mixed> $payload
     *
     * @return array{source: array<string, mixed>, sections: list<array<string, mixed>>, not_transferred: list<array<string, mixed>>, totals: array<string, int>}
     */

    /**
     * The timestamp an export row carried, falling back to now when the row
     * has no usable `created_at`. Favourite, bookmark and pin rows keep the
     * source ordering information they had.
     */
    public function rowTime(mixed $value): \DateTimeImmutable
    {
        if (is_string($value) && trim($value) !== '') {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Throwable) {
                // Fall through to the current time.
            }
        }

        return $this->clock->now();
    }

    /**
     * The local post id a row's post reference resolves to on this instance,
     * or null when the target does not host the canonical object. Rows carry
     * either `post_url` (the canonical `{instance}/api/v1/posts/{id}` object
     * id), `url`, or a bare source-local `post_id` that is rebuilt through
     * the export's `instance.url`.
     *
     * @param array<string, mixed> $row
     */

    /**
     * The local post id a row's post reference resolves to on this instance,
     * or null when the target does not host the canonical object. Rows carry
     * either `post_url` (the canonical `{instance}/api/v1/posts/{id}` object
     * id), `url`, or a bare source-local `post_id` that is rebuilt through
     * the export's `instance.url`.
     *
     * @param array<string, mixed> $row
     */
    public function localPostId(array $row, ?string $sourceInstance): ?string
    {
        foreach (['post_url', 'url', 'post_id'] as $key) {
            $ref = $row[$key] ?? null;
            if (!is_string($ref) && !is_int($ref)) {
                continue;
            }
            $ref = trim((string) $ref);
            if ($ref === '') {
                continue;
            }
            $postId = $this->resolvePostReference($ref, $sourceInstance);
            if ($postId !== null) {
                return $postId;
            }
        }

        return null;
    }

    /**
     * Resolves one post reference — an absolute object URL or a bare local
     * post id — to a post id hosted on this instance.
     */

    /**
     * Resolves one post reference — an absolute object URL or a bare local
     * post id — to a post id hosted on this instance.
     */
    public function resolvePostReference(string $ref, ?string $sourceInstance): ?string
    {
        if (preg_match('~^https?://~', $ref) === 1) {
            $objectId = $ref;
        } elseif ($sourceInstance !== null && $sourceInstance !== '') {
            $objectId = rtrim($sourceInstance, '/') . '/api/v1/posts/' . rawurlencode($ref);
        } else {
            // Without the source instance URL a bare id can only be checked
            // verbatim; it resolves only when this instance hosts it.
            return $this->existingLocalPostId($ref);
        }

        $prefix = rtrim($this->config->instanceUrl, '/') . '/api/v1/posts/';
        if (!str_starts_with($objectId, $prefix)) {
            return null;
        }

        return $this->existingLocalPostId(rawurldecode(substr($objectId, strlen($prefix))));
    }

    private function existingLocalPostId(string $postId): ?string
    {
        if ($postId === '' || strlen($postId) > 64) {
            return null;
        }
        $found = $this->db->fetchValue(
            'SELECT id FROM social_post WHERE id = :id AND deleted_at IS NULL',
            ['id' => $postId],
        );

        return is_string($found) ? $found : null;
    }

    /**
     * The target-local account an actor URL belongs to, or null. An actor on
     * this instance always resolves; an actor on the source instance resolves
     * only when the export marked the edge `is_local` (the account moved with
     * the export). Remote actors never resolve — their edges belong to the
     * ActivityPub Move handshake, not to an import.
     */

    /**
     * The target-local account an actor URL belongs to, or null. An actor on
     * this instance always resolves; an actor on the source instance resolves
     * only when the export marked the edge `is_local` (the account moved with
     * the export). Remote actors never resolve — their edges belong to the
     * ActivityPub Move handshake, not to an import.
     */
    public function localAccountIdForActor(string $actorId, mixed $isLocal): ?string
    {
        $host = parse_url($actorId, PHP_URL_HOST);
        $path = parse_url($actorId, PHP_URL_PATH);
        if (!is_string($host) || $host === '' || !is_string($path)) {
            return null;
        }
        if (preg_match('~^/@([^/?#]+)$~', $path, $match) !== 1) {
            return null;
        }

        $targetHost = parse_url($this->config->instanceUrl, PHP_URL_HOST);
        $localEdge = is_string($targetHost) && $host === $targetHost;
        $movedLocal = !$localEdge
            && ($isLocal === true || $isLocal === 1 || $isLocal === '1')
            && preg_match('~^https?://~', $actorId) === 1;
        if (!$localEdge && !$movedLocal) {
            return null;
        }

        $accountId = rawurldecode($match[1]);
        if ($accountId === '' || strlen($accountId) > 64) {
            return null;
        }
        $account = $this->accounts->find($accountId);
        if ($account === null || $account->isDisabled()) {
            return null;
        }

        return $account->id;
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * A draft's reply/quote target is a bare source-local post id; it is kept
     * only when the canonical object resolves to a post this instance hosts.
     */
    public function draftPostReference(mixed $value, ?string $sourceInstance): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return $this->resolvePostReference(trim($value), $sourceInstance);
    }

    /**
     * The export stores a draft poll as columns (`poll_options` JSON plus the
     * flags); a foreign document may carry the `poll` object directly. Both
     * are normalised to the shape {@see Drafts::save()} accepts.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */

    /**
     * The canonical ActivityPub actor URL an account id has on an instance.
     */
    public function sourceActorUrl(string $instanceUrl, string $accountId): string
    {
        return rtrim($instanceUrl, '/') . '/@' . rawurlencode($accountId);
    }

    /**
     * Collections are reading lists over posts the owner can read. Each row
     * re-creates through {@see Collections::create()} and items are added
     * only when the referenced post resolves to a local post — the same
     * canonical-id rule as favourites and bookmarks. Rows whose posts are
     * all unresolvable still create an empty collection, matching what a
     * move-in would show.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

}
