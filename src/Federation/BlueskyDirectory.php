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
 * Bluesky public AppView client for remote-directory lookups: actor
 * resolution, profiles, posts, threads, connections, search and
 * engagement reads. Extracted from RemoteDirectory.
 *
 * @internal collaborator of RemoteDirectory; not a public API.
 */
final class BlueskyDirectory
{
    public const BSKY_APPVIEW = 'https://public.api.bsky.app/xrpc/';

    public function __construct(
        private readonly RemoteHttpTransport $transport,
        private readonly RemoteValues $values,
    ) {
    }
    public function isBlueskyQuery(string $query): bool
    {
        $query = trim($query);
        if (str_starts_with($query, 'did:')) {
            return true;
        }

        if (preg_match('~^(?:https?://)?(?:www\.)?bsky\.app/profile/~i', $query) === 1) {
            return true;
        }

        // Any other absolute URL is an ActivityPub actor or profile URL, not
        // a Bluesky handle. Without this a `/users/<name>` URL would be sent
        // to the AppView resolver.
        if (preg_match('~^https?://~i', $query) === 1) {
            return false;
        }

        $address = ltrim($query, '@');
        if (str_contains($address, '@')) {
            return false;
        }

        return str_contains($address, '.');
    }

    /**
     * @return array{accounts: list<array<string, mixed>>, posts: list<array<string, mixed>>, cursor: ?string}
     */
    public function search(string $query, string $type, ?string $cursor): array
    {
        $accounts = [];
        $posts = [];
        $next = null;
        $failures = [];

        if ($type !== 'posts') {
            try {
                $data = $this->transport->fetchJson(
                    self::BSKY_APPVIEW . 'app.bsky.actor.searchActors?q=' . rawurlencode($query) . '&limit=20',
                    RemoteHttpTransport::JSON_ACCEPT,
                );
                foreach (is_array($data['actors'] ?? null) ? $data['actors'] : [] as $actor) {
                    if (is_array($actor)) {
                        $accounts[] = $this->profile($actor);
                    }
                }
            } catch (RemoteDirectoryException $exception) {
                $failures[] = $exception->getMessage();
            }
        }

        if ($type !== 'accounts') {
            try {
                $url = self::BSKY_APPVIEW . 'app.bsky.feed.searchPosts?q=' . rawurlencode($query) . '&limit=25&sort=latest';
                if ($cursor !== null && $cursor !== '') {
                    $url .= '&cursor=' . rawurlencode($cursor);
                }
                $data = $this->transport->fetchJson($url, RemoteHttpTransport::JSON_ACCEPT);
                foreach (is_array($data['posts'] ?? null) ? $data['posts'] : [] as $post) {
                    if (!is_array($post)) {
                        continue;
                    }
                    $mapped = $this->post($post);
                    if ($mapped !== null) {
                        $posts[] = $mapped;
                    }
                    if (count($posts) >= RemoteValues::MAX_POSTS) {
                        break;
                    }
                }
                $next = $this->values->string($data['cursor'] ?? null);
            } catch (RemoteDirectoryException $exception) {
                // The public AppView blocks post search on some addresses. The
                // actor results are still worth showing, so a partial failure
                // must not discard them.
                $failures[] = $exception->getMessage();
            }
        }

        if ($accounts === [] && $posts === [] && $failures !== []) {
            throw new RemoteDirectoryException(
                'remote_search_failed',
                $failures[0],
            );
        }

        return ['accounts' => $accounts, 'posts' => $posts, 'cursor' => $next];
    }

    /**
     * @return array{network: string, type: string, profiles: list<array<string, mixed>>, cursor: ?string}
     */
    public function engagement(string $uri, string $type, ?string $cursor): array
    {
        $parameters = '?uri=' . rawurlencode($uri) . '&limit=50';
        if ($cursor !== null && $cursor !== '') {
            $parameters .= '&cursor=' . rawurlencode($cursor);
        }

        $profiles = [];
        if ($type === 'likes') {
            $data = $this->transport->fetchJson(self::BSKY_APPVIEW . 'app.bsky.feed.getLikes' . $parameters, RemoteHttpTransport::JSON_ACCEPT);
            foreach (is_array($data['likes'] ?? null) ? $data['likes'] : [] as $like) {
                if (is_array($like) && is_array($like['actor'] ?? null)) {
                    $profiles[] = $this->profile($like['actor']);
                }
            }
        } else {
            $data = $this->transport->fetchJson(self::BSKY_APPVIEW . 'app.bsky.feed.getRepostedBy' . $parameters, RemoteHttpTransport::JSON_ACCEPT);
            foreach (is_array($data['repostedBy'] ?? null) ? $data['repostedBy'] : [] as $profile) {
                if (is_array($profile)) {
                    $profiles[] = $this->profile($profile);
                }
            }
        }

        return [
            'network' => 'bluesky',
            'type' => $type,
            'profiles' => $profiles,
            'cursor' => $this->values->string($data['cursor'] ?? null),
        ];
    }

