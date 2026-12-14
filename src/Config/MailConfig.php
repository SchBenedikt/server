<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

/**
 * Validated mail transport and SMTP settings from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final readonly class MailConfig
{
    public function __construct(
        public string $mailTransport,
        public string $smtpEncryption,
        public ?string $smtpHost,
        public ?string $smtpUser,
        public bool $smtpAllowPlaintextAuth,
        public string $mailFrom,
    ) {
    }
}
