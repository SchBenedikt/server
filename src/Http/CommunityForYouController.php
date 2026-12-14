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

use function array_values;
use function is_array;
use function is_string;

/**
 * For You recommendation feedback, impressions, trending and the personal timeline.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityForYouController implements CommunityRouteHandler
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

        if ($method === 'POST' && $path === '/api/v1/host/for-you/feedback') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'feedback' => $this->runtime->recommendation->forYou->setFeedback(
                    $userId,
                    is_string($body['post_id'] ?? null) ? $body['post_id'] : '',
                    is_string($body['kind'] ?? null) ? $body['kind'] : '',
                ),
            ], 201);
        }

        if ($method === 'POST' && $path === '/api/v1/host/for-you/impressions') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            if (($limited = $this->support->limit($request, $ip, $session)) !== null) {
                return $limited;
            }
            $body = $this->support->jsonBody($request);
            $impressions = is_array($body['impressions'] ?? null) ? $body['impressions'] : [];

            return Response::json([
                'recorded' => $this->runtime->recommendation->forYou->recordImpressions(
                    $userId,
                    array_values($impressions),
                ),
            ], 202);
        }

        if ($method === 'GET' && $path === '/api/v1/host/trending') {
            if (($limited = $this->support->limit($request, $ip, $session)) !== null) {
                return $limited;
            }

            return Response::json($this->runtime->recommendation->forYou->trending(
                $this->support->intParam($request, 'limit', 20, 1, 40),
                $this->support->intParam($request, 'offset', 0, 0, 10_000),
                $this->support->cursorParam($request),
            ));
        }

        if ($method === 'GET' && $path === '/api/v1/host/for-you') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your personal timeline.');
            }

            return Response::json(
                $this->runtime->recommendation->forYou->page(
                    $userId,
                    $this->support->intParam($request, 'limit', 20, 1, 40),
                    $this->support->cursorParam($request),
                ),
            );
        }

        return null;
    }
}