    /**
     * @return array{
     *     network: string,
     *     post: array<string, mixed>,
     *     parent: ?array<string, mixed>,
     *     replies: list<array<string, mixed>>,
     *     profile: null
     * }
     */
    public function thread(string $uri): array
    {
        $data = $this->transport->fetchJson(
            self::BSKY_APPVIEW . 'app.bsky.feed.getPostThread?uri=' . rawurlencode($uri)
                . '&depth=3&parentHeight=1',
            RemoteHttpTransport::JSON_ACCEPT,
        );

        $thread = is_array($data['thread'] ?? null) ? $data['thread'] : [];
        $post = $this->post(is_array($thread['post'] ?? null) ? $thread['post'] : []);
        if ($post === null) {
            throw new RemoteDirectoryException(
                'remote_post_unavailable',
                'This Bluesky post is not publicly available.',
                404,
            );
        }

        // The AppView answer must identify as the requested post; serving
        // a different post's thread under this URI would misattribute
        // content and counts to the requested link.
        if ((string) ($post['id'] ?? '') !== trim($uri)) {
            throw new RemoteDirectoryException(
                'remote_post_mismatch',
                'The document does not identify the requested post.',
                502,
            );
        }

        $parent = isset($thread['parent']['post']) && is_array($thread['parent']['post'])
            ? $this->post($thread['parent']['post'])
            : null;
        if ($parent !== null) {
            $parentUri = $this->replyParent(is_array($thread['post']['record'] ?? null) ? $thread['post']['record'] : []);
            if ($parentUri !== null && (string) ($parent['id'] ?? '') !== $parentUri) {
                $parent = null;
            }
        }

        $replies = [];
        $this->collectReplies($thread['replies'] ?? null, $replies);

        return [
            'network' => 'bluesky',
            'post' => $post,
            'parent' => $parent,
            'replies' => $replies,
            'profile' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $replies
     */
    private function collectReplies(mixed $value, array &$replies): void
    {
        if (!is_array($value)) {
            return;
        }

        foreach ($value as $reply) {
            if (!is_array($reply)) {
                continue;
            }

            if (isset($reply['post']) && is_array($reply['post'])) {
                $post = $this->post($reply['post']);
                if ($post !== null) {
                    $replies[] = $post;
                }
            }

            if (isset($reply['replies'])) {
                $this->collectReplies($reply['replies'], $replies);
            }

            if (count($replies) >= 30) {
                return;
            }
        }
    }

    /**
     * @return array{network: string, profiles: list<array<string, mixed>>, cursor: ?string}
     */
    public function connections(string $query, string $type, ?string $cursor): array
    {
        $actor = $this->actor($query);
        $endpoint = $type === 'followers' ? 'app.bsky.graph.getFollowers' : 'app.bsky.graph.getFollows';
        $url = self::BSKY_APPVIEW . $endpoint . '?actor=' . rawurlencode($actor) . '&limit=50';
        if ($cursor !== null && $cursor !== '') {
            $url .= '&cursor=' . rawurlencode($cursor);
        }

        $data = $this->transport->fetchJson($url, RemoteHttpTransport::JSON_ACCEPT);
        $key = $type === 'followers' ? 'followers' : 'follows';
        $entries = is_array($data[$key] ?? null) ? $data[$key] : [];

        $profiles = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $profiles[] = $this->profile($entry);
        }

        return [
            'network' => 'bluesky',
            'profiles' => $profiles,
            'cursor' => is_string($data['cursor'] ?? null) && $data['cursor'] !== '' ? $data['cursor'] : null,
        ];
    }

    /**
     * @return array{kind: string, profile: array<string, mixed>, posts: list<array<string, mixed>>, cursor: ?string}
     */
    public function lookup(string $query, ?string $cursor): array
    {
        $actor = $this->actor($query);
        $profile = $this->transport->fetchJson(
            self::BSKY_APPVIEW . 'app.bsky.actor.getProfile?actor=' . rawurlencode($actor),
            RemoteHttpTransport::JSON_ACCEPT,
        );

        // The profile answer must identify as the resolved actor; a
        // mismatched did would present (and attribute) somebody else.
        $profileDid = $this->values->string($profile['did'] ?? null);
        if ($profileDid !== null && $profileDid !== $actor) {
            throw new RemoteDirectoryException(
                'remote_actor_mismatch',
                'The actor document does not identify the requested actor.',
                502,
            );
        }

        $feedUrl = self::BSKY_APPVIEW . 'app.bsky.feed.getAuthorFeed?actor=' . rawurlencode($actor)
            . '&limit=30&filter=posts_no_replies';
        if ($cursor !== null && $cursor !== '') {
            $feedUrl .= '&cursor=' . rawurlencode($cursor);
        }
        $feed = $this->transport->fetchJson($feedUrl, RemoteHttpTransport::JSON_ACCEPT);

        return [
            'kind' => 'bluesky',
            'profile' => $this->profile($profile),
            'posts' => $this->posts($feed, $actor),
            'cursor' => is_string($feed['cursor'] ?? null) && $feed['cursor'] !== '' ? $feed['cursor'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $profile
     *
     * @return array<string, mixed>
     */
    public function profile(array $profile): array
    {
        $handle = $this->values->string($profile['handle'] ?? null) ?? '';
        $did = $this->values->string($profile['did'] ?? null) ?? $handle;
        $display = $this->values->string($profile['displayName'] ?? null);
        $url = $handle !== '' ? 'https://bsky.app/profile/' . rawurlencode($handle) : 'https://bsky.app';

        return [
            'id' => $handle !== '' ? 'https://bsky.app/profile/' . $handle : $did,
            'did' => $did,
            'handle' => $handle !== '' ? '@' . $handle : $did,
            'display_name' => $display !== null && $display !== '' ? $display : '@' . $handle,
            'url' => $url,
            'avatar' => $this->values->string($profile['avatar'] ?? null),
            'banner' => $this->values->string($profile['banner'] ?? null),
            'bio' => HtmlText::toPlainText($this->values->string($profile['description'] ?? null), 5_000),
            'followers_count' => $this->values->integer($profile['followersCount'] ?? null),
            'following_count' => $this->values->integer($profile['followsCount'] ?? null),
            'posts_count' => $this->values->integer($profile['postsCount'] ?? null),
            'inbox' => null,
            'outbox' => null,
            'is_remote' => true,
            'can_follow' => false,
            'network' => 'bluesky',
            'published_at' => $this->values->string($profile['createdAt'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $feed
     *
     * @return list<array<string, mixed>>
     */
    private function posts(array $feed, string $actorDid): array
    {
        $entries = $feed['feed'] ?? [];
        if (!is_array($entries)) {
            return [];
        }

        $posts = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            // An author feed belongs to one actor: an entry authored by a
            // different DID is foreign content in this profile's page.
            $authorDid = is_array($entry['post']['author'] ?? null)
                ? $this->values->string($entry['post']['author']['did'] ?? null)
                : null;
            if ($authorDid !== null && $authorDid !== $actorDid) {
                continue;
            }

            $post = $this->post(is_array($entry['post'] ?? null) ? $entry['post'] : []);
            if ($post !== null) {
                $posts[] = $post;
            }

            if (count($posts) >= RemoteValues::MAX_POSTS) {
                break;
            }
        }

        return $posts;
    }

    /**
     * @param array<string, mixed> $post an AppView post view
     *
     * @return array<string, mixed>|null
     */
    public function post(array $post): ?array
    {
        $record = $post['record'] ?? [];
        $author = $post['author'] ?? [];
        if (!is_array($record) || !is_array($author)) {
            return null;
        }

        $uri = $this->values->string($post['uri'] ?? null);
        if ($uri === null) {
            return null;
        }

        $handle = $this->values->string($author['handle'] ?? null) ?? '';
        $content = $this->values->string($record['text'] ?? null) ?? '';
        $published = $this->values->string($record['createdAt'] ?? null)
            ?? $this->values->string($post['indexedAt'] ?? null)
            ?? '';

        [$content, $attachments] = $this->embed($post['embed'] ?? null, $content, $published);

        return [
            'id' => $uri,
            'author_id' => $handle !== '' ? 'https://bsky.app/profile/' . $handle : $uri,
            'author_handle' => $handle !== '' ? '@' . $handle : null,
            'author_display_name' => $this->values->string($author['displayName'] ?? null),
            'author_avatar' => $this->values->string($author['avatar'] ?? null),
            'content' => $content,
            'content_warning' => null,
            'visibility' => 'public',
            'published_at' => $published,
            'edited_at' => null,
            'deleted_at' => null,
            'in_reply_to_id' => $this->replyParent($record),
            'recipient_ids' => [],
            'attachments' => $attachments,
            'poll' => null,
            'kind' => 'post',
            'object_id' => null,
            'object_author_id' => null,
            'boosted_by' => null,
            'is_remote' => true,
            'likes_count' => $this->values->integer($post['likeCount'] ?? null),
            'replies_count' => $this->values->integer($post['replyCount'] ?? null),
            'boosts_count' => $this->values->integer($post['repostCount'] ?? null),
            'external_url' => $this->postUrl($uri, $handle),
        ];
    }

    /**
     * The reply parent is an AT URI in the record. Older AppView payloads
     * wrap it as `{uri: …, cid: …}`; both shapes are flattened.
     * @param array<string, mixed> $record
     */
    private function replyParent(array $record): ?string
    {
        $reply = $record['reply'] ?? null;
        if (!is_array($reply) || !is_array($reply['parent'] ?? null)) {
            return null;
        }

        return $this->values->string($reply['parent']['uri'] ?? null);
    }
    private function postUrl(string $uri, string $handle): string
    {
        $parts = explode('/', substr($uri, strlen('at://')));
        $rkey = count($parts) >= 3 ? $parts[2] : '';
        if ($handle === '' || $rkey === '') {
            return 'https://bsky.app';
        }

        return 'https://bsky.app/profile/' . rawurlencode($handle) . '/post/' . rawurlencode($rkey);
    }

    /**
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function embed(mixed $embed, string $content, string $published): array
    {
        if (!is_array($embed)) {
            return [$content, []];
        }

        $type = $this->values->string($embed['$type'] ?? null) ?? $this->values->string($embed['type'] ?? null) ?? '';
        $attachments = [];

        if (str_starts_with($type, 'app.bsky.embed.images')) {
            $images = $embed['images'] ?? [];
            foreach (is_array($images) ? $images : [] as $image) {
                if (!is_array($image)) {
                    continue;
                }

                $full = $this->values->string($image['fullsize'] ?? null);
                $thumb = $this->values->string($image['thumb'] ?? null);
                $url = $full ?? $thumb;
                if ($url === null) {
                    continue;
                }

                $aspect = is_array($image['aspectRatio'] ?? null) ? $image['aspectRatio'] : [];
                $attachments[] = [
                    'id' => $url,
                    'media_type' => 'image',
                    'mime_type' => 'image/*',
                    'width' => $this->values->integer($aspect['width'] ?? null) ?? 0,
                    'height' => $this->values->integer($aspect['height'] ?? null) ?? 0,
                    'byte_size' => 0,
                    'alt_text' => $this->values->string($image['alt'] ?? null),
                    'created_at' => $published,
                    'url' => $url,
                    'thumbnail_url' => $thumb,
                ];
            }
        } elseif (str_starts_with($type, 'app.bsky.embed.video')) {
            $playlist = $this->values->string($embed['playlist'] ?? null);
            $thumbnail = $this->values->string($embed['thumbnail'] ?? null);
            $url = $playlist ?? $thumbnail;
            if ($url !== null) {
                $aspect = is_array($embed['aspectRatio'] ?? null) ? $embed['aspectRatio'] : [];
                $attachments[] = [
                    'id' => $url,
                    'media_type' => 'video',
                    'mime_type' => 'video/mp4',
                    'width' => $this->values->integer($aspect['width'] ?? null) ?? 0,
                    'height' => $this->values->integer($aspect['height'] ?? null) ?? 0,
                    'byte_size' => 0,
                    'alt_text' => $this->values->string($embed['alt'] ?? null),
                    'created_at' => $published,
                    'url' => $url,
                    'thumbnail_url' => $thumbnail,
                ];
            }
        } elseif (str_starts_with($type, 'app.bsky.embed.external')) {
            $external = is_array($embed['external'] ?? null) ? $embed['external'] : [];
            $uri = $this->values->string($external['uri'] ?? null);
            if ($uri !== null) {
                $title = $this->values->string($external['title'] ?? null);
                $content = rtrim($content) . "\n\n" . ($title !== null && $title !== '' ? $title . "\n" : '') . $uri;
            }
        }

        return [$content, $attachments];
    }
    private function actor(string $query): string
    {
        $query = trim($query);

        if (str_starts_with($query, 'did:')) {
            return $query;
        }

        if (preg_match('~^(?:https?://)?(?:www\.)?bsky\.app/profile/([^/?#]+)~i', $query, $matches) === 1) {
            $query = rawurldecode($matches[1]);
        }

        $query = ltrim($query, '@');
        if ($query === '') {
            throw new RemoteDirectoryException('remote_handle_missing', 'Please provide a Bluesky profile.', 422);
        }

        if (str_starts_with($query, 'did:')) {
            return $query;
        }

        $data = $this->transport->fetchJson(
            self::BSKY_APPVIEW . 'com.atproto.identity.resolveHandle?handle=' . rawurlencode($query),
            RemoteHttpTransport::JSON_ACCEPT,
        );
        $did = $this->values->string($data['did'] ?? null);
        if ($did === null) {
            throw new RemoteDirectoryException('bluesky_handle_unknown', 'This Bluesky profile was not found.');
        }

        return $did;
    }
}
