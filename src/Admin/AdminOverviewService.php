<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Storage\S3CompatibleClient;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Migrations\CoreSchemaFingerprint;
use AlohaSocial\Server\Migrations\MigrationRunner;
use AlohaSocial\Server\Migrations\Migrations;
use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Administration overview: aggregate statistics, the health grid,
 * the first-run checklist, schema status, recent activity and the
 * federation peer-domain rollup.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to).
 */
final class AdminOverviewService
{
    /**
     * @param Closure(int): list<array<string, mixed>> $audit recent audit entries provider (facade-owned)
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly HostConfig $config,
        private readonly AccountRepository $accounts,
        private readonly AdminJobsService $jobsService,
        private readonly AdminUsersService $usersService,
        private readonly AdminWorkerHealthService $workerHealthService,
        private readonly AdminPagesService $pagesService,
        private readonly ?S3CompatibleClient $s3Client,
        private readonly Closure $audit,
    ) {
    }

    public function overview(): array
    {
        $now = $this->clock->now();
        $today = Time::format($now->setTime(0, 0));
        $weekAgo = Time::format($now->modify('-7 days'));
        $dayAgo = Time::format($now->modify('-24 hours'));

        $stats = [
            'accounts' => [
                'total' => $this->intValue('SELECT COUNT(*) FROM account'),
                'active' => $this->intValue('SELECT COUNT(*) FROM account WHERE disabled_at IS NULL'),
                'disabled' => $this->intValue('SELECT COUNT(*) FROM account WHERE disabled_at IS NOT NULL'),
                'admins' => $this->intValue("SELECT COUNT(*) FROM account WHERE role = 'admin' AND disabled_at IS NULL"),
                'admins_without_mfa' => $this->intValue(
                    "SELECT COUNT(*) FROM account WHERE role = 'admin' AND disabled_at IS NULL AND totp_enabled_at IS NULL",
                ),
                'new_7d' => $this->intValue('SELECT COUNT(*) FROM account WHERE created_at >= :cutoff', ['cutoff' => $weekAgo]),
            ],
            'posts' => [
                'total' => $this->intValue('SELECT COUNT(*) FROM social_post WHERE deleted_at IS NULL'),
                'public' => $this->intValue("SELECT COUNT(*) FROM social_post WHERE deleted_at IS NULL AND visibility = 'public'"),
                'replies' => $this->intValue('SELECT COUNT(*) FROM social_post WHERE deleted_at IS NULL AND (in_reply_to_id IS NOT NULL OR in_reply_to_remote_object_id IS NOT NULL)'),
                'today' => $this->intValue('SELECT COUNT(*) FROM social_post WHERE deleted_at IS NULL AND published_at >= :today', ['today' => $today]),
            ],
            'media' => [
                'attachments' => $this->intValue('SELECT COUNT(*) FROM social_attachment'),
                'bytes' => $this->intValue('SELECT COALESCE(SUM(byte_size), 0) FROM social_attachment'),
                'blobs' => $this->blobCount(),
                'blob_bytes' => $this->blobBytes(),
                'storage_driver' => $this->config->storageDriver,
            ],
            'federation' => [
                'remote_posts' => $this->intValue('SELECT COUNT(*) FROM social_remote_post WHERE deleted_at IS NULL'),
                'remote_actors' => $this->intValue('SELECT COUNT(DISTINCT actor_id) FROM social_remote_post WHERE deleted_at IS NULL'),
                'followers' => $this->intValue('SELECT COUNT(*) FROM social_follower'),
                'following' => $this->intValue('SELECT COUNT(*) FROM social_following'),
                'blocked_actors' => $this->intValue('SELECT COUNT(*) FROM social_block'),
                'peer_domains' => count($this->peerDomains()),
            ],
            'notifications' => [
                'total' => $this->intValue('SELECT COUNT(*) FROM social_notification'),
                'unread' => $this->intValue('SELECT COUNT(*) FROM social_notification WHERE read_at IS NULL'),
            ],
            'queue' => $this->jobsService->queueCounts(),
            'reports' => [
                'open' => $this->intValue("SELECT COUNT(*) FROM moderation_report WHERE state = 'open'"),
                'total' => $this->intValue('SELECT COUNT(*) FROM moderation_report'),
            ],
            'scheduled' => $this->scheduledCounts(),
            'errors' => [
                'recent' => $this->intValue('SELECT COUNT(*) FROM runtime_error WHERE created_at >= :cutoff', ['cutoff' => $dayAgo]),
                'warnings' => $this->intValue("SELECT COUNT(*) FROM runtime_error WHERE created_at >= :cutoff AND level = 'warning'", ['cutoff' => $dayAgo]),
                'failures' => $this->intValue(
                    "SELECT COUNT(*) FROM runtime_error WHERE created_at >= :cutoff AND level IN ('error', 'critical', 'alert', 'emergency')",
                    ['cutoff' => $dayAgo],
                ),
            ],
        ];

        return [
            'generated_at' => Time::format($now),
            'stats' => $stats,
            'health' => $this->health($stats),
            'checklist' => $this->firstRunChecklist($stats),
            'worker' => $this->workerHealthService->workerStatus(),
            'recent_users' => $this->recentUsers(5),
            'recent_posts' => $this->recentPosts(6),
            'audit' => ($this->audit)(8),
        ];
    }
    /**
     * @return array<string, mixed>
     */
    private function scheduledCounts(): array
    {
        return [
            'pending' => $this->intValue("SELECT COUNT(*) FROM social_scheduled_post WHERE state IN ('scheduled', 'publishing')"),
            'published' => $this->intValue("SELECT COUNT(*) FROM social_scheduled_post WHERE state = 'published'"),
            'failed' => $this->intValue("SELECT COUNT(*) FROM social_scheduled_post WHERE state = 'failed'"),
            'cancelled' => $this->intValue("SELECT COUNT(*) FROM social_scheduled_post WHERE state = 'cancelled'"),
        ];
    }

