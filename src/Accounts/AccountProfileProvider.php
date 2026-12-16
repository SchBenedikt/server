<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Accounts;

use AlohaSocial\Core\Domain\Federation\BatchLocalActorProfiles;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Community\Preferences;

/**
 * Publish host-owned local profile settings to ActivityPub and the core inbox.
 *
 * In particular, a locked account must require approval for remote Follow
 * activities as well as for local follows. Returning null for a known account
 * would silently make the core treat its locked flag as false.
 *
 * Also implements the writer half of the port: the core hands complete
 * profiles back on Mastodon `update_credentials`, and only the display name
 * and locked flag have host storage to persist them in. Summary, avatar and
 * header stay empty/null in this host's model, so a wholesale save can only
 * round-trip those two fields — exactly what {@see profile()} projects.
 */
final class AccountProfileProvider implements LocalActorProfileProvider, LocalActorProfileWriter, BatchLocalActorProfiles
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly Preferences $preferences,
    ) {
    }

    public function profile(string $userId): ?LocalActorProfile
    {
        $account = $this->accounts->find($userId);
        if ($account === null || $account->isDisabled()) {
            return null;
        }

        return $this->buildProfile($account, $this->preferences->forAccount($userId));
    }

    public function profilesForUsers(array $userIds): array
    {
        $accounts = $this->accounts->findMany($userIds);
        $liveIds = [];
        foreach ($accounts as $accountId => $account) {
            if (!$account->isDisabled()) {
                $liveIds[] = $accountId;
            }
        }
        if ($liveIds === []) {
            return [];
        }

        $preferences = $this->preferences->forAccounts($liveIds);
        $profiles = [];
        foreach ($liveIds as $accountId) {
            $profiles[$accountId] = $this->buildProfile($accounts[$accountId], $preferences[$accountId]);
        }

        return $profiles;
    }

    /**
     * @param array<string, mixed> $preferences
     */
    private function buildProfile(Account $account, array $preferences): LocalActorProfile
    {
        $createdAt = Time::parse($account->createdAt);
        $updatedAt = Time::parse($preferences['updated_at'] ?? $account->createdAt);

        return new LocalActorProfile(
            userId: $account->id,
            displayName: $account->name(),
            summary: '',
            avatarUrl: null,
            headerUrl: null,
            attachmentUrls: [],
            fields: [],
            locked: $preferences['locked'],
            hideCollections: $preferences['locked'],
            updatedAt: $updatedAt,
            createdAt: $createdAt,
        );
    }

    public function save(LocalActorProfile $profile): void
    {
        $this->accounts->updateDisplayName(
            $profile->userId,
            $profile->displayName !== '' ? $profile->displayName : null,
        );
        $this->preferences->update($profile->userId, ['locked' => $profile->locked]);
    }
}
