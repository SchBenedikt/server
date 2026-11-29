<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests\Support;

use AlohaSocial\Core\Platform\Db\Connection;
use PDOException;
use ReflectionProperty;

/**
 * Throws the SQLSTATE a real PostgreSQL driver reports for a unique
 * violation (`23505`) when a statement matches the needle, so conflict
 * mapping can be tested without a PostgreSQL server. SQLite reports the
 * same failure as `23000`; only the pgsql code path was previously
 * unreachable in tests.
 */
final class UniqueViolationConnection implements Connection
{
    public function __construct(
        private readonly Connection $inner,
        private readonly string $needle,
    ) {
    }

    public function transaction(callable $work): mixed
    {
        return $this->inner->transaction($work);
    }

    public function execute(string $sql, array $parameters = []): int
    {
        if (str_contains($sql, $this->needle)) {
            $exception = new PDOException('duplicate key value violates unique constraint');
            $code = new ReflectionProperty(PDOException::class, 'code');
            $code->setValue($exception, '23505');

            throw $exception;
        }

        return $this->inner->execute($sql, $parameters);
    }

    public function fetchAll(string $sql, array $parameters = []): array
    {
        return $this->inner->fetchAll($sql, $parameters);
    }

    public function fetchOne(string $sql, array $parameters = []): ?array
    {
        return $this->inner->fetchOne($sql, $parameters);
    }

    public function fetchValue(string $sql, array $parameters = []): mixed
    {
        return $this->inner->fetchValue($sql, $parameters);
    }

    public function driver(): string
    {
        return $this->inner->driver();
    }
}
