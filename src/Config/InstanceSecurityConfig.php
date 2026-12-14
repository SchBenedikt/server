<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

/**
 * Validated instance identity and security settings from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final readonly class InstanceSecurityConfig
{
    public function __construct(
        public string $instanceUrl,
        public bool $debug,
        public string $varDirectory,
        public bool $secure,
        public int $lifetime,
        public ?string $secretKey,
    ) {
    }
}
