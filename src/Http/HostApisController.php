<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Atproto\AtprotoInteractionRejectedException;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Federation\RemoteDirectoryException;
use AlohaSocial\Server\Interactions\AtprotoRemoteInteractions;
use Throwable;

/**
 * Read-only host APIs the shared UI needs beyond the core contract:
 * profiles directory, worker status, live-update cursor, remote lookup/
 * post/connections/search/engagement passthroughs, batched interactions
 * and post hydration, the federated timeline and quoted-post summaries.
 *
 * Extracted from FrontController's dispatch; the controller keeps
 * routing/auth/CSRF. Presentation helpers shared with the like/boost
 * interceptions are public here and reused by the facade.
 */
final class HostApisController
{
    private ?string $requestId = null;

    public function __construct(
        private readonly Runtime $runtime,
    ) {
    }

    public function handle(Request $request, ?AuthenticatedSession $session, ?string $ip = null): ?Response
    {
        $requestId = $request->attribute('request_id');
        $this->requestId = is_string($requestId) ? $requestId : null;

        if ($request->method === 'GET' && $request->path === '/api/v1/host/profiles') {
            $idsParam = $request->queryParam('ids');
            if (is_string($idsParam) && $idsParam !== '') {
                $ids = [];
                foreach (explode(',', $idsParam) as $candidate) {
                    $candidate = trim($candidate);
                    if ($candidate !== '' && preg_match('/^[A-Za-z0-9._@-]{1,200}$/', $candidate) === 1) {
                        $ids[] = $candidate;
                    }
                    if (count($ids) >= 200) {
                        break;
                    }
                }

                return Response::json([
                    'profiles' => $this->runtime->accountsAuth->accounts->displayNamesFor($ids),
                ]);
            }

            return Response::json([
                'profiles' => $this->runtime->accountsAuth->accounts->displayNames(),
            ]);
        }

        // Coarse liveness for the UI's empty-feed states: whether the
        // background worker is checking in. One indexed row, no internals —
        // feeds use it to tell "genuinely quiet" apart from "sync is paused".
        if ($request->method === 'GET' && $request->path === '/api/v1/host/status') {
            $beat = $this->runtime->database->fetchValue(
                "SELECT value FROM runtime_state WHERE name = 'worker'",
            );
            $age = is_numeric($beat) ? max(0, time() - (int) $beat) : null;

            return Response::json([
                'worker' => [
                    'online' => $age !== null && $age <= 90,
                    'heartbeat_age_seconds' => $age,
                ],
            ]);
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/lookup') {
            $identity = $session?->userId() ?? $ip ?? 'anonymous';
            $retryAfter = $this->runtime->rateLimiter->attempt('host.remote_lookup', $identity, 30, 60);
            if ($retryAfter !== null) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'rate_limited',
                            'message' => 'Too many profile lookups. Please wait a moment.',
                        ],
                    ],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $handle = trim((string) ($request->queryParam('handle') ?? ''));
            $cursor = $request->queryParam('cursor');
            $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;

            try {
                return Response::json($this->runtime->federation->remoteDirectory->lookup($handle, $cursor));
            } catch (RemoteDirectoryException $exception) {
                return $this->apiError($exception->status, $exception->errorCode, $exception->getMessage());
            } catch (Throwable) {
                return $this->apiError(502, 'remote_lookup_failed', 'The remote profile could not be loaded.');
            }
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/updates') {
            // This route is handled before the shared viewer assignment, so it
            // must resolve the signed-in account itself. Reading `$userId`
            // here used to emit an undefined-variable warning and answer 401
            // even for a valid session, which disabled live updates entirely.
            $viewerId = $session?->userId() ?? $request->userId;
            if ($viewerId === null) {
                return $this->apiError(401, 'not_authenticated', 'Sign in to follow live updates.');
            }

