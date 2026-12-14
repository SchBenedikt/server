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

use function is_array;

/**
 * Discovery surfaces: featured tags, trends, memories and the following list.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityDiscoveryController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/featured-tags') {
            $account = $this->support->account($request, $session, 'account');
            if ($account === null) {
                return $this->support->error(404, 'account_not_found', 'This profile does not exist.');
            }

            return Response::json(['tags' => $this->runtime->community->featuredTags->forAccount($account->id)]);
        }

        if ($method === 'PUT' && $path === '/api/v1/host/featured-tags') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);
            $tags = $body['tags'] ?? [];
            if (!is_array($tags)) {
                return $this->support->error(422, 'validation_failed', 'Hashtags must be a list.');
            }

            return Response::json([
                'tags' => $this->runtime->community->featuredTags->replace($userId, $tags),
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/trends') {
            if (($limited = $this->support->limit($request, $ip, $session)) !== null) {
                return $limited;
            }

            return Response::json($this->runtime->community->trends->trends(
                $this->support->intParam($request, 'days', 7, 1, 30),
                $this->support->intParam($request, 'limit', 10, 1, 25),
            ));
        }

        if ($method === 'GET' && $path === '/api/v1/host/memories') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your memories.');
            }

            return Response::json($this->runtime->community->memories->forAccount($userId));
        }

        if ($method === 'GET' && $path === '/api/v1/host/following') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see the accounts you follow.');
            }

            $rows = $this->runtime->database->fetchAll(
                'SELECT id, actor_id, inbox_url, followed_at, state FROM social_following'
                . ' WHERE local_user_id = :local_user_id ORDER BY followed_at DESC, id DESC',
                ['local_user_id' => $userId],
            );

            return Response::json([
                'following' => array_map(
                    static fn (array $row): array => [
                        'id' => (string) $row['id'],
                        'actor' => (string) $row['actor_id'],
                        'inbox' => (string) $row['inbox_url'],
                        'followed_at' => (string) $row['followed_at'],
                        'state' => (string) $row['state'],
                    ],
                    $rows,
                ),
            ]);
        }

        return null;
    }
}
