<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;

/**
 * One typed route cluster of the community API. Implementations return
 * the response for their routes, or null when no route matches so the
 * facade can try the next cluster — the same fall-through the original
 * sequential route chain had.
 *
 * @internal collaborator of CommunityApiController; not a public API.
 */
interface CommunityRouteHandler
{
    public function handle(Request $request, ?AuthenticatedSession $session, ?string $ip = null): ?Response;
}