            $retryAfter = $this->runtime->rateLimiter->attempt('host.updates', $viewerId, 240, 60);
            if ($retryAfter !== null) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'rate_limited',
                            'message' => 'Too many update checks. Please wait a moment.',
                        ],
                    ],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $since = $request->queryParam('since');

            return Response::json($this->runtime->community->liveUpdates->changes(
                $viewerId,
                is_string($since) ? $since : null,
            ));
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/remote-post') {
            $identity = $session?->userId() ?? $ip ?? 'anonymous';
            $retryAfter = $this->runtime->rateLimiter->attempt('host.remote_post', $identity, 60, 60);
            if ($retryAfter !== null) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'rate_limited',
                            'message' => 'Too many post lookups. Please wait a moment.',
                        ],
                    ],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $id = trim((string) ($request->queryParam('id') ?? ''));
            if ($id === '') {
                return $this->apiError(422, 'remote_post_missing', 'Please provide a post.');
            }

            try {
                $thread = $this->runtime->federation->remoteDirectory->remotePost($id);

                // Keep the origin's public counters so feed cards can show the
                // real totals without fetching the thread again.
                $objectId = (string) $thread['post']['id'];
                $thread = $this->withLocalReplies($thread, $id, $objectId, $session?->userId());
                $this->runtime->federation->remoteEngagement->remember($objectId, $thread);

                return Response::json($thread);
            } catch (RemoteDirectoryException $exception) {
                // The store already has the post, but its origin is unreachable
                // (DNS failures are reported as 403 by the remote fetcher). A
                // cached card must still open instead of becoming a dead end in
                // the feed or in a notification. An authoritative 404 stays a
                // 404 so a deleted post is not resurrected from the cache.
                if ($exception->status !== 404) {
                    $cached = $this->presentRemotePost($id, $session?->userId());
                    if ($cached !== null) {
                        return Response::json([
                            'network' => 'activitypub',
                            'post' => $cached,
                            'parent' => null,
                            'replies' => [],
                            'profile' => null,
                        ]);
                    }
                }

                return $this->apiError($exception->status, $exception->errorCode, $exception->getMessage());
            } catch (Throwable) {
                return $this->apiError(502, 'remote_post_failed', 'The remote post could not be loaded.');
            }
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/remote-connections') {
            $identity = $session?->userId() ?? $ip ?? 'anonymous';
            $retryAfter = $this->runtime->rateLimiter->attempt('host.remote_connections', $identity, 30, 60);
            if ($retryAfter !== null) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'rate_limited',
                            'message' => 'Too many connection lookups. Please wait a moment.',
                        ],
                    ],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $handle = trim((string) ($request->queryParam('handle') ?? ''));
            $type = trim((string) ($request->queryParam('type') ?? ''));
            $cursor = $request->queryParam('cursor');
            $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;

            try {
                return Response::json($this->runtime->federation->remoteDirectory->remoteConnections($handle, $type, $cursor));
            } catch (RemoteDirectoryException $exception) {
                return $this->apiError($exception->status, $exception->errorCode, $exception->getMessage());
            } catch (Throwable) {
                return $this->apiError(502, 'remote_connections_failed', 'Connections could not be loaded.');
            }
        }

        // Cross-network discovery. Bluesky is read from the public AppView, the
        // Fediverse from the configured discovery instance (see
        // HostConfig::$discoveryInstance). Nothing is stored locally.
        if ($request->method === 'GET' && $request->path === '/api/v1/host/search') {
            $identity = $session?->userId() ?? $ip ?? 'anonymous';
            $retryAfter = $this->runtime->rateLimiter->attempt('host.remote_search', $identity, 40, 60);
            if ($retryAfter !== null) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'rate_limited',
                            'message' => 'Too many searches. Please wait a moment.',
                        ],
                    ],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $query = trim((string) ($request->queryParam('q') ?? ''));
            $type = trim((string) ($request->queryParam('type') ?? 'all'));
            $network = trim((string) ($request->queryParam('network') ?? 'all'));
            $cursor = $request->queryParam('cursor');
            $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;

            try {
                return Response::json($this->runtime->federation->remoteDirectory->search($query, $type, $network, $cursor));
            } catch (RemoteDirectoryException $exception) {
                return $this->apiError($exception->status, $exception->errorCode, $exception->getMessage());
            } catch (Throwable) {
                return $this->apiError(502, 'remote_search_failed', 'The search could not be completed.');
            }
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/remote-engagement') {
            $identity = $session?->userId() ?? $ip ?? 'anonymous';
            $retryAfter = $this->runtime->rateLimiter->attempt('host.remote_engagement', $identity, 60, 60);
            if ($retryAfter !== null) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'rate_limited',
                            'message' => 'Too many reaction lookups. Please wait a moment.',
                        ],
                    ],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $id = trim((string) ($request->queryParam('id') ?? ''));
            $type = trim((string) ($request->queryParam('type') ?? 'likes'));
            $cursor = $request->queryParam('cursor');
            $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;

            try {
                return Response::json($this->runtime->federation->remoteDirectory->remoteEngagement($id, $type, $cursor));
            } catch (RemoteDirectoryException $exception) {
                return $this->apiError($exception->status, $exception->errorCode, $exception->getMessage());
            } catch (Throwable) {
                return $this->apiError(502, 'remote_engagement_failed', 'Reactions could not be loaded.');
            }
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/interactions') {
            $ids = array_slice(explode(',', (string) ($request->queryParam('ids') ?? '')), 0, 80);
            $visible = [];
            $remote = [];
            $viewerId = $session?->userId();
            foreach ($ids as $id) {
                $id = trim($id);
                if ($id === '') {
                    continue;
                }

                if (AtprotoRemoteInteractions::supports($id)) {
                    if ($viewerId !== null && $this->runtime->federation->atprotoRemoteInteractions !== null) {
                        try {
                            $remote[$id] = $this->runtime->federation->atprotoRemoteInteractions->forUser($viewerId, $id);
                        } catch (AtprotoInteractionRejectedException) {
                            // Only currently followed, live and unblocked AT records are visible here.
                        }
                    }
                    continue;
                }

                if ($this->isRemoteObjectTarget($id)) {
                    $reactions = $this->runtime->app->reactions;
                    if ($viewerId !== null && mb_strlen($id) <= 2048 && $reactions !== null) {
                        try {
                            // The card state must exist for every cached post,
                            // including one whose author is not followed; the
                            // like action itself is no longer gated.
                            $remote[$id] = $this->remoteInteraction(
                                $this->runtime->federation->remoteReactions->snapshotFor($viewerId, $id),
                            );
                        } catch (ReactionException) {
                            // Core applies follow, visibility and block policy; unavailable items are omitted.
                        }
                    }
                    continue;
                }

                try {
                    // The interaction route must not reveal that a private post
                    // exists, and it must not return counts for a post the
                    // caller cannot read.
                    $this->runtime->app->posts->getVisible($id, $session?->userId());
                    $visible[] = $id;
                } catch (PostNotFoundException) {
                    continue;
                }
            }

            // Every time a card is displayed it asks for its interaction
            // state. Use that request to queue a counter refresh for entries
            // older than the view TTL; the worker drains the queue, so the
            // response never waits on a remote origin.
            if ($remote !== []) {
                $stale = $this->runtime->federation->remoteEngagement->staleObjects(array_keys($remote), 60);
                if ($stale !== []) {
                    $this->runtime->federation->remoteEngagementRefresher->requestRefresh($stale);
                }
            }

            return Response::json([
                'interactions' => array_replace(
                    $this->runtime->interactions->forPosts($visible, $viewerId),
                    $this->withRemoteEngagement($remote),
                ),
            ]);
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/posts') {
            $ids = array_slice(explode(',', (string) ($request->queryParam('ids') ?? '')), 0, 80);
            $posts = [];
            foreach ($ids as $id) {
                $id = trim($id);
                if ($id === '' || mb_strlen($id) > 512) {
                    continue;
                }

                try {
                    $post = $this->runtime->app->posts->getVisible($id, $session?->userId());
                    $posts[$id] = $this->runtime->app->media?->presentPost($post) ?? $post->toArray();
                } catch (PostNotFoundException) {
                    $remote = $this->presentRemotePost($id, $session?->userId());
                    if ($remote !== null) {
                        $posts[$id] = $remote;
                    }
                }
            }

            return Response::json(['posts' => $posts]);
        }

        // The federated timeline is the third public view a Nextcloud Social
        // reader expects next to the local and following feeds. It reads the
        // cached remote-post store, so paging it costs one bounded query and
        // never waits on a peer. An optional `tag` narrows it to posts that
        // mention a hashtag, which is what a federated hashtag page shows.
        if ($request->method === 'GET' && $request->path === '/api/v1/host/federated') {
            $before = $request->queryParam('before');
            $beforeId = $request->queryParam('before_id');
            $tag = $request->queryParam('tag');
            $media = $request->queryParam('media');
            if ($media !== null && !in_array($media, ['image', 'video'], true)) {
                return Response::json(
                    ['error' => 'invalid_media', 'message' => 'The media filter accepts image or video.'],
                    422,
                );
            }

            return Response::json($this->runtime->federation->federatedTimeline->page(
                $request->queryInt('limit', 20, 1, 40),
                is_string($before) && $before !== '' ? $before : null,
                is_string($beforeId) && $beforeId !== '' ? $beforeId : null,
                is_string($tag) && $tag !== '' ? $tag : null,
                $media,
            ));
        }

        // A quote stores the quoted object id, which is the ActivityPub note
        // URL for a local post (see ActivityFactory::noteIdFor). The UI needs
        // the summary back to draw the embedded card; resolve local notes from
        // the post table and remote notes through the same guarded fetcher the
        // remote views use. Unavailable or pending targets are simply absent.
        if ($request->method === 'GET' && $request->path === '/api/v1/host/quoted') {
            $identity = $session?->userId() ?? $ip ?? 'anonymous';
            $retryAfter = $this->runtime->rateLimiter->attempt('host.quoted', $identity, 120, 60);
            if ($retryAfter !== null) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'rate_limited',
                            'message' => 'Too many quote lookups. Please wait a moment.',
                        ],
                    ],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $ids = array_slice(explode(',', (string) ($request->queryParam('ids') ?? '')), 0, 40);
            $prefix = rtrim($this->runtime->config->instanceUrl, '/') . '/api/v1/posts/';
            $quoted = [];
            foreach ($ids as $objectId) {
                $objectId = trim($objectId);
                if ($objectId === '' || mb_strlen($objectId) > 2048) {
                    continue;
                }

                if (str_starts_with($objectId, $prefix)) {
                    $localId = rawurldecode(substr($objectId, strlen($prefix)));
                    if ($localId === '' || str_contains($localId, '/')) {
                        continue;
                    }

                    try {
                        $post = $this->runtime->app->posts->getVisible($localId, $session?->userId());
                    } catch (PostNotFoundException) {
                        continue;
                    }

                    $quoted[$objectId] = $this->runtime->app->media?->presentPost($post) ?? $post->toArray();
                    continue;
                }

                if (!preg_match('#^https?://#i', $objectId)) {
                    continue;
                }

                try {
                    $remote = $this->runtime->federation->remoteDirectory->remotePost($objectId);
                } catch (Throwable) {
                    // A removed, private or not-yet-fetched quote target stays
                    // an empty card rather than failing the whole feed.
                    continue;
                }

                $quoted[$objectId] = $remote['post'];
            }

            return Response::json(['quoted' => $quoted]);
        }

        return null;
    }

    /**
     * Adds local replies to a remote conversation.
     *
     * The remote origin only knows the replies it received. A reply written
     * here is stored with the remote post URL as its parent, so without this
     * merge it is visible in the author's profile but disappears from the
     * thread as soon as the page is reloaded. Only replies the viewer may read
     * are included, and a failed query leaves the remote thread untouched.
     *
     * @param array<string, mixed> $thread
     *
     * @return array<string, mixed>
     */
    private function withLocalReplies(array $thread, string $requestedId, string $objectId, ?string $viewerId): array
    {
        if (($thread['network'] ?? '') !== 'activitypub' || !is_array($thread['post'] ?? null)) {
            return $thread;
        }

        try {
            $rows = $this->runtime->database->fetchAll(
                'SELECT id, visibility FROM social_post'
                . ' WHERE (in_reply_to_id IN (:requested, :object)'
                . ' OR in_reply_to_remote_object_id IN (:requested, :object)) AND deleted_at IS NULL'
                . " AND (visibility IN ('public', 'unlisted') OR author_id = :viewer)"
                . ' ORDER BY published_at ASC, id ASC LIMIT 50',
                ['requested' => $requestedId, 'object' => $objectId, 'viewer' => $viewerId ?? ''],
            );
        } catch (Throwable) {
            return $thread;
        }

        $replies = is_array($thread['replies'] ?? null) ? array_values($thread['replies']) : [];
        $seen = [];
        foreach ($replies as $reply) {
            if (is_array($reply) && is_string($reply['id'] ?? null)) {
                $seen[$reply['id']] = true;
            }
        }

        $remoteCount = count($replies);
        $addedPublic = 0;
        foreach ($rows as $row) {
            $postId = is_string($row['id'] ?? null) ? $row['id'] : '';
            if ($postId === '') {
                continue;
            }

            // A peer that processed our Create may already list the note as a
            // descendant. Prefer the remote representation instead of showing
            // the same reply twice.
            try {
                $noteUrl = $this->runtime->federation->remoteReplies->noteUrlFor($postId);
            } catch (Throwable) {
                $noteUrl = '';
            }
            if ((isset($seen[$postId]) || ($noteUrl !== '' && isset($seen[$noteUrl])))) {
                continue;
            }

            try {
                $post = $this->runtime->app->posts->getVisible($postId, $viewerId);
            } catch (Throwable) {
                continue;
            }

            $replies[] = $this->runtime->app->media?->presentPost($post) ?? $post->toArray();
            $seen[$postId] = true;
            if ($noteUrl !== '') {
                $seen[$noteUrl] = true;
            }
            if (($row['visibility'] ?? null) === 'public' || ($row['visibility'] ?? null) === 'unlisted') {
                // Followers-only replies stay visible to their author, but
                // must not inflate the public counter cached for everyone.
                $addedPublic++;
            }
        }

        usort($replies, static function (mixed $left, mixed $right): int {
            $leftAt = is_array($left) && is_string($left['published_at'] ?? null) ? $left['published_at'] : '';
            $rightAt = is_array($right) && is_string($right['published_at'] ?? null) ? $right['published_at'] : '';

            return strcmp($leftAt, $rightAt);
        });

        $thread['replies'] = $replies;
        $reported = is_numeric($thread['post']['replies_count'] ?? null)
            ? (int) $thread['post']['replies_count']
            : $remoteCount;
        // The origin's total already counts its own replies; local public
        // replies are new to it and are added once.
        $thread['post']['replies_count'] = max($reported, $remoteCount) + $addedPublic;

        return $thread;
    }

    /**
     * Hydrate a cached federated post for the shared card without a network
     * call. The home timeline uses the same entry shape, so a For You card and
     * a Following card render from one representation.
     *
     * @return array<string, mixed>|null
     */
    private function presentRemotePost(string $id, ?string $viewerId): ?array
    {
        $repository = new PdoRemotePostRepository($this->runtime->database);
        // Feed cards link to the object id, while the store is keyed by the
        // activity id. Resolve both so a cached post keeps opening through the
        // same URL the card and a notification use.
        $post = str_starts_with($id, 'at://')
            ? $repository->findPostByObjectId($id)
            : ($repository->findByActivityId($id) ?? $repository->findPostByObjectId($id));
        if (!$post instanceof RemotePost
            || $post->deletedAt !== null
            || !$this->runtime->federation->remotePostAccess->viewerMayRead($post, $viewerId)
        ) {
            return null;
        }

        $entry = new TimelineEntry(
            id: $post->activityId,
            authorId: $post->actorId,
            objectId: $post->objectId,
            objectAuthorId: $post->objectAuthorId,
            content: $post->content,
            contentWarning: $post->contentWarning,
            publishedAt: $post->publishedAt,
            boostedBy: $post->kind === RemotePostKind::Boost ? $post->actorId : null,
        );
        $presented = $this->runtime->app->media?->presentTimelineEntries([$entry])[0]
            ?? $entry->toArray();

        // The caller asked for this key. A boost is hydrated by its object id
        // when a card fetches the original, so keep the requested id stable.
        $presented['id'] = $id;
        $presented['is_remote'] = true;

        // A federated post carries its origin's public totals. Without them a
        // feed card can only show zero likes and zero replies, because the
        // local tables know nothing about reactions on another server.
        $engagement = $this->runtime->federation->remoteEngagement->counts([$id, $post->objectId]);
        $counts = $engagement[$id] ?? $engagement[$post->objectId] ?? null;
        if ($counts !== null) {
            $presented['likes_count'] = $counts['likes'];
            $presented['boosts_count'] = $counts['boosts'];
            $presented['replies_count'] = $counts['replies'];
        }

        return $presented;
    }

    /**
     * Timelines address a cached remote post by its activity id, while the
     * core reaction service looks it up by object id. Both are the same post
     * to the reader, so resolve the alias before reacting.
     */
    public function remoteObjectId(string $id): string
    {
        if (str_starts_with($id, 'at://')
            || (!str_starts_with($id, 'http://') && !str_starts_with($id, 'https://'))
        ) {
            return $id;
        }

        $post = (new PdoRemotePostRepository($this->runtime->database))->findByActivityId($id);
        if ($post !== null && $post->objectId !== '') {
            return $post->objectId;
        }

        return $id;
    }

    public function isRemoteObjectTarget(string $id): bool
    {
        if ($id === '' || mb_strlen($id) > 2048) {
            return false;
        }

        $parts = parse_url($id);

        return is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && isset($parts['host']);
    }

    /**
     * A Bluesky like is a record in the member's own PDS repository. Without
     * a connected identity there is nowhere to publish it, so the card needs
     * an actionable answer instead of a generic 502.
     */
    public function atprotoInteractionAccountError(): Response
    {
        return $this->apiError(
            409,
            'atproto_account_not_connected',
            'Connect a Bluesky account in Settings to like or boost Bluesky posts.',
        );
    }

    public function atprotoInteractionError(AtprotoInteractionRejectedException $exception): Response
    {
        if ($exception->reason === AtprotoInteractionRejectedException::BLOCKED_ACTOR) {
            return $this->apiError(403, 'blocked_actor', $exception->getMessage());
        }

        return $this->apiError(404, 'atproto_post_unavailable', 'This AT Protocol post is not available.');
    }

    /**
     * @param array<string, mixed> $status
     * @return array{favourites_count: int, favourited: bool, reblogs_count: int, reblogged: bool, replies_count: int, emoji_reactions: list<array{emoji: string, count: int}>}
     */
    private function remoteInteraction(array $status): array
    {
        $viewer = is_array($status['viewer'] ?? null) ? $status['viewer'] : [];
        $favourited = ($viewer['favourited'] ?? false) === true;
        $reblogged = ($viewer['reblogged'] ?? false) === true;

        // The viewer's own reaction is a fact even when the origin total is
        // unknown or stale. Showing 0 likes on a card the viewer just liked
        // contradicts the pressed button; the export is never below one then.
        return [
            'favourites_count' => $favourited ? 1 : 0,
            'favourited' => $favourited,
            'reblogs_count' => $reblogged ? 1 : 0,
            'reblogged' => $reblogged,
            'replies_count' => 0,
            'emoji_reactions' => [],
        ];
    }

    /**
     * The action response a remote like or boost returns: viewer state plus
     * the cached origin totals, so the card does not fall back to zero.
     *
     * @param array<string, mixed> $interaction
     *
     * @return array<string, mixed>
     */
    public function remoteInteractionWithCounts(array $interaction, string $objectId): array
    {
        $result = $this->remoteInteraction($interaction);
        $cached = $this->runtime->federation->remoteEngagement->counts([$objectId])[$objectId] ?? null;
        if ($cached !== null) {
            $result['favourites_count'] = max((int) $cached['likes'], $result['favourited'] ? 1 : 0);
            $result['reblogs_count'] = max((int) $cached['boosts'], $result['reblogged'] ? 1 : 0);
            $result['replies_count'] = $cached['replies'];

            return $result;
        }

        $result['favourites_count'] = (int) ($interaction['favourites_count'] ?? 0);
        $result['reblogs_count'] = (int) ($interaction['reblogs_count'] ?? 0);

        return $result;
    }

    /**
     * Add the origin's public totals to the viewer's remote interaction
     * snapshot. The core only knows whether the viewer liked or boosted the
     * post, so without the cache a card shows "1" for a post with 400 likes.
     *
     * @param array<string, array<string, mixed>> $remote
     *
     * @return array<string, array<string, mixed>>
     */
    private function withRemoteEngagement(array $remote): array
    {
        if ($remote === []) {
            return $remote;
        }

        // Cards address a post by its activity id, the cache stores the
        // object id, and AT records use the same uri for both.
        $aliases = [];
        $lookup = [];
        foreach (array_keys($remote) as $id) {
            $aliases[$id] = $this->remoteObjectId($id);
            $lookup[] = $id;
            $lookup[] = $aliases[$id];
        }

        $counts = $this->runtime->federation->remoteEngagement->counts(array_values(array_unique($lookup)));
        foreach ($remote as $id => $interaction) {
            $cached = $counts[$id] ?? $counts[$aliases[$id]] ?? null;
            if ($cached === null) {
                continue;
            }

            $remote[$id]['favourites_count'] = max(
                (int) $cached['likes'],
                ($remote[$id]['favourited'] ?? false) === true ? 1 : 0,
            );
            $remote[$id]['reblogs_count'] = max(
                (int) $cached['boosts'],
                ($remote[$id]['reblogged'] ?? false) === true ? 1 : 0,
            );
            $remote[$id]['replies_count'] = $cached['replies'];
        }

        return $remote;
    }

    /**
     * Keeps a new direct message inside the existing conversation.
     *
     * The core gives every post without a parent its own conversation root.
     * The composer now supplies the latest message, but an API client could
     * still create a second root for the same participants. Linking the new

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
