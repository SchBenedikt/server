<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Domain\Moderation\ModerationAction;
use AlohaSocial\Core\Domain\Moderation\ModerationActionKind;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use DateTimeImmutable;

/**
 * Host-side federation allow list layered onto the core moderation actions.
 *
 * Core composes its `ModerationPolicy` from a `ModerationActionRepository`
 * and offers no separate allow-list port, so the host decorates the
 * repository it hands to `Application::forHost()`: while the allow list is
 * non-empty, `isDomainBlocked()` also answers true for every domain that is
 * not listed. Every core consumer — ingest, delivery, timelines, search,
 * notification policy and the federation target guard — then refuses
 * non-listed domains through the policy it already consults.
 *
 * The instance's own domain is always admitted: local actors addressed by
 * their public URL must not be caught by the allow list. Reads other than
 * the policy checks (including their batch forms) delegate unchanged, so
 * action history, reversal and admin listings see the stored rows exactly
 * as written.
 */
final class AllowListModerationActions implements ModerationActionRepository
{
    private readonly ?string $localDomain;

    public function __construct(
        private readonly ModerationActionRepository $inner,
        private readonly DomainAllows $allows,
        ?string $localDomain = null,
    ) {
        $this->localDomain = $localDomain === null ? null : StoredModerationPolicy::normalizeDomain($localDomain);
    }

    public function insert(ModerationAction $action): void
    {
        $this->inner->insert($action);
    }

    public function find(string $id): ?ModerationAction
    {
        return $this->inner->find($id);
    }

    public function findActive(ModerationActionKind $kind, string $target): ?ModerationAction
    {
        return $this->inner->findActive($kind, $target);
    }

    /**
     * @return list<ModerationAction>
     */
    public function active(?ModerationActionKind $kind = null, int $limit = 100): array
    {
        return $this->inner->active($kind, $limit);
    }

    /**
     * @return list<ModerationAction>
     */
    public function allActions(): array
    {
        return $this->inner->allActions();
    }

    /**
     * @return list<ModerationAction>
     */
    public function historyFor(string $target, int $limit = 100): array
    {
        return $this->inner->historyFor($target, $limit);
    }

    public function reverse(string $id, string $moderatorId, string $note, DateTimeImmutable $at): bool
    {
        return $this->inner->reverse($id, $moderatorId, $note, $at);
    }

    public function isDomainBlocked(string $domain): bool
    {
        if ($this->inner->isDomainBlocked($domain)) {
            return true;
        }

        if (!$this->allows->restricted()) {
            return false;
        }

        $normalized = StoredModerationPolicy::normalizeDomain($domain);
        if ($normalized === null) {
            return false;
        }

        return $normalized !== $this->localDomain && !$this->allows->has($normalized);
    }

    public function isActorRestricted(string $actorId): bool
    {
        return $this->inner->isActorRestricted($actorId);
    }

    public function isActorSuspended(string $actorId): bool
    {
        return $this->inner->isActorSuspended($actorId);
    }

    public function restrictedActors(array $actorIds): array
    {
        return $this->inner->restrictedActors($actorIds);
    }

    public function blockedDomains(array $domains): array
    {
        $blocked = $this->inner->blockedDomains($domains);
        if (!$this->allows->restricted()) {
            return $blocked;
        }

        foreach ($domains as $domain) {
            $normalized = StoredModerationPolicy::normalizeDomain($domain);
            if ($normalized === null) {
                continue;
            }
            if ($normalized !== $this->localDomain && !$this->allows->has($normalized)) {
                $blocked[$domain] = true;
            }
        }

        return $blocked;
    }
}
