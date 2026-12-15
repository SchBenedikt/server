<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Story\Story;
use AlohaSocial\Core\Domain\Story\StoryReaction;
use AlohaSocial\Core\Domain\Story\StoryReply;
use AlohaSocial\Core\Domain\Story\StoryRepository;

use function str_starts_with;

/**
 * Keeps host text stories out of the core's federated story feed.
 *
 * Both surfaces share `social_story`: {@see Stories} writes 24-hour text
 * stories with a `host-story:` object id, while the core media-story
 * service writes real ActivityPub objects that federate to followers. The
 * core feed must only see the federated rows — a text story has no AP
 * object, no attachment and must never be deleted or reacted to through
 * the core routes. Every other method delegates untouched: writes,
 * tombstones, views and reactions are keyed by id and behave the same for
 * both kinds.
 */
final class FederatedStoryRepository implements StoryRepository
{
    public function __construct(
        private readonly StoryRepository $inner,
    ) {
    }

    public function insert(Story $story): void
    {
        $this->inner->insert($story);
    }

    public function find(string $id): ?Story
    {
        return $this->inner->find($id);
    }

    public function findByObjectId(string $objectId): ?Story
    {
        return $this->inner->findByObjectId($objectId);
    }

    public function findByAttachmentId(string $attachmentId): ?Story
    {
        return $this->inner->findByAttachmentId($attachmentId);
    }

    /**
     * @param list<string> $ownerIds
     */
    public function activeForOwners(array $ownerIds, \DateTimeImmutable $now, int $limit): array
    {
        $stories = [];
        foreach ($this->inner->activeForOwners($ownerIds, $now, $limit) as $story) {
            if (str_starts_with($story->objectId, Stories::OBJECT_PREFIX)) {
                continue;
            }
            $stories[] = $story;
        }

        return $stories;
    }

    /**
     * @return list<Story>
     */
    public function allStories(): array
    {
        $stories = [];
        foreach ($this->inner->allStories() as $story) {
            if (str_starts_with($story->objectId, Stories::OBJECT_PREFIX)) {
                continue;
            }
            $stories[] = $story;
        }

        return $stories;
    }

    public function expiredBefore(\DateTimeImmutable $now, int $limit): array
    {
        return $this->inner->expiredBefore($now, $limit);
    }

    public function softDelete(string $id, \DateTimeImmutable $deletedAt): bool
    {
        return $this->inner->softDelete($id, $deletedAt);
    }

    public function markTombstone(string $objectId, string $ownerId, \DateTimeImmutable $deletedAt): void
    {
        $this->inner->markTombstone($objectId, $ownerId, $deletedAt);
    }

    public function isTombstoned(string $objectId, string $ownerId): bool
    {
        return $this->inner->isTombstoned($objectId, $ownerId);
    }

    public function recordView(string $storyId, string $viewerId, \DateTimeImmutable $viewedAt): void
    {
        $this->inner->recordView($storyId, $viewerId, $viewedAt);
    }

    public function viewers(string $storyId): array
    {
        return $this->inner->viewers($storyId);
    }

    public function saveReaction(StoryReaction $reaction): void
    {
        $this->inner->saveReaction($reaction);
    }

    public function removeReaction(string $storyId, string $userId, string $emoji): bool
    {
        return $this->inner->removeReaction($storyId, $userId, $emoji);
    }

    public function reactions(string $storyId): array
    {
        return $this->inner->reactions($storyId);
    }

    public function saveReply(StoryReply $reply): void
    {
        $this->inner->saveReply($reply);
    }

    public function replies(string $storyId, int $limit): array
    {
        return $this->inner->replies($storyId, $limit);
    }
}
