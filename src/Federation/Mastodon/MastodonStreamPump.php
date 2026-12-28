<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Mastodon;

use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Platform\Events\StreamEvent;
use AlohaSocial\Core\Platform\Events\StreamSubscription;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\Mastodon\MastodonRequestException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Auth\MastodonOAuthRepository;
use AlohaSocial\Server\Bootstrap\Runtime;
use Throwable;

/**
 * Per-subscription event pump shared by the SSE controller and the WebSocket
 * daemon. It owns the durable-broker cursor, the current-audience checks and
 * the status/notification projection; transports only format the
 * {@see StreamMessage}s it yields, so event business rules live in exactly
 * one place.
 */
final class MastodonStreamPump
{
    public const STREAMS = [
        'home', 'public', 'public:local', 'public:remote', 'user', 'user:notification',
        'direct', 'list', 'hashtag', 'hashtag:local', 'conversation',
    ];

    private const BATCH_SIZE = 100;

    private readonly MastodonOAuthRepository $oauth;

    private readonly PdoFollowerRepository $followers;

    private readonly PdoMuteRepository $mutes;

    private readonly ActivityFactory $activities;

    private readonly StreamSubscription $subscription;

    private ?string $cursor;

    private bool $live = true;

    private ?string $failure = null;

    /**
     * The OAuth grant for the current drain batch. Loaded fresh at every
     * drain start, then shared by the per-event scope checks inside the
     * batch — revocation is still noticed at the next drain (and by the
     * daemon's own periodic recheck), without a grant lookup per event.
     *
     * @var array<string, mixed>|null
     */
    private ?array $grant = null;

    /**
     * @param list<string> $hashtags
     * @param list<string> $scopes
     */
    public function __construct(
        private readonly Runtime $runtime,
        private readonly string $userId,
        private readonly string $token,
        private readonly string $stream,
        private readonly array $scopes,
        ?string $listId = null,
        private readonly array $hashtags = [],
        ?string $cursor = null,
    ) {
        $this->cursor = $cursor;
        $this->oauth = new MastodonOAuthRepository($runtime->database);
        $this->followers = new PdoFollowerRepository($runtime->database);
        $this->mutes = new PdoMuteRepository($runtime->database);
        $this->activities = new ActivityFactory($runtime->config->coreConfig());

        // `conversation` reuses the durable `direct` and
        // `user:notification` channels: direct-message statuses plus
        // mention notifications are exactly what Mastodon delivers on
        // that stream, and StreamSubscription only accepts the core's
        // channel names.
        $channels = [$stream === 'conversation' ? 'direct' : $stream];
        if (in_array($stream, ['user', 'conversation'], true)
            && (in_array('read', $scopes, true) || in_array('read:notifications', $scopes, true))) {
            $channels[] = 'user:notification';
        }
        $this->subscription = new StreamSubscription($userId, $channels, hashtags: $hashtags, listId: $listId);
    }

    public static function supports(string $stream): bool
    {
        return in_array($stream, self::STREAMS, true);
    }

    /** The OAuth scope a token needs before this channel may be opened. */
    public static function requiredScope(string $stream): string
    {
        return match ($stream) {
            'user:notification' => 'read:notifications',
            'list' => 'read:lists',
            default => 'read:statuses',
        };
    }

    /**
     * Whether the granted scopes cover this channel (`read` covers all).
     *
     * @param list<string> $scopes
     */
    public static function scopesAllow(array $scopes, string $stream): bool
    {
        return in_array('read', $scopes, true)
            || in_array(self::requiredScope($stream), $scopes, true);
    }

    /**
     * Normalize a `tag` query/message value into broker hashtags.
     *
     * @return list<string>
     */
    public static function hashtagsFor(string $raw): array
    {
        $tag = Hashtags::normalize($raw);

        return $tag === null ? [] : [$tag];
    }

    public function cursor(): ?string
    {
        return $this->cursor;
    }

    /** False once the token, account or broker made this pump unusable. */
    public function isLive(): bool
    {
        return $this->live;
    }

    /** Why the pump stopped: `token`, `cursor` or `broker`; null while live. */
    public function failure(): ?string
    {
        return $this->failure;
    }

