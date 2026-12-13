<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Auth;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use Throwable;

/**
 * A fixed-window failed-login throttle, keyed by handle and client address.
 *
 * Five failures per fifteen minutes are tolerated. The counter is stored in
 * the database, so a restart does not reset an attack and two PHP-FPM workers
 * share one budget.
 */
final class LoginThrottle
{
    public const MAX_ATTEMPTS = 5;

    public const WINDOW_SECONDS = 900;

    /**
     * Aggregate failures tolerated from one source address across all
     * identifiers. Without it, rotating the identifier spelling (handle vs.
     * email) or source addresses multiplies the per-identifier budget
     * without bound for credential stuffing.
     */
    public const MAX_ATTEMPTS_PER_IP = 30;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    public function isLimited(string $handle, ?string $ip): bool
    {
        if ($this->bucketLimited($this->bucket($handle, $ip), self::MAX_ATTEMPTS)) {
            return true;
        }

        return $ip !== null && $ip !== ''
            && $this->bucketLimited($this->ipBucket($ip), self::MAX_ATTEMPTS_PER_IP);
    }

    public function recordFailure(string $handle, ?string $ip): void
    {
        $this->increment($this->bucket($handle, $ip));
        if ($ip !== null && $ip !== '') {
            $this->increment($this->ipBucket($ip));
        }
    }

    /**
     * Single-statement upsert: concurrent first failures can no longer race
     * a DELETE+INSERT pair into unique violations (previously surfaced as
     * HTTP 500 and a counter stuck at 1). An expired window restarts at 1
     * inside the same statement.
     */
    private function increment(string $bucket): void
    {
        $nowInstant = $this->clock->now();
        $now = Time::format($nowInstant);
        $expiredBefore = Time::format($nowInstant->modify('-' . self::WINDOW_SECONDS . ' seconds'));

        $this->db->execute(
            'INSERT INTO login_attempt (bucket, attempts, window_started_at)'
            . ' VALUES (:bucket, 1, :now)'
            . ' ON CONFLICT (bucket) DO UPDATE SET'
            . ' attempts = CASE WHEN login_attempt.window_started_at <= :expired_before THEN 1 ELSE login_attempt.attempts + 1 END,'
            . ' window_started_at = CASE WHEN login_attempt.window_started_at <= :expired_before THEN :now ELSE login_attempt.window_started_at END',
            ['bucket' => $bucket, 'now' => $now, 'expired_before' => $expiredBefore],
        );
    }

    private function bucketLimited(string $bucket, int $maxAttempts): bool
    {
        $row = $this->row($bucket);
        if ($row === null) {
            return false;
        }

        if ($this->windowExpired((string) $row['window_started_at'])) {
            return false;
        }

        return (int) $row['attempts'] >= $maxAttempts;
    }

    public function clear(string $handle, ?string $ip): void
    {
        $this->db->execute(
            'DELETE FROM login_attempt WHERE bucket = :bucket',
            ['bucket' => $this->bucket($handle, $ip)],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $bucket): ?array
    {
        try {
            return $this->db->fetchOne(
                'SELECT attempts, window_started_at FROM login_attempt WHERE bucket = :bucket',
                ['bucket' => $bucket],
            );
        } catch (Throwable) {
            return null;
        }
    }

    private function windowExpired(string $startedAt): bool
    {
        $start = strtotime($startedAt);
        if ($start === false) {
            return true;
        }

        return $start + self::WINDOW_SECONDS <= $this->clock->now()->getTimestamp();
    }

    private function bucket(string $handle, ?string $ip): string
    {
        return hash('sha256', strtolower(trim($handle)) . '|' . ($ip ?? 'unknown'));
    }

    private function ipBucket(string $ip): string
    {
        return hash('sha256', 'ip|' . $ip);
    }
}
