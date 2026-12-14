<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Server\Admin\AllowListModerationActions;
use AlohaSocial\Server\Federation\RemoteDirectory;
use AlohaSocial\Server\Support\RuntimeLogger;

final readonly class HttpStack
{
    public function __construct(
        public RuntimeLogger $logger,
        public HttpClient $httpClient,
        public HostResolver $hostResolver,
        public FederationTargetGuard $targetGuard,
        public RemoteDirectory $remoteDirectory,
        public AllowListModerationActions $moderationActions,
        public StoredModerationPolicy $moderationPolicy,
    ) {
    }
}