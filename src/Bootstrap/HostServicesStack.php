<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Server\Accounts\EmailChangeService;
use AlohaSocial\Server\Accounts\EmailVerificationService;
use AlohaSocial\Server\Accounts\Invitations;
use AlohaSocial\Server\Auth\MfaService;
use AlohaSocial\Server\Community\Imports;
use AlohaSocial\Server\Community\InstancePages;
use AlohaSocial\Server\Auth\PasswordHasher;
use AlohaSocial\Server\Auth\SessionManager;
use AlohaSocial\Server\Interactions\PostInteractions;
use AlohaSocial\Server\Mail\MailOutbox;
use AlohaSocial\Server\Mail\Mailer;

final readonly class HostServicesStack
{
    public function __construct(
        public Mailer $mailer,
        public PasswordHasher $passwordHasher,
        public MailOutbox $mailOutbox,
        public EmailVerificationService $emailVerification,
        public Invitations $invitations,
        public EmailChangeService $emailChange,
        public SessionManager $sessions,
        public MfaService $mfa,
        public PostInteractions $interactions,
        public InstancePages $instancePages,
        public Imports $imports,
        public AdminRuntime $adminRuntime,
        public RecommendationRuntime $recommendationRuntime,
        public MailRuntime $mailRuntime,
        public AccountsRuntime $accountsRuntime,
    ) {
    }
}