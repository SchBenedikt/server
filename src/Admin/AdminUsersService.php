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
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Accounts\EmailChangeService;
use AlohaSocial\Server\Auth\AtprotoSessionRepository;
use AlohaSocial\Server\Auth\MastodonOAuthRepository;
use AlohaSocial\Server\Auth\MfaService;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\PasswordPolicy;
use AlohaSocial\Server\Auth\SessionManager;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Mail\MailOutbox;
use Closure;

/**
 * Account administration: listing, creation, role/display-name changes,
 * disable/enable, password resets and session revocation.
 *
 * Extracted from AdminService (which remains the facade the HTTP layer
 * talks to); audit recording stays centralized in the facade via the
 * injected recorder. Credential revocation on password reset/disable
 * always covers web sessions, native-PDS sessions, Mastodon OAuth
 * tokens, outstanding MFA challenges and pending email changes.
 */
final class AdminUsersService
{
    private readonly AtprotoSessionRepository $atprotoSessions;

    private readonly MastodonOAuthRepository $mastodonOAuth;

    /**
     * @param Closure(string, string, ?string, ?string, array<string, mixed>): void $record
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly AccountRepository $accounts,
        private readonly PasswordHasher $hasher,
        private readonly SessionManager $sessions,
        private readonly Application $app,
        private readonly HostConfig $config,
        private readonly ?EmailChangeService $emailChange = null,
        private readonly ?MailOutbox $mailOutbox = null,
        private readonly Closure|null $record = null,
        private readonly ?MfaService $mfa = null,
    ) {
        $this->atprotoSessions = new AtprotoSessionRepository($db);
        $this->mastodonOAuth = new MastodonOAuthRepository($db);
    }

    /**
     * @return array<string, mixed>
     */
    public function users(string $query = '', int $page = 1, int $perPage = 20): array
    {
        $perPage = max(5, min(100, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $query = trim($query);

        $where = '';
        $parameters = [];
        if ($query !== '') {
            $where = ' WHERE (handle LIKE :query OR email LIKE :query OR display_name LIKE :query)';
            $parameters['query'] = '%' . $query . '%';
        }

        $total = $this->intValue('SELECT COUNT(*) FROM account' . $where, $parameters);

        // Counts mirror the core's LocalRelationshipService: accepted rows
        // only, and local-to-local follows live in social_follower (marked
        // is_local, keyed by the follower's actor URL), not in
        // social_following — counting only the latter showed 0 following
        // for every local account.
        $parameters['actor_prefix'] = rtrim($this->config->instanceUrl, '/') . '/@';
        $rows = $this->db->fetchAll(
            'SELECT a.id, a.handle, a.email, a.pending_email, a.email_verified_at, a.role, a.display_name, a.created_at, a.disabled_at, a.disabled_reason,'
            . ' (SELECT COUNT(*) FROM social_post p WHERE p.author_id = a.id AND p.deleted_at IS NULL) AS post_count,'
            . " (SELECT COUNT(*) FROM social_follower f WHERE f.local_user_id = a.id AND f.state = 'accepted') AS follower_count,"
            . " (SELECT COUNT(*) FROM social_following g WHERE g.local_user_id = a.id AND g.state = 'accepted')"
            . " + (SELECT COUNT(*) FROM social_follower lf WHERE lf.actor_id = :actor_prefix || a.handle AND lf.is_local = 1 AND lf.state = 'accepted') AS following_count"
            . ' FROM account a' . $where . ' ORDER BY a.created_at DESC, a.handle ASC'
            . ' LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $parameters,
        );

        return [
            'users' => array_map(fn (array $row): array => $this->userRow($row), $rows),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => max(1, (int) ceil($total / $perPage)),
        ];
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
        $handle = strtolower(trim($handle));
        $email = strtolower(trim($email));
        $role = strtolower(trim($role));
        $displayName = $displayName === null ? null : trim($displayName);

        $fields = [];
        if (preg_match('/^[a-z0-9][a-z0-9_-]{1,29}$/', $handle) !== 1) {
            $fields['handle'] = '2–30 characters: lowercase letters, digits, "_" or "-".';
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $fields['email'] = 'Please enter a valid email address.';
        }
        $passwordError = PasswordPolicy::error($password);
        if ($passwordError !== null) {
            $fields['password'] = $passwordError;
        }
        if (!in_array($role, [Account::ROLE_ADMIN, Account::ROLE_MODERATOR, Account::ROLE_USER], true)) {
            $fields['role'] = 'Unknown role.';
        }
        if ($displayName !== null && mb_strlen($displayName) > 80) {
            $fields['display_name'] = 'At most 80 characters.';
        }
        if ($fields !== []) {
            throw AdminException::invalid('Please check the account details.', $fields);
        }

        if ($this->accounts->exists($handle, $email)) {
            throw AdminException::conflict('Handle or email address is already in use.');
        }

        $account = $this->accounts->create(
            $handle,
            $email,
            $this->hasher->hash($password),
            $role,
            $displayName,
        );

        $this->audit($adminId, 'user.create', 'account', $account->id, [
            'role' => $account->role,
        ]);

        return $this->user($account->id);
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
        $target = $this->requireUser($id);

        if ($role !== null) {
            $role = strtolower(trim($role));
            if (!in_array($role, [Account::ROLE_ADMIN, Account::ROLE_MODERATOR, Account::ROLE_USER], true)) {
                throw AdminException::invalid('Unknown role.', ['role' => 'admin, moderator or user.']);
            }

            if ($target->role === Account::ROLE_ADMIN
                && $role !== Account::ROLE_ADMIN
                && $this->accounts->activeAdminCount() <= 1
            ) {
                throw AdminException::conflict('The last active administrator cannot be demoted.');
            }

            if ($role !== $target->role) {
                // Atomic last-admin guard: covers the race where two admins
                // demote/disable each other concurrently after both passed
                // the count check above.
                if ($target->role === Account::ROLE_ADMIN) {
                    if (!$this->accounts->demoteUnlessLastAdmin($id, $role)) {
                        throw AdminException::conflict('The last active administrator cannot be demoted.');
                    }
                } else {
                    $this->accounts->updateRole($id, $role);
                }
                $this->audit($adminId, 'user.role', 'account', $id, [
                    'from' => $target->role,
                    'to' => $role,
                ]);
            }
        }

        if ($displayName !== null) {
            $displayName = trim($displayName);
            if (mb_strlen($displayName) > 80) {
                throw AdminException::invalid('The display name is too long.', ['display_name' => 'At most 80 characters.']);
            }

            $this->accounts->updateDisplayName($id, $displayName === '' ? null : $displayName);
            $this->audit($adminId, 'user.display_name', 'account', $id, []);
        }

        return $this->user($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function disableUser(string $adminId, string $id): array
    {
        $target = $this->requireUser($id);
        if ($id === $adminId) {
            throw AdminException::conflict('You cannot deactivate your own account.');
        }
        if ($target->isDisabled()) {
            return $this->user($id);
        }
        if ($target->role === Account::ROLE_ADMIN && $this->accounts->activeAdminCount() <= 1) {
            throw AdminException::conflict('The last active administrator cannot be deactivated.');
        }

        // Atomic last-admin guard (single conditional UPDATE) closes the
        // demote-vs-disable race between the last two administrators.
        if ($target->role === Account::ROLE_ADMIN) {
            if (!$this->accounts->disableUnlessLastAdmin($id)) {
                throw AdminException::conflict('The last active administrator cannot be deactivated.');
            }
        } else {
            $this->accounts->disable($id);
        }
        // A suspended account must not complete an in-flight email move.
        $this->emailChange?->cancelForAccount($id);
        // Outstanding registration-verification links die with the
        // suspension; a later explicit re-enable can issue a fresh one.
        $this->db->execute('DELETE FROM email_verification WHERE account_id = :id', ['id' => $id]);
        $cancelled = $this->app->queue->cancelBySubject(JobSubject::account($id));
        $revoked = $this->revokeAllCredentials($id);
        $this->audit($adminId, 'user.disable', 'account', $id, [
            'sessions_revoked' => $revoked,
            'jobs_cancelled' => $cancelled,
        ]);

        return $this->user($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function enableUser(string $adminId, string $id): array
    {
        $target = $this->requireUser($id);
        $deletion = $this->app->accountData?->deletionStatus($id);
        if ($deletion !== null && $deletion->state !== AccountDeletion::ACTIVE) {
            throw AdminException::conflict('An account with an active or completed deletion cannot be reactivated.');
        }

        $this->accounts->enable($id);
        $this->audit($adminId, 'user.enable', 'account', $id, [
            'previous_state' => $target->disabledReason,
        ]);

        // Approving a pending registration tells the member their account
        // is live; the mail is deduplicated per disable event so a later
        // suspension/approval cycle notifies again.
        if ($target->isAwaitingRegistration() && $this->mailOutbox !== null) {
            $this->mailOutbox->enqueue(
                MailOutbox::KIND_ACCOUNT_APPROVED,
                $id,
                'approved:' . $id . ':' . (string) $target->disabledAt,
                $target->email,
                'Your account on ' . $this->config->instanceName . ' is approved',
                "Hello " . $target->name() . ",\n\n"
                . "an administrator approved the account @" . $target->handle . " on " . $this->config->instanceUrl . ".\n"
                . "You can sign in now.\n",
            );
        }

        return $this->user($id);
    }

    public function resetPassword(string $adminId, string $id, string $password): int
    {
        $this->requireUser($id);
        $passwordError = PasswordPolicy::error($password);
        if ($passwordError !== null) {
            throw AdminException::invalid($passwordError, [
                'password' => $passwordError,
            ]);
        }

        $this->accounts->updatePasswordHash($id, $this->hasher->hash($password));
        $revoked = $this->revokeAllCredentials($id);
        // A credential reset must also kill everything minted under the old
        // password: outstanding MFA login challenges and any pending
        // email-address change (whose link is already in a possibly hostile
        // mailbox). Without this the old owner of a compromised account
        // keeps a takeover path after the admin "locked" the account. The
        // second factor itself goes too: an attacker who enrolled their own
        // authenticator through a stolen session must not be able to lock
        // the legitimate member out of a freshly reset account.
        if ($this->mfa !== null) {
            $this->mfa->resetForAccount($id);
        } else {
            $this->db->execute('DELETE FROM mfa_pending WHERE account_id = :id', ['id' => $id]);
        }
        $this->emailChange?->cancelForAccount($id);
        $this->audit($adminId, 'user.password', 'account', $id, ['sessions_revoked' => $revoked]);

        return $revoked;
    }

    public function revokeSessions(string $adminId, string $id): int
    {
        $this->requireUser($id);
        $revoked = $this->revokeAllCredentials($id);
        $this->audit($adminId, 'user.sessions', 'account', $id, ['sessions_revoked' => $revoked]);

        return $revoked;
    }

    /**
     * Revokes web sessions, native-PDS sessions and Mastodon OAuth
     * tokens/codes for one account. Shared by disable/reset/revoke so the
     * three paths can never drift apart again.
     */
    private function revokeAllCredentials(string $id): int
    {
        $revoked = $this->sessions->revokeAccount($id);
        $revoked += $this->atprotoSessions->deleteForAccount($id);
        $revoked += $this->mastodonOAuth->revokeAccount($id, Time::format($this->clock->now()));

        return $revoked;
    }

    /**
     * @return array<string, mixed>
     */
    private function user(string $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT a.id, a.handle, a.email, a.pending_email, a.email_verified_at, a.role, a.display_name, a.created_at, a.disabled_at, a.disabled_reason,'
            . ' (SELECT COUNT(*) FROM social_post p WHERE p.author_id = a.id AND p.deleted_at IS NULL) AS post_count,'
            . " (SELECT COUNT(*) FROM social_follower f WHERE f.local_user_id = a.id AND f.state = 'accepted') AS follower_count,"
            . " (SELECT COUNT(*) FROM social_following g WHERE g.local_user_id = a.id AND g.state = 'accepted')"
            . " + (SELECT COUNT(*) FROM social_follower lf WHERE lf.actor_id = :actor_prefix || a.handle AND lf.is_local = 1 AND lf.state = 'accepted') AS following_count"
            . ' FROM account a WHERE a.id = :id',
            ['id' => $id, 'actor_prefix' => rtrim($this->config->instanceUrl, '/') . '/@'],
        );
        if ($row === null) {
            throw AdminException::notFound('This account does not exist.');
        }

        return $this->userRow($row);
    }

    /**
     * Public row shape (also used by the overview's recent-users list).
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function userRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'handle' => (string) $row['handle'],
            'email' => (string) $row['email'],
            'pending_email' => $row['pending_email'] === null ? null : (string) $row['pending_email'],
            'email_verified_at' => $row['email_verified_at'] === null ? null : (string) $row['email_verified_at'],
            'role' => (string) $row['role'],
            'display_name' => $row['display_name'] === null ? null : (string) $row['display_name'],
            'created_at' => (string) $row['created_at'],
            'disabled_at' => $row['disabled_at'] === null ? null : (string) $row['disabled_at'],
            'disabled_reason' => ($row['disabled_reason'] ?? null) === null ? null : (string) $row['disabled_reason'],
            'posts' => (int) ($row['post_count'] ?? 0),
            'followers' => (int) ($row['follower_count'] ?? 0),
            'following' => (int) ($row['following_count'] ?? 0),
        ];
    }

    private function requireUser(string $id): Account
    {
        $account = $this->accounts->find($id);
        if ($account === null) {
            throw AdminException::notFound('This account does not exist.');
        }

        return $account;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function audit(string $actorId, string $action, ?string $targetType, ?string $targetId, array $details): void
    {
        if ($this->record !== null) {
            ($this->record)($actorId, $action, $targetType, $targetId, $details);
        }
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
