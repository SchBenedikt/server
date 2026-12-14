<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterKeyword;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Service\BlockActor;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\FollowActor;
use AlohaSocial\Core\Service\FollowedHashtagService;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Config\HostConfig;

use function array_key_exists;
use function array_chunk;
use function array_fill_keys;
use function array_map;
use function array_slice;
use function bin2hex;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function preg_match;
use function random_bytes;
use function rawurldecode;
use function rawurlencode;
use function sprintf;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strtotime;
use function substr;
use function trim;

/**
 * Graph/preference sections of an account import: preferences, followed
 * hashtags, filters, featured tags, mutes, blocks, follows, followers and
 * follow requests. Extracted verbatim from Imports; the orchestrator
 * keeps document analysis, dispatch and undo.
 */

final class ImportGraphSections
{
    /**
     * Preference keys safe to copy: display, notification and discovery
     * choices. Mirror and onboarding state describe the source instance or
     * this browser's progress and must not be claimed by an import.
     *
     * @var list<string>
     */
    private const PREFERENCE_KEYS = [
        'default_visibility',
        'default_quote_policy',
        'dm_policy',
        'show_boosts',
        'show_replies',
        'discoverable',
        'locked',
        'notify_follows',
        'notify_favourites',
        'notify_boosts',
        'notify_mentions',
        'ui_density',
    ];

    public function __construct(
        private readonly Preferences $preferences,
        private readonly FeaturedTags $featuredTags,
        private readonly FollowedHashtagService $hashtags,
        private readonly FilterService $filters,
        private readonly MuteService $mutes,
        private readonly BlockService $blockService,
        private readonly FollowingService $followingService,
        private readonly FollowerService $followerService,
        private readonly FollowRequests $followRequests,
        private readonly Clock $clock,
        private readonly HostConfig $config,
        private readonly ImportPostReferences $references,
    ) {
    }

    /**
     * @param array<string, mixed> $preferences
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    public function applyPreferences(string $accountId, array $preferences): array
    {
        $payload = [];
        $applied = 0;
        foreach (self::PREFERENCE_KEYS as $key) {
            if (array_key_exists($key, $preferences)) {
                $payload[$key] = $preferences[$key];
                ++$applied;
            }
        }
        if ($applied === 0) {
            return ['rows' => 0, 'skipped' => 0, 'detail' => 'No importable preference keys found.'];
        }

        $this->preferences->update($accountId, $payload);

        return ['rows' => $applied, 'skipped' => 0, 'detail' => 'Preferences updated.'];
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    public function applyHashtags(string $accountId, array $rows): array
    {
        $added = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $tag = is_array($row) ? ($row['hashtag'] ?? $row['tag'] ?? null) : $row;
            if (!is_string($tag) || trim($tag) === '') {
                ++$skipped;

                continue;
            }
            try {
                [, $isNew] = $this->hashtags->follow($accountId, $tag);
                if ($isNew) {
                    ++$added;
                }
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $added,
            'skipped' => $skipped,
            'detail' => sprintf('%d hashtag(s) followed, %d skipped.', $added, $skipped),
        ];
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    public function applyFilters(string $accountId, array $rows): array
    {
        $existing = [];
        foreach ($this->filters->forUser($accountId) as $rule) {
            $existing[$rule->name] = true;
        }

        $created = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            try {
                $name = is_string($row['name'] ?? null) ? $row['name'] : '';
                $action = FilterAction::fromString(is_string($row['action'] ?? null) ? $row['action'] : '');
                $contexts = $this->filterContexts($row['contexts'] ?? []);
                $keywords = $this->filterKeywords($row['keywords'] ?? []);
                $expiresAt = $this->filterExpiry($row['expires_at'] ?? null);

                if ($name === '' || $contexts === [] || $keywords === [] || isset($existing[$name])) {
                    ++$skipped;

                    continue;
                }
                if ($expiresAt !== null && $expiresAt <= $this->clock->now()) {
                    ++$skipped;

                    continue;
                }

                $this->filters->create($accountId, $name, $action, $contexts, $keywords, $expiresAt);
                $existing[$name] = true;
                ++$created;
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d filter(s) created, %d skipped.', $created, $skipped),
        ];
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */

    /**
     * @return list<FilterContext>
     */
    private function filterContexts(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $contexts = [];
        $seen = [];
        foreach ($value as $context) {
            if (is_string($context)) {
                try {
                    $parsed = FilterContext::fromString($context);
                } catch (\Throwable) {
                    continue;
                }
                if (!isset($seen[$parsed->value])) {
                    $seen[$parsed->value] = true;
                    $contexts[] = $parsed;
                }
            }
        }

        return $contexts;
    }

