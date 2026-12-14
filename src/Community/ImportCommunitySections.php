<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountRepository;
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
 * Community sections of an account import: lists, media collections,
 * starter packs, announcements and the Kokua board. Extracted verbatim
 * from Imports; actor references resolve through ImportPostReferences.
 */

final class ImportCommunitySections
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly HostConfig $config,
        private readonly AccountListService $accountLists,
        private readonly Collections $collections,
        private readonly StarterPacks $starterPacks,
        private readonly Announcements $announcements,
        private readonly KokuaBoard $kokua,
        private readonly AccountRepository $accounts,
        private readonly ImportPostReferences $references,
    ) {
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
    public function applyLists(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        $targetHost = parse_url($this->config->instanceUrl, PHP_URL_HOST);
        $sourceHost = $sourceInstance === null ? null : parse_url($sourceInstance, PHP_URL_HOST);
        $crossHost = is_string($sourceHost) && $sourceHost !== ''
            && is_string($targetHost) && strcasecmp($sourceHost, $targetHost) !== 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $members = is_array($row['members'] ?? null) ? $row['members'] : [];
            $memberIds = [];
            $seen = [];
            foreach ($members as $member) {
                $memberId = is_array($member) && is_string($member['account_id'] ?? null)
                    ? trim($member['account_id'])
                    : '';
                if ($memberId === '') {
                    continue;
                }
                $resolved = $this->listMemberId($memberId, $sourceInstance, $crossHost);
                if ($resolved === null || isset($seen[$resolved])) {
                    continue;
                }
                $seen[$resolved] = true;
                $memberIds[] = $resolved;
            }

            // Replay safety: a section that completed before a crash (but
            // whose checkpoint was not yet written) must not duplicate on
            // resume. A list with the same title AND the same resolved
            // member set is the same list.
            $title = is_string($row['title'] ?? null) ? trim($row['title']) : '';
            $isDuplicate = false;
            $sortedMembers = $memberIds;
            sort($sortedMembers);
            foreach ($this->db->fetchAll(
                'SELECT id FROM social_account_list WHERE user_id = :uid AND title = :title',
                ['uid' => $account->id, 'title' => $title],
            ) as $existing) {
                $existingMembers = array_map(
                    static fn (array $m): string => (string) $m['account_id'],
                    $this->db->fetchAll(
                        'SELECT account_id FROM social_account_list_member WHERE list_id = :list_id',
                        ['list_id' => (string) $existing['id']],
                    ),
                );
                sort($existingMembers);
                if ($existingMembers === $sortedMembers) {
                    $isDuplicate = true;
                    break;
                }
            }
            if ($isDuplicate) {
                ++$skipped;

                continue;
            }

            try {
                $list = $this->accountLists->create(
                    $account->id,
                    is_string($row['title'] ?? null) ? $row['title'] : '',
                    $this->listRepliesPolicy($row['replies_policy'] ?? null),
                    array_key_exists('exclusive', $row) ? (bool) $row['exclusive'] : null,
                );
                // Register the undo entry before any step that can fail, so
                // a partially applied list is still rollback-able.
                $undo[] = ['op' => 'list.remove', 'list_id' => $list->id];
                foreach (array_chunk($memberIds, AccountListService::MAX_ACCOUNTS_PER_REQUEST) as $chunk) {
                    $this->accountLists->addMembers($account->id, $list->id, $chunk);
                }
                ++$created;
                if (count($memberIds) !== count($members)) {
                    // Members that did not resolve are reported, not silently
                    // dropped: the list still imports with what could be kept.
                    $skipped += count($members) - count($memberIds);
                }
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d list(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * The export stores the core policy values; the Mastodon spelling `all`
     * maps onto `list` so a reference-format document imports unchanged.
     */

    /**
     * The export stores the core policy values; the Mastodon spelling `all`
     * maps onto `list` so a reference-format document imports unchanged.
     */
    private function listRepliesPolicy(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $policy = trim($value);
        if ($policy === 'all') {
            return 'list';
        }

        return in_array($policy, ['followed', 'list', 'none'], true) ? $policy : null;
    }

    /**
     * Maps one exported list member id onto the identity the target stores.
     * Returns null for members that cannot be represented honestly.
     */

    /**
     * Maps one exported list member id onto the identity the target stores.
     * Returns null for members that cannot be represented honestly.
     */
    private function listMemberId(string $memberId, ?string $sourceInstance, bool $crossHost): ?string
    {
        if (preg_match('~^https?://~', $memberId) !== 1) {
            // DIDs and other non-URL identities are already canonical.
            if (str_starts_with($memberId, 'did:')) {
                return $memberId;
            }
            // A bare id is a source-local account id. On the same instance it
            // resolves directly; cross-host it becomes the source actor URL
            // so the member survives as a remote identity.
            if (!$crossHost) {
                $account = $this->accounts->find($memberId);

                return $account !== null && !$account->isDisabled() ? $account->id : null;
            }

            return $sourceInstance === null ? null : $this->references->sourceActorUrl($sourceInstance, $memberId);
        }

        $host = parse_url($memberId, PHP_URL_HOST);
        $path = parse_url($memberId, PHP_URL_PATH);
        if (!is_string($host) || $host === '' || !is_string($path)
            || preg_match('~^/@([^/?#]+)$~', $path, $match) !== 1
        ) {
            // DIDs and non-actor URLs are already canonical identities.
            return $memberId;
        }

        $targetHost = parse_url($this->config->instanceUrl, PHP_URL_HOST);
        $sourceHost = $sourceInstance === null ? null : parse_url($sourceInstance, PHP_URL_HOST);
        if (is_string($targetHost) && strcasecmp($host, $targetHost) === 0) {
            $account = $this->accounts->find(rawurldecode($match[1]));

            return $account !== null && !$account->isDisabled() ? $account->id : null;
        }
        if (is_string($sourceHost) && strcasecmp($host, $sourceHost) === 0 && $crossHost) {
            // The account was local on the source; on the target it is a
            // remote identity addressed by the same canonical actor URL.
            return $memberId;
        }

        // Any other host is already a remote actor id.
        return $memberId;
    }

    /**
     * The canonical ActivityPub actor URL an account id has on an instance.
     */

    /**
     * Collections are reading lists over posts the owner can read. Each row
     * re-creates through {@see Collections::create()} and items are added
     * only when the referenced post resolves to a local post — the same
     * canonical-id rule as favourites and bookmarks. Rows whose posts are
     * all unresolvable still create an empty collection, matching what a
     * move-in would show.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyCollections(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $items = is_array($row['items'] ?? null) ? $row['items'] : [];
            $postIds = [];
            foreach ($items as $item) {
                $postId = is_array($item) ? $this->references->localPostId($item, $sourceInstance) : null;
                if ($postId !== null && !in_array($postId, $postIds, true)) {
                    $postIds[] = $postId;
                }
            }
            $isPublic = array_key_exists('is_public', $row) ? (bool) $row['is_public'] : true;
            $title = is_string($row['title'] ?? null) ? trim($row['title']) : '';
            $description = is_string($row['description'] ?? null) ? $row['description'] : '';
            $ownerId = $isPublic ? $account->id : Collections::PRIVATE_OWNER_PREFIX . $account->id;
            $sortedPosts = $postIds;
            sort($sortedPosts);
            $isDuplicate = false;
            foreach ($this->db->fetchAll(
                'SELECT id FROM social_media_collection WHERE owner_id = :owner AND title = :title AND description = :description',
                ['owner' => $ownerId, 'title' => $title, 'description' => $description],
            ) as $existing) {
                $existingPosts = array_map(
                    static fn (array $i): string => (string) $i['post_id'],
                    $this->db->fetchAll(
                        'SELECT post_id FROM social_media_collection_item WHERE collection_id = :cid',
                        ['cid' => (string) $existing['id']],
                    ),
                );
                sort($existingPosts);
                if ($existingPosts === $sortedPosts) {
                    $isDuplicate = true;
                    break;
                }
            }
            if ($isDuplicate) {
                ++$skipped;

                continue;
            }

            try {
                $collection = $this->collections->create(
                    $account->id,
                    $row['title'] ?? null,
                    $row['description'] ?? '',
                    $isPublic,
                );
                $collectionId = (string) $collection['id'];
                $undo[] = ['op' => 'collection.remove', 'collection_id' => $collectionId];
                $added = 0;
                foreach ($postIds as $postId) {
                    try {
                        $this->collections->addItem($collectionId, $account->id, $postId);
                        ++$added;
                    } catch (\Throwable) {
                        // Invisible, direct or duplicate items are skipped.
                    }
                }
                ++$created;
                $skipped += count($items) - $added;
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d collection(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Starter packs are directories, not a social graph: members are stored
     * with their canonical identity (local account id, ActivityPub actor URL
     * or DID) and display snapshot. The import writes the member rows
     * directly instead of going through {@see StarterPacks::addMember()},
     * which would resolve every remote member over the network. A member
     * that was local on the source keeps its canonical actor URL as an
     * ActivityPub member when the target does not host that account.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Starter packs are directories, not a social graph: members are stored
     * with their canonical identity (local account id, ActivityPub actor URL
     * or DID) and display snapshot. The import writes the member rows
     * directly instead of going through {@see StarterPacks::addMember()},
     * which would resolve every remote member over the network. A member
     * that was local on the source keeps its canonical actor URL as an
     * ActivityPub member when the target does not host that account.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyStarterPacks(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        $targetHost = parse_url($this->config->instanceUrl, PHP_URL_HOST);
        $sourceHost = $sourceInstance === null ? null : parse_url($sourceInstance, PHP_URL_HOST);
        $crossHost = is_string($sourceHost) && $sourceHost !== ''
            && is_string($targetHost) && strcasecmp($sourceHost, $targetHost) !== 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $members = is_array($row['members'] ?? null) ? $row['members'] : [];
            $resolvedMembers = [];
            $seenKeys = [];
            foreach ($members as $member) {
                if (!is_array($member)) {
                    continue;
                }
                $resolved = $this->packMember($member, $sourceInstance, $crossHost);
                if ($resolved === null) {
                    continue;
                }
                $key = $resolved['network'] . '|' . $resolved['member_id'];
                if (isset($seenKeys[$key]) || count($resolvedMembers) >= StarterPacks::MAX_MEMBERS) {
                    continue;
                }
                $seenKeys[$key] = true;
                $resolvedMembers[] = $resolved;
            }
            $title = is_string($row['title'] ?? null) ? trim($row['title']) : '';
            $description = is_string($row['description'] ?? null) ? $row['description'] : '';
            $sortedKeys = array_keys($seenKeys);
            sort($sortedKeys);
            $isDuplicate = false;
            foreach ($this->db->fetchAll(
                'SELECT id FROM social_starter_pack WHERE owner_id = :owner AND title = :title AND description = :description',
                ['owner' => $account->id, 'title' => $title, 'description' => $description],
            ) as $existing) {
                $existingKeys = array_map(
                    static fn (array $m): string => (string) $m['network'] . '|' . (string) $m['member_id'],
                    $this->db->fetchAll(
                        'SELECT network, member_id FROM social_starter_pack_member WHERE pack_id = :pid',
                        ['pid' => (string) $existing['id']],
                    ),
                );
                sort($existingKeys);
                if ($existingKeys === $sortedKeys) {
                    $isDuplicate = true;
                    break;
                }
            }
            if ($isDuplicate) {
                ++$skipped;

                continue;
            }

            try {
                $pack = $this->starterPacks->create(
                    $account->id,
                    $row['title'] ?? null,
                    $row['description'] ?? '',
                );
                $packId = (string) $pack['id'];
                $undo[] = ['op' => 'starter_pack.remove', 'pack_id' => $packId];
                $added = 0;
                $position = 0;
                foreach ($resolvedMembers as $resolved) {
                    $this->insertPackMember($packId, $position++, $resolved);
                    ++$added;
                }
                ++$created;
                $skipped += count($members) - $added;
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d starter pack(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Normalizes one exported pack member into the stored shape. Local
     * members resolve only when the account exists on the target and the
     * export is not crossing instances; a source-local member on a
     * cross-host import becomes an ActivityPub member addressed by the
     * source actor URL.
     *
     * @param array<string, mixed> $member
     *
     * @return array{member_id: string, network: string, handle: string, display_name: ?string, avatar_url: ?string, inbox_url: ?string}|null
     */

    /**
     * Normalizes one exported pack member into the stored shape. Local
     * members resolve only when the account exists on the target and the
     * export is not crossing instances; a source-local member on a
     * cross-host import becomes an ActivityPub member addressed by the
     * source actor URL.
     *
     * @param array<string, mixed> $member
     *
     * @return array{member_id: string, network: string, handle: string, display_name: ?string, avatar_url: ?string, inbox_url: ?string}|null
     */
    private function packMember(array $member, ?string $sourceInstance, bool $crossHost): ?array
    {
        $memberId = is_string($member['member_id'] ?? null) ? trim($member['member_id']) : '';
        $network = is_string($member['network'] ?? null) ? trim($member['network']) : '';
        if ($memberId === '' || !in_array($network, ['local', 'activitypub', 'bluesky'], true)) {
            return null;
        }

        $handle = is_string($member['handle'] ?? null) ? trim($member['handle']) : $memberId;
        $displayName = is_string($member['display_name'] ?? null) ? $member['display_name'] : null;
        $avatarUrl = is_string($member['avatar_url'] ?? null) ? $member['avatar_url'] : null;
        $inboxUrl = is_string($member['inbox_url'] ?? null) ? $member['inbox_url'] : null;

        if ($network === 'local') {
            if (!$crossHost) {
                $account = $this->accounts->find($memberId);
                if ($account === null || $account->isDisabled()) {
                    return null;
                }

                return [
                    'member_id' => $account->id,
                    'network' => 'local',
                    'handle' => $account->handle,
                    'display_name' => $account->displayName,
                    'avatar_url' => null,
                    'inbox_url' => null,
                ];
            }
            if ($sourceInstance === null) {
                return null;
            }

            return [
                'member_id' => $this->references->sourceActorUrl($sourceInstance, $memberId),
                'network' => 'activitypub',
                'handle' => $handle,
                'display_name' => $displayName,
                'avatar_url' => $avatarUrl,
                'inbox_url' => $inboxUrl,
            ];
        }

        return [
            'member_id' => $memberId,
            'network' => $network,
            'handle' => $handle,
            'display_name' => $displayName,
            'avatar_url' => $avatarUrl,
            'inbox_url' => $inboxUrl,
        ];
    }

    /**
     * @param array{member_id: string, network: string, handle: string, display_name: ?string, avatar_url: ?string, inbox_url: ?string} $member
     */

    /**
     * @param array{member_id: string, network: string, handle: string, display_name: ?string, avatar_url: ?string, inbox_url: ?string} $member
     */
    private function insertPackMember(string $packId, int $position, array $member): void
    {
        $this->db->execute(
            'INSERT INTO social_starter_pack_member'
            . ' (id, pack_id, member_id, network, handle, display_name, avatar_url, inbox_url, position, created_at)'
            . ' VALUES (:id, :pack, :member, :network, :handle, :display, :avatar, :inbox, :position, :now)',
            [
                'id' => bin2hex(random_bytes(12)),
                'pack' => $packId,
                'member' => $member['member_id'],
                'network' => $member['network'],
                'handle' => $member['handle'],
                'display' => $member['display_name'],
                'avatar' => $member['avatar_url'],
                'inbox' => $member['inbox_url'],
                'position' => $position,
                'now' => Time::format($this->clock->now()),
            ],
        );
    }

    /**
     * Announcements are authored content: each row is re-created through
     * {@see Announcements::create()} and the exported active flag and
     * expiry are applied afterwards, so an inactive or expired announcement
     * does not resurrect as live.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Announcements are authored content: each row is re-created through
     * {@see Announcements::create()} and the exported active flag and
     * expiry are applied afterwards, so an inactive or expired announcement
     * does not resurrect as live.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyAnnouncements(Account $account, array $rows): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            // Replay safety: an identical announcement by the same author
            // (same content and expiry) is the same row on resume.
            $content = is_string($row['content'] ?? null) ? trim($row['content']) : '';
            $expiresAt = is_string($row['expires_at'] ?? null) && $row['expires_at'] !== '' ? $row['expires_at'] : null;
            if ($content !== '' && (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM announcement WHERE author_id = :author AND content = :content'
                . ' AND ((expires_at IS NULL AND :expires IS NULL) OR expires_at = :expires)',
                ['author' => $account->id, 'content' => $content, 'expires' => $expiresAt],
            ) > 0) {
                ++$skipped;

                continue;
            }

            try {
                $announcement = $this->announcements->create(
                    $account->id,
                    $row['content'] ?? null,
                    $row['expires_at'] ?? null,
                );
                $announcementId = (string) $announcement['id'];
                $undo[] = ['op' => 'announcement.remove', 'announcement_id' => $announcementId];
                $this->announcements->update(
                    $announcementId,
                    null,
                    array_key_exists('active', $row) ? (bool) $row['active'] : null,
                    null,
                );
                ++$created;
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d announcement(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Kokua board entries are re-created through {@see KokuaBoard::create()};
     * an entry that was already `done` on the source is closed again so the
     * restored state matches. created_at/updated_at/done_at are not
     * preserved — the board is live community content, not an archive.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Kokua board entries are re-created through {@see KokuaBoard::create()};
     * an entry that was already `done` on the source is closed again so the
     * restored state matches. created_at/updated_at/done_at are not
     * preserved — the board is live community content, not an archive.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyKokuaPosts(Account $account, array $rows): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            // Replay safety: the same entry (author, kind, title, details,
            // category) already on the board is the resumed section's row.
            $title = is_string($row['title'] ?? null) ? trim($row['title']) : '';
            $kind = is_string($row['kind'] ?? null) ? $row['kind'] : '';
            $category = is_string($row['category'] ?? null) ? $row['category'] : '';
            $details = is_string($row['details'] ?? null) ? $row['details'] : '';
            if ($title !== '' && (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM kokua WHERE account_id = :account AND kind = :kind'
                . ' AND title = :title AND category = :category AND details = :details',
                [
                    'account' => $account->id,
                    'kind' => $kind,
                    'title' => $title,
                    'category' => $category,
                    'details' => $details,
                ],
            ) > 0) {
                ++$skipped;

                continue;
            }

            try {
                $entry = $this->kokua->create($account->id, [
                    'kind' => $row['kind'] ?? null,
                    'title' => $row['title'] ?? null,
                    'details' => $row['details'] ?? null,
                    'category' => $row['category'] ?? null,
                    'place' => $row['place'] ?? null,
                    'needed_by' => $row['needed_by'] ?? null,
                ]);
                $entryId = (string) $entry['id'];
                $undo[] = ['op' => 'kokua.remove', 'kokua_id' => $entryId];
                if (($row['status'] ?? null) === 'done') {
                    $this->kokua->setStatus($entryId, $account->id, 'done');
                }
                ++$created;
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d Kokua entrie(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Kokua responses are the account's offers of help on other people's
     * entries. They apply only when the referenced Kokua already exists on
     * the target (same-instance re-import, or a board entry that moved
     * independently); a response row carries no title to re-match a
     * re-created entry against, so unresolvable references are skipped.
     * Offering on the account's own entry or a done entry is skipped the
     * same way the board rejects it.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */

    /**
     * Kokua responses are the account's offers of help on other people's
     * entries. They apply only when the referenced Kokua already exists on
     * the target (same-instance re-import, or a board entry that moved
     * independently); a response row carries no title to re-match a
     * re-created entry against, so unresolvable references are skipped.
     * Offering on the account's own entry or a done entry is skipped the
     * same way the board rejects it.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    public function applyKokuaResponses(Account $account, array $rows): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $kokuaId = is_string($row['kokua_id'] ?? null) ? trim($row['kokua_id']) : '';
            if ($kokuaId === '' || strlen($kokuaId) > 64) {
                ++$skipped;

                continue;
            }
            $existing = $this->db->fetchValue(
                'SELECT account_id FROM kokua WHERE id = :id',
                ['id' => $kokuaId],
            );
            if (!is_string($existing) || $existing === $account->id) {
                ++$skipped;

                continue;
            }
            $alreadyOffered = $this->db->fetchValue(
                'SELECT id FROM kokua_help WHERE kokua_id = :kokua AND account_id = :account',
                ['kokua' => $kokuaId, 'account' => $account->id],
            );
            if (is_string($alreadyOffered) && $alreadyOffered !== '') {
                ++$skipped;

                continue;
            }
            try {
                $this->kokua->help($kokuaId, $account->id, $row['message'] ?? null);
                ++$created;
                $undo[] = ['op' => 'kokua_help.remove', 'kokua_id' => $kokuaId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d Kokua response(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Reverses the `undo` operations recorded by the mapped sections, in the
     * order the caller passes them (ImportJobs walks section results in
     * reverse). Each op is best-effort: a row that changed since the import
     * counts as failed rather than aborting the rest. Local graph sections
     * are deliberately absent — their federated activities have their own
     * Undo lifecycle and are not rolled back here.
     *
     * @param list<array<string, mixed>> $operations
     *
     * @return array{undone: int, failed: int}
     */

}
