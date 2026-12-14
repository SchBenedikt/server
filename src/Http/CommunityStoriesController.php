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

use function array_filter;
use function array_values;
use function is_array;
use function preg_match;
use function rawurldecode;

/**
 * Ephemeral stories: publish, read, background media, delete and seen receipts.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityStoriesController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/stories') {
            if (($limited = $this->support->limit($request, $ip, $session)) !== null) {
                return $limited;
            }
            if ($userId === null) {
                return Response::json(['stories' => [], 'groups' => []]);
            }

            return Response::json($this->runtime->community->stories->active($userId));
        }

        if ($method === 'POST' && $path === '/api/v1/host/stories') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'story' => $this->runtime->community->stories->create(
                    $userId,
                    $body['content'] ?? null,
                    $body['background'] ?? null,
                ),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/stories/([^/]+)/background$#', $path, $matches) === 1 && $method === 'GET') {
            $story = $this->runtime->community->stories->find(rawurldecode($matches[1]));
            if ($story === null) {
                return $this->support->error(404, 'not_found', 'This story no longer exists.');
            }

            return new Response(200, [
                'Content-Type' => 'image/svg+xml; charset=utf-8',
                'Cache-Control' => 'private, max-age=3600',
            ], $this->runtime->community->stories->backgroundSvg((string) $story['background']));
        }

        if (preg_match('#^/api/v1/host/stories/([^/]+)$#', $path, $matches) === 1 && $method === 'DELETE') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $this->runtime->community->stories->delete(rawurldecode($matches[1]), $userId);

            return Response::json(['deleted' => true]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/stories/seen') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);
            $ids = is_array($body['ids'] ?? null)
                ? array_values(array_filter($body['ids'], 'is_string'))
                : [];

            return Response::json([
                'seen' => $this->runtime->community->stories->markSeen($userId, $ids),
            ]);
        }

        return null;
    }
}
