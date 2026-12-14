<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Domain\Atproto\AtprotoInteractionRecord;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoInteractionRejectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\Atproto\AtprotoPublishDisabledException;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Federation\RemoteReplyException;
use AlohaSocial\Server\Interactions\AtprotoRemoteInteractions;
use InvalidArgumentException;
use Throwable;

/**
 * Post interaction interceptions ahead of the core kernel: replies to
 * remote posts (host-side parent resolution + delivery), and like/boost
 * triage across AT Protocol records, cached remote ActivityPub posts
 * and local posts.
 *
 * Extracted from FrontController's dispatch; routing, auth and CSRF stay
 * in the facade, which delegates matching paths here before the
 * sub-controllers. Remote presentation helpers live in
 * {@see HostApisController} and are reused from there.
 */
final class InteractionsController
{
    private ?string $requestId = null;

    public function __construct(
        private readonly Runtime $runtime,
        private readonly HostApisController $hostApis,
    ) {
    }

    /**
     * Handles remote replies and like/boost interceptions, or returns
     * null when the request is none of those.
     */
    public function handle(Request $request, ?string $userId): ?Response
    {
        $requestId = $request->attribute('request_id');
        $this->requestId = is_string($requestId) ? $requestId : null;

        // The core validates a reply target against its local post table. A
        // remote inReplyTo therefore needs the host path, which stores the
        // post first and retargets its already queued Create atomically.
        if ($request->method === 'POST' && $request->path === '/api/v1/posts') {
            $replyBody = json_decode($request->body, true);
            if (is_array($replyBody)
                && is_string($replyBody['in_reply_to_id'] ?? null)
                && preg_match('#^(https?://|at://)#i', trim($replyBody['in_reply_to_id'])) === 1
            ) {
                return $this->remoteReply($request, $userId);
            }
        }

        return $this->boost($request, $userId) ?? $this->like($request, $userId);
    }