    /**
     * Whether the resume cursor still exists in the replay log. Transports
     * probe this before committing to a stream so an expired cursor can
     * still answer 410/400 instead of an empty 200.
     */
    public function cursorIsValid(): bool
    {
        if ($this->cursor === null) {
            return true;
        }

        return is_numeric($this->runtime->database->fetchValue(
            'SELECT sequence FROM mastodon_stream_event WHERE event_id = :event_id',
            ['event_id' => $this->cursor],
        ));
    }

    /**
     * Read one broker batch and project it into stream messages.
     *
     * @return list<StreamMessage>|null Null when the pump is dead; an empty
     *     list means the broker had no new events for this subscription.
     */
    public function drain(): ?array
    {
        if (!$this->live) {
            return null;
        }
        $this->loadGrant();
        if (!$this->tokenIsLive()) {
            $this->die('token');

            return null;
        }
        $broker = $this->broker();
        if ($broker === null) {
            $this->die('broker');

            return null;
        }

        try {
            $events = $broker->read($this->subscription, $this->cursor, self::BATCH_SIZE);
        } catch (\InvalidArgumentException) {
            // The stored cursor aged out of the seven-day replay log.
            $this->die('cursor');

            return null;
        } catch (Throwable) {
            $this->die('broker');

            return null;
        }

        $messages = [];
        try {
            foreach ($events as $event) {
                // The cursor advances for every stored event, including ones the
                // subscriber may not see, so a reconnect never replays them.
                // The token was already verified for this batch above; the
                // daemon rechecks it on its own interval, so a mid-batch
                // revocation lands at the next drain, not mid-batch — and
                // the per-event DB recheck this replaced cost one grant
                // lookup per event.
                $this->cursor = $event->id;
                $messages[] = $this->message($event);
            }
        } catch (Throwable) {
            // Building one message must not kill the daemon loop for every
            // subscriber: fail this subscription like a broker read error.
            $this->die('broker');

            return null;
        }

        return $messages;
    }

    private function broker(): ?EventBroker
    {
        $broker = $this->runtime->app->eventBroker;

        return $broker instanceof EventBroker ? $broker : null;
    }

    private function die(string $reason): void
    {
        $this->live = false;
        $this->failure ??= $reason;
    }

    private function message(StreamEvent $event): StreamMessage
    {
        if ($event->name === 'notification.created') {
            $wantsNotifications = $this->stream === 'user:notification'
                || (in_array($this->stream, ['user', 'conversation'], true)
                    && $this->tokenHasScope('read:notifications'));
            if ($wantsNotifications) {
                $notificationId = $event->payload['notification_id'] ?? null;
                $notification = is_string($notificationId)
                    ? $this->notificationFor($notificationId)
                    : null;
                // The conversation channel carries mentions only;
                // follows, favourites and the rest stay on `user`.
                $deliverable = is_array($notification)
                    && ($this->stream !== 'conversation' || ($notification['type'] ?? null) === 'mention');
                if ($deliverable) {
                    return new StreamMessage($event->id, 'notification', $notification);
                }
            }

            return new StreamMessage($event->id, null, null);
        }

        $statusId = $event->payload['status_id'] ?? null;
        if (!is_string($statusId) || !$this->eligibleForStream($event)) {
            return new StreamMessage($event->id, null, null);
        }

        if ($event->name === 'status.deleted') {
            return new StreamMessage($event->id, 'delete', $statusId);
        }

        try {
            $status = $this->runtime->app->mastodon?->status($statusId, $this->userId);
        } catch (PostNotFoundException|MastodonRequestException) {
            $status = null;
        }

        return is_array($status)
            ? new StreamMessage($event->id, 'update', $status)
            : new StreamMessage($event->id, null, null);
    }

