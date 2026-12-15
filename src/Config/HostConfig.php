<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Server\Support\CoreVersion;
use RuntimeException;

/**
 * The host half of the configuration.
 *
 * The core reads `social/*` keys through its Config port; everything a
 * library cannot know (database, cookie policy, secrets, storage, debug)
 * stays here. The standalone server owns these values, the core never sees
 * them.
 *
 * Precedence is defaults < config/server.php < environment (and `.env`).
 * Loading itself lives in HostConfigLoader and its typed section
 * collaborators; this class remains the immutable value object plus the
 * public entry points hosts and tests call.
 */
final readonly class HostConfig
{
    public function __construct(
        public string $instanceUrl,
        public string $instanceName,
        public string $instanceDescription,
        public string $contactEmail,
        public string $databaseDsn,
        public ?string $databaseUser,
        public ?string $databasePassword,
        public string $varDirectory,
        public string $blobDirectory,
        public string $storageDriver,
        public ?string $s3Endpoint,
        public string $s3Region,
        public ?string $s3Bucket,
        public string $s3Prefix,
        public ?string $s3AccessKey,
        public ?string $s3SecretKey,
        public bool $s3PathStyle,
        public ?string $s3ServerSideEncryption,
        public ?string $s3KmsKeyId,
        public int $s3TimeoutSeconds,
        public int $s3MaxObjectBytes,
        public string $secretKeyFile,
        public ?string $secretKey,
        public ?string $metricsToken,
        public bool $debug,
        public bool $secureCookies,
        public string $sessionCookieName,
        public int $sessionLifetimeSeconds,
        public bool $remoteMedia,
        public bool $storiesEnabled,
        public bool $publishDomainBlocks,
        public bool $registrations,
        public bool $registrationApproval,
        public bool $registrationEmailVerification,
        public string $coreChannel,
        public string $coreVersion,
        public bool $mastodonApi,
        public string $mastodonPrefix,
        public bool $atprotoPublish,
        public bool $atprotoPds,
        public string $atprotoPdsUrl,
        public string $atprotoPdsHandleDomain,
        public string $atprotoPlcUrl,
        public string $discoveryInstance,
        public string $mailTransport,
        public string $mailFrom,
        public string $mailLogDirectory,
        public ?string $smtpHost,
        public int $smtpPort,
        public ?string $smtpUser,
        public ?string $smtpPassword,
        public string $smtpEncryption,
        public string $envFile,
        public string $atprotoJetstreamUrl = '',
        /** @var list<string> Trusted proxy IPs or CIDRs for X-Forwarded-For. */
        public array $trustedProxies = [],
        public int $runtimeErrorRetentionDays = 90,
        /** @var list<string> Report reason slugs users may pick. */
        public array $reportCategories = [],
        /**
         * Setup-owned keys that were already present in the real process
         * environment before dotenv loading. The setup file still wins, but
         * the setup form reports the conflict instead of hiding it.
         *
         * @var list<string>
         */
        public array $externallyManagedSetupKeys = [],
        public bool $smtpAllowPlaintextAuth = false,
        /**
         * Operator decode ceilings for image uploads (0 = core default).
         * A 40 MP decode costs ~160 MB of bitmap; small hosts lower these.
         */
        public int $mediaMaxDimension = 0,
        public int $mediaMaxPixels = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $overrides test-only overrides; highest precedence
     */
    public static function load(string $root, array $overrides = []): self
    {
        return HostConfigLoader::load($root, $overrides);
    }

    /**
     * The session cookie name as actually emitted and read.
     *
     * With secure cookies on, the name carries the `__Host-` prefix:
     * browsers then only accept the cookie over HTTPS, only for this
     * host (no Domain attribute is ever sent), and only on Path=/ —
     * which is exactly what cookie()/expiredCookie() emit. Readers
     * fall back to the unprefixed name so sessions issued before the
     * prefix keep working until they expire instead of logging every
     * user out at deploy time. On plaintext development setups the
     * prefix is not applied (browsers would reject the cookie).
     */
    public function effectiveSessionCookieName(): string
    {
        if (!$this->secureCookies || str_starts_with($this->sessionCookieName, '__Host-')) {
            return $this->sessionCookieName;
        }

        return '__Host-' . $this->sessionCookieName;
    }

    /**
     * The configuration the core reads. Everything else belongs to the host.
     */
    public function coreConfig(): Config
    {
        $social = [
            'instance.url' => $this->instanceUrl,
            'instance.name' => $this->instanceName,
            'instance.version' => CoreVersion::current(),
            'federation.enabled' => 'true',
            'instance.registrations' => $this->registrations ? 'true' : 'false',
            'instance.approval_required' => $this->registrationApproval ? 'true' : 'false',
            'media.remote_fetch' => $this->remoteMedia ? 'true' : 'false',
            // Present only when the operator set a ceiling: the core clamps
            // to its domain maxima and treats absence as the default.
            ...($this->mediaMaxDimension > 0 ? ['media.max_dimension' => (string) $this->mediaMaxDimension] : []),
            ...($this->mediaMaxPixels > 0 ? ['media.max_pixels' => (string) $this->mediaMaxPixels] : []),
            'stories.enabled' => $this->storiesEnabled ? 'true' : 'false',
            'mastodon.api' => $this->mastodonApi ? 'true' : 'false',
            'mastodon.prefix' => $this->mastodonPrefix,
            'atproto.publish' => $this->atprotoPublish ? 'true' : 'false',
            'atproto.pds.enabled' => $this->atprotoPds ? 'true' : 'false',
            'atproto.pds.public_url' => $this->atprotoPdsUrl,
            'atproto.pds.handle_domain' => $this->atprotoPdsHandleDomain,
            // The core recommendation routes are served by the host-wired
            // service assembled in ApplicationFactory; the flag gates them
            // (and the capability manifest) exactly as core intends.
            'recommendations.enabled' => 'true',
        ];

        if ($this->atprotoPds && $this->atprotoPdsHandleDomain === '') {
            throw new RuntimeException('atproto_pds_handle_domain is required when the native PDS is enabled.');
        }

        if ($this->atprotoPds
            && parse_url($this->atprotoPdsUrl, PHP_URL_SCHEME) !== 'https'
            && !HostConfigValues::isLoopbackUrl($this->atprotoPdsUrl)
        ) {
            throw new RuntimeException('atproto_pds_url must be an https origin when the native PDS is enabled.');
        }

        if ($this->atprotoPds && parse_url($this->atprotoPlcUrl, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('atproto_plc_url must be https when the native PDS is enabled.');
        }

        if ($this->instanceDescription !== '') {
            $social['instance.description'] = $this->instanceDescription;
        }

        if ($this->contactEmail !== '') {
            $social['instance.contact_email'] = $this->contactEmail;
        }

        return new ArrayConfig(['social' => $social]);
    }

    public function host(): string
    {
        $host = parse_url($this->instanceUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'localhost';
    }

    public static function normalizeCoreChannel(string $value): string
    {
        return HostConfigValues::normalizeCoreChannel($value);
    }

    public static function normalizeHandleDomain(string $value): string
    {
        return HostConfigValues::normalizeHandleDomain($value);
    }

    public static function normalizeDiscoveryHost(string $value): string
    {
        return HostConfigValues::normalizeDiscoveryHost($value);
    }

    /**
     * Marks values written by the caller as file-backed, so the next load
     * clears and re-reads them instead of treating them as real environment.
     *
     * @param array<string, string> $values
     */
    public static function markLoadedEnvironment(array $values): void
    {
        DotEnvLoader::markLoadedEnvironment($values);
    }
}
