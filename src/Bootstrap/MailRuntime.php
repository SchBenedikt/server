<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Server\Mail\Mailer;
use AlohaSocial\Server\Mail\MailOutbox;
use AlohaSocial\Server\Push\PushSender;
use AlohaSocial\Server\Push\PushService;

/**
 * The transactional-mail and Web Push slice of the runtime assembly:
 * the mail transport, the durable outbox, push subscriptions and the
 * push sender.
 *
 * Grouped out of the flat {@see Runtime} bag (same pattern as
 * {@see FederationRuntime}, {@see AccountsRuntime} and
 * {@see CommunityRuntime}) so consumers depend on a typed mail/push
 * surface via `$runtime->mail`.
 */
final readonly class MailRuntime
{
    public function __construct(
        public Mailer $mailer,
        public MailOutbox $mailOutbox,
        public PushService $pushSubscriptions,
        public PushSender $pushSender,
    ) {
    }
}
