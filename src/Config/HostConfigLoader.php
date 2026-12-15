<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

use RuntimeException;

/**
 * Orchestrates `HostConfig::load()`: config file, environment preparation,
 * section loaders (instance security, mail, network, storage) and the
 * remaining inline picks, in the original order and with the original
 * validation sequence.
 * @internal collaborator of HostConfig; not a public API.
 */
final class HostConfigLoader
{
    /**
     * @param array<string, mixed> $overrides test-only overrides; highest precedence
     */
    public static function load(string $root, array $overrides = []): HostConfig
    {
        $file = self::fileConfig($root);
        $externallyManagedSetupKeys = DotEnvLoader::prepare($root, $overrides);
        $source = new ConfigSource($file, $overrides);

        $instance = (new InstanceSecurityLoader($source))->load($root);
        $mail = (new MailConfigLoader($source))->load($instance->instanceUrl);
        $network = (new NetworkConfigLoader($source))->load();
        $storage = (new StorageConfigLoader($source))->load($instance->debug);

        return new HostConfig(
            instanceUrl: $instance->instanceUrl,
            instanceName: trim((string) $source->pick('instance_name', 'ALOHASOCIAL_INSTANCE_NAME', 'Aloha Social')),
            instanceDescription: trim((string) $source->pick('instance_description', 'ALOHASOCIAL_INSTANCE_DESCRIPTION', '')),
            contactEmail: trim((string) $source->pick('contact_email', 'ALOHASOCIAL_CONTACT_EMAIL', '')),
            databaseDsn: HostConfigValues::resolveSqliteDsn((string) $source->pick('database_dsn', 'ALOHASOCIAL_DB_DSN', 'sqlite:' . $instance->varDirectory . '/server.sqlite'), $root),
            databaseUser: HostConfigValues::nullable($source->pick('database_user', 'ALOHASOCIAL_DB_USER', null)),
            databasePassword: HostConfigValues::nullable($source->pick('database_password', 'ALOHASOCIAL_DB_PASSWORD', null)),
            varDirectory: $instance->varDirectory,
            blobDirectory: HostConfigValues::resolvePath((string) $source->pick('blob_directory', 'ALOHASOCIAL_BLOB_DIRECTORY', $instance->varDirectory . '/blobs'), $root),
            storageDriver: $storage->storageDriver,
            s3Endpoint: $storage->s3Endpoint,
            s3Region: $storage->s3Region,
            s3Bucket: $storage->s3Bucket,
            s3Prefix: $storage->s3Prefix,
            s3AccessKey: $storage->s3AccessKey,
            s3SecretKey: $storage->s3SecretKey,
            s3PathStyle: $source->bool($source->pick('s3_path_style', 'ALOHASOCIAL_S3_PATH_STYLE', false)),
            s3ServerSideEncryption: $storage->s3Encryption,
            s3KmsKeyId: $storage->s3KmsKeyId,
            s3TimeoutSeconds: $storage->s3Timeout,
            s3MaxObjectBytes: $storage->s3MaxObjectBytes,
            secretKeyFile: HostConfigValues::resolvePath((string) $source->pick('secret_key_file', 'ALOHASOCIAL_SECRET_KEY_FILE', $instance->varDirectory . '/secret.key'), $root),
            secretKey: $instance->secretKey,
            metricsToken: HostConfigValues::nullable($source->pick('metrics_token', 'ALOHASOCIAL_METRICS_TOKEN', null)),
            debug: $instance->debug,
            secureCookies: $instance->secure,
            sessionCookieName: (string) $source->pick('session_cookie_name', 'ALOHASOCIAL_SESSION_COOKIE_NAME', 'alohasocial_session'),
            sessionLifetimeSeconds: $instance->lifetime,
            remoteMedia: $source->bool($source->pick('remote_media', 'ALOHASOCIAL_REMOTE_MEDIA', true)),
            storiesEnabled: $source->bool($source->pick('stories_enabled', 'ALOHASOCIAL_STORIES', true)),
            publishDomainBlocks: $source->bool($source->pick('publish_domain_blocks', 'ALOHASOCIAL_PUBLISH_DOMAIN_BLOCKS', false)),
            registrations: $source->bool($source->pick('registrations', 'ALOHASOCIAL_REGISTRATIONS', false)),
            registrationApproval: $source->bool($source->pick('registration_approval', 'ALOHASOCIAL_REGISTRATION_APPROVAL', true)),
            registrationEmailVerification: $source->bool($source->pick('registration_email_verify', 'ALOHASOCIAL_REGISTRATION_EMAIL_VERIFY', false)),
            coreChannel: HostConfigValues::normalizeCoreChannel((string) $source->pick('core_channel', 'ALOHASOCIAL_CORE_CHANNEL', 'main')),
            coreVersion: trim((string) $source->pick('core_version', 'ALOHASOCIAL_CORE_VERSION', '')),
            mastodonApi: $source->bool($source->pick('mastodon_api', 'ALOHASOCIAL_MASTODON_API', true)),
            mastodonPrefix: (string) $source->pick('mastodon_prefix', 'ALOHASOCIAL_MASTODON_PREFIX', '/api/mastodon/v1'),
            atprotoPublish: $source->bool($source->pick('atproto_publish', 'ALOHASOCIAL_ATPROTO_PUBLISH', true)),
            atprotoPds: $source->bool($source->pick('atproto_pds', 'ALOHASOCIAL_ATPROTO_PDS', false)),
            atprotoPdsUrl: rtrim(trim((string) $source->pick('atproto_pds_url', 'ALOHASOCIAL_ATPROTO_PDS_URL', $instance->instanceUrl)), '/'),
            atprotoPdsHandleDomain: HostConfigValues::normalizeHandleDomain((string) $source->pick(
                'atproto_pds_handle_domain',
                'ALOHASOCIAL_ATPROTO_PDS_HANDLE_DOMAIN',
                (string) (parse_url($instance->instanceUrl, PHP_URL_HOST) ?: ''),
            )),
            atprotoPlcUrl: rtrim(trim((string) $source->pick('atproto_plc_url', 'ALOHASOCIAL_ATPROTO_PLC_URL', 'https://plc.directory')), '/'),
            discoveryInstance: HostConfigValues::normalizeDiscoveryHost((string) $source->pick('discovery_instance', 'ALOHASOCIAL_DISCOVERY_INSTANCE', 'mastodon.social')),
            mailTransport: $mail->mailTransport,
            mailFrom: $mail->mailFrom,
            mailLogDirectory: HostConfigValues::resolvePath((string) $source->pick('mail_log_directory', 'ALOHASOCIAL_MAIL_LOG_DIR', $instance->varDirectory . '/mail'), $root),
            smtpHost: $mail->smtpHost,
            smtpPort: (int) $source->pick('smtp_port', 'ALOHASOCIAL_SMTP_PORT', 587),
            smtpUser: $mail->smtpUser,
            smtpPassword: HostConfigValues::nullable($source->pick('smtp_password', 'ALOHASOCIAL_SMTP_PASSWORD', null)),
            smtpEncryption: $mail->smtpEncryption,
            smtpAllowPlaintextAuth: $mail->smtpAllowPlaintextAuth,
            mediaMaxDimension: (int) $source->pick('media_max_dimension', 'ALOHASOCIAL_MEDIA_MAX_DIMENSION', 0),
            mediaMaxPixels: (int) $source->pick('media_max_pixels', 'ALOHASOCIAL_MEDIA_MAX_PIXELS', 0),
            envFile: HostConfigValues::resolvePath((string) $source->pick('env_file', 'ALOHASOCIAL_ENV_FILE', $root . '/.env'), $root),
            atprotoJetstreamUrl: $network->atprotoJetstreamUrl,
            trustedProxies: $network->trustedProxies,
            runtimeErrorRetentionDays: $storage->runtimeErrorRetentionDays,
            reportCategories: $network->reportCategories,
            externallyManagedSetupKeys: $externallyManagedSetupKeys,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function fileConfig(string $root): array
    {
        $file = [];
        $path = $root . '/config/server.php';
        if (is_file($path)) {
            $loaded = require $path;
            if (!is_array($loaded)) {
                throw new RuntimeException('config/server.php must return an array.');
            }
            /** @var array<string, mixed> $loaded */
            $file = $loaded;
        }

        return $file;
    }
}