    private function boost(Request $request, ?string $userId): ?Response
    {
        if (preg_match('#^/api/v1/posts/([^/]+)/boost$#', $request->path, $matches) === 1
            && in_array($request->method, ['POST', 'DELETE'], true)
        ) {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $rateLimited = $this->enforceIdentityRateLimit('host.post_boost', $userId, 60, 60);
            if ($rateLimited !== null) {
                return $rateLimited;
            }

            $postId = rawurldecode($matches[1]);
            $interactionBody = json_decode($request->body, true);
            $accountDid = is_array($interactionBody) && is_string($interactionBody['account_did'] ?? null)
                ? trim($interactionBody['account_did'])
                : null;
            if ($accountDid === '') {
                $accountDid = null;
            }
            $accountDid ??= $this->runtime->community->preferences->forAccount($userId)['mirror_atproto_account_did'];
            if (AtprotoRemoteInteractions::supports($postId)) {
                if ($this->runtime->federation->atprotoRemoteInteractions === null) {
                    return $this->apiError(503, 'atproto_interactions_not_configured', 'AT Protocol interactions are not available.');
                }

                try {
                    $this->runtime->federation->atprotoRemoteInteractions->change(
                        $userId,
                        $postId,
                        AtprotoInteractionRecord::REPOST,
                        $request->method === 'POST',
                        $accountDid,
                    );

                    return Response::json(['ok' => true]);
                } catch (AtprotoInteractionRejectedException $exception) {
                    return $this->hostApis->atprotoInteractionError($exception);
                } catch (AtprotoAccountNotConnectedException) {
                    return $this->hostApis->atprotoInteractionAccountError();
                } catch (AtprotoPublishDisabledException | AtprotoNotConfiguredException) {
                    return $this->apiError(503, 'atproto_interactions_not_configured', 'AT Protocol interactions are not available.');
                } catch (Throwable) {
                    return $this->apiError(502, 'atproto_interaction_failed', 'The AT Protocol interaction could not be published.');
                }
            }

            if ($this->hostApis->isRemoteObjectTarget($postId)) {
                $reactions = $this->runtime->app->reactions;
                if ($reactions === null) {
                    return $this->apiError(503, 'remote_reactions_not_configured', 'Remote post interactions are not available.');
                }

                try {
                    // A public post may be boosted from discovery, even when
                    // its author is not followed. The host service keeps the
                    // signed Announce and resolves the inbox itself.
                    $objectId = $this->hostApis->remoteObjectId($postId);
                    $interaction = $request->method === 'POST'
                        ? $this->runtime->federation->remoteReactions->boost($userId, $objectId)
                        : $this->runtime->federation->remoteReactions->unboost($userId, $objectId);

                    return Response::json([
                        'interaction' => $this->hostApis->remoteInteractionWithCounts($interaction, $objectId),
                    ]);
                } catch (ReactionException $exception) {
                    [$status, $code, $message] = match ($exception->reason) {
                        'remote_post_not_found' => [404, 'not_found', 'Status not found.'],
                        'remote_post_not_followed' => [403, 'follow_required', $exception->getMessage()],
                        'blocked_actor' => [403, 'blocked_actor', $exception->getMessage()],
                        'authorization_unavailable' => [503, 'authorization_unavailable', 'Remote interaction authorization is temporarily unavailable.'],
                        'remote_delivery_unreachable', 'remote_post_unreachable' => [502, $exception->reason, $exception->getMessage()],
                        default => [422, $exception->reason, $exception->getMessage()],
                    };

                    return $this->apiError($status, $code, $message);
                }
            }

            $boosts = $this->runtime->app->boosts;
            if ($boosts === null) {
                return $this->apiError(503, 'boosts_not_configured', 'Post boosts are not available.');
            }

            try {
                $atprotoMirror = null;
                if ($request->method === 'POST') {
                    $boosts->boost($userId, $postId);
                    $atprotoMirror = $this->runtime->interactions->mirrorBoost($userId, $postId, true, $accountDid);
                } else {
                    $boosts->unboost($userId, $postId);
                    $atprotoMirror = $this->runtime->interactions->mirrorBoost($userId, $postId, false, $accountDid);
                }
            } catch (PostNotFoundException) {
                return $this->apiError(404, 'post_not_found', 'This post is not available.');
            } catch (ValidationException $exception) {
                return $this->apiError(422, 'validation_failed', $exception->getMessage());
            }

            return Response::json($atprotoMirror === null
                ? ['ok' => true]
                : ['ok' => true, 'atproto_mirror' => $atprotoMirror]);
        }

        return null;
    }

