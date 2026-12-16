<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Accounts;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use RuntimeException;

use function array_unique;
use function array_values;
use function implode;

/**
 * The account table.
 *
 * The core has no user table (ADR 0006); this repository is the identity
 * authority of the standalone host and the source of the id the core is
 * trusted with.
 */
final class AccountRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    public function find(string $id): ?Account
    {
        $row = $this->db->fetchOne('SELECT * FROM account WHERE id = :id', ['id' => $id]);

        return $row === null ? null : self::fromRow($row);
    }

    /**
     * @param list<string> $ids
     * @return array<string, Account> keyed by account id; unknown ids are omitted
     */
    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        $placeholders = [];
        $parameters = [];
        foreach ($ids as $index => $id) {
            $name = 'id_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        $rows = $this->db->fetchAll(
            'SELECT * FROM account WHERE id IN (' . implode(', ', $placeholders) . ')',
            $parameters,
        );

        $accounts = [];
        foreach ($rows as $row) {
            $account = self::fromRow($row);
            $accounts[$account->id] = $account;
        }

        return $accounts;
    }

    public function findByHandle(string $handle): ?Account
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM account WHERE handle = :handle',
            ['handle' => strtolower(trim($handle))],
        );

        return $row === null ? null : self::fromRow($row);
    }

    public function findByEmail(string $email): ?Account
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM account WHERE email = :email',
            ['email' => strtolower(trim($email))],
        );

        return $row === null ? null : self::fromRow($row);
    }

    public function exists(string $handle, string $email): bool
    {
        return $this->findByHandle($handle) !== null || $this->findByEmail($email) !== null;
    }

    public function create(
        string $handle,
        string $email,
        string $passwordHash,
        string $role = Account::ROLE_USER,
        ?string $displayName = null,
        ?string $disabledReason = null,
    ): Account {
        $handle = strtolower(trim($handle));
        $email = strtolower(trim($email));

        $this->db->execute(
            'INSERT INTO account (id, handle, email, password_hash, role, display_name, created_at, disabled_at, disabled_reason, credential_version)'
            . ' VALUES (:id, :handle, :email, :password_hash, :role, :display_name, :created_at, :disabled_at, :disabled_reason, 1)',
            [
                'id' => $handle,
                'handle' => $handle,
                'email' => $email,
                'password_hash' => $passwordHash,
                'role' => $role,
                'display_name' => $displayName,
                'created_at' => Time::format($this->clock->now()),
                'disabled_at' => $disabledReason === null ? null : Time::format($this->clock->now()),
                'disabled_reason' => $disabledReason,
            ],
        );

        $account = $this->find($handle);
        if ($account === null) {
            throw new RuntimeException('The account was written but cannot be read back.');
        }

        return $account;
    }

    /**
     * Replaces the credential and advances its generation.
     *
     * The increment is part of the same statement, so a concurrent reset
     * cannot observe the new hash with a stale generation.
     */
    public function updatePasswordHash(string $id, string $passwordHash): void
    {
        $this->db->execute(
            'UPDATE account SET password_hash = :hash, credential_version = credential_version + 1 WHERE id = :id',
            ['hash' => $passwordHash, 'id' => $id],
        );
    }

    /**
     * Upgrades the stored hash without changing the password.
     *
     * A login-time algorithm upgrade must not invalidate an outstanding
     * password-reset link, so it deliberately leaves the generation alone.
     */
    public function rehashPasswordHash(string $id, string $passwordHash): void
    {
        $this->db->execute(
            'UPDATE account SET password_hash = :hash WHERE id = :id',
            ['hash' => $passwordHash, 'id' => $id],
        );
    }

    public function updateDisplayName(string $id, ?string $displayName): void
    {
        $name = $displayName === null ? null : trim($displayName);
        $this->db->execute(
            'UPDATE account SET display_name = :display_name WHERE id = :id',
            [
                'display_name' => $name === '' ? null : $name,
                'id' => $id,
            ],
        );
    }

    public function disable(string $id, string $reason = 'admin'): void
    {
        $this->db->execute(
            'UPDATE account SET disabled_at = :now, disabled_reason = :reason WHERE id = :id',
            ['now' => Time::format($this->clock->now()), 'reason' => $reason, 'id' => $id],
        );
    }

    public function enable(string $id): void
    {
        $this->db->execute(
            'UPDATE account SET disabled_at = NULL, disabled_reason = NULL WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * Moves a still-pending registration to the next lifecycle stage, e.g.
     * from `verification` to `approval` once the mailbox is proven.
     */
    public function setDisabledReason(string $id, string $reason): void
    {
        $this->db->execute(
            'UPDATE account SET disabled_reason = :reason WHERE id = :id AND disabled_at IS NOT NULL',
            ['reason' => $reason, 'id' => $id],
        );
    }

    public function updateRole(string $id, string $role): void
    {
        $this->db->execute(
            'UPDATE account SET role = :role WHERE id = :id',
            ['role' => $role, 'id' => $id],
        );
    }

    /**
     * Demotes an administrator in a single conditional UPDATE. The guard is
     * part of the statement itself, so two concurrent demotions/disables of
     * the last two admins cannot both pass a separate count check and leave
     * the instance with zero active administrators. Returns false when the
     * target is the last active admin (or does not exist).
     */
    public function demoteUnlessLastAdmin(string $id, string $role): bool
    {
        return $this->db->execute(
            "UPDATE account SET role = :role WHERE id = :id AND role = 'admin'"
            . " AND (SELECT COUNT(*) FROM account WHERE role = 'admin' AND disabled_at IS NULL) > 1",
            ['role' => $role, 'id' => $id],
        ) === 1;
    }

    /**
     * Disables an administrator under the same atomic last-admin guard as
     * {@see demoteUnlessLastAdmin()}. For non-admin targets the caller uses
     * {@see disable()} directly.
     */
    public function disableUnlessLastAdmin(string $id): bool
    {
        return $this->db->execute(
            "UPDATE account SET disabled_at = :now, disabled_reason = 'admin' WHERE id = :id AND role = 'admin'"
            . " AND (SELECT COUNT(*) FROM account WHERE role = 'admin' AND disabled_at IS NULL) > 1",
            ['now' => Time::format($this->clock->now()), 'id' => $id],
        ) === 1;
    }

    public function activeAdminCount(): int
    {
        $value = $this->db->fetchValue(
            "SELECT COUNT(*) FROM account WHERE role = 'admin' AND disabled_at IS NULL",
        );

        return $value === null ? 0 : (int) $value;
    }

    public function count(): int
    {
        $value = $this->db->fetchValue('SELECT COUNT(*) FROM account WHERE disabled_at IS NULL');

        return $value === null ? 0 : (int) $value;
    }

    /**
     * Public display names for the shared UI directory.
     *
     * Email addresses and other account fields never leave the host.
     *
     * @return array<string, string>
     */
    public function displayNames(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, display_name FROM account WHERE disabled_at IS NULL AND display_name IS NOT NULL'
            . ' ORDER BY handle ASC LIMIT 500',
        );

        $names = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['display_name'] ?? ''));
            if ($name !== '') {
                $names[(string) $row['id']] = $name;
            }
        }

        return $names;
    }

    /**
     * Display names for an explicit set of account ids.
     *
     * The bounded counterpart of {@see displayNames()} for clients that know
     * exactly which profiles they render; the caller caps the id count.
     *
     * @param list<string> $ids
     *
     * @return array<string, string>
     */
    public function displayNamesFor(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return [];
        }

        // Chunked placeholder lists: an over-eager caller passing a whole
        // follow graph must not exceed driver parameter limits.
        $rows = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $rows = array_merge($rows, $this->db->fetchAll(
                'SELECT id, display_name FROM account WHERE disabled_at IS NULL AND display_name IS NOT NULL'
                . ' AND id IN (' . $placeholders . ')',
                $chunk,
            ));
        }

        $names = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['display_name'] ?? ''));
            if ($name !== '') {
                $names[(string) $row['id']] = $name;
            }
        }

        return $names;
    }

    /**
     * @param list<string>|null $allowedIds
     *
     * @return list<string>
     */
    public function search(string $query, int $limit, int $offset, ?array $allowedIds = null): array
    {
        $limit = max(1, min(80, $limit));
        $offset = max(0, $offset);

        $sql = 'SELECT id FROM account WHERE disabled_at IS NULL';
        $parameters = [];

        $query = trim($query);
        if ($query !== '') {
            // Never match the private registration email here. Admin account
            // search has its own authorized query in AdminService::users().
            // Wildcards in the user input are escaped (a query of "%" must
            // not return every account) and both sides are lowered in SQL:
            // SQLite LIKE folds ASCII case but PostgreSQL LIKE does not, so
            // the bare form searched differently per dialect.
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);
            $sql .= " AND (LOWER(handle) LIKE :query ESCAPE '\\' OR LOWER(display_name) LIKE :query ESCAPE '\\')";
            $parameters['query'] = '%' . mb_strtolower($escaped) . '%';
        }

        if ($allowedIds !== null) {
            if ($allowedIds === []) {
                return [];
            }

            $placeholders = [];
            foreach (array_values($allowedIds) as $index => $id) {
                $key = 'allowed' . $index;
                $placeholders[] = ':' . $key;
                $parameters[$key] = $id;
            }

            $sql .= ' AND id IN (' . implode(', ', $placeholders) . ')';
        }

        $sql .= ' ORDER BY handle ASC LIMIT ' . $limit . ' OFFSET ' . $offset;

        $rows = $this->db->fetchAll($sql, $parameters);

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    /**
     * One deterministic page of discoverable (not opted-out) account ids.
     *
     * No preference row means discoverable — the host-wide default the
     * recommendation eligibility already applies — and disabled accounts
     * (including pending registrations) never appear. Handle order keeps
     * paging stable and matches {@see search()}.
     *
     * @return list<string>
     */
    public function discoverablePage(int $limit, int $offset): array
    {
        $limit = max(1, min(80, $limit));
        $offset = max(0, $offset);

        $rows = $this->db->fetchAll(
            'SELECT a.id FROM account a'
            . ' LEFT JOIN account_preference p ON p.account_id = a.id'
            . ' WHERE a.disabled_at IS NULL AND COALESCE(p.discoverable, 1) = 1'
            . " ORDER BY a.handle ASC, a.id ASC LIMIT {$limit} OFFSET {$offset}",
        );

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    public function discoverableCount(): int
    {
        return (int) ($this->db->fetchValue(
            'SELECT COUNT(*) FROM account a'
            . ' LEFT JOIN account_preference p ON p.account_id = a.id'
            . ' WHERE a.disabled_at IS NULL AND COALESCE(p.discoverable, 1) = 1',
        ) ?? 0);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function fromRow(array $row): Account
    {
        return new Account(
            id: (string) $row['id'],
            handle: (string) $row['handle'],
            email: (string) $row['email'],
            passwordHash: (string) $row['password_hash'],
            role: (string) $row['role'],
            displayName: $row['display_name'] === null ? null : (string) $row['display_name'],
            createdAt: (string) $row['created_at'],
            disabledAt: $row['disabled_at'] === null ? null : (string) $row['disabled_at'],
            credentialVersion: (int) ($row['credential_version'] ?? 1),
            emailVerifiedAt: ($row['email_verified_at'] ?? null) === null ? null : (string) $row['email_verified_at'],
            disabledReason: ($row['disabled_reason'] ?? null) === null ? null : (string) $row['disabled_reason'],
        );
    }
}
