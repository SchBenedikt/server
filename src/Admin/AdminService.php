<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Account\AccountDeletion;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Storage\S3CompatibleClient;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Accounts\EmailChangeService;
use AlohaSocial\Server\Accounts\Invitations;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\PasswordPolicy;
use AlohaSocial\Server\Auth\SessionManager;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Community\InstancePages;
use AlohaSocial\Server\Mail\MailException;
use AlohaSocial\Server\Mail\MailOutbox;
use AlohaSocial\Server\Mail\Mailer;
use AlohaSocial\Server\Migrations\CoreSchemaFingerprint;
use AlohaSocial\Server\Migrations\MigrationRunner;
use AlohaSocial\Server\Migrations\Migrations;
use AlohaSocial\Server\Support\BuildInfo;
use AlohaSocial\Server\Support\CoreVersion;
use DateTimeImmutable;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

use function array_diff;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_slice;
use function arsort;
use function basename;
use function count;
use function explode;
use function hash;
use function file_exists;
use function filesize;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_readable;
use function is_scalar;
use function is_string;
use function is_writable;
use function json_decode;
use function max;
use function mb_strlen;
use function mb_substr;
use function min;
use function parse_url;
use function preg_match;
use function preg_split;
use function rawurlencode;
use function round;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_getcsv;
use function strlen;
use function strpos;
use function strrpos;
use function str_starts_with;
use function strstr;
use function strtolower;
use function substr;
use function time;
use function trim;

/**
 * Administration and moderation read/write model.
 *
 * Everything that needs privileged access lives here rather than in the core:
 * the host owns accounts, sessions and the moderation queue. The core
 * application is only used for actions the core authorises itself, such as a
 * federation-aware post deletion.
 */
final class AdminService
{
    public const REPORT_CATEGORIES = ['spam', 'abuse', 'harassment', 'misinformation', 'other'];

    public const REPORT_STATES = ['open', 'resolved', 'dismissed'];

    private readonly AdminJobsService $jobsService;

    private readonly AdminReportsService $reportsService;

    private readonly AdminUsersService $usersService;

    private readonly AdminModerationService $moderationService;

    private readonly AdminSettingsService $settingsService;

    private readonly AdminInvitationsService $invitationsService;

    private readonly AdminPagesService $pagesService;

    private readonly AdminCommunicationsService $communicationsService;

    private readonly AdminWorkerHealthService $workerHealthService;