    private function eligibleForStream(StreamEvent $event): bool
    {
        $stream = $this->stream;
        $userId = $this->userId;
        $statusId = $event->payload['status_id'] ?? null;
        if ($stream === 'home' && $event->actorId !== $userId) {
            if (!in_array($userId, $event->recipientIds, true)) {
                return false;
            }

            $remoteActor = str_starts_with($event->actorId, 'https://')
                || str_starts_with($event->actorId, 'http://');
            if ($remoteActor) {
                if ($this->runtime->app->following->find($userId, $event->actorId)?->state !== FollowState::Accepted) {
                    return false;
                }
                $authorActorId = $event->actorId;
            } else {
                $authorActorId = $this->activities->actorId($event->actorId);
                $followerActorId = $this->activities->actorId($userId);
                if ($this->followers->findByActor($event->actorId, $followerActorId)?->local !== true) {
                    return false;
                }
            }
            if ($this->runtime->app->blocks->isBlocked($userId, $authorActorId)) {
                return false;
            }
            $mute = $this->mutes->find($userId, $authorActorId);

            return $mute === null
                || ($mute->expiresAt !== null && $mute->expiresAt <= $this->runtime->clock->now());
        }
        if ($stream === 'user') {
            return $event->actorId === $userId;
        }
        if ($stream === 'direct' || $stream === 'conversation') {
            return $event->audience->value === 'direct' && in_array($userId, $event->recipientIds, true);
        }
        if (str_starts_with($stream, 'hashtag')) {
            return $stream === 'hashtag:local'
                ? $this->isLocalPublicStatus($event)
                : $event->audience->value === 'public' || $this->isRemotePublicStatus($statusId);
        }
        if ($stream === 'list') {
            $listId = $this->subscription->listId;
            if ($listId === null || !in_array($event->audience->value, ['public', 'followers'], true)) {
                return false;
            }
            $isMember = $this->runtime->database->fetchValue(
                'SELECT 1 FROM social_account_list owned_list'
                . ' JOIN social_account_list_member list_member ON list_member.list_id = owned_list.id'
                . ' WHERE owned_list.id = :list_id AND owned_list.user_id = :user_id'
                . ' AND list_member.account_id = :actor_id',
                ['list_id' => $listId, 'user_id' => $userId, 'actor_id' => $event->actorId],
            );

            return $isMember !== null
                && ($event->audience->value === 'public' || in_array($userId, $event->recipientIds, true));
        }

        if ($stream === 'public') {
            return $event->audience->value === 'public' || $this->isRemotePublicStatus($statusId);
        }
        if ($stream === 'public:local') {
            return $this->isLocalPublicStatus($event);
        }
        if ($stream === 'public:remote') {
            return $this->isRemotePublicStatus($statusId);
        }

        return $event->actorId === $userId || in_array($userId, $event->recipientIds, true);
    }

    private function isLocalPublicStatus(StreamEvent $event): bool
    {
        return $event->audience->value === 'public'
            && $this->runtime->database->fetchValue(
                'SELECT 1 FROM account WHERE id = :actor_id LIMIT 1',
                ['actor_id' => $event->actorId],
            ) !== null;
    }

    /**
     * Remote public statuses stream as follower-scoped events (their only
     * local recipients are followers), so the channel must consult the
     * verified remote audience before dropping them from public and
     * hashtag subscriptions. The row is kept for deletes as well.
     */
    private function isRemotePublicStatus(mixed $statusId): bool
    {
        if (!is_string($statusId) || $statusId === '') {
            return false;
        }

        return $this->runtime->database->fetchValue(
            'SELECT 1 FROM social_remote_post'
            . " WHERE object_id = :object_id AND kind = 'post' AND audience = 'public' LIMIT 1",
            ['object_id' => $statusId],
        ) !== null;
    }

    /** @return array<string, mixed>|null */
    private function grant(): ?array
    {
        // Null outside a drain (loaded at drain start); callers treat a
        // missing grant as not live, matching the unqueried-token case.
        return $this->grant;
    }

    private function loadGrant(): void
    {
        $this->grant = $this->oauth->accountForAccess(
            hash('sha256', $this->token),
            Time::format($this->runtime->clock->now()),
        );
    }

    private function tokenIsLive(): bool
    {
        $grant = $this->grant();
        if ($grant === null || $grant['account_id'] !== $this->userId) {
            return false;
        }
        $account = $this->runtime->accountsAuth->accounts->find($this->userId);

        return $account !== null
            && !$account->isDisabled()
            && $this->runtime->app->accountData?->deletionStatus($this->userId)->blockedStatus() === null
            && self::scopesAllow($grant['scopes'], $this->stream);
    }

    private function tokenHasScope(string $scope): bool
    {
        $grant = $this->grant();

        return $grant !== null
            && (in_array('read', $grant['scopes'], true) || in_array($scope, $grant['scopes'], true));
    }

    /** @return array<string, mixed>|null */
    private function notificationFor(string $notificationId): ?array
    {
        return $this->runtime->app->mastodon?->notificationById($this->userId, $notificationId);
    }
}
