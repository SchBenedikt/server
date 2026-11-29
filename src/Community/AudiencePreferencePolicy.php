<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Post\DirectMessagePolicy;
use AlohaSocial\Core\Domain\Post\QuotePolicy;

/**
 * Enforces a per-recipient audience preference (`dm_policy` or
 * `default_quote_policy`) through the core policy ports.
 *
 * The preference belongs to the recipient of the action — the DM addressee
 * or the quoted author: `everyone` accepts any local actor, `followers`
 * accepts only accounts with an accepted follow edge onto the recipient, and
 * `nobody` accepts none. Accounts without a preference row keep the
 * `everyone` default, matching {@see Preferences::forAccount()}.
 */
final class AudiencePreferencePolicy implements DirectMessagePolicy, QuotePolicy
{
    public function __construct(
        private readonly Preferences $preferences,
        private readonly SocialGraph $graph,
        private readonly string $preferenceKey,
    ) {
    }

    public function allows(string $senderId, string $recipientId): bool
    {
        return match ($this->preferences->forAccount($recipientId)[$this->preferenceKey]) {
            'nobody' => false,
            'followers' => $this->graph->hasAcceptedFollower($recipientId, $senderId),
            default => true,
        };
    }
}
