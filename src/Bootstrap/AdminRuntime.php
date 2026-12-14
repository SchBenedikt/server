<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Server\Admin\AdminService;
use AlohaSocial\Server\Community\InstancePages;

/**
 * The administration slice of the runtime assembly: the admin API
 * service (which decomposes into the Admin* domain services) and the
 * instance-pages store it shares with the public pages surface.
 *
 * Grouped out of the flat {@see Runtime} bag (same pattern as
 * {@see FederationRuntime}, {@see AccountsRuntime},
 * {@see CommunityRuntime}, {@see MailRuntime} and
 * {@see RecommendationRuntime}) so consumers depend on a typed
 * administration surface via `$runtime->administration`.
 */
final readonly class AdminRuntime
{
    public function __construct(
        public AdminService $service,
        public InstancePages $instancePages,
    ) {
    }
}
