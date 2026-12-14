<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

use RuntimeException;

/**
 * Instance URL, debug/loopback policy, secure-cookie defaults, session
 * lifetime and secret presence. Verbatim from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final class InstanceSecurityLoader
{
    public function __construct(
        private readonly ConfigSource $source,
    ) {
    }

    public function load(string $root): InstanceSecurityConfig
    {
        $instanceUrl = rtrim(trim((string) $this->source->pick('instance_url', 'ALOHASOCIAL_INSTANCE_URL', 'http://localhost:3000')), '/');
        if (preg_match('#^https?://[^/]+#', $instanceUrl) !== 1) {
            throw new RuntimeException('The instance URL must be an absolute http(s) URL, got: ' . $instanceUrl);
        }

        $debug = $this->source->bool($this->source->pick('debug', 'ALOHASOCIAL_DEBUG', false));
        $localInstance = HostConfigValues::isLoopbackUrl($instanceUrl);
        if (!$debug && !$localInstance && !str_starts_with(strtolower($instanceUrl), 'https://')) {
            throw new RuntimeException('A public instance URL must use HTTPS.');
        }

        // Relative paths resolve against the project root, not the process
        // working directory: PHP-FPM starts in public/, the CLI in the root.
        $varDirectory = HostConfigValues::resolvePath((string) $this->source->pick('var_directory', 'ALOHASOCIAL_VAR_DIRECTORY', $root . '/var'), $root);
        $secureDefault = str_starts_with(strtolower($instanceUrl), 'https://');
        $secure = $secureDefault;
        $secureValue = $this->source->pick('secure_cookies', 'ALOHASOCIAL_SECURE_COOKIES', null);
        if ($secureValue !== null) {
            $secure = $this->source->bool($secureValue);
        }
        if (!$debug && !$localInstance && !$secure) {
            throw new RuntimeException('Secure session cookies are required for public instances.');
        }

        $lifetime = (int) $this->source->pick('session_lifetime', 'ALOHASOCIAL_SESSION_LIFETIME', 604800);
        if ($lifetime < 60) {
            throw new RuntimeException('The session lifetime must be at least 60 seconds.');
        }

        $secret = $this->source->pick('secret_key', 'ALOHASOCIAL_SECRET_KEY', null);
        return new InstanceSecurityConfig(
            instanceUrl: $instanceUrl,
            debug: $debug,
            varDirectory: $varDirectory,
            secure: $secure,
            lifetime: $lifetime,
            secretKey: HostConfigValues::nullable($secret),
        );
    }
}
