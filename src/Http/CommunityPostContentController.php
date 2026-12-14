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
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;

use function is_string;
use function preg_match;
use function rawurldecode;
use function trim;

/**
 * Own post content lifecycle: revisions, drafts, archives, follow requests and profile pins.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityPostContentController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/post-revisions') {
            $postId = trim((string) ($request->queryParam('id') ?? ''));
            if ($postId === '') {
                return $this->support->error(422, 'validation_failed', 'The post ID is missing.');
            }

            try {
                $post = $this->runtime->app->posts->getVisible($postId, $userId);
            } catch (PostNotFoundException) {
                return $this->support->error(404, 'post_not_found', 'This post is not available.');
            }

            return Response::json([
                'post_id' => $post->id,
                'current_revision' => $post->revision,
                'current' => [
                    'content' => $post->content,
                    'content_warning' => $post->contentWarning,
                    'visibility' => $post->visibility->value,
                    'edited_at' => $post->editedAt === null ? null : \AlohaSocial\Core\Support\Time::format($post->editedAt),
                ],
                'revisions' => array_map(
                    static fn ($revision): array => $revision->toArray(),
                    $this->runtime->postRevisions->forPost($post->id),
                ),
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/drafts') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your drafts.');
            }

            return Response::json(['drafts' => $this->runtime->community->drafts->forAccount($userId)]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/drafts') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'draft' => $this->runtime->community->drafts->save($userId, $this->support->jsonBody($request)),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/drafts/([^/]+)$#', $path, $matches) === 1 && $method === 'DELETE') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'draft' => $this->runtime->community->drafts->delete(rawurldecode($matches[1]), $userId),
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/archived') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your archive.');
            }

            return Response::json(['archived' => $this->runtime->community->archives->forAccount($userId)]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/archived') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);
            $postId = is_string($body['post_id'] ?? null) ? $body['post_id'] : '';

            return Response::json([
                'archived' => $this->runtime->community->archives->archive($userId, $postId),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/archived/([^/]+)$#', $path, $matches) === 1 && $method === 'DELETE') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'archived' => $this->runtime->community->archives->restore($userId, rawurldecode($matches[1])),
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/follow-requests') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see follow requests.');
            }

            return Response::json([
                'requests' => $this->runtime->community->followRequests->forAccount($userId),
                'locked' => (bool) $this->runtime->community->preferences->forAccount($userId)['locked'],
            ]);
        }

        if (preg_match('#^/api/v1/host/follow-requests/([^/]+)/(accept|reject)$#', $path, $matches) === 1
            && $method === 'POST'
        ) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $requestId = rawurldecode($matches[1]);
            $request = $matches[2] === 'accept'
                ? $this->runtime->community->followRequests->accept($requestId, $userId)
                : $this->runtime->community->followRequests->reject($requestId, $userId);

            return Response::json(['request' => $request]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/pinned') {
            $account = $this->support->account($request, $session, 'account');
            if ($account === null) {
                return $this->support->error(404, 'not_found', 'This account does not exist.');
            }

            return Response::json([
                'account_id' => $account->id,
                'pins' => $this->runtime->community->pinnedPosts->idsFor($account->id),
            ]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/pinned') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'pin' => $this->runtime->community->pinnedPosts->pin(
                    $userId,
                    is_string($body['post_id'] ?? null) ? $body['post_id'] : '',
                ),
            ], 201);
        }

        if (preg_match('#^/api/v1/host/pinned/([^/]+)$#', $path, $matches) === 1 && $method === 'DELETE') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'pin' => $this->runtime->community->pinnedPosts->unpin($userId, rawurldecode($matches[1])),
            ]);
        }

        return null;
    }
}
