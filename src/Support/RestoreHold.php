<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Support;

use AlohaSocial\Server\Config\HostConfig;

use function date;
use function file_put_contents;
use function is_file;
use function json_encode;
use function rtrim;
use function unlink;

/**
 * Marker that pauses the worker after a restore until an operator confirms.
 *
 * While `var/restore.pending` exists the worker loop skips every tick without
 * writing its heartbeat, so dashboards show the worker as stale and no
 * outbound federation or mail delivery happens on top of freshly restored
 * state. Inbound web requests are unaffected; jobs simply queue.
 */
final class RestoreHold
{
    public static function path(HostConfig $config): string
    {
        return rtrim($config->varDirectory, '/') . '/restore.pending';
    }

    public static function active(HostConfig $config): bool
    {
        return is_file(self::path($config));
    }

    /**
     * The manifest this hold was engaged for, or null when no readable
     * hold exists. Lets a resumed apply recognize its own earlier attempt.
     */
    public static function detail(HostConfig $config): ?string
    {
        $path = self::path($config);
        if (!is_file($path)) {
            return null;
        }
        $payload = json_decode((string) @file_get_contents($path), true);

        return is_array($payload) && is_string($payload['detail'] ?? null) ? $payload['detail'] : null;
    }

    public static function engage(HostConfig $config, string $detail): void
    {
        $path = self::path($config);
        $payload = json_encode(['created_at' => date('c'), 'detail' => $detail]);
        // Fail loud: apply() engages the hold before its first mutation,
        // so a silently unwritten hold would let the worker run on the
        // restored state unconfirmed.
        if ($payload === false || @file_put_contents($path, $payload . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('Cannot engage the restore hold: ' . $path);
        }
    }

    public static function release(HostConfig $config): bool
    {
        $path = self::path($config);
        if (!is_file($path)) {
            return false;
        }

        return @unlink($path);
    }
}
