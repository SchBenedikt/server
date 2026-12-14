<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Storage\S3CompatibleClient;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Accounts\EmailChangeService;
use AlohaSocial\Server\Accounts\Invitations;
use AlohaSocial\Server\Auth\MfaService;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\SessionManager;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Community\InstancePages;
use AlohaSocial\Server\Mail\MailOutbox;
use AlohaSocial\Server\Mail\Mailer;
use AlohaSocial\Server\Migrations\CoreSchemaFingerprint;
use AlohaSocial\Server\Migrations\MigrationRunner;
use AlohaSocial\Server\Migrations\Migrations;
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

    private readonly AdminInstanceService $instanceService;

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
        private readonly ?MfaService $mfa = null,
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
            $this->mfa,
        );
        $this->instanceService = new AdminInstanceService(
            $db,
            $clock,
            $config,
            $app,
            $this->workerHealthService,
            $s3Client,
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
            $this->instanceService,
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

    /**
     * @return array<string, mixed>
     */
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
     * Instance-facing surfaces live in {@see AdminInstanceService}; these
     * methods are the facade the HTTP layer already calls.
     */
    public function deletePost(string $adminId, string $postId): void
    {
        $this->instanceService->deletePost($adminId, $postId);
    }

    /**
     * @return array<string, mixed>
     */
    public function federation(): array
    {
        return $this->instanceService->federation();
    }

    /**
     * @return array<string, mixed>
     */
    public function instance(): array
    {
        return $this->instanceService->instance();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function audit(int $limit = 100): array
    {
        return $this->instanceService->audit($limit);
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

    /**
     * @return array<string, mixed>
     */
    public function revokeInvitation(string $adminId, string $id): array
    {
        return $this->invitationsService->revokeInvitation($adminId, $id);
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


}
