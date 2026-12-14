<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation;

use AlohaSocial\Core\Domain\Federation\BlockedActorPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;

/**
 * Presents the instance moderation policy as the core's blocked-actor port.
 *
 * The core consults this policy on paths of its own (notably outbox
 * backfill, which only this port gates). Without an adapter it defaults to
 * "nobody is blocked", so a suspended or domain-blocked actor could still
 * be imported by backfill while the inbox refused them. The stored policy
 * is the single source: an actor it does not allow is blocked here.
 */
final class ModerationBlockedActorPolicy implements BlockedActorPolicy
{
    public function __construct(
        private readonly StoredModerationPolicy $policy,
    ) {
    }

    public function isBlocked(string $actorId): bool
    {
        return !$this->policy->allowsActor($actorId);
    }
}
