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
use function strlen;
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
        $encoded = json_encode(['created_at' => date('c'), 'detail' => $detail]);
        // Fail loud: apply() engages the hold before its first mutation,
        // so a silently unwritten hold would let the worker run on the
        // restored state unconfirmed. The byte count is compared, not just
        // false: a short write (full disk) would otherwise leave a
        // truncated hold whose detail no resumed apply can recognize.
        $payload = $encoded === false ? false : $encoded . "\n";
        if ($payload === false || @file_put_contents($path, $payload, LOCK_EX) !== strlen($payload)) {
            throw new \RuntimeException('Cannot engage the restore hold: ' . $path);
        }
    }

    /**
     * Removes the hold. False only when no hold was engaged; a hold file
     * that exists but cannot be removed fails loud instead, so the CLI
     * never reports "no hold active" while the worker stays paused.
     */
    public static function release(HostConfig $config): bool
    {
        $path = self::path($config);
        if (!is_file($path)) {
            return false;
        }

        if (@unlink($path) === false) {
            throw new \RuntimeException('Cannot release the restore hold: ' . $path);
        }

        return true;
    }
}
