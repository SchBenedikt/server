<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Mail\MailException;
use AlohaSocial\Server\Mail\Mailer;
use AlohaSocial\Server\Support\LogRedactor;
use Closure;

/**
 * Communications health surface: recent runtime errors with dead-job
 * cross-reference, mail outbox counters, and the diagnostic test mail.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to); audit recording stays centralized in the facade via the
 * injected recorder.
 */
final class AdminCommunicationsService
{
    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly AccountRepository $accounts,
        private readonly HostConfig $config,
        private readonly ?Mailer $mailer,
        private readonly AdminJobsService $jobs,
        private readonly Closure $record,
    ) {
    }

    /**
     * Recent background and communication failures, plus dead delivery jobs.
     *
     * @return array<string, mixed>
     */
    public function communications(int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $cutoff = Time::format($this->clock->now()->modify('-24 hours'));

        $rows = $this->db->fetchAll(
            'SELECT * FROM runtime_error ORDER BY created_at DESC, id DESC LIMIT ' . $limit,
        );
        $dead = $this->db->fetchAll(
            'SELECT * FROM social_job WHERE dead_at IS NOT NULL ORDER BY dead_at DESC, id DESC LIMIT 25',
        );

        return [
            'errors' => array_map(fn (array $row): array => [
                'id' => (string) $row['id'],
                'level' => (string) $row['level'],
                'source' => $row['source'] === null ? null : LogRedactor::text((string) $row['source'], 120),
                'message' => LogRedactor::text((string) $row['message'], 1000),
                'context' => LogRedactor::contextArray($this->decodeDetails($row['context'])),
                'created_at' => (string) $row['created_at'],
            ], $rows),
            'counts' => [
                'last_24h' => $this->intValue('SELECT COUNT(*) FROM runtime_error WHERE created_at >= :cutoff', ['cutoff' => $cutoff]),
                'warnings' => $this->intValue("SELECT COUNT(*) FROM runtime_error WHERE level = 'warning'"),
                'failures' => $this->intValue(
                    "SELECT COUNT(*) FROM runtime_error WHERE level IN ('error', 'critical', 'alert', 'emergency')",
                ),
                'dead_jobs' => $this->intValue('SELECT COUNT(*) FROM social_job WHERE dead_at IS NOT NULL'),
                'mail_outbox_pending' => $this->intValue("SELECT COUNT(*) FROM mail_outbox WHERE status = 'pending'"),
                'mail_outbox_failed' => $this->intValue("SELECT COUNT(*) FROM mail_outbox WHERE status = 'failed'"),
            ],
            'dead_jobs' => array_map(fn (array $row): array => $this->jobs->jobRow($row), $dead),
        ];
    }

    /**
     * Send a diagnostic mail to the calling administrator's own address.
     *
     * This bypasses the durable outbox on purpose: the operator needs the
     * transport's answer now, not after the next worker tick. Failures are
     * reported as a sanitized error class — never the recipient list or
     * message body.
     *
     * @return array{sent: bool, transport: string, error?: string}
     */
    public function sendTestMail(string $adminId): array
    {
        if ($this->mailer === null) {
            throw AdminException::invalid('Mail is not configured on this host.');
        }

        $account = $this->accounts->find($adminId);
        if ($account === null || $account->isDisabled()) {
            throw AdminException::notFound('This account was not found.');
        }

        $result = ['sent' => false, 'transport' => $this->config->mailTransport];
        try {
            $this->mailer->send(
                $account->email,
                'Aloha Social mail test',
                "This is a test message from " . $this->config->instanceName . " (" . $this->config->instanceUrl . ").\n"
                . "If you received it, the configured mail transport works.\n",
            );
            $result['sent'] = true;
        } catch (MailException $exception) {
            $result['error'] = substr(get_class($exception), (int) strrpos(get_class($exception), '\\') + 1) . ': send failed';
        }

        ($this->record)($adminId, 'mail.test', 'account', $adminId, [
            'sent' => $result['sent'],
            'transport' => $this->config->mailTransport,
        ]);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeDetails(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : ['raw' => mb_substr($value, 0, 500)];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function intValue(string $sql, array $parameters = []): int
    {
        $value = $this->db->fetchValue($sql, $parameters);

        return $value === null ? 0 : (int) $value;
    }
}