    private readonly AdminOverviewService $overviewService;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly AccountRepository $accounts,
        private readonly PasswordHasher $hasher,
        private readonly SessionManager $sessions,
        private readonly Application $app,
        private readonly HostConfig $config,
        private readonly ?S3CompatibleClient $s3Client = null,
        private readonly ?EmailChangeService $emailChange = null,
        private readonly ?InstancePages $instancePages = null,
        private readonly ?Mailer $mailer = null,
        private readonly ?Invitations $invitations = null,
        private readonly ?MailOutbox $mailOutbox = null,
    ) {
        $this->jobsService = new AdminJobsService(
            $db,
            $clock,
            $app,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->workerHealthService = new AdminWorkerHealthService($db, $clock, $this->jobsService);
        $this->communicationsService = new AdminCommunicationsService(
            $db,
            $clock,
            $accounts,
            $config,
            $mailer,
            $this->jobsService,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->reportsService = new AdminReportsService(
            $db,
            $clock,
            $accounts,
            $config,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->invitationsService = new AdminInvitationsService(
            $invitations,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->pagesService = new AdminPagesService(
            $instancePages,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->settingsService = new AdminSettingsService(
            $config,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->moderationService = new AdminModerationService(
            $db,
            $clock,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->usersService = new AdminUsersService(
            $db,
            $clock,
            $accounts,
            $hasher,
            $sessions,
            $app,
            $config,
            $emailChange,
            $mailOutbox,
            fn (string $actor, string $action, ?string $targetType, ?string $targetId, array $details) => $this->record($actor, $action, $targetType, $targetId, $details),
        );
        $this->overviewService = new AdminOverviewService(
            $db,
            $clock,
            $config,
            $accounts,
            $this->jobsService,
            $this->usersService,
            $this->workerHealthService,
            $this->pagesService,
            $s3Client,
            fn (int $limit): array => $this->audit($limit),
        );
    }

    /**
     * Worker health and readiness live in {@see AdminWorkerHealthService};
     * these methods are the facade the worker loop and HTTP layer call.
     */
    public function heartbeat(): void
    {
        $this->workerHealthService->heartbeat();
    }

    public function taskSuccess(string $task): void
    {
        $this->workerHealthService->taskSuccess($task);
    }

    public function taskFailure(string $task, string $reason): void
    {
        $this->workerHealthService->taskFailure($task, $reason);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function workerTasks(): array
    {
        return $this->workerHealthService->workerTasks();
    }

    /**
     * @return array<string, mixed>
     */
    public function readiness(): array
    {
        return $this->workerHealthService->readiness();
    }

    /**
     * The administration overview lives in {@see AdminOverviewService};
     * this method is the facade the HTTP layer already calls.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        return $this->overviewService->overview();
    }

    /**
     * Account administration lives in {@see AdminUsersService}; these
     * methods are the facade the HTTP layer already calls.
     *
     * @return array<string, mixed>
     */
    public function users(string $query = '', int $page = 1, int $perPage = 20): array
    {
        return $this->usersService->users($query, $page, $perPage);
    }

    /**
     * @return array<string, mixed>
     */
    public function createUser(
        string $adminId,
        string $handle,
        string $email,
        string $password,
        string $role = Account::ROLE_USER,
        ?string $displayName = null,
    ): array {
        return $this->usersService->createUser($adminId, $handle, $email, $password, $role, $displayName);
    }

    /**
     * @return array<string, mixed>
     */
    public function updateUser(
        string $adminId,
        string $id,
        ?string $displayName = null,
        ?string $role = null,
    ): array {
        return $this->usersService->updateUser($adminId, $id, $displayName, $role);
    }

    /**
     * @return array<string, mixed>
     */
    public function disableUser(string $adminId, string $id): array
    {
        return $this->usersService->disableUser($adminId, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function enableUser(string $adminId, string $id): array
    {
        return $this->usersService->enableUser($adminId, $id);
    }

    public function resetPassword(string $adminId, string $id, string $password): int
    {
        return $this->usersService->resetPassword($adminId, $id, $password);
    }

    public function revokeSessions(string $adminId, string $id): int
    {
        return $this->usersService->revokeSessions($adminId, $id);
    }

    /**
     * Report-queue administration lives in {@see AdminReportsService};
     * these methods are the facade the HTTP layer already calls.
     *
     * @return array<string, mixed>
     */
    public function reports(string $state = 'open', int $limit = 50): array
    {
        return $this->reportsService->reports($state, $limit);
    }

    /**
     * @return list<string>
     */
    public function reportCategories(): array
    {
        return $this->reportsService->reportCategories();
    }

    public function createReport(
        string $reporterId,
        string $targetType,
        string $targetId,
        string $category,
        ?string $comment,
    ): array {
        return $this->reportsService->createReport($reporterId, $targetType, $targetId, $category, $comment);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveReport(string $adminId, string $id, string $state, ?string $note): array
    {
        return $this->reportsService->resolveReport($adminId, $id, $state, $note);
    }

    /**
     * @return array<string, mixed>
     */
    public function assignReport(string $adminId, string $id, ?string $assigneeId): array
    {
        return $this->reportsService->assignReport($adminId, $id, $assigneeId);
    }

    /**
     * @return array<string, mixed>
     */
    public function reopenReport(string $adminId, string $id): array
    {
        return $this->reportsService->reopenReport($adminId, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function myReports(string $userId, int $limit = 50): array
    {
        return $this->reportsService->myReports($userId, $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function appealReport(string $userId, string $id, ?string $note): array
    {
        return $this->reportsService->appealReport($userId, $id, $note);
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
            $this->record($adminId, 'post.delete', 'post', $postId, ['scope' => 'local']);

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
        $this->record($adminId, 'post.delete', 'post', $postId, ['scope' => 'remote']);
    }

    /**
     * Queue administration lives in {@see AdminJobsService}; these methods
     * are the facade the HTTP layer already calls.
     *
     * @return array<string, mixed>
     */
    public function jobs(string $state = 'all', int $limit = 100): array
    {
        return $this->jobsService->jobs($state, $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function retryJob(string $adminId, string $id): array
    {
        return $this->jobsService->retryJob($adminId, $id);
    }

    public function deleteJob(string $adminId, string $id): void
    {
        $this->jobsService->deleteJob($adminId, $id);
    }

    public function retryDeadJobs(string $adminId): int
    {
        return $this->jobsService->retryDeadJobs($adminId);
    }

    public function purgeDeadJobs(string $adminId, int $olderThanDays = 7): int
    {
        return $this->jobsService->purgeDeadJobs($adminId, $olderThanDays);
    }

    public function runQueue(string $adminId): int
    {
        return $this->jobsService->runQueue($adminId);
    }

    /**
     * @return array<string, mixed>
     */
    public function federation(): array
    {
        $peers = $this->overviewService->peerDomains();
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
                'following' => $this->intValue('SELECT COUNT(*) FROM social_following'),
                'blocks' => $this->intValue('SELECT COUNT(*) FROM social_block'),
                'peers' => count($peers),
            ],
            'peers' => array_slice($peers, 0, 50),
            'recent' => array_map(fn (array $row): array => [
                'id' => (string) $row['object_id'],
                'author' => (string) ($row['object_author_id'] ?? $row['actor_id']),
                'actor' => (string) $row['actor_id'],
                'domain' => $this->overviewService->hostOf((string) $row['actor_id']),
                'content' => $this->excerpt((string) $row['content'], 240),
                'published_at' => (string) $row['published_at'],
            ], $recent),
            'blocks' => array_map(fn (array $row): array => [
                'id' => (string) $row['id'],
                'local_user_id' => (string) $row['local_user_id'],
                'actor' => (string) $row['actor_id'],
                'domain' => $this->overviewService->hostOf((string) $row['actor_id']),
                'blocked_at' => (string) $row['blocked_at'],
            ], $blocks),
        ];
    }

    /**
     * Moderation actions and federation policy lists live in
     * {@see AdminModerationService}; these methods are the facade the
     * HTTP layer already calls.
     *
     * @return array<string, mixed>
     */
    public function moderation(int $limit = 100): array
    {
        return $this->moderationService->moderation($limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyModeration(
        string $adminId,
        string $kind,
        string $target,
        ?string $note = null,
        ?string $publicComment = null,
    ): array {
        return $this->moderationService->applyModeration($adminId, $kind, $target, $note, $publicComment);
    }

    /**
     * @return array<string, mixed>
     */
    public function reverseModeration(string $adminId, string $id, ?string $note = null): array
    {
        return $this->moderationService->reverseModeration($adminId, $id, $note);
    }

    /**
     * @return list<array{domain: string, digest: string, severity: string, comment: string}>
     */
    public function domainBlocks(): array
    {
        return $this->moderationService->domainBlocks();
    }

    /**
     * @return list<mixed>
     */
    public static function parseDomainBlockImport(string $content, string $format): array
    {
        return AdminModerationService::parseDomainBlockImport($content, $format);
    }

    /**
     * @param list<mixed> $entries
     *
     * @return array<string, mixed>
     */
    public function importDomainBlocks(string $adminId, array $entries, bool $apply): array
    {
        return $this->moderationService->importDomainBlocks($adminId, $entries, $apply);
    }

    /**
     * @param list<string> $targets
     *
     * @return array<string, mixed>
     */
    public function bulkModeration(
        string $adminId,
        string $kind,
        array $targets,
        ?string $note = null,
        ?string $publicComment = null,
        bool $apply = false,
    ): array {
        return $this->moderationService->bulkModeration($adminId, $kind, $targets, $note, $publicComment, $apply);
    }

    /**
     * @return array{domains: list<array<string, mixed>>, restricted: bool}
     */
    public function domainAllows(): array
    {
        return $this->moderationService->domainAllows();
    }

    /**
     * @return array<string, mixed>
     */
    public function addDomainAllow(string $adminId, string $domain, ?string $note): array
    {
        return $this->moderationService->addDomainAllow($adminId, $domain, $note);
    }

    public function removeDomainAllow(string $adminId, string $domain): void
    {
        $this->moderationService->removeDomainAllow($adminId, $domain);
    }

    /**
     * @return array{domains: list<array<string, mixed>>}
     */
    public function mediaBlocks(): array
    {
        return $this->moderationService->mediaBlocks();
    }

    /**
     * @return array<string, mixed>
     */
    public function addMediaBlock(string $adminId, string $domain, ?string $note): array
    {
        return $this->moderationService->addMediaBlock($adminId, $domain, $note);
    }

    public function removeMediaBlock(string $adminId, string $domain): void
    {
        $this->moderationService->removeMediaBlock($adminId, $domain);
    }

    /**
     * Invitation administration lives in {@see AdminInvitationsService};
     * these methods are the facade the HTTP layer already calls.
     *
     * @return array{invitations: list<array<string, mixed>>}
     */
    public function invitations(): array
    {
        return $this->invitationsService->invitations();
    }

    /**
     * @return array<string, mixed>
     */
    public function createInvitation(string $adminId, int $maxUses, ?int $expiresInDays, ?string $note): array
    {
        return $this->invitationsService->createInvitation($adminId, $maxUses, $expiresInDays, $note);
    }

    public function revokeInvitation(string $adminId, string $id): array
    {
        return $this->invitationsService->revokeInvitation($adminId, $id);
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
                'application' => CoreVersion::current(),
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
     * Instance-page administration lives in {@see AdminPagesService};
     * these methods are the facade the HTTP layer already calls.
     *
     * @return list<array<string, mixed>>
     */
    public function instancePages(): array
    {
        return $this->pagesService->instancePages();
    }

    /**
     * @return array<string, mixed>
     */
    public function saveInstancePage(string $adminId, string $slug, mixed $title, mixed $body, mixed $published): array
    {
        return $this->pagesService->saveInstancePage($adminId, $slug, $title, $body, $published);
    }

    public function deleteInstancePage(string $adminId, string $slug): void
    {
        $this->pagesService->deleteInstancePage($adminId, $slug);
    }

    /**
     * Operator settings live in {@see AdminSettingsService}; these methods
     * are the facade the HTTP layer already calls.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return $this->settingsService->settings();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function updateSettings(string $adminId, array $input): array
    {
        return $this->settingsService->updateSettings($adminId, $input);
    }

    /**
     * Communications health lives in {@see AdminCommunicationsService};
     * these methods are the facade the HTTP layer already calls.
     *
     * @return array<string, mixed>
     */
    public function communications(int $limit = 100): array
    {
        return $this->communicationsService->communications($limit);
    }

    /**
     * @return array{sent: bool, transport: string, error?: string}
     */
    public function sendTestMail(string $adminId): array
    {
        return $this->communicationsService->sendTestMail($adminId);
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
     * @param array<string, mixed> $details
     */
    private function record(string $actorId, string $action, ?string $targetType, ?string $targetId, array $details): void
    {
        $this->db->execute(
            'INSERT INTO admin_audit (id, actor_id, action, target_type, target_id, details, created_at)'
            . ' VALUES (:id, :actor, :action, :target_type, :target_id, :details, :created_at)',
            [
                'id' => $this->newId(),
                'actor' => $actorId,
                'action' => $action,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
                'created_at' => Time::format($this->clock->now()),
            ],
        );
    }

    private function newId(): string
    {
        return bin2hex(random_bytes(16));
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

        return $warnings;
    }

}
