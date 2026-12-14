<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;

/**
 * Dispatch pipeline stages that used to be inline in the front
 * controller: rate-limit and account-deletion guards, direct-message
 * conversation linking before the core store, and the core-kernel
 * dispatch with its response post-processing (federation decoration,
 * Mastodon notification targets, direct-message stripping on the home
 * timeline, and inbound reply indexing after accepted inbox POSTs).
 *
 * Extracted from FrontController behind the unchanged routing; the
 * facade keeps session/CSRF handling and sub-controller chaining.
 */
final class DispatchPipeline
{
    public function __construct(
        private readonly Runtime $runtime,
        private readonly FederationController $federation,
    ) {
    }

    /**
     * Runs the core kernel and applies the host's response post-processing.
     * The recommendation routes are served by the core kernel too: the host
     * injects its RecommendationService (PDO snapshot cache, discoverability
     * eligibility) into `forHost()`, so no dispatch intercept is needed —
     * only the consent-flag mirror below remains host-side.
     */
    public function dispatchCore(Request $request, Request $authenticated, ?string $userId, ?string $sessionUserId): Response
    {
        $response = $this->federation->decorate(
            $request,
            $this->runtime->app->handle($authenticated),
        );

        // A core preferences write is authoritative for `enabled`; keep the
        // legacy host flag in step so the settings page and the host feed
        // report the same on/off state.
        if ($request->method === 'PATCH'
            && $request->path === '/api/v1/recommendations/preferences'
            && $response->status === 200
            && $userId !== null
        ) {
            $this->runtime->recommendation->consent->syncLegacyFlag(
                $userId,
                $this->runtime->recommendation->service->preferences($userId)->enabled,
            );
        }
        $response = $this->withMastodonNotificationTargets($request, $response, $userId);

        // The core home timeline also returns the reader's own direct posts.
        // The first-party feed is public timeline content; private messages
        // belong to the direct timeline and its inbox. Strip them at the API
        // boundary so following/local cards can never show a DM.
        if ($request->method === 'GET'
            && $request->path === '/api/v1/timelines/home'
            && $sessionUserId !== null
        ) {
            $response = $this->withoutDirectMessages($response);
        }

        // The core accepted an inbox POST, but a remote Create has no local
        // reply row and its RemotePost record does not keep `inReplyTo`. Index
        // the reply only after signature, audience and replay checks passed.
        if ($request->method === 'POST'
            && str_ends_with($request->path, '/inbox')
            && $response->status >= 200
            && $response->status < 300
        ) {
            $this->runtime->interactions->recordInboundActivity($request->body);
        }

        return $response;
    }

    /**
     * Keeps a new direct message inside the existing conversation.
     *
     * The core gives every post without a parent its own conversation root.
     * The composer now supplies the latest message, but an API client could
     * still create a second root for the same participants. Linking the new
     * message before the core stores it makes the one-inbox-row invariant a
     * server rule rather than a property of one UI path.
     */
    public function linkDirectConversation(Request $request, ?string $userId): Request
    {
        if ($userId === null
            || $request->method !== 'POST'
            || $request->path !== '/api/v1/posts'
        ) {
            return $request;
        }

        $body = json_decode($request->body, true);
        if (!is_array($body)
            || ($body['visibility'] ?? null) !== 'direct'
            || (is_string($body['in_reply_to_id'] ?? null) && trim($body['in_reply_to_id']) !== '')
        ) {
            return $request;
        }

        $rawRecipients = $body['recipient_ids'] ?? null;
        if (!is_array($rawRecipients) || $rawRecipients === []) {
            return $request;
        }
        $recipients = [];
        foreach ($rawRecipients as $recipient) {
            if (is_string($recipient) && trim($recipient) !== '') {
                $recipients[] = trim($recipient);
            }
        }
        if ($recipients === []) {
            return $request;
        }

        $participants = array_values(array_unique(array_merge([$userId], $recipients)));
        sort($participants, SORT_STRING);

        $rows = $this->runtime->database->fetchAll(
            'SELECT post.id, post.author_id, recipient.recipient_id'
            . ' FROM social_post post'
            . ' LEFT JOIN social_post_recipient recipient ON recipient.post_id = post.id'
            . ' WHERE post.visibility = :visibility AND post.deleted_at IS NULL'
            . ' AND (post.author_id = :author_view OR EXISTS ('
            . ' SELECT 1 FROM social_post_recipient visible'
            . ' WHERE visible.post_id = post.id AND visible.recipient_id = :recipient_view))'
            . ' ORDER BY post.published_at DESC, post.id DESC',
            [
                'visibility' => 'direct',
                'author_view' => $userId,
                'recipient_view' => $userId,
            ],
        );

        $grouped = [];
        foreach ($rows as $row) {
            $postId = (string) ($row['id'] ?? '');
            $authorId = (string) ($row['author_id'] ?? '');
            if ($postId === '' || $authorId === '') {
                continue;
            }
            $grouped[$postId]['author'] = $authorId;
            $recipientId = $row['recipient_id'] ?? null;
            if (is_string($recipientId) && $recipientId !== '') {
                $grouped[$postId]['recipients'][] = $recipientId;
            }
        }

        $latest = null;
        foreach ($grouped as $postId => $conversation) {
            $members = array_values(array_unique(array_merge(
                [(string) $conversation['author']],
                $conversation['recipients'] ?? [],
            )));
            sort($members, SORT_STRING);
            if ($members === $participants) {
                $latest = $postId;
                break;
            }
        }
        if ($latest === null) {
            return $request;
        }

        $body['in_reply_to_id'] = $latest;

        return new Request(
            method: $request->method,
            path: $request->path,
            query: $request->query,
            headers: $request->headers,
            body: json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            attributes: $request->attributes,
            remoteAddress: $request->remoteAddress,
            userId: $request->userId,
            scopes: $request->scopes,
        );
    }

