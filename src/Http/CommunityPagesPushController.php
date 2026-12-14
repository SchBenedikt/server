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
use function preg_match;
use function rawurldecode;

/**
 * Host pages and Web Push subscription management.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityPagesPushController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/pages') {
            return Response::json(['pages' => $this->runtime->administration->instancePages->published()]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/push/vapid-key') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to use push notifications.');
            }

            return Response::json(['key' => $this->runtime->mail->pushSubscriptions->vapidPublicKey()]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/push/subscriptions') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to manage push subscriptions.');
            }

            return Response::json(['subscriptions' => $this->runtime->mail->pushSubscriptions->subscriptionsFor($userId)]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/push/subscriptions') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to use push notifications.');
            }

            $body = $this->support->jsonBody($request);
            $keys = is_array($body['keys'] ?? null) ? $body['keys'] : [];

            return Response::json([
                'subscription' => $this->runtime->mail->pushSubscriptions->subscribe(
                    $userId,
                    $body['endpoint'] ?? null,
                    $keys['p256dh'] ?? null,
                    $keys['auth'] ?? null,
                ),
            ], 201);
        }

        if ($method === 'DELETE' && $path === '/api/v1/host/push/subscriptions') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to manage push subscriptions.');
            }

            $body = $this->support->jsonBody($request);
            $removed = $this->runtime->mail->pushSubscriptions->unsubscribe(
                $userId,
                $body['endpoint'] ?? null,
            );

            return Response::json(['removed' => $removed]);
        }

        if ($method === 'GET' && preg_match('#^/api/v1/host/pages/([^/]+)$#', $path, $matches) === 1) {
            $page = $this->runtime->administration->instancePages->find(rawurldecode($matches[1]));
            if ($page === null) {
                return $this->support->error(404, 'not_found', 'This page does not exist.');
            }

            return Response::json(['page' => $page]);
        }

        return null;
    }
}
