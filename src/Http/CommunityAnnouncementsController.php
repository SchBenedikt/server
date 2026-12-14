<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;

use function preg_match;
use function rawurldecode;

/**
 * Host announcements: public list, admin management and targeted reads.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityAnnouncementsController implements CommunityRouteHandler
{
    public function __construct(
        private readonly Runtime $runtime,
        private readonly CommunityRequestSupport $support,
    ) {
    }

    public function handle(Request $request, ?AuthenticatedSession $session, ?string $ip = null): ?Response
    {
        $path = $request->path;
        $method = $request->method;
        $userId = $session?->userId();
        $isAdmin = $session?->account?->isAdmin() === true;

        if ($method === 'GET' && $path === '/api/v1/host/announcements') {
            if ($request->queryParam('all') === '1') {
                if (!$isAdmin) {
                    return $this->support->error(403, 'admin_required', 'This list is reserved for the administration.');
                }

                return Response::json(['announcements' => $this->runtime->community->announcements->all()]);
            }

            return Response::json(['announcements' => $this->runtime->community->announcements->active()]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/announcements') {
            if (!$isAdmin) {
                return $this->support->error(403, 'admin_required', 'Only the administration can write announcements.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'announcement' => $this->runtime->community->announcements->create(
                    (string) $userId,
                    $body['content'] ?? null,
                    $body['expires_at'] ?? null,
                ),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/announcements/([^/]+)$#', $path, $matches) === 1
            && in_array($method, ['PATCH', 'DELETE'], true)
        ) {
            if (!$isAdmin) {
                return $this->support->error(403, 'admin_required', 'Only the administration can change announcements.');
            }

            $id = rawurldecode($matches[1]);
            if ($method === 'DELETE') {
                $this->runtime->community->announcements->delete($id);

                return Response::json(['deleted' => true]);
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'announcement' => $this->runtime->community->announcements->update(
                    $id,
                    $body['content'] ?? null,
                    $body['active'] ?? null,
                    $body['expires_at'] ?? null,
                ),
            ]);
        }

        return null;
    }
}