    private function like(Request $request, ?string $userId): ?Response
    {
        if (preg_match('#^/api/v1/posts/([^/]+)/like$#', $request->path, $matches) === 1
            && in_array($request->method, ['POST', 'DELETE'], true)
        ) {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $rateLimited = $this->enforceIdentityRateLimit('host.post_like', $userId, 60, 60);
            if ($rateLimited !== null) {
                return $rateLimited;
            }

            $postId = rawurldecode($matches[1]);
            $interactionBody = json_decode($request->body, true);
            $accountDid = is_array($interactionBody) && is_string($interactionBody['account_did'] ?? null)
                ? trim($interactionBody['account_did'])
                : null;
            if ($accountDid === '') {
                $accountDid = null;
            }
            $accountDid ??= $this->runtime->community->preferences->forAccount($userId)['mirror_atproto_account_did'];
            if (AtprotoRemoteInteractions::supports($postId)) {
                if ($this->runtime->federation->atprotoRemoteInteractions === null) {
                    return $this->apiError(503, 'atproto_interactions_not_configured', 'AT Protocol interactions are not available.');
                }

                try {
                    $result = $this->runtime->federation->atprotoRemoteInteractions->change(
                        $userId,
                        $postId,
                        AtprotoInteractionRecord::LIKE,
                        $request->method === 'POST',
                        $accountDid,
                    );

                    return Response::json($result);
                } catch (AtprotoInteractionRejectedException $exception) {
                    return $this->hostApis->atprotoInteractionError($exception);
                } catch (AtprotoAccountNotConnectedException) {
                    return $this->hostApis->atprotoInteractionAccountError();
                } catch (AtprotoPublishDisabledException | AtprotoNotConfiguredException) {
                    return $this->apiError(503, 'atproto_interactions_not_configured', 'AT Protocol interactions are not available.');
                } catch (Throwable) {
                    return $this->apiError(502, 'atproto_interaction_failed', 'The AT Protocol interaction could not be published.');
                }
            }

            if ($this->hostApis->isRemoteObjectTarget($postId)) {
                $reactions = $this->runtime->app->reactions;
                if ($reactions === null) {
                    return $this->apiError(503, 'remote_reactions_not_configured', 'Remote post reactions are not available.');
                }

                try {
                    $objectId = $this->hostApis->remoteObjectId($postId);
                    $interaction = $request->method === 'POST'
                        ? $this->runtime->federation->remoteReactions->like($userId, $objectId)
                        : $this->runtime->federation->remoteReactions->unlike($userId, $objectId);

                    return Response::json([
                        'interaction' => $this->hostApis->remoteInteractionWithCounts($interaction, $objectId),
                    ]);
                } catch (ReactionException $exception) {
                    [$status, $code, $message] = match ($exception->reason) {
                        'remote_post_not_found' => [404, 'not_found', 'Status not found.'],
                        'remote_post_not_followed' => [403, 'follow_required', $exception->getMessage()],
                        'blocked_actor' => [403, 'blocked_actor', $exception->getMessage()],
                        'authorization_unavailable' => [503, 'authorization_unavailable', 'Remote interaction authorization is temporarily unavailable.'],
                        'remote_delivery_unreachable', 'remote_post_unreachable' => [502, $exception->reason, $exception->getMessage()],
                        default => [422, $exception->reason, $exception->getMessage()],
                    };

                    return $this->apiError($status, $code, $message);
                }
            }

            try {
                $interaction = $request->method === 'POST'
                    ? $this->runtime->interactions->like($userId, $postId, $accountDid)
                    : $this->runtime->interactions->unlike($userId, $postId, $accountDid);
            } catch (PostNotFoundException) {
                return $this->apiError(404, 'post_not_found', 'This post is not available.');
            }

            return Response::json(['interaction' => $interaction]);
        }

        return null;
    }

