<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Post\DirectMessagePolicy;

/**
 * Enforces the recipient's `dm_policy` account preference on direct posts.
 *
 * The preference is per recipient: `everyone` accepts any local sender,
 * `followers` accepts only accounts that follow the recipient, and `nobody`
 * accepts none. Accounts without a preference row keep the `everyone`
 * default, matching {@see Preferences::forAccount()}.
 */
final class DirectMessagePolicyAdapter implements DirectMessagePolicy
{
    public function __construct(
        private readonly Preferences $preferences,
        private readonly SocialGraph $graph,
    ) {
    }

    public function allows(string $senderId, string $recipientId): bool
    {
        return match ($this->preferences->forAccount($recipientId)['dm_policy']) {
            'nobody' => false,
            'followers' => $this->graph->hasAcceptedFollower($recipientId, $senderId),
            default => true,
        };
    }
}
