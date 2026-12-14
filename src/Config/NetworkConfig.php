<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

/**
 * Validated network-adjacent settings (Jetstream, trusted proxies, report
 * categories) from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final readonly class NetworkConfig
{
    public function __construct(
        public string $atprotoJetstreamUrl,
        /** @var list<string> Trusted proxy IPs or CIDRs for X-Forwarded-For. */
        public array $trustedProxies,
        /** @var list<string> Report reason slugs users may pick. */
        public array $reportCategories,
    ) {
    }
}
