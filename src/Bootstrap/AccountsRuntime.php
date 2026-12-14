<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Server\Accounts\AccountDirectory;
use AlohaSocial\Server\Accounts\AccountErasureCleanup;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Accounts\EmailChangeService;
use AlohaSocial\Server\Accounts\EmailVerificationService;
use AlohaSocial\Server\Accounts\Invitations;
use AlohaSocial\Server\Accounts\RegistrationService;
use AlohaSocial\Server\Auth\LoginThrottle;
use AlohaSocial\Server\Auth\MfaService;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\PasswordResetService;
use AlohaSocial\Server\Auth\SessionManager;

/**
 * The account/auth slice of the runtime assembly: account repository
 * and directory, registration and invitations, email verification and
 * change, sessions, MFA, login throttling and password reset.
 *
 * Grouped out of the flat {@see Runtime} bag (same pattern as
 * {@see FederationRuntime}) so consumers depend on a typed account/auth
 * surface via `$runtime->accountsAuth`.
 */
final readonly class AccountsRuntime
{
    public function __construct(
        public AccountRepository $accounts,
        public AccountErasureCleanup $accountErasureCleanup,
        public AccountDirectory $directory,
        public RegistrationService $registration,
        public Invitations $invitations,
        public EmailVerificationService $emailVerification,
        public EmailChangeService $emailChange,
        public SessionManager $sessions,
        public MfaService $mfa,
        public LoginThrottle $throttle,
        public PasswordHasher $passwordHasher,
        public PasswordResetService $passwordReset,
    ) {
    }
}