    /**
     * @param array<string, mixed> $stats
     *
     * @return list<array<string, string>>
     */
    private function health(array $stats): array
    {
        $worker = $this->workerHealthService->workerStatus();
        $queue = is_array($stats['queue'] ?? null) ? $stats['queue'] : [];
        $dead = (int) ($queue['dead'] ?? 0);

        $storageWritable = $this->storageAvailable();
        $freeRatio = $this->config->storageDriver === 'local'
            ? $this->freeDiskRatio($this->config->blobDirectory)
            : null;

        $adminsWithoutMfa = (int) ($stats['accounts']['admins_without_mfa'] ?? 0);
        $schema = $this->schemaStatus();
        $tasks = $this->workerHealthService->workerTasks();
        $feed = $this->workerHealthService->feedFreshness($queue);
        $staleTasks = [];
        foreach ($tasks as $task) {
            if ($task['stale']) {
                $staleTasks[] = (string) $task['task'];
            }
        }

        return [
            [
                'id' => 'database',
                'label' => 'Database',
                'status' => $this->dbReachable() ? 'ok' : 'error',
                'detail' => $this->databaseDriver(),
            ],
            [
                'id' => 'schema',
                'label' => 'Database schema',
                'status' => $schema['status'],
                'detail' => $schema['detail'],
            ],
            [
                'id' => 'worker',
                'label' => 'Worker',
                'status' => $worker['online'] ? 'ok' : 'warn',
                'detail' => $worker['online']
                    ? 'Last heartbeat ' . $worker['last_beat']
                    : 'No recent heartbeat',
            ],
            [
                'id' => 'background-tasks',
                'label' => 'Background tasks',
                'status' => $staleTasks === [] ? 'ok' : 'warn',
                'detail' => $staleTasks === []
                    ? ($tasks === [] ? 'No task reports yet' : count($tasks) . ' pipeline(s) reporting')
                    : 'Stale: ' . implode(', ', $staleTasks),
            ],
            [
                'id' => 'feed',
                'label' => 'Federated feed',
                'status' => $feed['status'],
                'detail' => $feed['detail'],
            ],
            [
                'id' => 'queue',
                'label' => 'Job queue',
                'status' => $dead > 0 ? 'warn' : 'ok',
                'detail' => $dead > 0 ? $dead . ' failed jobs' : 'No failed jobs',
            ],
            [
                'id' => 'errors',
                'label' => 'Delivery and federation errors',
                'status' => (int) ($stats['errors']['failures'] ?? 0) > 0
                    ? 'error'
                    : ((int) ($stats['errors']['warnings'] ?? 0) > 0 ? 'warn' : 'ok'),
                'detail' => (int) ($stats['errors']['recent'] ?? 0) === 0
                    ? 'No errors in the last 24 hours'
                    : (int) ($stats['errors']['recent'] ?? 0) . ' logged in the last 24 hours',
            ],
            [
                'id' => 'storage',
                'label' => 'Media storage',
                'status' => $storageWritable ? ($freeRatio !== null && $freeRatio < 0.1 ? 'warn' : 'ok') : 'error',
                'detail' => $storageWritable
                    ? ($this->config->storageDriver === 's3'
                        ? 'S3-compatible bucket reachable'
                        : ($freeRatio === null ? 'Writable' : sprintf('Writable · %.0f%% free', $freeRatio * 100)))
                    : ($this->config->storageDriver === 's3' ? 'S3-compatible bucket unreachable' : 'Not writable'),
            ],
            [
                'id' => 'mail',
                'label' => 'E-Mail',
                'status' => $this->config->mailTransport === 'smtp' ? 'ok' : 'warn',
                'detail' => $this->config->mailTransport === 'smtp'
                    ? 'SMTP configured'
                    : 'Log transport: emails are only written to files',
            ],
            [
                'id' => 'admin-mfa',
                'label' => 'Admin two-factor sign-in',
                'status' => $adminsWithoutMfa > 0 ? 'warn' : 'ok',
                'detail' => $adminsWithoutMfa === 0
                    ? 'Every admin uses two-factor sign-in'
                    : $adminsWithoutMfa . ' admin account(s) without two-factor sign-in',
            ],
            [
                'id' => 'https',
                'label' => 'TLS',
                'status' => $this->httpsStatus(),
                'detail' => str_starts_with($this->config->instanceUrl, 'https://')
                    ? 'HTTPS active'
                    : (in_array(parse_url($this->config->instanceUrl, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1'], true)
                        ? 'Local development over HTTP'
                        : 'Public instance without HTTPS'),
            ],
            [
                'id' => 'debug',
                'label' => 'Debug mode',
                'status' => $this->config->debug ? 'warn' : 'ok',
                'detail' => $this->config->debug ? 'Error details are exposed' : 'Disabled',
            ],
        ];
    }

    /**
     * Pending-migration and fingerprint state for the health grid. Versions
     * are operator-facing here (admin-only), unlike the public boot page.
     *
     * @return array{status: string, detail: string}
     */
    private function schemaStatus(): array
    {
        try {
            $all = Migrations::all();
            $applied = (new MigrationRunner($this->db, new SystemClock(), $all))->applied();
            $pending = count(array_diff(
                array_map(static fn ($migration): string => $migration->version(), $all),
                array_keys($applied),
            ));

            CoreSchemaFingerprint::assertCurrent($this->db);
        } catch (Throwable) {
            return ['status' => 'error', 'detail' => 'Schema check failed — run php bin/update.php'];
        }

        if ($pending > 0) {
            return ['status' => 'warn', 'detail' => $pending . ' pending — run php bin/update.php'];
        }

        $latest = $applied === [] ? 'none' : (string) max(array_keys($applied));

        return ['status' => 'ok', 'detail' => count($applied) . ' applied · latest ' . $latest];
    }

    /**
     * First-run checklist for #190: the same signals the health grid reports,
     * flattened into ordered setup steps an operator can work through. Items
     * are derived live, so completing a step flips its status on the next
     * overview load — nothing is stored or dismissed server-side.
     *
     * @param array<string, mixed> $stats
     *
     * @return list<array{id: string, label: string, status: string, hint: string, href: string}>
     */
    private function firstRunChecklist(array $stats): array
    {
        $worker = $this->workerHealthService->workerStatus();
        $schema = $this->schemaStatus();
        $publishedPages = $this->pagesService->publishedCount();
        $adminsWithoutMfa = (int) ($stats['accounts']['admins_without_mfa'] ?? 0);

        return [
            [
                'id' => 'worker',
                'label' => 'Run the background worker',
                'status' => $worker['online'] ? 'done' : 'warn',
                'hint' => 'Mail, federation delivery and cleanup only happen while bin/worker.php runs.',
                'href' => '#/admin/overview',
            ],
            [
                'id' => 'schema',
                'label' => 'Apply pending migrations',
                'status' => $schema['status'] === 'ok' ? 'done' : 'warn',
                'hint' => $schema['status'] === 'ok' ? $schema['detail'] : 'Run php bin/update.php until the schema is current.',
                'href' => '#/admin/overview',
            ],
            [
                'id' => 'mail',
                'label' => 'Configure outgoing mail',
                'status' => $this->config->mailTransport === 'smtp' ? 'done' : 'todo',
                'hint' => 'Without SMTP, password resets, invitations and email changes are only written to log files.',
                'href' => '#/admin/settings',
            ],
            [
                'id' => 'admin-mfa',
                'label' => 'Two-factor for every admin',
                'status' => $adminsWithoutMfa === 0 ? 'done' : 'todo',
                'hint' => $adminsWithoutMfa === 0
                    ? 'Every administrator uses two-factor sign-in.'
                    : $adminsWithoutMfa . ' admin account(s) still sign in with a password alone.',
                'href' => '#/admin/users',
            ],
            [
                'id' => 'https',
                'label' => 'Serve the instance over HTTPS',
                'status' => $this->httpsStatus() === 'ok' ? 'done' : 'todo',
                'hint' => 'Federation partners prefer signed HTTPS deliveries; plain HTTP is only acceptable on localhost.',
                'href' => '#/admin/settings',
            ],
            [
                'id' => 'instance-page',
                'label' => 'Publish an instance page',
                'status' => $publishedPages > 0 ? 'done' : 'todo',
                'hint' => 'An about, terms or code-of-conduct page helps visitors and other servers understand this instance.',
                'href' => '#/admin/pages',
            ],
            [
                'id' => 'federation-preflight',
                'label' => 'Verify federation reachability',
                'status' => 'todo',
                'hint' => 'Run the preflight under Settings — it checks DNS, HTTPS, WebFinger and NodeInfo from outside the instance.',
                'href' => '#/admin/settings',
            ],
        ];
    }


    /**
     * @return list<array<string, mixed>>
     */
    private function recentUsers(int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, handle, email, pending_email, email_verified_at, role, display_name, created_at, disabled_at, disabled_reason,'
            . ' (SELECT COUNT(*) FROM social_post p WHERE p.author_id = account.id AND p.deleted_at IS NULL) AS post_count,'
            . ' (SELECT COUNT(*) FROM social_follower f WHERE f.local_user_id = account.id) AS follower_count,'
            . ' (SELECT COUNT(*) FROM social_following g WHERE g.local_user_id = account.id) AS following_count'
            . ' FROM account ORDER BY created_at DESC LIMIT ' . max(1, $limit),
        );

        return array_map(fn (array $row): array => $this->usersService->userRow($row), $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentPosts(int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, author_id, content, visibility, in_reply_to_id, in_reply_to_remote_object_id, published_at FROM social_post'
            . ' WHERE deleted_at IS NULL ORDER BY published_at DESC LIMIT ' . max(1, $limit),
        );

        return array_map(fn (array $row): array => [
            'id' => (string) $row['id'],
            'author' => (string) $row['author_id'],
            'author_name' => $this->localName((string) $row['author_id']),
            'content' => $this->excerpt((string) $row['content'], 220),
            'visibility' => (string) $row['visibility'],
            'reply' => $row['in_reply_to_id'] !== null || $row['in_reply_to_remote_object_id'] !== null,
            'published_at' => (string) $row['published_at'],
        ], $rows);
    }

    /**
     * @return list<array{domain: string, posts: int, actors: int}>
     */
    public function peerDomains(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT actor_id, COUNT(*) AS posts FROM social_remote_post WHERE deleted_at IS NULL GROUP BY actor_id LIMIT 20000',
        );

        $domains = [];
        foreach ($rows as $row) {
            $domain = $this->hostOf((string) $row['actor_id']);
            if ($domain === '') {
                continue;
            }

            $domains[$domain] ??= ['domain' => $domain, 'posts' => 0, 'actors' => 0];
            $domains[$domain]['posts'] += (int) $row['posts'];
            $domains[$domain]['actors']++;
        }

        $values = array_values($domains);
        usort($values, static fn (array $left, array $right): int => $right['posts'] <=> $left['posts']);

        return $values;
    }
    private function localName(string $id): string
    {
        $account = $this->accounts->find($id);

        return $account?->name() ?? $id;
    }

    public function hostOf(string $actor): string
    {
        $host = parse_url($actor, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    private function excerpt(string $value, int $length): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return mb_strlen($value) <= $length ? $value : mb_substr($value, 0, $length - 1) . '…';
    }
    /**
     * @param array<string, mixed> $parameters
     */
    private function intValue(string $sql, array $parameters = []): int
    {
        $value = $this->db->fetchValue($sql, $parameters);

        return $value === null ? 0 : (int) $value;
    }
    private function dbReachable(): bool
    {
        try {
            $this->db->fetchValue('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function databaseDriver(): string
    {
        $dsn = $this->config->databaseDsn;
        $driver = explode(':', $dsn, 2)[0];

        if ($driver === 'sqlite') {
            return 'SQLite · ' . basename(substr($dsn, 7));
        }

        return strtoupper($driver);
    }
    private function blobCount(): ?int
    {
        if ($this->config->storageDriver === 's3') {
            return null;
        }

        if (!is_dir($this->config->blobDirectory)) {
            return 0;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->config->blobDirectory, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            $count = 0;
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $count++;
                }
            }

            return $count;
        } catch (Throwable) {
            return 0;
        }
    }

    private function blobBytes(): ?int
    {
        if ($this->config->storageDriver === 's3') {
            return null;
        }

        if (!is_dir($this->config->blobDirectory)) {
            return 0;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->config->blobDirectory, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            $bytes = 0;
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $bytes += (int) $file->getSize();
                }
            }

            return $bytes;
        } catch (Throwable) {
            return 0;
        }
    }

    private function freeDiskRatio(string $path): ?float
    {
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if ($free === false || $total === false || $total <= 0) {
            return null;
        }

        return $free / $total;
    }
    private function storageAvailable(): bool
    {
        if ($this->config->storageDriver === 'local') {
            return is_dir($this->config->blobDirectory) && is_writable($this->config->blobDirectory);
        }

        if ($this->s3Client === null || $this->config->s3Bucket === null) {
            return false;
        }

        try {
            $prefix = $this->config->s3Prefix === '' ? '' : $this->config->s3Prefix . '/';
            $this->s3Client->listObjects($this->config->s3Bucket, $prefix, null, 1);

            return true;
        } catch (Throwable) {
            // Avoid returning SDK error details which could contain endpoint or
            // credential-provider information in an admin response.
            return false;
        }
    }
    private function httpsStatus(): string
    {
        if (str_starts_with($this->config->instanceUrl, 'https://')) {
            return 'ok';
        }

        $host = parse_url($this->config->instanceUrl, PHP_URL_HOST);

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true) ? 'ok' : 'warn';
    }
}
