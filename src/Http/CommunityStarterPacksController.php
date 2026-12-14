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
 * Starter packs and their membership management.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityStarterPacksController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/starter-packs') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see starter packs.');
            }

            return Response::json([
                'mine' => $this->runtime->community->starterPacks->forAccount($userId),
                'discover' => $this->runtime->community->starterPacks->discover($userId),
            ]);
        }

        if (preg_match('#^/api/v1/host/starter-packs/([^/]+)/members/([^/]+)$#', $path, $matches) === 1
            && $method === 'DELETE'
        ) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'starter_pack' => $this->runtime->community->starterPacks->removeMember(
                    rawurldecode($matches[1]),
                    $userId,
                    rawurldecode($matches[2]),
                ),
            ]);
        }

        if (preg_match('#^/api/v1/host/starter-packs/([^/]+)/members$#', $path, $matches) === 1
            && $method === 'POST'
        ) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            if (($limited = $this->support->limit($request, $ip, $session)) !== null) {
                return $limited;
            }
            $body = $this->support->jsonBody($request);

            return Response::json([
                'starter_pack' => $this->runtime->community->starterPacks->addMember(
                    rawurldecode($matches[1]),
                    $userId,
                    $body['member'] ?? null,
                ),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/starter-packs/([^/]+)$#', $path, $matches) === 1) {
            $packId = rawurldecode($matches[1]);
            if ($method === 'GET') {
                $pack = $this->runtime->community->starterPacks->find($packId);
                if ($pack === null) {
                    return $this->support->error(404, 'not_found', 'This starter pack does not exist.');
                }

                return Response::json(['starter_pack' => $pack]);
            }

            if (in_array($method, ['PATCH', 'DELETE'], true)) {
                if ($userId === null) {
                    return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
                }
                if ($method === 'DELETE') {
                    $this->runtime->community->starterPacks->delete($packId, $userId);

                    return Response::json(['deleted' => true]);
                }

                $body = $this->support->jsonBody($request);

                return Response::json([
                    'starter_pack' => $this->runtime->community->starterPacks->update(
                        $packId,
                        $userId,
                        $body['title'] ?? null,
                        $body['description'] ?? null,
                    ),
                ]);
            }
        }

        if ($method === 'POST' && $path === '/api/v1/host/starter-packs') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            if (($limited = $this->support->limit($request, $ip, $session)) !== null) {
                return $limited;
            }
            $body = $this->support->jsonBody($request);

            return Response::json([
                'starter_pack' => $this->runtime->community->starterPacks->create(
                    $userId,
                    $body['title'] ?? null,
                    $body['description'] ?? '',
                ),
            ], 201);
        }

        return null;
    }
}
