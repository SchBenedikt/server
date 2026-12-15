<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation;

use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\MentionTarget;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use Throwable;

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
 * Resolves public Fediverse and Bluesky profiles for the standalone UI.
 *
 * ActivityPub profiles go through WebFinger, the actor document and the
 * actor's public outbox. Bluesky profiles use the unauthenticated public
 * AppView. Both paths are outbound, peer-controlled requests, so every URL is
 * checked by the federation target guard and fetched with a byte limit. The
 * requested profile may be a handle (`@user@host`, `user.bsky.social`) or an
 * absolute profile/actor URL.
 */
final class RemoteDirectory implements ActorInboxResolver
{
    private readonly RemoteHttpTransport $transport;

    private readonly RemoteValues $values;

    private readonly MastodonDirectory $mastodon;

    private readonly BlueskyDirectory $bluesky;

    private readonly ActivityPubDirectory $activityPub;

    /**
     * @param null|callable(string, string, string): array<string, string> $signer
     */
    public function __construct(
        BoundedHttpClient $http,
        FederationTargetGuard $guard,
        string $discoveryInstance = 'mastodon.social',
        ?callable $signer = null,
    ) {
        $this->values = new RemoteValues();
        $this->transport = new RemoteHttpTransport($http, $guard, $this->values, $signer);
        $this->mastodon = new MastodonDirectory($this->transport, $this->values);
        $this->bluesky = new BlueskyDirectory($this->transport, $this->values);
        $this->activityPub = new ActivityPubDirectory($this->transport, $this->values, $this->mastodon, $discoveryInstance);
    }

