<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Platform\Db\Connection;

use function array_map;
use function is_string;

/**
 * The instance's remote-media domain block list.
 *
 * While a domain is listed here, the host refuses to download media objects
 * (images, video, audio and emoji artwork) hosted on that domain. The list
 * is enforced at fetch time by {@see MediaBlockHttpClient}, which sits in
 * front of every bounded outbound request the core makes: federation,
 * actor and thread traffic to the same domain keeps working, only the
 * media byte fetch is refused. Media already imported into local storage
 * stays readable — the block stops new downloads, it is not a takedown.
 *
 * Entries are exact normalized hosts, matching how domain blocks are
 * scoped. The set is cached per instance like {@see DomainAllows}, TTL
 * included: the delivery worker enforces it through MediaBlockHttpClient
 * from a long-lived process, where an unbounded cache would never notice
 * a new block (or an unblock) until restart.
 */
final class MediaBlocks
{
    private const CACHE_TTL_SECONDS = 60;

    /** @var array<string, true>|null */
    private ?array $domains = null;

    private ?int $loadedAt = null;

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    /**
     * @return list<array{domain: string, note: string|null, created_by: string, created_at: string}>
     */
    public function all(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT domain, note, created_by, created_at FROM moderation_media_block ORDER BY domain',
        );

        return array_map(static fn (array $row): array => [
            'domain' => (string) $row['domain'],
            'note' => $row['note'] === null ? null : (string) $row['note'],
            'created_by' => (string) $row['created_by'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    public function has(string $domain): bool
    {
        return isset($this->set()[$domain]);
    }

    public function add(string $domain, ?string $note, string $createdBy, string $createdAt): void
    {
        $this->db->execute(
            'INSERT INTO moderation_media_block (domain, note, created_by, created_at)'
            . ' VALUES (:domain, :note, :created_by, :created_at)',
            ['domain' => $domain, 'note' => $note, 'created_by' => $createdBy, 'created_at' => $createdAt],
        );
        $this->domains = null;
    }

    public function remove(string $domain): bool
    {
        $removed = $this->db->execute(
            'DELETE FROM moderation_media_block WHERE domain = :domain',
            ['domain' => $domain],
        ) > 0;
        if ($removed) {
            $this->domains = null;
        }

        return $removed;
    }

    /**
     * Normalizes a host or URL the way the fetch guard compares it.
     */
    public static function normalize(string $value): ?string
    {
        return StoredModerationPolicy::normalizeDomain($value);
    }

    /**
     * @return array<string, true>
     */
    private function set(): array
    {
        if ($this->domains === null || $this->loadedAt === null || time() - $this->loadedAt >= self::CACHE_TTL_SECONDS) {
            $this->domains = [];
            foreach ($this->db->fetchAll('SELECT domain FROM moderation_media_block') as $row) {
                $domain = $row['domain'] ?? null;
                if (is_string($domain) && $domain !== '') {
                    $this->domains[$domain] = true;
                }
            }
            $this->loadedAt = time();
        }

        return $this->domains;
    }
}
