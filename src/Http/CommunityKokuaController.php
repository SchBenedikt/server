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
use function trim;

/**
 * Kokua help-board entries: list, create, read, status, delete and help offers.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityKokuaController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/kokua') {
            return Response::json($this->runtime->community->kokua->page(
                $userId,
                trim((string) ($request->queryParam('kind') ?? 'all')),
                trim((string) ($request->queryParam('category') ?? 'all')),
                trim((string) ($request->queryParam('state') ?? 'open')),
                $this->support->intParam($request, 'limit', 30, 1, 50),
                $this->support->intParam($request, 'offset', 0, 0, 10_000),
                $isAdmin,
            ));
        }

        if ($method === 'POST' && $path === '/api/v1/host/kokua') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in to ask for or offer help.');
            }

            return Response::json([
                'kokua' => $this->runtime->community->kokua->create($userId, $this->support->jsonBody($request)),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/kokua/([^/]+)$#', $path, $matches) === 1 && $method === 'GET') {
            $entry = $this->runtime->community->kokua->find(rawurldecode($matches[1]), $userId, $isAdmin);
            if ($entry === null) {
                return $this->support->error(404, 'not_found', 'This Kokua does not exist.');
            }

            return Response::json(['kokua' => $entry]);
        }

        if (preg_match('#^/api/v1/host/kokua/([^/]+)$#', $path, $matches) === 1 && $method === 'PATCH') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'kokua' => $this->runtime->community->kokua->setStatus(
                    rawurldecode($matches[1]),
                    $userId,
                    $body['status'] ?? null,
                ),
            ]);
        }

        if (preg_match('#^/api/v1/host/kokua/([^/]+)$#', $path, $matches) === 1 && $method === 'DELETE') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $this->runtime->community->kokua->delete(rawurldecode($matches[1]), $userId);

            return Response::json(['deleted' => true]);
        }

        if (preg_match('#^/api/v1/host/kokua/([^/]+)/help$#', $path, $matches) === 1 && $method === 'POST') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in to offer help.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'kokua' => $this->runtime->community->kokua->help(
                    rawurldecode($matches[1]),
                    $userId,
                    $body['message'] ?? null,
                ),
            ]);
        }

        if (preg_match('#^/api/v1/host/kokua/([^/]+)/help$#', $path, $matches) === 1 && $method === 'DELETE') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'kokua' => $this->runtime->community->kokua->withdrawHelp(rawurldecode($matches[1]), $userId),
            ]);
        }

        return null;
    }
}
