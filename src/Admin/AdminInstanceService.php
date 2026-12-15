<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Storage\S3CompatibleClient;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Support\BuildInfo;
use AlohaSocial\Server\Support\CoreVersion;
use AlohaSocial\Server\Support\ServerVersion;
use Closure;
use Throwable;

/**
 * Instance-facing administration surfaces: the instance/self-description
 * view, federation counters and recent remote content, the audit-log
 * listing, and moderation post deletion.
 *
 * Extracted from AdminService as the final decomposition slice; the
 * facade now only delegates. Audit recording stays centralized in the
 * facade via the injected recorder.
 */
final class AdminInstanceService
{
    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly HostConfig $config,
        private readonly Application $app,
        private readonly AdminWorkerHealthService $workerHealthService,
        private readonly ?S3CompatibleClient $s3Client,
        private readonly Closure $record,
    ) {
    }

    /**
     * Removes a reported post. Local posts go through the core so a federated
     * delete is queued; remote copies are tombstoned in the local cache.
     */
    public function deletePost(string $adminId, string $postId): void
    {
        try {
            $post = $this->app->posts->get($postId);
            $this->app->posts->delete($post->authorId, $postId);
            ($this->record)($adminId, 'post.delete', 'post', $postId, ['scope' => 'local']);

            return;
        } catch (PostNotFoundException) {
            // Fall through to the remote cache.
        }

        $remote = $this->db->fetchOne(
            'SELECT activity_id, object_id FROM social_remote_post WHERE object_id = :id AND deleted_at IS NULL LIMIT 1',
            ['id' => $postId],
        );
        if ($remote === null) {
            throw AdminException::notFound('This post is not available.');
        }

        $now = Time::format($this->clock->now());
        $this->db->execute(
            'UPDATE social_remote_post SET deleted_at = :now WHERE object_id = :id',
            ['now' => $now, 'id' => $postId],
        );
        ($this->record)($adminId, 'post.delete', 'post', $postId, ['scope' => 'remote']);
    }
    /**
     * @return array<string, mixed>
     */
    public function federation(): array
    {
        $peers = $this->peerDomains();
        $blocks = $this->db->fetchAll(
            'SELECT b.id, b.local_user_id, b.actor_id, b.blocked_at FROM social_block b ORDER BY b.blocked_at DESC LIMIT 100',
        );

        $recent = $this->db->fetchAll(
            'SELECT object_id, object_author_id, actor_id, content, published_at FROM social_remote_post'
            . ' WHERE deleted_at IS NULL AND kind = :kind ORDER BY published_at DESC LIMIT 12',
            ['kind' => 'post'],
        );

        return [
            'counts' => [
                'remote_posts' => $this->intValue('SELECT COUNT(*) FROM social_remote_post WHERE deleted_at IS NULL'),
                'remote_actors' => $this->intValue('SELECT COUNT(DISTINCT actor_id) FROM social_remote_post WHERE deleted_at IS NULL'),
                'followers' => $this->intValue('SELECT COUNT(*) FROM social_follower'),
                'following' => $this->intValue('SELECT COUNT(*) FROM social_following')
                    + $this->intValue("SELECT COUNT(*) FROM social_follower WHERE is_local = 1 AND state = 'accepted'"),
                'blocks' => $this->intValue('SELECT COUNT(*) FROM social_block'),
                'peers' => count($peers),
            ],
            'peers' => array_slice($peers, 0, 50),
            'recent' => array_map(fn (array $row): array => [
                'id' => (string) $row['object_id'],
                'author' => (string) ($row['object_author_id'] ?? $row['actor_id']),
                'actor' => (string) $row['actor_id'],
                'domain' => $this->hostOf((string) $row['actor_id']),
                'content' => $this->excerpt((string) $row['content'], 240),
                'published_at' => (string) $row['published_at'],
            ], $recent),
            'blocks' => array_map(fn (array $row): array => [
                'id' => (string) $row['id'],
                'local_user_id' => (string) $row['local_user_id'],
                'actor' => (string) $row['actor_id'],
                'domain' => $this->hostOf((string) $row['actor_id']),
                'blocked_at' => (string) $row['blocked_at'],
            ], $blocks),
        ];
    }
    /**
     * @return array<string, mixed>
     */
    public function instance(): array
    {
        $worker = $this->workerHealthService->workerStatus();
        $core = CoreVersion::details();
        $required = [
            'database' => $this->dbReachable(),
            'blob_directory' => $this->storageAvailable(),
            'secret_key' => $this->config->secretKey !== null || is_readable($this->config->secretKeyFile),
            'worker' => $worker['online'],
        ];

        return [
            'instance' => [
                'name' => $this->config->instanceName,
                'url' => $this->config->instanceUrl,
                'description' => $this->config->instanceDescription,
                'contact' => $this->config->contactEmail,
                'actor_domain' => parse_url($this->config->instanceUrl, PHP_URL_HOST) ?: 'localhost',
            ],
            'versions' => [
                'application' => ServerVersion::current(),
                'core' => CoreVersion::current(),
                'core_reference' => $core['reference'],
                'server_build' => BuildInfo::server(),
                'ui_bundle' => BuildInfo::uiBundle(dirname(__DIR__, 2)),
                'php' => PHP_VERSION,
                'database' => $this->databaseDriver(),
                'environment' => $this->config->debug ? 'development' : 'production',
            ],
            'features' => [
                'federation' => true,
                'remote_media' => $this->config->remoteMedia,
                'mastodon_api' => $this->config->mastodonApi,
                'mastodon_prefix' => $this->config->mastodonPrefix,
                'mail_transport' => $this->config->mailTransport,
                'secure_cookies' => $this->config->secureCookies,
                'atproto' => $this->config->atprotoPublish,
                'atproto_pds' => $this->config->atprotoPds,
                'registrations' => $this->config->registrations,
                'storage_driver' => $this->config->storageDriver,
            ],
            'limits' => [
                'session_lifetime_seconds' => $this->config->sessionLifetimeSeconds,
                'max_post_characters' => 5000,
                'max_attachments' => 4,
                'max_attachment_bytes' => 5 * 1024 * 1024,
            ],
            'paths' => [
                'var' => $this->config->varDirectory,
                'blobs' => $this->config->storageDriver === 'local' ? $this->config->blobDirectory : 's3://' . $this->config->s3Bucket,
                'mail' => $this->config->mailLogDirectory,
                'secret_key' => $this->config->secretKeyFile,
            ],
            'worker' => $worker,
            'checks' => $required,
            'warnings' => $this->configurationWarnings(),
        ];
    }
    /**
     * @return list<array<string, mixed>>
     */
    public function audit(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $rows = $this->db->fetchAll(
            'SELECT * FROM admin_audit ORDER BY created_at DESC, id DESC LIMIT ' . $limit,
        );

        return array_map(fn (array $row): array => [
            'id' => (string) $row['id'],
            'actor_id' => (string) $row['actor_id'],
            'action' => (string) $row['action'],
            'target_type' => $row['target_type'] === null ? null : (string) $row['target_type'],
            'target_id' => $row['target_id'] === null ? null : (string) $row['target_id'],
            'details' => $this->decodeDetails($row['details']),
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    private function excerpt(string $value, int $length): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return mb_strlen($value) <= $length ? $value : mb_substr($value, 0, $length - 1) . '…';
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


    /**
     * @return list<string>
     */
    private function configurationWarnings(): array
    {
        $warnings = [];
        if ($this->config->debug) {
            $warnings[] = 'Debug mode is active and exposes internal error details.';
        }
        if (!str_starts_with($this->config->instanceUrl, 'https://')
            && !in_array(parse_url($this->config->instanceUrl, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1'], true)
        ) {
            $warnings[] = 'The instance runs over HTTP. Federation and sign-in should use HTTPS.';
        }
        if ($this->config->mailTransport !== 'smtp') {
            $warnings[] = 'With the log transport, emails are only written to files.';
        }
        if ($this->config->contactEmail === '') {
            $warnings[] = 'No contact address is configured for the instance.';
        }
        if ($this->config->instanceDescription === '') {
            $warnings[] = 'The instance description is empty.';
        }
        if ($this->config->atprotoPds && !$this->config->atprotoPublish) {
            $warnings[] = 'The native AT Protocol PDS is enabled, but AT Protocol publishing is off. Members cannot publish or mirror posts.';
        }

        return $warnings;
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

    public function hostOf(string $actor): string
    {
        $host = parse_url($actor, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }
}
