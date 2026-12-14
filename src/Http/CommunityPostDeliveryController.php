<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Federation\ActivityPubDeliveryStatus;

use function preg_match;
use function rawurldecode;

/**
 * ActivityPub delivery status and retry for the author's own posts.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityPostDeliveryController implements CommunityRouteHandler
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

        if (preg_match('#^/api/v1/host/posts/([^/]+)/activitypub-delivery(?:/(retry))?$#', $path, $matches) === 1
            && in_array($method, ['GET', 'POST'], true)
        ) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to view delivery status.');
            }
            $retryAfter = $this->runtime->rateLimiter->attempt(
                'host.activitypub_delivery.' . strtolower($method),
                $userId,
                $method === 'POST' ? 10 : 60,
                60,
            );
            if ($retryAfter !== null) {
                return Response::json([
                    'error' => ['code' => 'rate_limited', 'message' => 'Wait before checking or retrying delivery again.'],
                ], 429, ['Retry-After' => (string) $retryAfter]);
            }
            $postId = rawurldecode($matches[1]);
            try {
                $post = $this->runtime->app->posts->get($postId);
            } catch (PostNotFoundException) {
                return $this->support->error(404, 'not_found', 'This post is not available.');
            }
            if ($post->authorId !== $userId) {
                return $this->support->error(404, 'not_found', 'This post is not available.');
            }
            $delivery = new ActivityPubDeliveryStatus(
                $this->runtime->database,
                new ActivityFactory($this->runtime->config->coreConfig()),
                $this->runtime->clock,
            );
            if ($method === 'POST' && ($matches[2] ?? '') === 'retry') {
                $retried = $delivery->retry($userId, $postId);

                return Response::json(['retried' => $retried] + $delivery->forPost($userId, $postId));
            }
            if ($method === 'GET' && ($matches[2] ?? '') === '') {
                return Response::json($delivery->forPost($userId, $postId));
            }
        }

        return null;
    }
}
