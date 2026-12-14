<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

use AlohaSocial\Core\Platform\Storage\BlobPath;
use RuntimeException;

/**
 * Storage driver, S3 endpoint/bucket/credentials/encryption validity and
 * bounds, and runtime-error retention. Verbatim from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final class StorageConfigLoader
{
    public function __construct(
        private readonly ConfigSource $source,
    ) {
    }

    public function load(bool $debug): StorageConfig
    {
        $storageDriver = strtolower(trim((string) $this->source->pick('storage_driver', 'ALOHASOCIAL_STORAGE_DRIVER', 'local')));
        if (!in_array($storageDriver, ['local', 's3'], true)) {
            throw new RuntimeException('storage_driver must be local or s3.');
        }

        $s3Endpoint = HostConfigValues::nullable($this->source->pick('s3_endpoint', 'ALOHASOCIAL_S3_ENDPOINT', null));
        if ($s3Endpoint !== null) {
            $endpoint = parse_url($s3Endpoint);
            if (!is_array($endpoint)
                || !in_array(strtolower((string) ($endpoint['scheme'] ?? '')), ['http', 'https'], true)
                || trim((string) ($endpoint['host'] ?? '')) === ''
                || isset($endpoint['user'])
                || isset($endpoint['pass'])
                || isset($endpoint['query'])
                || isset($endpoint['fragment'])
            ) {
                throw new RuntimeException('ALOHASOCIAL_S3_ENDPOINT must be an http(s) URL without credentials, query or fragment.');
            }
            if (strtolower((string) $endpoint['scheme']) !== 'https' && !$debug) {
                throw new RuntimeException('An S3 endpoint must use HTTPS outside debug mode.');
            }
        }

        $s3Region = trim((string) $this->source->pick('s3_region', 'ALOHASOCIAL_S3_REGION', 'us-east-1'));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $s3Region) !== 1) {
            throw new RuntimeException('ALOHASOCIAL_S3_REGION is invalid.');
        }

        $s3Bucket = HostConfigValues::nullable($this->source->pick('s3_bucket', 'ALOHASOCIAL_S3_BUCKET', null));
        if ($storageDriver === 's3') {
            if ($s3Bucket === null
                || preg_match('/^(?=.{3,63}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])$/', $s3Bucket) !== 1
                || str_contains($s3Bucket, '..')
                || str_contains($s3Bucket, '.-')
                || str_contains($s3Bucket, '-.')
                || filter_var($s3Bucket, FILTER_VALIDATE_IP) !== false
            ) {
                throw new RuntimeException('ALOHASOCIAL_S3_BUCKET must be a valid S3 bucket name.');
            }
        }

        $s3Prefix = trim((string) $this->source->pick('s3_prefix', 'ALOHASOCIAL_S3_PREFIX', ''));
        if ($s3Prefix !== '') {
            try {
                BlobPath::normalize($s3Prefix);
            } catch (\Throwable $exception) {
                throw new RuntimeException('ALOHASOCIAL_S3_PREFIX must be a safe relative key prefix.', 0, $exception);
            }
        }

        $s3AccessKey = HostConfigValues::nullable($this->source->pick('s3_access_key', 'ALOHASOCIAL_S3_ACCESS_KEY', null));
        $s3SecretKey = HostConfigValues::nullable($this->source->pick('s3_secret_key', 'ALOHASOCIAL_S3_SECRET_KEY', null));
        if (($s3AccessKey === null) !== ($s3SecretKey === null)) {
            throw new RuntimeException('ALOHASOCIAL_S3_ACCESS_KEY and ALOHASOCIAL_S3_SECRET_KEY must be set together.');
        }
        foreach ([$s3AccessKey, $s3SecretKey] as $credential) {
            if ($credential !== null
                && (strlen($credential) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $credential) === 1)
            ) {
                throw new RuntimeException('S3 credentials contain invalid characters or exceed the supported length.');
            }
        }

        $s3EncryptionValue = strtolower(trim((string) $this->source->pick(
            's3_server_side_encryption',
            'ALOHASOCIAL_S3_SERVER_SIDE_ENCRYPTION',
            'AES256',
        )));
        $s3Encryption = match ($s3EncryptionValue) {
            '', 'none' => null,
            'aes256' => 'AES256',
            'aws:kms' => 'aws:kms',
            default => throw new RuntimeException('ALOHASOCIAL_S3_SERVER_SIDE_ENCRYPTION must be AES256, aws:kms or none.'),
        };
        $s3KmsKeyId = HostConfigValues::nullable($this->source->pick('s3_kms_key_id', 'ALOHASOCIAL_S3_KMS_KEY_ID', null));
        if ($s3KmsKeyId !== null && $s3Encryption !== 'aws:kms') {
            throw new RuntimeException('ALOHASOCIAL_S3_KMS_KEY_ID requires aws:kms encryption.');
        }

        $s3Timeout = (int) $this->source->pick('s3_timeout', 'ALOHASOCIAL_S3_TIMEOUT', 30);
        if ($s3Timeout < 1 || $s3Timeout > 120) {
            throw new RuntimeException('ALOHASOCIAL_S3_TIMEOUT must be between 1 and 120 seconds.');
        }
        $s3MaxObjectBytes = (int) $this->source->pick('s3_max_object_bytes', 'ALOHASOCIAL_S3_MAX_OBJECT_BYTES', 268435456);
        if ($s3MaxObjectBytes < 1 || $s3MaxObjectBytes > 5368709120) {
            throw new RuntimeException('ALOHASOCIAL_S3_MAX_OBJECT_BYTES must be between 1 byte and 5 GiB.');
        }
        $runtimeErrorRetentionDays = (int) $this->source->pick(
            'runtime_error_retention_days',
            'ALOHASOCIAL_RUNTIME_ERROR_RETENTION_DAYS',
            90,
        );
        if ($runtimeErrorRetentionDays < 1 || $runtimeErrorRetentionDays > 3650) {
            throw new RuntimeException('ALOHASOCIAL_RUNTIME_ERROR_RETENTION_DAYS must be between 1 and 3650 days.');
        }
        return new StorageConfig(
            storageDriver: $storageDriver,
            s3Endpoint: $s3Endpoint,
            s3Region: $s3Region,
            s3Bucket: $s3Bucket,
            s3Prefix: $s3Prefix,
            s3AccessKey: $s3AccessKey,
            s3SecretKey: $s3SecretKey,
            s3Encryption: $s3Encryption,
            s3KmsKeyId: $s3KmsKeyId,
            s3Timeout: $s3Timeout,
            s3MaxObjectBytes: $s3MaxObjectBytes,
            runtimeErrorRetentionDays: $runtimeErrorRetentionDays,
        );
    }
}
