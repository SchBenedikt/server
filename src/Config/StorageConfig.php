<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

/**
 * Validated blob storage (local/S3) settings and runtime-error retention
 * from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final readonly class StorageConfig
{
    public function __construct(
        public string $storageDriver,
        public ?string $s3Endpoint,
        public string $s3Region,
        public ?string $s3Bucket,
        public string $s3Prefix,
        public ?string $s3AccessKey,
        public ?string $s3SecretKey,
        public ?string $s3Encryption,
        public ?string $s3KmsKeyId,
        public int $s3Timeout,
        public int $s3MaxObjectBytes,
        public int $runtimeErrorRetentionDays,
    ) {
    }
}
