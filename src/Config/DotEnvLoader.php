<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

/**
 * Process-environment lifecycle for configuration loading: the registry
 * of dotenv-loaded keys, the minimal `.env` reader and the ordered
 * environment preparation (drop previously loaded values, snapshot the
 * real environment, load root `.env`, then the setup-owned env file).
 * @internal collaborator of HostConfig; not a public API.
 */
final class DotEnvLoader
{
    /**
     * Drops values this process published for an earlier request, snapshots
     * the real environment, loads the dotenv files in precedence order and
     * returns the setup keys the real environment already manages.
     *
     * @param array<string, mixed> $overrides
     * @return list<string>
     */
    public static function prepare(string $root, array $overrides): array
    {
        // Drop values this process published for an earlier request. They
        // came from a file, not from the operator's real environment, and the
        // file may have changed (web setup, deployment, an edited .env).
        foreach (self::loadedEnvironment() as $key => $value) {
            if (getenv($key) === $value) {
                putenv($key);
            }
        }
        self::loadedEnvironment(clear: true);

        // Snapshot the remaining real process environment. It keeps the
        // highest precedence and must not be overwritten by any dotenv file.
        $realEnv = getenv();
        $realEnv = is_array($realEnv) ? $realEnv : [];
        $externallyManagedSetupKeys = [];
        foreach ([
            'ALOHASOCIAL_INSTANCE_URL',
            'ALOHASOCIAL_INSTANCE_NAME',
            'ALOHASOCIAL_INSTANCE_DESCRIPTION',
            'ALOHASOCIAL_CONTACT_EMAIL',
            'ALOHASOCIAL_SECURE_COOKIES',
            'ALOHASOCIAL_MAIL_TRANSPORT',
            'ALOHASOCIAL_MAIL_FROM',
            'ALOHASOCIAL_SMTP_HOST',
            'ALOHASOCIAL_SMTP_PORT',
            'ALOHASOCIAL_SMTP_USER',
            'ALOHASOCIAL_SMTP_PASSWORD',
            'ALOHASOCIAL_SMTP_ENCRYPTION',
            'ALOHASOCIAL_SMTP_ALLOW_PLAINTEXT_AUTH',
        ] as $key) {
            if (isset($realEnv[$key]) && trim((string) $realEnv[$key]) !== '') {
                $externallyManagedSetupKeys[] = $key;
            }
        }

        $rootEnv = $root . '/.env';
        self::loadDotEnv($rootEnv, $realEnv, false);

        // Setup writes to the configured env file. In Docker that file lives in
        // the persistent `var` volume, so it survives container recreation; it
        // deliberately overrides the checkout's `.env` defaults.
        $configuredEnv = $overrides['env_file'] ?? getenv('ALOHASOCIAL_ENV_FILE');
        $envFile = is_string($configuredEnv) && trim($configuredEnv) !== ''
            ? HostConfigValues::resolvePath(trim($configuredEnv), $root)
            : $rootEnv;
        if ($envFile !== $rootEnv) {
            // Compose forwards the host `.env` as real process variables. The
            // setup-owned file must still win there, otherwise a localhost
            // default from the host file would silently override the domain a
            // visitor configured in the browser.
            self::loadDotEnv($envFile, [], true);
        }
        return $externallyManagedSetupKeys;
    }

    /**
     * A minimal `.env` reader: KEY=VALUE lines, comments ignored, real
     * environment variables win. `$override` lets the setup-owned env file
     * take precedence over the checkout's `.env`, while `$protected` keeps
     * genuine process variables above both. No dependency, no magic.
     *
     * @param array<string, string> $protected
     */
    private static function loadDotEnv(string $file, array $protected, bool $override): void
    {
        if (!is_file($file)) {
            return;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if ($key === '' || array_key_exists($key, $protected)) {
                continue;
            }

            if (!$override && getenv($key) !== false) {
                continue;
            }

            $value = trim($value);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[strlen($value) - 1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            putenv($key . '=' . $value);
            self::loadedEnvironment($key, $value);
        }
    }

    /**
     * Keys this process loaded from a dotenv file. A static local keeps the
     * state without making the immutable config object hold mutable state.
     *
     * @return array<string, string>
     */
    private static function loadedEnvironment(?string $track = null, ?string $value = null, bool $clear = false): array
    {
        static $loaded = [];

        if ($clear) {
            $loaded = [];
        }

        if ($track !== null && $value !== null) {
            $loaded[$track] = $value;
        }

        return $loaded;
    }

    /**
     * Marks values written by the caller as file-backed, so the next load
     * clears and re-reads them instead of treating them as real environment.
     *
     * @param array<string, string> $values
     */
    public static function markLoadedEnvironment(array $values): void
    {
        foreach ($values as $key => $value) {
            self::loadedEnvironment($key, $value);
        }
    }
}
