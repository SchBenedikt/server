<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation;

use function array_filter;
use function array_is_list;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function filter_var;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function mb_strlen;
use function mb_substr;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function strrpos;
use function substr;
use function trim;
use const FILTER_VALIDATE_URL;

/**
 * Mastodon-compatible API client for remote-directory lookups: status
 * lookup, profiles, threads, connections and discovery search against a
 * peer's public API. Extracted from RemoteDirectory.
 *
 * @internal collaborator of RemoteDirectory; not a public API.
 */
final class MastodonDirectory
{
    public function __construct(
        private readonly RemoteHttpTransport $transport,
        private readonly RemoteValues $values,
    ) {
    }

    /**
     * @return array{kind: string, profile: array<string, mixed>, posts: list<array<string, mixed>>, cursor: ?string}|null
     */
    public function lookup(string $user, string $host, ?string $cursor): ?array
    {
        $base = 'https://' . $host . '/api/v1/';
        try {
            $account = $this->transport->fetchJson($base . 'accounts/lookup?acct=' . rawurlencode($user), RemoteHttpTransport::JSON_ACCEPT);
        } catch (RemoteDirectoryException) {
            return null;
        }

        $id = $this->values->string($account['id'] ?? null);
        if ($id === null) {
            return null;
        }

        $statusesUrl = $base . 'accounts/' . rawurlencode($id) . '/statuses?limit=30&exclude_replies=true';
        if ($cursor !== null && $cursor !== '') {
            $statusesUrl .= '&max_id=' . rawurlencode($cursor);
        }

        try {
            $statuses = $this->transport->fetchJson($statusesUrl, RemoteHttpTransport::JSON_ACCEPT);
        } catch (RemoteDirectoryException) {
            $statuses = [];
        }

        $posts = [];
        $next = null;
        foreach ($statuses as $status) {
            if (!is_array($status)) {
                continue;
            }

            if (isset($status['reblog']) && is_array($status['reblog'])) {
                $status = $status['reblog'];
            }

            $post = $this->post($status, $host);
            if ($post !== null) {
                $posts[] = $post;
            }

            $statusId = $this->values->string($status['id'] ?? null);
            if ($statusId !== null) {
                $next = $statusId;
            }

            if (count($posts) >= RemoteValues::MAX_POSTS) {
                break;
            }
        }

        return [
            'kind' => 'activitypub',
            'profile' => $this->profile($account, $host),
            'posts' => $posts,
            'cursor' => $next,
        ];
    }