    /**
     * A reply whose parent lives on another server.
     *
     * The input contract mirrors the core's POST /api/v1/posts, so the UI and
     * native clients keep sending the same body; only the parent resolution
     * differs. Nothing is written when the remote author's inbox cannot be
     * resolved, which keeps a comment from existing locally without reaching
     * the conversation it belongs to.
     */
    private function remoteReply(Request $request, ?string $userId): Response
    {
        if ($userId === null) {
            return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
        }

        $limited = $this->enforceIdentityRateLimit('host.remote_reply', $userId, 30, 60);
        if ($limited !== null) {
            return $limited;
        }

        $body = json_decode($request->body, true);
        if (!is_array($body)) {
            return $this->apiError(422, 'validation_failed', 'The request body must be a JSON object.');
        }

        $target = $body['in_reply_to_id'] ?? null;
        if (!is_string($target) || trim($target) === '') {
            return $this->apiError(422, 'validation_failed', 'in_reply_to_id must be a remote post URL.', [
                'in_reply_to_id' => 'Please provide the post you are replying to.',
            ]);
        }

        $content = $body['content'] ?? '';
        if (!is_string($content)) {
            return $this->apiError(422, 'validation_failed', 'content must be a string.', [
                'content' => 'content must be a string.',
            ]);
        }

        $contentWarning = $body['content_warning'] ?? null;
        if ($contentWarning !== null && !is_string($contentWarning)) {
            return $this->apiError(422, 'validation_failed', 'content_warning must be a string or null.', [
                'content_warning' => 'content_warning must be a string or null.',
            ]);
        }

        $language = $body['language'] ?? null;
        if ($language !== null && !is_string($language)) {
            return $this->apiError(422, 'validation_failed', 'language must be a string or null.', [
                'language' => 'language must be a string or null.',
            ]);
        }

        $rawAttachmentIds = $body['attachment_ids'] ?? [];
        if (!is_array($rawAttachmentIds) || !array_is_list($rawAttachmentIds)) {
            return $this->apiError(422, 'validation_failed', 'attachment_ids must be a list of strings.', [
                'attachment_ids' => 'attachment_ids must be a list of strings.',
            ]);
        }

        $attachmentIds = [];
        foreach ($rawAttachmentIds as $attachmentId) {
            if (!is_string($attachmentId) || trim($attachmentId) === '') {
                return $this->apiError(422, 'validation_failed', 'attachment_ids must be a list of strings.', [
                    'attachment_ids' => 'attachment_ids must be a list of strings.',
                ]);
            }
            $attachmentIds[] = $attachmentId;
        }

        $rawVisibility = $body['visibility'] ?? 'public';
        if (!is_string($rawVisibility)) {
            return $this->apiError(422, 'validation_failed', 'visibility must be a string.', [
                'visibility' => 'visibility must be a string.',
            ]);
        }

        try {
            $visibility = Visibility::fromString($rawVisibility);
        } catch (InvalidArgumentException $exception) {
            return $this->apiError(422, 'validation_failed', $exception->getMessage(), [
                'visibility' => $exception->getMessage(),
            ]);
        }

        if ($visibility === Visibility::Direct) {
            return $this->apiError(422, 'validation_failed', 'A reply to a remote post cannot be a direct message.', [
                'visibility' => 'Choose public, unlisted or followers-only.',
            ]);
        }

        $quotedPostId = $body['quoted_post_id'] ?? null;
        if ($quotedPostId !== null && !is_string($quotedPostId)) {
            return $this->apiError(422, 'validation_failed', 'quoted_post_id must be a string or null.', [
                'quoted_post_id' => 'quoted_post_id must be a string or null.',
            ]);
        }

        try {
            $post = $this->runtime->federation->remoteReplies->create(
                $userId,
                $target,
                $content,
                $visibility,
                $contentWarning === null ? null : trim($contentWarning),
                $attachmentIds,
                $quotedPostId === null ? null : trim($quotedPostId),
                $language === null ? null : trim($language),
            );
        } catch (ValidationException $exception) {
            return $this->apiError(422, 'validation_failed', $exception->getMessage(), $exception->fields());
        } catch (RemoteReplyException $exception) {
            return $this->apiError($exception->status, $exception->errorCode, $exception->getMessage());
        } catch (Throwable) {
            return $this->apiError(502, 'remote_reply_failed', 'The reply could not be delivered to the remote server.');
        }

        $shape = $this->runtime->app->media?->presentPost($post) ?? $post->toArray();

        return Response::json(['post' => $shape], 201, [
            'Location' => '/api/v1/posts/' . rawurlencode($post->id),
        ]);
    }

    /**
     * The core declares a budget per route and leaves enforcement to the
     * host. The identity is the signed-in account, or the client address for
     * anonymous requests.
     */
    private function enforceIdentityRateLimit(string $route, string $identity, int $limit, int $window): ?Response
    {
        $retryAfter = $this->runtime->rateLimiter->attempt($route, $identity, $limit, $window);

        if ($retryAfter === null) {
            return null;
        }

        return Response::json(
            [
                'error' => [
                    'code' => 'rate_limited',
                    'message' => 'Too many requests; retry in ' . $retryAfter . ' seconds.',
                ],
            ],
            429,
            ['Retry-After' => (string) $retryAfter, 'Cache-Control' => 'no-store'],
        );
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function apiError(int $status, string $code, string $message, array $fields = []): Response
    {
        $error = ['code' => $code, 'message' => $message];
        if ($this->requestId !== null) {
            $error['request_id'] = $this->requestId;
        }
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return Response::json(['error' => $error], $status);
    }
}
