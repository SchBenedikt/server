<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Platform\Moderation\AdminAuthorization;
use AlohaSocial\Server\Accounts\AccountRepository;

/**
 * The core's moderator question, answered from host account roles.
 *
 * The port has a single method, so administrators count as moderators too —
 * the same superset the host admin gate applies. Unknown, remote or disabled
 * accounts are refused (fail-closed), and there is no cache: a role change
 * by an administrator takes effect on the next moderation action. Host-side
 * report rules (assignment, appeals) stay host rules; this adapter only
 * unlocks the core services' gates.
 */
final class AccountRoleAuthorization implements AdminAuthorization
{
    public function __construct(
        private readonly AccountRepository $accounts,
    ) {
    }

    public function isModerator(string $userId): bool
    {
        $account = $this->accounts->find($userId);

        return $account !== null
            && !$account->isDisabled()
            && ($account->isAdmin() || $account->isModerator());
    }
}
