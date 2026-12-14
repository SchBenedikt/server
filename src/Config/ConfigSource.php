<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

/**
 * Precedence-resolving reader over the layered configuration sources:
 * explicit overrides (tests) win, then the real process environment,
 * then `config/server.php`, then the caller's default. Extracted from
 * the `$pick`/`$bool` closures in the original `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final readonly class ConfigSource
{
    /**
     * @param array<string, mixed> $file
     * @param array<string, mixed> $overrides
     */
    public function __construct(
        private array $file,
        private array $overrides,
    ) {
    }

    public function pick(string $key, string $env, mixed $default): mixed
    {
        if (array_key_exists($key, $this->overrides)) {
            return $this->overrides[$key];
        }

        $value = getenv($env);
        if ($value !== false && $value !== '') {
            return $value;
        }

        if (array_key_exists($key, $this->file)) {
            return $this->file[$key];
        }

        return $default;
    }

    public function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
