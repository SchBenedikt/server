<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

use AlohaSocial\Server\Http\TrustedProxyClientAddress;
use RuntimeException;

/**
 * AT Protocol Jetstream URL, trusted proxy ranges and report category
 * slugs. Verbatim from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final class NetworkConfigLoader
{
    public function __construct(
        private readonly ConfigSource $source,
    ) {
    }

    public function load(): NetworkConfig
    {
        // Inbound AT Protocol ingestion is opt-in: without a relay URL the
        // host neither opens a WebSocket nor runs the reconciler.
        $atprotoJetstream = trim((string) $this->source->pick('atproto_jetstream', 'ALOHASOCIAL_ATPROTO_JETSTREAM', ''));
        if ($atprotoJetstream !== '' && preg_match('#^wss?://[^/]+#i', $atprotoJetstream) !== 1) {
            throw new RuntimeException('The AT Protocol Jetstream URL must be a ws(s) URL, got: ' . $atprotoJetstream);
        }

        $trustedProxiesValue = $this->source->pick('trusted_proxies', 'ALOHASOCIAL_TRUSTED_PROXIES', '');
        $trustedProxies = is_array($trustedProxiesValue)
            ? array_values(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), $trustedProxiesValue)))
            : array_values(array_filter(array_map('trim', explode(',', (string) $trustedProxiesValue))));
        foreach ($trustedProxies as $proxy) {
            if (!TrustedProxyClientAddress::isValidRange($proxy)) {
                throw new RuntimeException('ALOHASOCIAL_TRUSTED_PROXIES contains an invalid IP or CIDR: ' . $proxy);
            }
        }

        $reportCategoriesValue = $this->source->pick('report_categories', 'ALOHASOCIAL_REPORT_CATEGORIES', '');
        $reportCategoriesRaw = is_array($reportCategoriesValue)
            ? $reportCategoriesValue
            : explode(',', (string) $reportCategoriesValue);
        $reportCategories = [];
        foreach ($reportCategoriesRaw as $categoryValue) {
            $slug = strtolower(trim((string) $categoryValue));
            if ($slug === '') {
                continue;
            }
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $slug) !== 1) {
                throw new RuntimeException(
                    'ALOHASOCIAL_REPORT_CATEGORIES must be a comma-separated list of slugs'
                    . ' (letters, digits, "-" and "_", at most 32 characters), got: ' . $slug,
                );
            }
            $reportCategories[] = $slug;
        }
        $reportCategories = array_values(array_unique($reportCategories));
        return new NetworkConfig(
            atprotoJetstreamUrl: $atprotoJetstream,
            trustedProxies: $trustedProxies,
            reportCategories: $reportCategories,
        );
    }
}
