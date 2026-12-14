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

use function array_key_exists;
use function is_string;
use function preg_match;
use function rawurldecode;
use function trim;

/**
 * Owner-scoped media collections and their items.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityCollectionsController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/collections') {
            $account = $this->support->account($request, $session, 'account');
            if ($account === null) {
                return $this->support->error(404, 'account_not_found', 'This profile does not exist.');
            }

            $owner = $account->id === $userId;

            return Response::json([
                'collections' => $this->runtime->community->collections->forAccount($account->id, $owner, $userId),
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/collection') {
            $id = trim((string) ($request->queryParam('id') ?? ''));
            if ($id === '') {
                return $this->support->error(422, 'validation_failed', 'The collection ID is missing.');
            }

            $collection = $this->runtime->community->collections->find($id, $userId);
            if ($collection === null) {
                return $this->support->error(404, 'not_found', 'This collection does not exist.');
            }

            return Response::json(['collection' => $collection]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/collections') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'collection' => $this->runtime->community->collections->create(
                    $userId,
                    $body['title'] ?? null,
                    $body['description'] ?? '',
                    $body['is_public'] ?? true,
                ),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/collections/([^/]+)$#', $path, $matches) === 1
            && in_array($method, ['PATCH', 'DELETE'], true)
        ) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $id = rawurldecode($matches[1]);
            if ($method === 'DELETE') {
                $this->runtime->community->collections->delete($id, $userId);

                return Response::json(['deleted' => true]);
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'collection' => $this->runtime->community->collections->update(
                    $id,
                    $userId,
                    $body['title'] ?? null,
                    $body['description'] ?? null,
                    array_key_exists('is_public', $body) ? $body['is_public'] : null,
                ),
            ]);
        }

        if (preg_match('#^/api/v1/host/collections/([^/]+)/items$#', $path, $matches) === 1 && $method === 'POST') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);
            $postId = is_string($body['post_id'] ?? null) ? trim($body['post_id']) : '';
            if ($postId === '') {
                return $this->support->error(422, 'validation_failed', 'The post is missing.', ['post_id' => 'Please choose a post.']);
            }

            return Response::json([
                'collection' => $this->runtime->community->collections->addItem(rawurldecode($matches[1]), $userId, $postId),
            ]);
        }

        if (preg_match('#^/api/v1/host/collections/([^/]+)/items/([^/]+)$#', $path, $matches) === 1
            && $method === 'DELETE'
        ) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'collection' => $this->runtime->community->collections->removeItem(
                    rawurldecode($matches[1]),
                    $userId,
                    rawurldecode($matches[2]),
                ),
            ]);
        }

        return null;
    }
}