    /**
     * Keeps the target id on a Mastodon notification when the status itself
     * cannot be projected.
     *
     * The compatibility presenter omits `status` for a remote notification
     * whose origin is unreachable, which left the first-party UI without any
     * link to the post. `post_id` is the durable target the core notification
     * already stores; adding it here keeps the notification actionable without
     * inventing a status shape.
     */
    private function withMastodonNotificationTargets(Request $request, Response $response, ?string $userId): Response
    {
        if ($userId === null
            || $request->method !== 'GET'
            || $request->path !== rtrim($this->runtime->config->mastodonPrefix, '/') . '/notifications'
            || $response->status !== 200
            || $response->body === ''
        ) {
            return $response;
        }

        $rows = json_decode($response->body, true);
        if (!is_array($rows) || $rows === []) {
            return $response;
        }

        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') {
                $ids[] = $row['id'];
            }
        }
        if ($ids === []) {
            return $response;
        }

        $parameters = ['recipient' => $userId];
        $placeholders = [];
        foreach (array_values(array_unique($ids)) as $index => $id) {
            $name = 'id_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        $stored = $this->runtime->database->fetchAll(
            'SELECT id, post_id FROM social_notification'
            . ' WHERE recipient_id = :recipient AND id IN (' . implode(', ', $placeholders) . ')',
            $parameters,
        );
        $targets = [];
        foreach ($stored as $row) {
            $id = (string) ($row['id'] ?? '');
            $postId = $row['post_id'] ?? null;
            if ($id !== '' && is_string($postId) && $postId !== '') {
                $targets[$id] = $postId;
            }
        }

        $changed = false;
        foreach ($rows as $index => $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                continue;
            }
            $postId = $targets[$row['id']] ?? null;
            if ($postId === null) {
                continue;
            }
            $rows[$index]['post_id'] = $postId;
            $changed = true;
        }

        return $changed
            ? new Response(
                $response->status,
                $response->headers,
                json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            )
            : $response;
    }

    /**
     * Removes direct posts from a timeline response without touching the
     * private direct timeline. Pagination is retargeted to the last visible
     * post so a filtered page cannot make the reader skip older entries.
     */
    private function withoutDirectMessages(Response $response): Response
    {
        if ($response->status !== 200 || $response->body === '') {
            return $response;
        }

        $data = json_decode($response->body, true);
        if (!is_array($data) || !is_array($data['posts'] ?? null)) {
            return $response;
        }

        $posts = array_values(array_filter(
            $data['posts'],
            static fn (mixed $post): bool => !is_array($post) || ($post['visibility'] ?? null) !== 'direct',
        ));
        if (count($posts) === count($data['posts'])) {
            return $response;
        }

        $data['posts'] = $posts;
        $last = $posts === [] ? null : $posts[array_key_last($posts)];
        if (is_array($last)) {
            $data['next_before'] = $last['published_at'] ?? ($data['next_before'] ?? null);
            $data['next_before_id'] = $last['id'] ?? ($data['next_before_id'] ?? null);
        }

        return Response::json($data, 200, $response->headers);
    }

    public function enforceRateLimit(Request $request, ?string $userId): ?Response
    {
        try {
            $match = $this->runtime->router->match($request->method, $request->path);
        } catch (HttpException) {
            // Unknown path or wrong method: the kernel owns that answer.
            return null;
        }

        $spec = $match->route->rateLimit;
        if ($spec === null) {
            return null;
        }

        $parts = explode('/', $spec, 2);
        $limit = (int) $parts[0];
        $window = (int) ($parts[1] ?? 0);
        if ($limit < 1 || $window < 1) {
            return null;
        }

        $identity = $userId ?? $request->remoteAddress ?? 'unknown';

        return $this->enforceIdentityRateLimit($match->route->name, $identity, $limit, $window);
    }

    public function rejectAccountDeletionAccess(Request $request, ?AuthenticatedSession $session): ?Response
    {
        if ($request->path === '/logout'
            || ($request->method === 'DELETE' && $request->path === '/api/v1/account/data')
        ) {
            return null;
        }

        $userId = $session?->userId() ?? $request->userId;
        if ($userId === null || $this->runtime->app->accountData === null) {
            return null;
        }

        $deletion = $this->runtime->app->accountData->deletionStatus($userId);
        $status = $deletion->blockedStatus();
        if ($status === null) {
            return null;
        }

        $deleted = $status === 410;
        return Response::json([
            'error' => [
                'code' => $deleted ? 'account_deleted' : 'account_deletion_in_progress',
                'message' => $deleted
                    ? 'This account has been deleted; further access is blocked.'
                    : 'This account is being deleted; access is temporarily blocked.',
            ],
        ], $status);
    }


    /**
     * The core declares a budget per route and leaves enforcement to the
     * host. The identity is the signed-in account, or the client address for
     * anonymous requests.
     */
    public function enforceIdentityRateLimit(string $route, string $identity, int $limit, int $window): ?Response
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
}
