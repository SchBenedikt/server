<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

/**
 * Pure value helpers for host configuration: URL/path checks and the
 * normalizers for core channel, handle domain and discovery host.
 * @internal collaborator of HostConfig; not a public API.
 */
final class HostConfigValues
{
    public static function normalizeCoreChannel(string $value): string
    {
        $value = strtolower(trim($value));

        return in_array($value, ['main', 'release'], true) ? $value : 'main';
    }

    public static function isLoopbackUrl(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    }

    public static function normalizeHandleDomain(string $value): string
    {
        $value = strtolower(trim($value));

        return preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $value) === 1 ? $value : '';
    }

    /**
     * The discovery host used for federated keyword and hashtag search.
     *
     * A plain host (`mastodon.social`), an `http(s)://` URL and an empty value
     * (disable remote discovery) are all accepted. The search is a public,
     * unauthenticated read; the operator can point it at a different
     * Mastodon-compatible instance or turn it off.
     */
    public static function normalizeDiscoveryHost(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '://')) {
            $host = parse_url($value, PHP_URL_HOST);
            $value = is_string($host) ? $host : '';
        }

        return preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $value) === 1 ? $value : '';
    }

    /**
     * Turns a relative path into a root-relative one. Absolute paths (POSIX or
     * Windows) are returned unchanged.
     */
    public static function resolvePath(string $path, string $root): string
    {
        $path = rtrim(trim($path), '/');
        if ($path === '') {
            return rtrim($root, '/');
        }

        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
            return $path;
        }

        return rtrim($root, '/') . '/' . $path;
    }

    /**
     * `sqlite:var/server.sqlite` must not depend on the process working
     * directory either.
     */
    public static function resolveSqliteDsn(string $dsn, string $root): string
    {
        if (!str_starts_with($dsn, 'sqlite:')) {
            return $dsn;
        }

        $path = substr($dsn, 7);
        if ($path === '' || $path === ':memory:' || str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
            return $dsn;
        }

        return 'sqlite:' . rtrim($root, '/') . '/' . $path;
    }

    public static function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