    /**
     * @param array<string, mixed> $account
     *
     * @return array<string, mixed>
     */
    public function profile(array $account, string $host): array
    {
        $acct = $this->values->string($account['acct'] ?? null) ?? '';
        $handle = $acct !== ''
            ? '@' . (str_contains($acct, '@') ? $acct : $acct . '@' . $host)
            : '@' . $host;

        return [
            'id' => $this->values->string($account['uri'] ?? null) ?? $this->values->string($account['url'] ?? null) ?? '',
            'handle' => $handle,
            'display_name' => $this->values->string($account['display_name'] ?? null) ?? $handle,
            'url' => $this->values->string($account['url'] ?? null) ?? '',
            'avatar' => $this->values->string($account['avatar_static'] ?? null) ?? $this->values->string($account['avatar'] ?? null),
            'banner' => $this->values->string($account['header_static'] ?? null) ?? $this->values->string($account['header'] ?? null),
            'bio' => HtmlText::toPlainText($this->values->string($account['note'] ?? null), 5_000),
            'followers_count' => $this->values->integer($account['followers_count'] ?? null),
            'following_count' => $this->values->integer($account['following_count'] ?? null),
            'posts_count' => $this->values->integer($account['statuses_count'] ?? null),
            'inbox' => null,
            'outbox' => null,
            'is_remote' => true,
            'can_follow' => false,
            'network' => 'activitypub',
            'via' => 'mastodon_api',
            'published_at' => $this->values->string($account['created_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $status
     *
     * @return array<string, mixed>|null
     */
    public function post(array $status, string $host): ?array
    {
        $id = $this->values->string($status['uri'] ?? null) ?? $this->values->string($status['url'] ?? null);
        if ($id === null) {
            return null;
        }

        $account = is_array($status['account'] ?? null) ? $status['account'] : [];
        $author = $this->values->string($account['uri'] ?? null) ?? $this->values->string($account['url'] ?? null) ?? '';
        $acct = $this->values->string($account['acct'] ?? null) ?? '';
        $authorHandle = $acct !== ''
            ? '@' . (str_contains($acct, '@') ? $acct : $acct . '@' . $host)
            : null;
        $authorDisplay = $this->values->string($account['display_name'] ?? null);
        $authorAvatar = $this->values->string($account['avatar_static'] ?? null)
            ?? $this->values->string($account['avatar'] ?? null);
        $published = $this->values->string($status['created_at'] ?? null) ?? '';
        $attachments = [];

        foreach (is_array($status['media_attachments'] ?? null) ? $status['media_attachments'] : [] as $media) {
            if (!is_array($media)) {
                continue;
            }

            $url = $this->values->string($media['url'] ?? null) ?? $this->values->string($media['remote_url'] ?? null);
            if ($url === null) {
                continue;
            }

            $type = strtolower($this->values->string($media['type'] ?? null) ?? 'image');
            $kind = in_array($type, ['video', 'gifv'], true) ? 'video' : ($type === 'audio' ? 'audio' : 'image');
            $meta = is_array($media['meta'] ?? null) ? $media['meta'] : [];
            $original = is_array($meta['original'] ?? null) ? $meta['original'] : [];

            $attachments[] = [
                'id' => $url,
                'media_type' => $kind,
                'mime_type' => $this->values->string($media['mime_type'] ?? null)
                    ?? ($kind === 'image' ? 'image/*' : $kind . '/*'),
                'width' => $this->values->integer($original['width'] ?? null) ?? 0,
                'height' => $this->values->integer($original['height'] ?? null) ?? 0,
                'byte_size' => 0,
                'alt_text' => $this->values->string($media['description'] ?? null),
                'created_at' => $published,
                'url' => $url,
                'thumbnail_url' => $this->values->string($media['preview_url'] ?? null),
            ];
        }

        return [
            'id' => $id,
            'author_id' => $author !== '' ? $author : $id,
            'author_handle' => $authorHandle,
            'author_display_name' => $authorDisplay,
            'author_avatar' => $authorAvatar,
            'content' => HtmlText::toPlainText($this->values->string($status['content'] ?? null), 10_000),
            'content_warning' => $this->values->string($status['spoiler_text'] ?? null),
            'visibility' => $this->values->string($status['visibility'] ?? null) ?? 'public',
            'published_at' => $published,
            'edited_at' => $this->values->string($status['edited_at'] ?? null),
            'deleted_at' => null,
            'in_reply_to_id' => null,
            'recipient_ids' => [],
            'attachments' => $attachments,
            'poll' => null,
            'kind' => 'post',
            'object_id' => null,
            'object_author_id' => null,
            'boosted_by' => null,
            'is_remote' => true,
            'likes_count' => $this->values->integer($status['favourites_count'] ?? null),
            'replies_count' => $this->values->integer($status['replies_count'] ?? null),
            'boosts_count' => $this->values->integer($status['reblogs_count'] ?? null),
            'external_url' => $this->values->string($status['url'] ?? null) ?? $id,
        ];
    }

    /**
     * @return array{
     *     network: string,
     *     post: array<string, mixed>,
     *     parent: ?array<string, mixed>,
     *     replies: list<array<string, mixed>>,
     *     profile: array<string, mixed>
     * }
     */
    public function thread(string $host, string $statusId, string $url): array
    {
        $base = 'https://' . $host . '/api/v1/';
        $status = $this->transport->fetchJson($base . 'statuses/' . rawurlencode($statusId), RemoteHttpTransport::JSON_ACCEPT);

        // The answer must be the status that was asked for, not whatever
        // document the host chose to serve at this endpoint. A reblog
        // wrapper legitimately carries the boost's own id, so the check
        // runs before unwrapping.
        $returnedId = $this->values->string($status['id'] ?? null);
        $isReblog = isset($status['reblog']) && is_array($status['reblog']);
        if (!$isReblog && $returnedId !== null && $returnedId !== $statusId) {
            throw new RemoteDirectoryException(
                'remote_post_mismatch',
                'The document does not identify the requested post.',
                502,
            );
        }

        if (isset($status['reblog']) && is_array($status['reblog'])) {
            $status = $status['reblog'];
        }
        $innerStatusId = $this->values->string($status['id'] ?? null);

        $post = $this->post($status, $host);
        if ($post === null) {
            throw new RemoteDirectoryException(
                'remote_post_unavailable',
                'This post is not publicly available.',
                404,
            );
        }

        $context = [];
        try {
            $context = $this->transport->fetchJson(
                $base . 'statuses/' . rawurlencode($statusId) . '/context',
                RemoteHttpTransport::JSON_ACCEPT,
            );
        } catch (RemoteDirectoryException) {
            // The post and its own counts stay useful without the context.
        }

        $ancestors = is_array($context['ancestors'] ?? null) ? $context['ancestors'] : [];
        $descendants = is_array($context['descendants'] ?? null) ? $context['descendants'] : [];

        $parent = null;
        $parentStatusId = null;
        $knownStatusIds = [];
        if ($innerStatusId !== null) {
            $knownStatusIds[$innerStatusId] = true;
        }
        foreach ($ancestors as $ancestor) {
            if (!is_array($ancestor)) {
                continue;
            }

            // Ancestors arrive root-first as a reply chain: an entry whose
            // declared parent is not the previous link is not part of this
            // thread, and neither is anything beyond it.
            $replyToId = $this->values->string($ancestor['in_reply_to_id'] ?? null);
            if ($parent !== null && $replyToId !== null && $parentStatusId !== null && $replyToId !== $parentStatusId) {
                break;
            }

            $candidate = $this->post($ancestor, $host);
            if ($candidate !== null) {
                $parent = $candidate;
                $candidateId = $this->values->string($ancestor['id'] ?? null);
                if ($candidateId !== null) {
                    $parentStatusId = $candidateId;
                    $knownStatusIds[$candidateId] = true;
                }
            }
        }

        if ($parent !== null) {
            $post['in_reply_to_id'] = $parent['id'];
        }

        $replies = [];
        foreach ($descendants as $descendant) {
            if (!is_array($descendant)) {
                continue;
            }

            // Only chain members belong to this thread: the declared
            // parent must be the post itself, an ancestor, or an already
            // accepted descendant. Foreign entries the host mixed into
            // the context are not replies to this status.
            $replyToId = $this->values->string($descendant['in_reply_to_id'] ?? null);
            if ($replyToId !== null && !isset($knownStatusIds[$replyToId])) {
                continue;
            }

            $reply = $this->post($descendant, $host);
            if ($reply !== null) {
                $replies[] = $reply;
                $replyId = $this->values->string($descendant['id'] ?? null);
                if ($replyId !== null) {
                    $knownStatusIds[$replyId] = true;
                }
            }

            if (count($replies) >= 40) {
                break;
            }
        }

        $post['external_url'] = $this->values->string($status['url'] ?? null) ?? $post['external_url'] ?? $url;

        return [
            'network' => 'activitypub',
            'post' => $post,
            'parent' => $parent,
            'replies' => $replies,
            'profile' => $this->profile(
                is_array($status['account'] ?? null) ? $status['account'] : [],
                $host,
            ),
        ];
    }

    /**
     * @return array{network: string, profiles: list<array<string, mixed>>, cursor: ?string}|null
     */
    public function connections(string $user, string $host, string $type, ?string $cursor): ?array
    {
        $base = 'https://' . $host . '/api/v1/';
        try {
            $account = $this->transport->fetchJson($base . 'accounts/lookup?acct=' . rawurlencode($user), RemoteHttpTransport::JSON_ACCEPT);
        } catch (RemoteDirectoryException) {
            return null;
        }

        $id = $this->values->string($account['id'] ?? null);
        if ($id === null) {
            return null;
        }

        $url = $base . 'accounts/' . rawurlencode($id) . '/' . $type . '?limit=40';
        if ($cursor !== null && $cursor !== '') {
            $url .= '&max_id=' . rawurlencode($cursor);
        }

        try {
            $list = $this->transport->fetchJson($url, RemoteHttpTransport::JSON_ACCEPT);
        } catch (RemoteDirectoryException) {
            return null;
        }

        if (!array_is_list($list)) {
            return null;
        }

        $profiles = [];
        $next = null;
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $profiles[] = $this->profile($entry, $host);
            $entryId = $this->values->string($entry['id'] ?? null);
            if ($entryId !== null) {
                $next = $entryId;
            }
        }

        return ['network' => 'activitypub', 'profiles' => $profiles, 'cursor' => $next];
    }

    /**
     * Mastodon's v2 search shape, with a v1 fallback for older servers.
     *
     * @return array{accounts: list<array<string, mixed>>, statuses: list<array<string, mixed>>}
     */
    public function search(string $host, string $query, string $type, ?string $cursor): array
    {
        $parameters = '?q=' . rawurlencode($query) . '&type=' . $type . '&limit=20&resolve=false';
        if ($cursor !== null && $cursor !== '') {
            $parameters .= '&max_id=' . rawurlencode($cursor);
        }

        try {
            $data = $this->transport->fetchJson('https://' . $host . '/api/v2/search' . $parameters, RemoteHttpTransport::JSON_ACCEPT);
        } catch (RemoteDirectoryException) {
            $data = $this->transport->fetchJson('https://' . $host . '/api/v1/search' . $parameters, RemoteHttpTransport::JSON_ACCEPT);
        }

        $accounts = is_array($data['accounts'] ?? null) ? $data['accounts'] : [];
        $statuses = is_array($data['statuses'] ?? null) ? $data['statuses'] : [];

        return [
            'accounts' => array_values(array_filter($accounts, 'is_array')),
            'statuses' => array_values(array_filter($statuses, 'is_array')),
        ];
    }
    public function statusId(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }

        if (preg_match('~^/(?:@[^/]+|users/[^/]+)/statuses/(\d+)$~', $path, $matches) === 1
            || preg_match('~^/@[^/]+/(\d+)$~', $path, $matches) === 1
        ) {
            return $matches[1];
        }

        return null;
    }
}
