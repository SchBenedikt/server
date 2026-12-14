<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Config;

use RuntimeException;

/**
 * Mail transport, SMTP encryption/host/user, plaintext-auth guard and
 * the envelope sender. Verbatim from `HostConfig::load()`.
 * @internal collaborator of HostConfig; not a public API.
 */
final class MailConfigLoader
{
    public function __construct(
        private readonly ConfigSource $source,
    ) {
    }

    public function load(string $instanceUrl): MailConfig
    {
        $mailTransport = strtolower(trim((string) $this->source->pick('mail_transport', 'ALOHASOCIAL_MAIL_TRANSPORT', 'log')));
        if (!in_array($mailTransport, ['log', 'smtp'], true)) {
            throw new RuntimeException('mail_transport must be log or smtp, got: ' . $mailTransport);
        }

        $smtpEncryption = strtolower(trim((string) $this->source->pick('smtp_encryption', 'ALOHASOCIAL_SMTP_ENCRYPTION', 'starttls')));
        if (!in_array($smtpEncryption, ['none', 'starttls', 'tls'], true)) {
            throw new RuntimeException('smtp_encryption must be none, starttls or tls, got: ' . $smtpEncryption);
        }

        $smtpHost = HostConfigValues::nullable($this->source->pick('smtp_host', 'ALOHASOCIAL_SMTP_HOST', null));
        if ($mailTransport === 'smtp' && $smtpHost === null) {
            throw new RuntimeException('mail_transport smtp needs ALOHASOCIAL_SMTP_HOST.');
        }
        $smtpUser = HostConfigValues::nullable($this->source->pick('smtp_user', 'ALOHASOCIAL_SMTP_USER', null));
        $smtpAllowPlaintextAuth = in_array(
            strtolower(trim((string) $this->source->pick('smtp_allow_plaintext_auth', 'ALOHASOCIAL_SMTP_ALLOW_PLAINTEXT_AUTH', 'false'))),
            ['1', 'true', 'yes', 'on'],
            true,
        );
        if ($mailTransport === 'smtp'
            && $smtpEncryption === 'none'
            && $smtpUser !== null
            && !$smtpAllowPlaintextAuth
        ) {
            throw new RuntimeException(
                'SMTP authentication over an unencrypted connection is disabled. '
                . 'Use STARTTLS or implicit TLS, or set ALOHASOCIAL_SMTP_ALLOW_PLAINTEXT_AUTH=true '
                . 'for local testing only.',
            );
        }

        $mailFrom = trim((string) $this->source->pick(
            'mail_from',
            'ALOHASOCIAL_MAIL_FROM',
            'no-reply@' . (parse_url($instanceUrl, PHP_URL_HOST) ?: 'localhost'),
        ));
        // A local development instance has a host like "localhost" or an IP,
        // which FILTER_VALIDATE_EMAIL rejects. Check the shape instead; a real
        // SMTP server still validates the envelope it accepts.
        if ($mailFrom === '' || preg_match('/^[^@\s]+@[^@\s]+$/', $mailFrom) !== 1 || str_contains($mailFrom, "\n") || str_contains($mailFrom, "\r")) {
            throw new RuntimeException('mail_from must be an email address, got: ' . $mailFrom);
        }
        return new MailConfig(
            mailTransport: $mailTransport,
            smtpEncryption: $smtpEncryption,
            smtpHost: $smtpHost,
            smtpUser: $smtpUser,
            smtpAllowPlaintextAuth: $smtpAllowPlaintextAuth,
            mailFrom: $mailFrom,
        );
    }
}
