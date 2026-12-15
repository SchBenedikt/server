<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonRequestException;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;

use function array_key_last;
use function in_array;
use function is_string;
use function max;
use function min;
use function rawurlencode;
use function rtrim;
use function trim;

/**
 * Mastodon compatibility endpoints the core manifest still lacks.
 *
 * Favourites are the one timeline Mastodon clients expect that the core
 * only implements as a write action (favourite/unfavourite). The read path
 * lives here because the storage is already shared: rows are paged from
 * `social_favourite` and every visible status is projected through the same
 * core Mastodon service as the bookmarks timeline.
 */
final class MastodonCompatibilityController
{
    public function __construct(
        private readonly Runtime $runtime,
    ) {
    }

    public function handle(Request $request, ?AuthenticatedSession $session): ?Response
    {
        if (!$this->runtime->config->mastodonApi || $request->method !== 'GET') {
            return null;
        }
        $prefix = rtrim($this->runtime->config->mastodonPrefix, '/');
        if ($request->path !== $prefix . '/favourites') {
            return null;
        }

        $userId = $request->userId ?? $session?->userId();
        if ($userId === null) {
            return $this->error(401, 'not_authenticated', 'Sign in or use an OAuth bearer token.');
        }
        if (($request->attribute('mastodon_oauth') ?? false) === true
            && !$this->scopesAllow($request->scopes, 'read:favourites')
        ) {
            return $this->error(403, 'insufficient_scope', 'The access token needs read:favourites.');
        }

        $mastodon = $this->runtime->app->mastodon;
        if ($mastodon === null) {
            return $this->error(503, 'instance_not_configured', 'The Mastodon compatibility API is not configured.');
        }

        $limit = max(1, min(40, $request->queryInt('limit', 20, 1, 40)));
        $maxId = $this->nonEmpty($request->queryParam('max_id'));
        $forwardId = $this->nonEmpty($request->queryParam('since_id'))
            ?? $this->nonEmpty($request->queryParam('min_id'));
        if ($maxId !== null && $forwardId !== null) {
            return $this->error(422, 'validation_failed', 'max_id and since_id/min_id cannot be combined.');
        }

        $before = $maxId === null ? null : $this->cursor($userId, $maxId);
        $after = $forwardId === null ? null : $this->cursor($userId, $forwardId);
        if (($maxId !== null && $before === null) || ($forwardId !== null && $after === null)) {
            return $this->error(404, 'not_found', 'Status cursor not found.');
        }

        $sql = 'SELECT favourite.post_id FROM social_favourite favourite'
            . ' JOIN social_post post ON post.id = favourite.post_id'
            . ' WHERE favourite.user_id = :user_id AND post.deleted_at IS NULL';
        $parameters = ['user_id' => $userId];
        if ($before !== null) {
            $sql .= ' AND (favourite.created_at < :before'
                . ' OR (favourite.created_at = :before AND favourite.post_id < :before_post))';
            $parameters['before'] = $before['created_at'];
            $parameters['before_post'] = $before['post_id'];
        }
        if ($after !== null) {
            $sql .= ' AND (favourite.created_at > :after'
                . ' OR (favourite.created_at = :after AND favourite.post_id > :after_post))';
            $parameters['after'] = $after['created_at'];
            $parameters['after_post'] = $after['post_id'];
        }
        $sql .= ' ORDER BY favourite.created_at DESC, favourite.post_id DESC LIMIT ' . $limit;

        $statuses = [];
        foreach ($this->runtime->database->fetchAll($sql, $parameters) as $row) {
            $postId = (string) ($row['post_id'] ?? '');
            if ($postId === '') {
                continue;
            }
            try {
                $statuses[] = $mastodon->status($postId, $userId);
            } catch (MastodonRequestException) {
                // A hidden or deleted post must not fail the whole timeline.
            }
        }

        $response = Response::json($statuses, 200, ['Cache-Control' => 'no-store']);
        if ($statuses === []) {
            return $response;
        }
        $lastId = $statuses[array_key_last($statuses)]['id'] ?? null;
        if (!is_string($lastId) || $lastId === '') {
            return $response;
        }
        $base = rtrim($mastodon->baseUrl(), '/');

        return $response->withHeader('Link', '<' . $base . $request->path
            . '?limit=' . $limit . '&max_id=' . rawurlencode($lastId) . '>; rel="next"');
    }

    /** @param list<string> $scopes */
    private function scopesAllow(array $scopes, string $scope): bool
    {
        return in_array('*', $scopes, true)
            || in_array('read', $scopes, true)
            || in_array($scope, $scopes, true);
    }

    private function nonEmpty(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /** @return array{created_at: string, post_id: string}|null */
    private function cursor(string $userId, string $postId): ?array
    {
        $row = $this->runtime->database->fetchOne(
            'SELECT created_at, post_id FROM social_favourite WHERE user_id = :user_id AND post_id = :post_id',
            ['user_id' => $userId, 'post_id' => $postId],
        );
        if ($row === null) {
            return null;
        }

        return [
            'created_at' => (string) $row['created_at'],
            'post_id' => (string) $row['post_id'],
        ];
    }

    private function error(int $status, string $code, string $message): Response
    {
        return Response::json(
            ['error' => $code, 'error_description' => $message],
            $status,
            ['Cache-Control' => 'no-store'],
        );
    }
}
