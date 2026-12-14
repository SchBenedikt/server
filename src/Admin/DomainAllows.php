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
 * The instance's federation domain allow list.
 *
 * While the list holds at least one entry, the moderation policy refuses
 * every remote domain that is not on it; an empty list means "no allow-list
 * restriction". Entries are exact normalized hosts — `example.com` does not
 * cover `sub.example.com` — matching how domain blocks are scoped.
 *
 * The set is cached for a short TTL: the web process is per-request, but
 * the delivery worker and stream daemon are long-lived processes that reuse
 * this instance, so an unbounded cache would keep enforcing a superseded
 * allow list there until restart. Sixty seconds bounds the staleness an
 * admin change can have in any process.
 */
final class DomainAllows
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
            'SELECT domain, note, created_by, created_at FROM moderation_domain_allow ORDER BY domain',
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

    /**
     * The allow-list restriction is active only while at least one domain is
     * listed; removing the last entry reopens federation.
     */
    public function restricted(): bool
    {
        return $this->set() !== [];
    }

    public function add(string $domain, ?string $note, string $createdBy, string $createdAt): void
    {
        $this->db->execute(
            'INSERT INTO moderation_domain_allow (domain, note, created_by, created_at)'
            . ' VALUES (:domain, :note, :created_by, :created_at)',
            ['domain' => $domain, 'note' => $note, 'created_by' => $createdBy, 'created_at' => $createdAt],
        );
        $this->domains = null;
    }

    public function remove(string $domain): bool
    {
        $removed = $this->db->execute(
            'DELETE FROM moderation_domain_allow WHERE domain = :domain',
            ['domain' => $domain],
        ) > 0;
        if ($removed) {
            $this->domains = null;
        }

        return $removed;
    }

    /**
     * Normalizes a host or URL the way the moderation policy compares it.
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
            foreach ($this->db->fetchAll('SELECT domain FROM moderation_domain_allow') as $row) {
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