    /**
     * @return array{kind: string, profile: array<string, mixed>, posts: list<array<string, mixed>>, cursor: ?string}
     */
    public function lookup(string $query, ?string $cursor = null): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new RemoteDirectoryException('remote_handle_missing', 'Please provide a fediverse or Bluesky profile.', 422);
        }

        if ($this->bluesky->isBlueskyQuery($query)) {
            return $this->bluesky->lookup($query, $cursor);
        }

        return $this->activityPub->lookup($query, $cursor);
    }

    /**
     * Resolves a `@user@host` mention to the actor and its personal inbox.
     *
     * Mention delivery must not fetch the outbox: a public post is stored
     * immediately and the network lookup is only needed for the actor
     * document. A normal profile read is far more expensive, so this path
     * resolves WebFinger and the actor directly.
     */
    /**
     * Reads one ActivityPub actor document for the display-profile cache.
     *
     * A stored remote post already carries the canonical actor URL, so this
     * path skips WebFinger and the outbox and makes one bounded, guarded
     * request. Collection counts are deliberately not fetched: a timeline
     * card needs the handle, display name and avatar, and two extra requests
     * per author would make the worker's cache pass expensive.
     *
     * @return array<string, mixed>|null
     */
    public function actorProfile(string $actorUrl): ?array
    {
        $actorUrl = trim($actorUrl);
        if ($actorUrl === '') {
            return null;
        }

        $scheme = strtolower((string) parse_url($actorUrl, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $actor = $this->transport->fetchJson($actorUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
        $id = $this->values->link($actor['id'] ?? null) ?? $actorUrl;
        if (!$this->values->sameOrigin($id, $actorUrl)) {
            throw new RemoteDirectoryException(
                'remote_actor_mismatch',
                'The actor document does not belong to the requested address.',
            );
        }

        return $this->activityPub->profile($actor, $actorUrl, false);
    }

    public function mentionTarget(string $handle): ?MentionTarget
    {
        $handle = strtolower(ltrim(trim($handle), '@'));
        if ($handle === '' || $this->bluesky->isBlueskyQuery($handle)) {
            return null;
        }

        try {
            [$actorUrl, $actor] = $this->activityPub->resolveActor($handle);
            $profile = $this->activityPub->profile($actor, $actorUrl, false);
        } catch (\Throwable) {
            return null;
        }

        $id = $profile['id'] ?? null;
        $inbox = $profile['inbox'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($inbox) || $inbox === '') {
            return null;
        }

        return new MentionTarget($handle, $id, $inbox);
    }

    /**
     * Reads one remote post with its direct parent, replies and engagement
     * counts. The id is the canonical ActivityPub object id or an AT Protocol
     * post URI, exactly as the feed presents it.
     *
     * @return array{
     *     network: string,
     *     post: array<string, mixed>,
     *     parent: ?array<string, mixed>,
     *     replies: list<array<string, mixed>>,
     *     profile: ?array<string, mixed>
     * }
     */
    public function remotePost(string $id): array
    {
        $id = trim($id);
        if ($id === '') {
            throw new RemoteDirectoryException('remote_post_missing', 'Please provide a post.', 422);
        }

        if (str_starts_with($id, 'at://')) {
            return $this->bluesky->thread($id);
        }

        if (!preg_match('#^https?://#i', $id) || filter_var($id, FILTER_VALIDATE_URL) === false) {
            throw new RemoteDirectoryException('remote_post_invalid', 'The post address is invalid.', 422);
        }

        return $this->activityPub->thread($id);
    }

    /**
     * Reads one public post object for the interaction cache.
     *
     * Search results and remote profiles are read live, while a like or a
     * reply needs a cached row. This path deliberately skips counters,
     * replies and the actor profile: the interaction service only needs the
     * author, content and reply parent. Mastodon-compatible instances that
     * reject an unsigned actor request still expose the status through their
     * public API, so that shape is tried first when the URL is a status URL.
     *
     * @return array<string, mixed>|null
     *
     * @throws RemoteDirectoryException when the origin cannot be read
     */
    public function remoteObject(string $url): ?array
    {
        $url = trim($url);
        if ($url === ''
            || preg_match('#^https?://#i', $url) !== 1
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $statusId = $this->mastodon->statusId($url);
        if ($statusId !== null && is_string($host) && $host !== '') {
            try {
                $status = $this->transport->fetchJson(
                    'https://' . $host . '/api/v1/statuses/' . rawurlencode($statusId),
                    RemoteHttpTransport::JSON_ACCEPT,
                );
                // The API answer must be the status that was asked for; a
                // different numeric id falls through to the object fetch
                // instead of importing the wrong post into the cache. A
                // reblog wrapper legitimately carries the boost's own id,
                // so the check runs before unwrapping.
                $returnedId = $this->values->string($status['id'] ?? null);
                $isReblog = isset($status['reblog']) && is_array($status['reblog']);
                if (isset($status['reblog']) && is_array($status['reblog'])) {
                    $status = $status['reblog'];
                }

                $post = (!$isReblog && $returnedId !== null && $returnedId !== $statusId)
                    ? null
                    : $this->mastodon->post($status, $host);
                if ($post !== null) {
                    // remoteObject feeds only the import cache, so it reports
                    // the proven audience rather than the display fallback.
                    $post['visibility'] = $this->values->string($status['visibility'] ?? null);

                    return $post;
                }
            } catch (RemoteDirectoryException) {
                // Not every server exposes the Mastodon API; the object
                // endpoint may still answer.
            }
        }

        $note = $this->transport->fetchJson($url, RemoteHttpTransport::ACTIVITY_ACCEPT);
        if (isset($note['object']) && is_array($note['object'])) {
            $note = $note['object'];
        }

        // Same identity rule as the thread path: the served document must
        // identify as the requested object, or it is not that post.
        $noteId = $this->values->link($note['id'] ?? null);
        if ($noteId !== null && !$this->samePostIdentity($url, $noteId)) {
            return null;
        }

        $post = $this->activityPub->post($note, []);
        if ($post !== null) {
            $post['visibility'] = $this->values->visibility($note);
        }

        return $post;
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

    /**
     * The actor's personal inbox, resolved from its public document.
     *
     * A like on a discovered post has no stored follow edge to read the inbox
     * from. The actor document is a public, guarded request and the inbox is
     * the only address a signed ActivityPub delivery may use.
     */
    public function actorInbox(string $actorUrl): ?string
    {
        try {
            return $this->resolveActorInbox($actorUrl);
        } catch (RemoteDirectoryException) {
            return null;
        }
    }

    /**
     * {@see ActorInboxResolver}: the core's actor-inbox port. The directory's
     * fetch is signed, so peers that require authorized fetch still resolve;
     * an unsigned core fetch would be refused before the inbox is read.
     */
    public function inboxFor(string $actorId): ?string
    {
        return $this->actorInbox($actorId);
    }

    /**
     * The actor's inbox, with the peer's HTTP status and message on failure.
     *
     * Interaction services must not turn a refused authorized fetch into a
     * silent local-only reaction: the like or reply would look delivered while
     * the origin never saw it. They call this variant so the caller can show
     * exactly why the inbox could not be read.
     *
     * @throws RemoteDirectoryException when the actor or its inbox is unusable
     */
    public function resolveActorInbox(string $actorUrl): string
    {
        $actorUrl = trim($actorUrl);
        if ($actorUrl === ''
            || !preg_match('#^https?://#i', $actorUrl)
            || filter_var($actorUrl, FILTER_VALIDATE_URL) === false
        ) {
            throw new RemoteDirectoryException('remote_actor_invalid', 'The remote actor address is invalid.', 422);
        }

        $actor = $this->transport->fetchJson($actorUrl, RemoteHttpTransport::ACTIVITY_ACCEPT);
        $inbox = $this->values->link($actor['inbox'] ?? null);
        if ($inbox === null || preg_match('#^https?://#i', $inbox) !== 1) {
            throw new RemoteDirectoryException(
                'remote_inbox_missing',
                'The remote actor document has no usable inbox.',
                502,
            );
        }

        return $inbox;
    }

    /**
     * Reads only the public counters of one federated post.
     *
     * The worker refreshes many cards per minute, and a full thread with its
     * parent and replies is far more work than three numbers. A Mastodon-style
     * status or a Bluesky post needs one request; other ActivityPub servers
     * fall back to their object document.
     *
     * @return array{likes?: int, boosts?: int, replies?: int}|null null when
     *         the origin publishes no countable total at all
     */
    public function remoteCounts(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }

        if (str_starts_with($id, 'at://')) {
            try {
                $data = $this->transport->fetchJson(
                    BlueskyDirectory::BSKY_APPVIEW . 'app.bsky.feed.getPostThread?uri='
                        . rawurlencode($id) . '&depth=0&parentHeight=0',
                    RemoteHttpTransport::JSON_ACCEPT,
                );
            } catch (RemoteDirectoryException) {
                return null;
            }

            $post = is_array($data['thread']['post'] ?? null) ? $data['thread']['post'] : [];

            return $this->values->countPayload([
                'likes' => $this->values->integer($post['likeCount'] ?? null),
                'replies' => $this->values->integer($post['replyCount'] ?? null),
                'boosts' => $this->values->integer($post['repostCount'] ?? null),
            ]);
        }

        if (!preg_match('#^https?://#i', $id) || filter_var($id, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $host = parse_url($id, PHP_URL_HOST);
        $statusId = $this->mastodon->statusId($id);
        if ($statusId !== null && is_string($host) && $host !== '') {
            try {
                $status = $this->transport->fetchJson(
                    'https://' . $host . '/api/v1/statuses/' . rawurlencode($statusId),
                    RemoteHttpTransport::JSON_ACCEPT,
                );
                if (isset($status['reblog']) && is_array($status['reblog'])) {
                    $status = $status['reblog'];
                }

                $counts = $this->values->countPayload([
                    'likes' => $this->values->integer($status['favourites_count'] ?? null),
                    'replies' => $this->values->integer($status['replies_count'] ?? null),
                    'boosts' => $this->values->integer($status['reblogs_count'] ?? null),
                ]);
                if ($counts !== null) {
                    return $counts;
                }
            } catch (RemoteDirectoryException) {
                // The status API is optional; read the object below instead.
            }
        }

        try {
            $note = $this->transport->fetchJson($id, RemoteHttpTransport::ACTIVITY_ACCEPT);
        } catch (RemoteDirectoryException) {
            return null;
        }
        if (isset($note['object']) && is_array($note['object'])) {
            $note = $note['object'];
        }

        return $this->values->countPayload([
            'likes' => $this->transport->collectionCount($this->values->link($note['likes'] ?? null)),
            'replies' => $this->transport->collectionCount($this->values->link($note['replies'] ?? null)),
            'boosts' => $this->transport->collectionCount($this->values->link($note['shares'] ?? null)),
        ]);
    }

    /**
     * Reads a remote profile's followers or following list.
     *
     * @return array{network: string, profiles: list<array<string, mixed>>, cursor: ?string}
     */
    public function remoteConnections(string $query, string $type, ?string $cursor = null): array
    {
        $type = strtolower(trim($type));
        if (!in_array($type, ['followers', 'following'], true)) {
            throw new RemoteDirectoryException('remote_connection_type_invalid', 'Unknown connection type.', 422);
        }

        if ($this->bluesky->isBlueskyQuery($query)) {
            return $this->bluesky->connections($query, $type, $cursor);
        }

        return $this->activityPub->connections($query, $type, $cursor);
    }

    /**
     * Searches both networks without requiring a local account.
     *
     * Bluesky uses the public AppView's actor and post search. The Fediverse
     * has no shared search endpoint, so a handle is resolved through WebFinger
     * and an outbox, while keywords and hashtags are read from the configured
     * public discovery instance. That instance is a read-only convenience:
     * point `ALOHASOCIAL_DISCOVERY_INSTANCE` at another host, or set it empty
     * to turn the federated keyword search off.
     *
     * @return array{
     *     query: string,
     *     accounts: list<array<string, mixed>>,
     *     posts: list<array<string, mixed>>,
     *     cursor: ?string,
     *     notes: list<string>
     * }
     */
    public function search(string $query, string $type = 'all', string $network = 'all', ?string $cursor = null): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new RemoteDirectoryException('remote_search_missing', 'Please enter a search term.', 422);
        }
        if (mb_strlen($query) > 200) {
            throw new RemoteDirectoryException('remote_search_too_long', 'The search term is too long.', 422);
        }

        $type = in_array($type, ['accounts', 'posts'], true) ? $type : 'all';
        $network = in_array($network, ['activitypub', 'bluesky'], true) ? $network : 'all';

        $accounts = [];
        $posts = [];
        $next = null;
        $notes = [];

        if ($network !== 'activitypub') {
            try {
                $result = $this->bluesky->search($query, $type, $cursor);
                $accounts = array_merge($accounts, $result['accounts']);
                $posts = array_merge($posts, $result['posts']);
                $next = $result['cursor'];
            } catch (RemoteDirectoryException $exception) {
                $notes[] = 'Bluesky: ' . $exception->getMessage();
            }
        }

        if ($network !== 'bluesky') {
            try {
                $result = $this->activityPub->search($query, $type, $cursor, fn (string $lookupQuery, ?string $lookupCursor): array => $this->lookup($lookupQuery, $lookupCursor));
                $accounts = array_merge($accounts, $result['accounts']);
                $posts = array_merge($posts, $result['posts']);
                $next ??= $result['cursor'];
                foreach ($result['notes'] as $note) {
                    $notes[] = $note;
                }
            } catch (RemoteDirectoryException $exception) {
                $notes[] = 'Fediverse: ' . $exception->getMessage();
            }
        }

        return [
            'query' => $query,
            'accounts' => $this->values->uniqueProfiles($accounts),
            'posts' => $this->values->uniquePosts($posts),
            'cursor' => $next,
            'notes' => $notes,
        ];
    }

    /**
     * Reads who liked or reposted one remote post.
     *
     * Mastodon-compatible servers expose two public collections for a status;
     * Bluesky exposes them as AppView endpoints. Both return profile cards in
     * the shape the rest of the remote views already understand.
     *
     * @return array{network: string, type: string, profiles: list<array<string, mixed>>, cursor: ?string}
     */
    public function remoteEngagement(string $id, string $type = 'likes', ?string $cursor = null): array
    {
        $id = trim($id);
        $type = strtolower(trim($type));
        if (!in_array($type, ['likes', 'reposts'], true)) {
            throw new RemoteDirectoryException('remote_engagement_type_invalid', 'Unknown reaction type.', 422);
        }
        if ($id === '') {
            throw new RemoteDirectoryException('remote_post_missing', 'Please provide a post.', 422);
        }

        if (str_starts_with($id, 'at://')) {
            return $this->bluesky->engagement($id, $type, $cursor);
        }

        $host = parse_url($id, PHP_URL_HOST);
        $statusId = $this->mastodon->statusId($id);
        if (!is_string($host) || $host === '' || $statusId === null) {
            throw new RemoteDirectoryException(
                'remote_engagement_unsupported',
                'This server does not publish a public list of reactions.',
                404,
            );
        }

        $collection = $type === 'likes' ? 'favourited_by' : 'reblogged_by';
        $url = 'https://' . $host . '/api/v1/statuses/' . rawurlencode($statusId) . '/' . $collection . '?limit=40';
        if ($cursor !== null && $cursor !== '') {
            $url .= '&max_id=' . rawurlencode($cursor);
        }

        $list = $this->transport->fetchJson($url, RemoteHttpTransport::JSON_ACCEPT);
        if (!array_is_list($list)) {
            throw new RemoteDirectoryException('remote_invalid_response', 'The remote server returned an unexpected response.');
        }

        $profiles = [];
        $next = null;
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $profiles[] = $this->mastodon->profile($entry, $host);
            $entryId = $this->values->string($entry['id'] ?? null);
            if ($entryId !== null) {
                $next = $entryId;
            }
        }

        return [
            'network' => 'activitypub',
            'type' => $type,
            'profiles' => $profiles,
            'cursor' => count($profiles) >= 40 ? $next : null,
        ];
    }

}