    /**
     * @return list<FilterKeyword>
     */

    /**
     * @return list<FilterKeyword>
     */
    private function filterKeywords(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $keywords = [];
        foreach ($value as $keyword) {
            try {
                if (is_string($keyword)) {
                    $keywords[] = new FilterKeyword($keyword);
                } elseif (is_array($keyword) && is_string($keyword['text'] ?? null)) {
                    $keywords[] = new FilterKeyword(
                        $keyword['text'],
                        ($keyword['whole_word'] ?? false) === true,
                    );
                }
            } catch (\Throwable) {
                // Invalid keywords are dropped individually.
            }
        }

        return $keywords;
    }

    private function filterExpiry(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Actor ids in an export are canonical ActivityPub URLs, so a mute can be
     * recreated verbatim. An expiry that already passed is skipped instead of
     * importing a dead mute; a live one keeps only its remaining duration.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    public function applyFeaturedTags(string $accountId, array $rows): array
    {
        $current = array_map(
            static fn (array $entry): string => (string) ($entry['tag'] ?? ''),
            $this->featuredTags->forAccount($accountId),
        );
        $merged = $current;
        $seen = array_fill_keys($current, true);
        $skipped = 0;

        foreach ($rows as $row) {
            $tag = is_array($row) ? ($row['tag'] ?? null) : $row;
            if (!is_string($tag)) {
                ++$skipped;

                continue;
            }
            $normalized = $this->featuredTags->normalize($tag);
            if ($normalized === '' || isset($seen[$normalized])) {
                ++$skipped;

                continue;
            }
            $seen[$normalized] = true;
            $merged[] = $normalized;
        }

        // The profile cap applies to the merged list, current tags first:
        // an import never evicts tags the account already pinned, and tags
        // that do not fit are reported as skipped rather than stored silently
        // short of what the result claims.
        $accepted = count($merged);
        $merged = array_slice($merged, 0, FeaturedTags::MAX_TAGS);
        $overflow = $accepted - count($merged);
        $skipped += $overflow;

        $this->featuredTags->replace($accountId, $merged);

        return [
            'rows' => count($merged) - count($current),
            'skipped' => $skipped,
            'detail' => sprintf('%d tag(s) added to %d total.', count($merged) - count($current), count($merged)),
        ];
    }

    /**
     * @return list<FilterContext>
     */

    /**
     * Actor ids in an export are canonical ActivityPub URLs, so a mute can be
     * recreated verbatim. An expiry that already passed is skipped instead of
     * importing a dead mute; a live one keeps only its remaining duration.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    public function applyMutes(string $accountId, array $rows): array
    {
        $now = $this->clock->now();
        $added = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $actorId = is_array($row) && is_string($row['actor_id'] ?? null) ? trim($row['actor_id']) : '';
            if ($actorId === '') {
                ++$skipped;

                continue;
            }

            $duration = null;
            $expiresAt = is_array($row) && is_string($row['expires_at'] ?? null) ? trim($row['expires_at']) : '';
            if ($expiresAt !== '') {
                try {
                    $remaining = Time::parse($expiresAt)->getTimestamp() - $now->getTimestamp();
                } catch (\Throwable) {
                    ++$skipped;

                    continue;
                }
                if ($remaining <= 0) {
                    ++$skipped;

                    continue;
                }
                $duration = $remaining;
            }

            try {
                $this->mutes->mute(
                    $accountId,
                    $actorId,
                    is_array($row) && (bool) ($row['notifications'] ?? false),
                    $duration,
                );
                ++$added;
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $added,
            'skipped' => $skipped,
            'detail' => sprintf('%d mute(s) restored, %d skipped.', $added, $skipped),
        ];
    }

    /**
     * Blocks carry only the canonical actor id; the core service queues the
     * federated Block/Undo pair like a manual block would.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */

    /**
     * Blocks carry only the canonical actor id; the core service queues the
     * federated Block/Undo pair like a manual block would.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    public function applyBlocks(string $accountId, array $rows): array
    {
        $added = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $actorId = is_array($row) && is_string($row['actor_id'] ?? null) ? trim($row['actor_id']) : '';
            if ($actorId === '') {
                ++$skipped;

                continue;
            }

            try {
                $result = $this->blockService->block(new BlockActor($accountId, $actorId));
                if ($result->created) {
                    ++$added;
                }
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $added,
            'skipped' => $skipped,
            'detail' => sprintf('%d block(s) restored, %d skipped.', $added, $skipped),
        ];
    }

    /**
     * Follows are re-requested, never claimed: the exported inbox URL is the
     * actor's canonical inbox, and the remote side still has to accept. Rows
     * whose state was already terminal on the source are requested the same
     * way — the target learns the real state from the peer's answer.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */

    /**
     * Follows are re-requested, never claimed: the exported inbox URL is the
     * actor's canonical inbox, and the remote side still has to accept. Rows
     * whose state was already terminal on the source are requested the same
     * way — the target learns the real state from the peer's answer.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    public function applyFollows(string $accountId, array $rows): array
    {
        $added = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $actorId = is_array($row) && is_string($row['actor_id'] ?? null) ? trim($row['actor_id']) : '';
            $inboxUrl = is_array($row) && is_string($row['inbox_url'] ?? null) ? trim($row['inbox_url']) : '';
            if ($actorId === '' || $inboxUrl === '') {
                ++$skipped;

                continue;
            }

            try {
                $this->followingService->follow($accountId, $actorId, $inboxUrl);
                ++$added;
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $added,
            'skipped' => $skipped,
            'detail' => sprintf('%d follow(s) requested, %d skipped.', $added, $skipped),
        ];
    }

    /**
     * The timestamp an export row carried, falling back to now when the row
     * has no usable `created_at`. Favourite, bookmark and pin rows keep the
     * source ordering information they had.
     */

    /**
     * Follower edges are recreated only for actors that resolve to a
     * target-local account; remote followers arrive through the ActivityPub
     * Move handshake and are never fabricated here. Local edges auto-accept,
     * matching {@see \AlohaSocial\Core\Service\LocalRelationshipService}.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyFollowers(Account $account, array $rows): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        $inbox = rtrim($this->config->instanceUrl, '/') . '/inbox/shared';
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $actorId = is_string($row['actor_id'] ?? null) ? trim($row['actor_id']) : '';
            if ($actorId === '') {
                ++$skipped;

                continue;
            }
            $followerId = $this->references->localAccountIdForActor($actorId, $row['is_local'] ?? null);
            if ($followerId === null || $followerId === $account->id) {
                ++$skipped;

                continue;
            }
            try {
                $result = $this->followerService->follow(
                    new FollowActor(
                        localUserId: $account->id,
                        actorId: $actorId,
                        inboxUrl: $inbox,
                    ),
                    local: true,
                );
                if (!$result->created) {
                    ++$skipped;

                    continue;
                }
                ++$created;
                $undo[] = ['op' => 'follower.remove', 'actor_id' => $actorId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d follower edge(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Pending follow requests are recreated only for target-local followers,
     * through the same path a local account's request takes. An existing
     * edge or pending request makes the row a replay and counts as skipped.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Pending follow requests are recreated only for target-local followers,
     * through the same path a local account's request takes. An existing
     * edge or pending request makes the row a replay and counts as skipped.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyFollowRequests(Account $account, array $rows): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $actorId = is_string($row['actor_id'] ?? null) ? trim($row['actor_id']) : '';
            if ($actorId === '') {
                ++$skipped;

                continue;
            }
            $followerId = $this->references->localAccountIdForActor($actorId, $row['is_local'] ?? null);
            if ($followerId === null || $followerId === $account->id) {
                ++$skipped;

                continue;
            }
            $edgeActorId = $this->references->actorId($followerId);
            if ($this->followerService->edge($account->id, $edgeActorId) !== null
                || $this->followRequests->hasPending($account->id, $edgeActorId)
            ) {
                ++$skipped;

                continue;
            }
            try {
                $this->followRequests->requestFromLocal($account->id, $followerId);
                ++$created;
                $undo[] = ['op' => 'follow_request.remove', 'actor_id' => $edgeActorId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d follow request(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Lists are private to their owner, so they re-create cleanly. Members
     * keep their canonical identity: a member that is already a local
     * account id stays local, a remote actor URL or DID is stored verbatim,
     * and a member on the source instance is rewritten to that instance's
     * canonical actor URL — the moved account's old identity stays valid
     * through the ActivityPub Move redirect instead of being dropped. The
     * source-instance rewrite only applies when the export names a different
     * instance; on a same-instance re-import the member stays a local id.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

}
