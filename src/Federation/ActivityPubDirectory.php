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
 * ActivityPub client for remote-directory lookups: WebFinger/handle
 * resolution, actor documents, outboxes, threads, connections and
 * discovery search. Extracted from RemoteDirectory; the Mastodon
 * fallback reads go through MastodonDirectory.
 *
 * @internal collaborator of RemoteDirectory; not a public API.
 */
final class ActivityPubDirectory
{
    private const ACTOR_CACHE_TTL_SECONDS = 300;

    private const ACTOR_CACHE_MAX_ENTRIES = 512;

    /**
     * Actor documents already fetched. Entries expire and the cache is
     * bounded: the directory also lives in the long-lived worker/stream
     * processes, where an unbounded per-process cache would grow forever
     * and keep serving fallback profiles fetched during a transient outage.
     *
     * @var array<string, array{profile: array<string, mixed>, expires: int}>
     */
    private array $actorCache = [];

    public function __construct(
        private readonly RemoteHttpTransport $transport,
        private readonly RemoteValues $values,
        private readonly MastodonDirectory $mastodon,
        private readonly string $discoveryInstance,
    ) {
    }

    /**
     * @return array{0: string, 1: string}|null user and host
     */
    private function parseHandle(string $query): ?array
    {
        $query = trim($query);

        if (preg_match('~^https?://~i', $query) === 1 && filter_var($query, FILTER_VALIDATE_URL) !== false) {
            $host = parse_url($query, PHP_URL_HOST);
            $path = parse_url($query, PHP_URL_PATH);
            if (!is_string($host) || $host === '' || !is_string($path)) {
                return null;
            }

            if (preg_match('~^/@([^/]+)~', $path, $matches) === 1
                || preg_match('~^/users/([^/]+)~', $path, $matches) === 1
            ) {
                return [rawurldecode($matches[1]), $host];
            }

            return null;
        }

        $address = ltrim($query, '@');
        $at = strrpos($address, '@');
        if ($at === false) {
            return null;
        }

        $user = substr($address, 0, $at);
        $host = substr($address, $at + 1);

        return $user !== '' && $host !== '' && !str_contains($user, '@') ? [$user, $host] : null;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function resolveActor(string $query): array
    {
        $actorUrl = $this->actorUrl($query);
        $actor = $this->transport->fetchJson($actorUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);

        return [$actorUrl, $actor];
    }

    /**
     * @return array{kind: string, profile: array<string, mixed>, posts: list<array<string, mixed>>, cursor: ?string}
     */
    public function lookup(string $query, ?string $cursor): array
    {
        $handle = $this->parseHandle($query);

        try {
            [$actorUrl, $actor] = $this->resolveActor($query);
            $profile = $this->profile($actor, $actorUrl);

            $outbox = $this->values->link($actor['outbox'] ?? null);
            [$posts, $next, $total] = $this->posts($outbox, $cursor, $profile);
            if ($total !== null) {
                $profile['posts_count'] = $total;
            }

            return [
                'kind' => 'activitypub',
                'profile' => $profile,
                'posts' => $posts,
                'cursor' => $next,
            ];
        } catch (RemoteDirectoryException $exception) {
            // Some instances enable authorized fetch and answer 401/403 to
            // an unsigned actor request. Their public Mastodon-compatible API
            // still exposes the same profile, so use it for reading. The
            // actor document stays the authority for following.
            if (in_array($exception->status, [401, 403], true) && $handle !== null) {
                $fallback = $this->mastodon->lookup($handle[0], $handle[1], $cursor);
                if ($fallback !== null) {
                    return $fallback;
                }
            }

            throw $exception;
        }
    }

    /**
     * @param callable(string, ?string): array{kind: string, profile: array<string, mixed>, posts: list<array<string, mixed>>, cursor: ?string} $lookup
     * @return array{accounts: list<array<string, mixed>>, posts: list<array<string, mixed>>, cursor: ?string, notes: list<string>}
     */
    public function search(string $query, string $type, ?string $cursor, callable $lookup): array
    {
        $accounts = [];
        $posts = [];
        $notes = [];

        if ($this->parseHandle($query) !== null || str_starts_with($query, 'did:')) {
            $lookup = $lookup($query, $cursor);

            return [
                'accounts' => [$lookup['profile']],
                'posts' => $lookup['posts'],
                'cursor' => $lookup['cursor'],
                'notes' => $notes,
            ];
        }

        $host = $this->discoveryHost();
        if ($host === null) {
            $notes[] = 'No discovery instance is configured for keyword search in the fediverse.';

            return ['accounts' => [], 'posts' => [], 'cursor' => null, 'notes' => $notes];
        }

        $base = 'https://' . $host . '/api/';

        if ($type !== 'posts') {
            $search = $this->mastodon->search($host, $query, 'accounts', $cursor);
            foreach ($search['accounts'] as $account) {
                $accounts[] = $this->mastodon->profile($account, $host);
            }
        }

        if ($type !== 'accounts') {
            if (str_starts_with($query, '#')) {
                $tag = ltrim($query, '#');
                $url = $base . 'v1/timelines/tag/' . rawurlencode($tag) . '?limit=25';
                $list = $this->transport->fetchJson($url, RemoteHttpTransport::JSON_ACCEPT);
                foreach (is_array($list) ? $list : [] as $status) {
                    if (!is_array($status)) {
                        continue;
                    }
                    $mapped = $this->mastodon->post($status, $host);
                    if ($mapped !== null) {
                        $posts[] = $mapped;
                    }
                }
            } else {
                $search = $this->mastodon->search($host, $query, 'statuses', $cursor);
                foreach ($search['statuses'] as $status) {
                    if (!is_array($status)) {
                        continue;
                    }
                    $mapped = $this->mastodon->post($status, $host);
                    if ($mapped !== null) {
                        $posts[] = $mapped;
                    }
                }
            }
        }

        return [
            'accounts' => $accounts,
            'posts' => $posts,
            'cursor' => null,
            'notes' => $notes,
        ];
    }

    /**
     * @return array{
     *     network: string,
     *     post: array<string, mixed>,
     *     parent: ?array<string, mixed>,
     *     replies: list<array<string, mixed>>,
     *     profile: ?array<string, mixed>
     * }
     */
    public function thread(string $url): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        $statusId = $this->mastodon->statusId($url);
        if ($statusId !== null && is_string($host) && $host !== '') {
            try {
                return $this->mastodon->thread($host, $statusId, $url);
            } catch (RemoteDirectoryException) {
                // Not every ActivityPub server exposes the Mastodon API, and
                // the API may hide a status that the object endpoint still
                // serves to an unauthenticated request.
            }
        }

        $note = $this->transport->fetchJson($url, RemoteHttpTransport::ACTIVITY_ACCEPT);
        if (isset($note['object']) && is_array($note['object'])) {
            $note = $note['object'];
        }

        // The document served at this URL must identify as this object;
        // a redirect (or confused peer) serving a different note must not
        // be presented — or counted — as the requested post.
        $noteId = $this->values->link($note['id'] ?? null);
        if ($noteId !== null && !$this->samePostIdentity($url, $noteId)) {
            throw new RemoteDirectoryException(
                'remote_post_mismatch',
                'The document does not identify the requested post.',
                502,
            );
        }

        $authorUrl = $this->values->firstLink($note['attributedTo'] ?? null);
        $profile = $authorUrl !== null ? $this->resolveActorProfile($authorUrl, false) : null;

        $likes = $this->transport->collectionCount($this->values->link($note['likes'] ?? null));
        $boosts = $this->transport->collectionCount($this->values->link($note['shares'] ?? null));
        $repliesUrl = $this->values->link($note['replies'] ?? null);
        $replyTotal = $this->transport->collectionCount($repliesUrl);

        $post = $this->post($note, $profile ?? [], [
            'likes' => $likes,
            'replies' => $replyTotal,
            'boosts' => $boosts,
        ]);
        if ($post === null) {
            throw new RemoteDirectoryException(
                'remote_post_unavailable',
                'This post is not publicly available.',
                404,
            );
        }

        $parent = null;
        $parentUrl = $this->values->link($note['inReplyTo'] ?? null);
        if ($parentUrl !== null) {
            try {
                $parentNote = $this->transport->fetchJson($parentUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
                if (isset($parentNote['object']) && is_array($parentNote['object'])) {
                    $parentNote = $parentNote['object'];
                }
                $parentId = $this->values->link($parentNote['id'] ?? null);
                if ($parentId !== null && !$this->samePostIdentity($parentUrl, $parentId)) {
                    throw new RemoteDirectoryException(
                        'remote_post_mismatch',
                        'The parent document does not identify the requested post.',
                        502,
                    );
                }
                $parentAuthor = $this->values->firstLink($parentNote['attributedTo'] ?? null);
                $parent = $this->post(
                    $parentNote,
                    $parentAuthor !== null ? $this->resolveActorProfile($parentAuthor, false) : [],
                );
            } catch (RemoteDirectoryException) {
                $parent = null;
            }
        }

        $replies = $this->replies($repliesUrl);
        if ($replyTotal === null) {
            $post['replies_count'] = count($replies);
        }

        return [
            'network' => 'activitypub',
            'post' => $post,
            'parent' => $parent,
            'replies' => $replies,
            'profile' => $profile,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function replies(?string $repliesUrl): array
    {
        if ($repliesUrl === null) {
            return [];
        }

        try {
            $collection = $this->transport->fetchJson($repliesUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
        } catch (RemoteDirectoryException) {
            return [];
        }

        if (isset($collection['first'])) {
            $first = $collection['first'];
            if (is_array($first) && !array_is_list($first)) {
                $collection = $first;
            } else {
                $firstUrl = $this->values->link($first);
                if ($firstUrl !== null) {
                    try {
                        $collection = $this->transport->fetchJson($firstUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
                    } catch (RemoteDirectoryException) {
                        return [];
                    }
                }
            }
        }

        $items = $collection['orderedItems'] ?? $collection['items'] ?? [];
        $replies = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_string($item)) {
                try {
                    $item = $this->transport->fetchJson($item, RemoteHttpTransport::ACTIVITY_ACCEPT);
                } catch (RemoteDirectoryException) {
                    continue;
                }
            }
            if (!is_array($item)) {
                continue;
            }

            $object = is_array($item['object'] ?? null) ? $item['object'] : $item;
            $author = $this->values->firstLink($object['attributedTo'] ?? null);
            $reply = $this->post(
                $object,
                $author !== null ? $this->resolveActorProfile($author, false) : [],
            );
            if ($reply !== null) {
                $replies[] = $reply;
            }

            if (count($replies) >= 20) {
                break;
            }
        }

        return $replies;
    }

    /**
     * @return array{network: string, profiles: list<array<string, mixed>>, cursor: ?string}
     */
    public function connections(string $query, string $type, ?string $cursor): array
    {
        $handle = $this->parseHandle($query);
        if ($handle !== null) {
            try {
                $fallback = $this->mastodon->connections($handle[0], $handle[1], $type, $cursor);
                if ($fallback !== null) {
                    return $fallback;
                }
            } catch (RemoteDirectoryException) {
                // Fall through to the actor's ActivityPub collection.
            }
        }

        [$actorUrl, $actor] = $this->resolveActor($query);
        $collectionUrl = $this->values->link($actor[$type] ?? null);
        if ($collectionUrl === null) {
            return ['network' => 'activitypub', 'profiles' => [], 'cursor' => null];
        }

        $url = $cursor ?? $collectionUrl;
        if ($cursor !== null && !$this->values->sameOrigin($cursor, $collectionUrl)) {
            throw new RemoteDirectoryException('remote_cursor_invalid', 'The next page does not belong to this profile.');
        }

        $collection = $this->transport->fetchJson($url, RemoteHttpTransport::ACTIVITY_ACCEPT);
        $next = $this->values->link($collection['next'] ?? null);

        if ($cursor === null && isset($collection['first'])) {
            $first = $collection['first'];
            if (is_array($first) && !array_is_list($first)) {
                $collection = $first;
                $next = $this->values->link($collection['next'] ?? null);
            } else {
                $firstUrl = $this->values->link($first);
                if ($firstUrl !== null && $this->values->sameOrigin($firstUrl, $collectionUrl)) {
                    $collection = $this->transport->fetchJson($firstUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
                    $next = $this->values->link($collection['next'] ?? null);
                }
            }
        }

        $items = $collection['orderedItems'] ?? $collection['items'] ?? [];
        $profiles = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $actorLink = is_string($item)
                ? $item
                : $this->values->link(is_array($item) ? ($item['object'] ?? $item) : null);
            if ($actorLink === null) {
                continue;
            }

            $profiles[] = $this->resolveActorProfile($actorLink, false);
            if (count($profiles) >= 20) {
                break;
            }
        }

        return ['network' => 'activitypub', 'profiles' => $profiles, 'cursor' => $next];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveActorProfile(string $actorUrl, bool $withCounts = true): array
    {
        if (isset($this->actorCache[$actorUrl])) {
            $entry = $this->actorCache[$actorUrl];
            if ($entry['expires'] > time()) {
                $cached = $entry['profile'];
                if (!$withCounts) {
                    $cached['followers_count'] = null;
                    $cached['following_count'] = null;
                }

                return $cached;
            }

            unset($this->actorCache[$actorUrl]);
        }

        try {
            $actor = $this->transport->fetchJson($actorUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
            $profile = $this->profile($actor, $actorUrl, $withCounts);
        } catch (RemoteDirectoryException) {
            $profile = $this->fallbackActorProfile($actorUrl);
        }

        if (count($this->actorCache) >= self::ACTOR_CACHE_MAX_ENTRIES) {
            unset($this->actorCache[array_key_first($this->actorCache)]);
        }

        $this->actorCache[$actorUrl] = [
            'profile' => $profile,
            'expires' => time() + self::ACTOR_CACHE_TTL_SECONDS,
        ];

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private function fallbackActorProfile(string $actorUrl): array
    {
        $host = parse_url($actorUrl, PHP_URL_HOST);
        $path = parse_url($actorUrl, PHP_URL_PATH);
        $name = '';

        if (is_string($path)) {
            $segments = array_values(array_filter(
                explode('/', $path),
                static fn (string $part): bool => $part !== '',
            ));
            $last = $segments !== [] ? $segments[count($segments) - 1] : '';
            $name = rawurldecode(ltrim($last, '@'));
        }

        $host = is_string($host) ? $host : '';
        $handle = '@' . ($name !== '' ? $name : $host) . ($host !== '' ? '@' . $host : '');

        return [
            'id' => $actorUrl,
            'handle' => $handle,
            'display_name' => $name !== '' ? $name : $handle,
            'url' => $actorUrl,
            'avatar' => null,
            'banner' => null,
            'bio' => null,
            'followers_count' => null,
            'following_count' => null,
            'posts_count' => null,
            'inbox' => null,
            'outbox' => null,
            'is_remote' => true,
            'can_follow' => false,
            'network' => 'activitypub',
            'published_at' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     * @param array<string, mixed> $actor
     */
    public function profile(array $actor, string $actorUrl, bool $withCounts = true): array
    {
        $documentId = $this->values->string($actor['id'] ?? null);
        if ($documentId !== null && rtrim($documentId, '/') !== rtrim($actorUrl, '/')) {
            // The document served at this URL identifies somebody else:
            // its inbox/handle must not be trusted for this actor (the
            // caller falls back to the safe derived profile, unfollowable).
            throw new RemoteDirectoryException(
                'remote_actor_mismatch',
                'The actor document does not identify the requested actor.',
                502,
            );
        }

        $id = $documentId ?? $actorUrl;
        $host = parse_url($id, PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : '';
        $preferred = $this->values->string($actor['preferredUsername'] ?? null) ?? '';
        $handle = $preferred !== ''
            ? '@' . $preferred . ($host !== '' ? '@' . $host : '')
            : ($this->values->string($actor['name'] ?? null) ?? $id);

        $inbox = $this->values->link($actor['inbox'] ?? null);
        $outbox = $this->values->link($actor['outbox'] ?? null);
        $followers = $this->values->link($actor['followers'] ?? null);
        $following = $this->values->link($actor['following'] ?? null);

        $name = $this->values->string($actor['name'] ?? null);
        $summary = $this->values->string($actor['summary'] ?? null);

        return [
            'id' => $id,
            'handle' => $handle,
            'display_name' => $name !== null && $name !== '' ? $name : $handle,
            'url' => $this->values->link($actor['url'] ?? null) ?? $id,
            'avatar' => $this->values->imageUrl($actor['icon'] ?? null),
            'banner' => $this->values->imageUrl($actor['image'] ?? null),
            'bio' => HtmlText::toPlainText($summary, 5_000),
            'followers_count' => $withCounts ? $this->transport->collectionCount($followers) : null,
            'following_count' => $withCounts ? $this->transport->collectionCount($following) : null,
            'posts_count' => null,
            'inbox' => $inbox,
            'outbox' => $outbox,
            'followers_url' => $followers,
            'following_url' => $following,
            'is_remote' => true,
            'can_follow' => $inbox !== null,
            'network' => 'activitypub',
            'published_at' => $this->values->string($actor['published'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $profile
     *
     * @return array{0: list<array<string, mixed>>, 1: ?string, 2: ?int}
     */
    private function posts(?string $outbox, ?string $cursor, array $profile): array
    {
        if ($outbox === null) {
            return [[], null, null];
        }

        $url = $cursor ?? $outbox;
        if ($cursor !== null && !$this->values->sameOrigin($cursor, $outbox)) {
            throw new RemoteDirectoryException('remote_cursor_invalid', 'The next page does not belong to this profile.');
        }

        $collection = $this->transport->fetchJson($url, RemoteHttpTransport::ACTIVITY_ACCEPT);
        $total = $this->values->integer($collection['totalItems'] ?? null);
        $next = $this->values->link($collection['next'] ?? null);

        if ($cursor === null && isset($collection['first'])) {
            $first = $collection['first'];
            if (is_array($first) && !array_is_list($first)) {
                $collection = $first;
                $next = $this->values->link($collection['next'] ?? null);
            } else {
                $firstUrl = $this->values->link($first);
                if ($firstUrl !== null && $this->values->sameOrigin($firstUrl, $outbox)) {
                    $collection = $this->transport->fetchJson($firstUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
                    $next = $this->values->link($collection['next'] ?? null);
                }
            }
        }

        $items = $collection['orderedItems'] ?? $collection['items'] ?? [];
        $total ??= $this->values->integer($collection['totalItems'] ?? null);
        $posts = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $object = $item['object'] ?? $item;
            if (!is_array($object)) {
                continue;
            }

            $type = strtolower($this->values->string($object['type'] ?? null) ?? '');
            if (!in_array($type, ['note', 'article', 'page', 'question', 'video'], true)) {
                continue;
            }

            // An outbox page belongs to the profile actor: an item naming
            // a different author is foreign content mixed into the page
            // and must not be presented under this profile's handle.
            $author = $this->values->firstLink($object['attributedTo'] ?? null);
            if ($author === null || rtrim($author, '/') !== rtrim((string) ($profile['id'] ?? ''), '/')) {
                continue;
            }

            $post = $this->post($object, $profile);
            if ($post !== null) {
                $posts[] = $post;
            }

            if (count($posts) >= RemoteValues::MAX_POSTS) {
                break;
            }
        }

        return [$posts, $next, $total];
    }

    /**
     * @param array<string, mixed> $note
     * @param array<string, mixed> $profile
     * @param array{likes?: ?int, replies?: ?int, boosts?: ?int} $counts
     *
     * @return array<string, mixed>|null
     */
    public function post(array $note, array $profile, array $counts = []): ?array
    {
        $id = $this->values->link($note['id'] ?? null);
        if ($id === null) {
            return null;
        }

        $author = $this->values->firstLink($note['attributedTo'] ?? null) ?? '';
        $published = $this->values->string($note['published'] ?? null) ?? '';
        $summary = $this->values->string($note['summary'] ?? null);
        $attachments = $this->attachments($note, $published);

        return [
            'id' => $id,
            'author_id' => $author !== '' ? $author : $id,
            'author_handle' => $this->values->string($profile['handle'] ?? null),
            'author_display_name' => $this->values->string($profile['display_name'] ?? null),
            'author_avatar' => $this->values->string($profile['avatar'] ?? null),
            'content' => HtmlText::toPlainText($this->values->string($note['content'] ?? null), 10_000),
            'content_warning' => $summary !== null && trim($summary) !== ''
                ? HtmlText::toPlainText($summary, 500)
                : null,
            'visibility' => $this->values->visibility($note) ?? 'unlisted',
            'published_at' => $published,
            'edited_at' => $this->values->string($note['updated'] ?? null),
            'deleted_at' => null,
            'in_reply_to_id' => $this->values->link($note['inReplyTo'] ?? null),
            'recipient_ids' => [],
            'attachments' => $attachments,
            'poll' => null,
            'kind' => 'post',
            'object_id' => null,
            'object_author_id' => null,
            'boosted_by' => null,
            'is_remote' => true,
            'likes_count' => isset($counts['likes']) ? $counts['likes'] : null,
            'replies_count' => isset($counts['replies']) ? $counts['replies'] : null,
            'boosts_count' => isset($counts['boosts']) ? $counts['boosts'] : null,
            'external_url' => $id,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     * @param array<string, mixed> $note
     */
    private function attachments(array $note, string $published): array
    {
        $values = $note['attachment'] ?? [];
        if (!is_array($values)) {
            return [];
        }

        $attachments = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }

            $url = $this->values->link($value['url'] ?? null);
            if ($url === null) {
                continue;
            }

            $mime = $this->values->string($value['mediaType'] ?? null) ?? '';
            $type = strtolower($this->values->string($value['type'] ?? null) ?? '');
            $kind = str_starts_with($mime, 'video/') || $type === 'video'
                ? 'video'
                : (str_starts_with($mime, 'audio/') ? 'audio' : 'image');

            $attachments[] = [
                'id' => $url,
                'media_type' => $kind,
                'mime_type' => $mime !== '' ? $mime : ($kind === 'image' ? 'image/*' : $kind . '/*'),
                'width' => $this->values->integer($value['width'] ?? null) ?? 0,
                'height' => $this->values->integer($value['height'] ?? null) ?? 0,
                'byte_size' => 0,
                'alt_text' => $this->values->string($value['name'] ?? null),
                'created_at' => $published,
                'url' => $url,
                'thumbnail_url' => null,
            ];
        }

        return $attachments;
    }
    /**
     * Whether a fetched document id identifies the requested post: exact
     * (trailing-slash tolerant) match, or the same host + numeric status
     * id — the short web form `/@alice/100` and the canonical
     * `/users/alice/statuses/100` are one object.
     */
    private function samePostIdentity(string $requestedUrl, string $documentId): bool
    {
        if (rtrim($documentId, '/') === rtrim($requestedUrl, '/')) {
            return true;
        }
        $requestedStatusId = $this->mastodon->statusId($requestedUrl);
        $documentStatusId = $this->mastodon->statusId($documentId);

        return $requestedStatusId !== null
            && $requestedStatusId === $documentStatusId
            && parse_url($requestedUrl, PHP_URL_HOST) === parse_url($documentId, PHP_URL_HOST);
    }

    private function discoveryHost(): ?string
    {
        $value = strtolower(trim($this->discoveryInstance));
        if ($value === '') {
            return null;
        }

        if (str_contains($value, '://')) {
            $host = parse_url($value, PHP_URL_HOST);

            return is_string($host) && $host !== '' ? $host : null;
        }

        return preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $value) === 1 ? $value : null;
    }

    private function actorUrl(string $query): string
    {
        $query = trim($query);

        if (preg_match('#^https?://#i', $query) === 1 && filter_var($query, FILTER_VALIDATE_URL) !== false) {
            return $query;
        }

        $address = ltrim($query, '@');
        $at = strrpos($address, '@');
        if ($at === false) {
            throw new RemoteDirectoryException(
                'remote_handle_invalid',
                'Please provide a profile like @name@server.tld or a profile URL.',
                422,
            );
        }

        $user = substr($address, 0, $at);
        $host = substr($address, $at + 1);
        if ($user === '' || $host === '' || str_contains($user, '@')) {
            throw new RemoteDirectoryException('remote_handle_invalid', 'This profile handle is invalid.', 422);
        }

        $resource = 'acct:' . $user . '@' . $host;
        $webfinger = 'https://' . $host . '/.well-known/webfinger?resource=' . rawurlencode($resource);
        $document = $this->transport->fetchJson($webfinger, RemoteHttpTransport::JRD_ACCEPT);

        $links = $document['links'] ?? [];
        foreach (is_array($links) ? $links : [] as $link) {
            if (!is_array($link) || ($link['rel'] ?? null) !== 'self') {
                continue;
            }

            $type = $this->values->string($link['type'] ?? null) ?? '';
            if ($type === '' || str_contains($type, 'activity+json') || str_contains($type, 'ld+json')) {
                $href = $this->values->string($link['href'] ?? null);
                if ($href !== null) {
                    return $href;
                }
            }
        }

        throw new RemoteDirectoryException(
            'webfinger_not_found',
            'The server did not publish an ActivityPub profile for this handle.',
            404,
        );
    }
}
