<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterKeyword;
use AlohaSocial\Core\Domain\Filter\PdoFilterRuleRepository;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\PdoBookmarkRepository;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostPinRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Scheduling\PdoScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPoll;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostSchema;
use AlohaSocial\Core\Domain\Timeline\PdoAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\PdoFollowedHashtagRepository;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Service\BlockActor;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\FollowActor;
use AlohaSocial\Core\Service\FollowedHashtagService;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Service\PinService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ScheduledPostService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Federation\RemoteDirectory;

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
 * Dry-run analysis and sectioned apply for an `aloha-account-export`
 * payload. Sections are classified `local` when their rows carry no
 * source-instance object references, `mapped` when each row can be applied
 * once its referenced local objects resolve on the target through canonical
 * ids, and `deferred` when they cannot. Only local and mapped sections are
 * ever written, each independently so a partial failure is reported per
 * section instead of aborting the whole import.
 *
 * Canonical mapping: every post reference resolves to the `{instance}/api/v1/posts/{id}`
 * object id the source export carries (`post_url`, or derived from the
 * source instance URL for bare local ids). A reference applies only when the
 * target instance hosts that exact object as a local post — the same
 * instance re-importing its own export, or a target that already holds the
 * post. Anything else is counted in `skipped_rows`, because post content
 * itself still needs the deferred archive/Move semantics. Account graph
 * rows resolve the same way: a follower or follow request applies only when
 * the actor is a local account on the target instance; remote followers are
 * owned by the ActivityPub Move handshake and are never fabricated here.
 *
 * The remaining mapped sections re-create host content through the same
 * services the UI uses: lists keep only members that resolve (local
 * accounts stay local, remote actors keep their canonical id, and
 * source-instance members are rewritten to their canonical actor URL so a
 * moved account is not silently dropped), collections keep only items whose
 * post resolves locally, starter packs keep canonical member identities
 * without any directory lookup, announcements are re-authored, and Kokua
 * entries are re-created with their final status. Kokua responses apply
 * only when the referenced Kokua already exists on the target — response
 * rows carry no title to re-match against.
 *
 * Media never crosses this boundary: attachment ids inside draft and
 * schedule rows are dropped rather than copied, and no local or mapped
 * section touches `social_attachment` or the blob store. When post import
 * lands, media must flow through the upload/federation quota path
 * (`MediaService` byte/dimension limits, `Post::MAX_ATTACHMENTS`,
 * `RemoteMediaService` fetch caps) — attachment rows are never copied
 * quota-free. The record-level caps the normal write paths enforce
 * (followed hashtags, keyword filters, featured tags, mute duration, pin
 * count, draft/schedule validation, scheduling quota) apply here unchanged
 * because every section writes through the same services.
 *
 * Rollback: mapped sections record the rows they created in each result's
 * `undo` list, and {@see undo()} reverses them. That covers the private
 * markers (favourites, bookmarks, pins, drafts, schedules, archives,
 * follower edges and follow requests) and the re-created host content
 * (lists, collections, starter packs, announcements, Kokua entries and
 * Kokua responses). It deliberately does not cover the
 * `local` graph sections — follows, blocks and mutes federate signed
 * activities whose Undo pair the interactive paths own — nor preferences,
 * filters and featured tags, whose merge semantics have no single prior
 * state to restore.
 */
final class Imports
{
    public const FORMAT = 'aloha-account-export';

    public const SUPPORTED_VERSION = 1;

    /**
     * The synchronous apply is for small one-shot imports; anything larger
     * must go through the checkpointed job path, which stores the sealed
     * document and applies it section by section.
     */
    public const MAX_DOCUMENT_BYTES = 32 * 1024 * 1024;

    /**
     * Sections whose rows carry no source-instance object references.
     *
     * @var list<string>
     */
    private const LOCAL_SECTIONS = [
        'preferences',
        'followed_hashtags',
        'filters',
        'featured_tags',
        'mutes',
        'blocks',
        'following',
    ];

    /**
     * Sections applied per row once the objects they reference resolve on
     * the target through canonical ids. See the class docblock for the
     * mapping rules; rows that cannot resolve are skipped and reported.
     *
     * @var list<string>
     */
    private const MAPPED_SECTIONS = [
        'favourites',
        'bookmarks',
        'pinned_posts',
        'archived_posts',
        'drafts',
        'scheduled_posts',
        'followers',
        'follow_requests',
        'lists',
        'collections',
        'starter_packs',
        'announcements',
        'kokua_posts',
        'kokua_responses',
    ];

    /**
     * Why a section cannot be applied verbatim on the target instance.
     *
     * @var array<string, string>
     */
    private const DEFERRED_REASONS = [
        'posts' => 'Post content needs the core archive/Move semantics, including media and revision history.',
        'recommendation_feedback' => 'Rows reference source-instance post ids and behavioral signals.',
        'recommendation_impressions' => 'Rows reference source-instance post ids and behavioral signals.',
        'stories' => 'Stories are ephemeral and viewer-scoped.',
        'story_views' => 'Story views are private receipt data.',
    ];

    /**
     * Top-level payload members that are never section rows: they describe
     * the export or carry data owned outside the portable format.
     *
     * @var array<string, string>
     */
    private const NOT_TRANSFERRED = [
        'core_archive' => 'Owned by the core account-data port, not the host export format.',
        'linked_bluesky_account' => 'An external Bluesky identity is never transferable.',
    ];

    /**
     * Top-level keys that describe the export rather than carry section rows.
     *
     * @var list<string>
     */
    private const META_KEYS = [
        'format',
        'version',
        'exported_at',
        'instance',
        'profile',
        'manifest',
    ];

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

    private readonly FollowedHashtagService $hashtags;

    private readonly FilterService $filters;

    private readonly MuteService $mutes;

    private readonly PinnedPosts $pinnedPosts;

    private readonly Drafts $drafts;

    private readonly ScheduledPostService $scheduledPosts;

    private readonly PdoFavouriteRepository $favourites;

    private readonly PdoBookmarkRepository $bookmarks;

    private readonly PdoPostRepository $postReads;

    private readonly FollowRequests $followRequests;

    private readonly AccountListService $accountLists;

    private readonly Collections $collections;

    private readonly StarterPacks $starterPacks;

    private readonly Announcements $announcements;

    private readonly KokuaBoard $kokua;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Preferences $preferences,
        private readonly FeaturedTags $featuredTags,
        private readonly BlockService $blockService,
        private readonly FollowingService $followingService,
        private readonly FollowerService $followerService,
        private readonly PostService $postService,
        private readonly JobQueue $queue,
        private readonly AccountRepository $accounts,
        private readonly HostConfig $config,
        private readonly RemoteDirectory $remoteDirectory,
    ) {
        $this->hashtags = new FollowedHashtagService(
            new PdoFollowedHashtagRepository($db),
            $clock,
        );
        $this->filters = new FilterService(
            new PdoFilterRuleRepository($db),
            $clock,
            new RandomIdGenerator(),
        );
        $this->mutes = new MuteService(new PdoMuteRepository($db), $clock);
        $postReads = new PdoPostRepository($db);
        $this->postReads = $postReads;
        $this->followRequests = new FollowRequests(
            $db,
            $clock,
            $followerService,
            new ActivityFactory($config->coreConfig()),
        );
        $this->pinnedPosts = new PinnedPosts(
            $db,
            new PinService($postReads, new PdoPostPinRepository($db), $clock),
        );
        $this->drafts = new Drafts($db, $clock);
        $this->scheduledPosts = new ScheduledPostService(
            new PdoScheduledPostRepository($db),
            $postService,
            $postReads,
            new PdoAttachmentRepository($db),
            $queue,
            $clock,
            new RandomIdGenerator(),
            $config->coreConfig(),
        );
        $this->favourites = new PdoFavouriteRepository($db);
        $this->bookmarks = new PdoBookmarkRepository($db);
        // The list service is wired without its eligibility ports: the import
        // resolves members itself (canonical actor ids and local accounts)
        // and must not require a follow edge the graph sections may not have
        // restored yet.
        $this->accountLists = new AccountListService(
            new PdoAccountListRepository($db),
            $clock,
            new RandomIdGenerator(),
        );
        $this->collections = new Collections($db, $clock, $postService);
        $this->starterPacks = new StarterPacks($db, $clock, $accounts, $remoteDirectory);
        $this->announcements = new Announcements($db, $clock);
        $this->kokua = new KokuaBoard($db, $clock);
    }

    /**
     * @param array<string, mixed> $payload decoded export document
     *
     * @return array<string, mixed>
     */
    public function preview(array $payload): array
    {
        $analysis = $this->analyze($payload);

        return [
            'format' => self::FORMAT,
            'version' => self::SUPPORTED_VERSION,
            'source' => $analysis['source'],
            'sections' => $analysis['sections'],
            'not_transferred' => $analysis['not_transferred'],
            'totals' => $analysis['totals'],
            'apply' => [
                'available' => true,
                'note' => 'Local and canonically mapped sections are applied; deferred and unknown sections are reported and skipped.',
            ],
        ];
    }

    /**
     * Applies the `local` and `mapped` sections of an export to the
     * signed-in account. Each section is independent: a failure is reported
     * on that section and the remaining sections still run. Re-running is
     * safe — hashtags dedupe, filters skip existing names, featured tags
     * merge, preferences overwrite only the whitelisted keys, and mapped
     * sections resolve each row before writing so replayed rows either
     * dedupe or skip.
     *
     * @param array<string, mixed> $payload decoded export document
     * @param list<string>|null $sections restrict the apply to these section names
     *
     * @return array<string, mixed>
     */
    public function apply(Account $account, array $payload, ?array $sections = null): array
    {
        $this->assertDocumentSize($payload);
        $analysis = $this->analyze($payload);
        $wanted = $sections === null ? null : array_fill_keys($sections, true);
        $sourceInstance = $this->sourceInstanceUrl($payload);

        $results = [];
        foreach ($analysis['sections'] as $section) {
            $name = $section['name'];
            if ($wanted !== null && !isset($wanted[$name])) {
                $results[] = [
                    'name' => $name,
                    'disposition' => $section['disposition'],
                    'status' => 'skipped',
                    'reason' => 'Not selected for this import.',
                ];

                continue;
            }
            if (!$this->isApplicable($section['disposition'])) {
                $results[] = [
                    'name' => $name,
                    'disposition' => $section['disposition'],
                    'status' => 'skipped',
                    'reason' => $section['reason'],
                ];

                continue;
            }

            try {
                $outcome = $this->applySection($account, $name, $payload[$name], $sourceInstance);
                $results[] = $this->appliedResult($name, $section['disposition'], $outcome);
            } catch (\Throwable $caught) {
                $results[] = [
                    'name' => $name,
                    'disposition' => $section['disposition'],
                    'status' => 'failed',
                    'reason' => $caught->getMessage(),
                ];
            }
        }

        return [
            'format' => self::FORMAT,
            'version' => self::SUPPORTED_VERSION,
            'source' => $analysis['source'],
            'target' => $this->target($account),
            'results' => $results,
            'not_transferred' => $analysis['not_transferred'],
        ];
    }

    /**
     * Applies exactly one section of an export and returns its result entry,
     * in the same shape `apply()` reports per section. Import jobs use this
     * as their checkpoint unit: one call per section, recorded before the
     * next starts, so an interrupted run resumes at the next section.
     * Deferred and unknown sections report `skipped` exactly like `apply()`.
     *
     * @param array<string, mixed> $payload decoded export document
     *
     * @return array<string, mixed>
     */
    public function applyOne(Account $account, array $payload, string $name): array
    {
        $analysis = $this->analyze($payload);
        foreach ($analysis['sections'] as $section) {
            if ($section['name'] !== $name) {
                continue;
            }
            if (!$this->isApplicable($section['disposition'])) {
                return [
                    'name' => $name,
                    'disposition' => $section['disposition'],
                    'status' => 'skipped',
                    'reason' => $section['reason'],
                ];
            }

            try {
                $outcome = $this->applySection(
                    $account,
                    $name,
                    $payload[$name],
                    $this->sourceInstanceUrl($payload),
                );

                return $this->appliedResult($name, $section['disposition'], $outcome);
            } catch (\Throwable $caught) {
                return [
                    'name' => $name,
                    'disposition' => $section['disposition'],
                    'status' => 'failed',
                    'reason' => $caught->getMessage(),
                ];
            }
        }

        throw CommunityException::invalid('This section is not part of the export.', [
            'section' => $name,
        ]);
    }

    /**
     * The explicit local/remote identity mapping for an import report: the
     * source account's own id and canonical ActivityPub URL next to the
     * target account's. Graph rows carry canonical actor URLs and need no
     * further mapping; post references resolve per row through
     * {@see localPostId()} and stay skipped when the target does not host
     * the object.
     *
     * @return array<string, mixed>
     */
    private function target(Account $account): array
    {
        return [
            'account_id' => $account->id,
            'actor_id' => $this->actorId($account->id),
            'instance_url' => $this->config->instanceUrl,
        ];
    }

    private function actorId(string $accountId): string
    {
        return $this->config->instanceUrl . '/@' . rawurlencode($accountId);
    }

    /**
     * Validates the envelope and classifies every top-level member.
     *
     * @param array<string, mixed> $payload
     *
     * @return array{source: array<string, mixed>, sections: list<array<string, mixed>>, not_transferred: list<array<string, mixed>>, totals: array<string, int>}
     */
    private function analyze(array $payload): array
    {
        $format = $payload['format'] ?? null;
        if ($format !== self::FORMAT) {
            throw CommunityException::invalid('This is not an Aloha account export.', [
                'format' => 'Expected ' . self::FORMAT . '.',
            ]);
        }

        $version = $payload['version'] ?? null;
        if ($version !== self::SUPPORTED_VERSION) {
            throw CommunityException::invalid('This export version is not supported.', [
                'version' => 'Expected ' . self::SUPPORTED_VERSION . '.',
            ]);
        }

        $sections = [];
        $totals = ['rows' => 0, 'local_rows' => 0, 'mapped_rows' => 0, 'deferred_rows' => 0, 'unknown_rows' => 0];
        foreach ($payload as $name => $value) {
            if (!is_string($name) || in_array($name, self::META_KEYS, true) || isset(self::NOT_TRANSFERRED[$name])) {
                continue;
            }
            if (!is_array($value)) {
                continue;
            }

            $rows = count($value);
            $local = in_array($name, self::LOCAL_SECTIONS, true);
            $mapped = in_array($name, self::MAPPED_SECTIONS, true);
            $deferred = isset(self::DEFERRED_REASONS[$name]);
            $disposition = $local ? 'local' : ($mapped ? 'mapped' : ($deferred ? 'deferred' : 'unknown'));
            $reason = $local || $mapped ? null : (self::DEFERRED_REASONS[$name] ?? 'This section is not recognized by this importer.');

            $sections[] = [
                'name' => $name,
                'rows' => $rows,
                'disposition' => $disposition,
                'reason' => $reason,
            ];

            $totals['rows'] += $rows;
            if ($local) {
                $totals['local_rows'] += $rows;
            } elseif ($mapped) {
                $totals['mapped_rows'] += $rows;
            } elseif ($deferred) {
                $totals['deferred_rows'] += $rows;
            } else {
                $totals['unknown_rows'] += $rows;
            }
        }

        $profile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];
        $instance = is_array($payload['instance'] ?? null) ? $payload['instance'] : [];

        $notTransferred = [];
        foreach (self::NOT_TRANSFERRED as $name => $reason) {
            if (array_key_exists($name, $payload)) {
                $notTransferred[] = ['name' => $name, 'reason' => $reason];
            }
        }

        return [
            'source' => [
                'instance_url' => is_string($instance['url'] ?? null) ? $instance['url'] : null,
                'instance_name' => is_string($instance['name'] ?? null) ? $instance['name'] : null,
                'exported_at' => is_string($payload['exported_at'] ?? null) ? $payload['exported_at'] : null,
                'local_id' => is_string($profile['id'] ?? null) ? $profile['id'] : null,
                'handle' => is_string($profile['handle'] ?? null) ? $profile['handle'] : null,
                'actor_id' => is_string($profile['actor_id'] ?? null) ? $profile['actor_id'] : null,
            ],
            'sections' => $sections,
            'not_transferred' => $notTransferred,
            'totals' => $totals,
        ];
    }

    /**
     * The synchronous apply shares the job path's document cap: a larger
     * archive is refused here and belongs in `ImportJobs`, whose worker
     * paces the writes instead of running them inside one request. A payload
     * that cannot be re-encoded (invalid UTF-8) skips the check rather than
     * turning into a new failure mode; the section services validate it.
     *
     * @param array<string, mixed> $payload
     */
    private function assertDocumentSize(array $payload): void
    {
        $encoded = json_encode($payload);
        if ($encoded !== false && strlen($encoded) > self::MAX_DOCUMENT_BYTES) {
            throw new CommunityException(
                413,
                'import_too_large',
                'The export is too large for a synchronous import; queue it as an import job instead.',
            );
        }
    }

    private function isApplicable(string $disposition): bool
    {
        return $disposition === 'local' || $disposition === 'mapped';
    }

    /**
     * @param array{rows: int, skipped: int, detail: string, undo?: list<array<string, mixed>>} $outcome
     *
     * @return array<string, mixed>
     */
    private function appliedResult(string $name, string $disposition, array $outcome): array
    {
        $result = [
            'name' => $name,
            'disposition' => $disposition,
            'status' => 'applied',
            'rows' => $outcome['rows'],
            'skipped_rows' => $outcome['skipped'],
            'detail' => $outcome['detail'],
        ];
        if (($outcome['undo'] ?? []) !== []) {
            $result['undo'] = $outcome['undo'];
        }

        return $result;
    }

    /**
     * The instance URL the export was produced on, used to rebuild canonical
     * post object ids for rows that only carry a bare local post id.
     *
     * @param array<string, mixed> $payload
     */
    private function sourceInstanceUrl(array $payload): ?string
    {
        $instance = is_array($payload['instance'] ?? null) ? $payload['instance'] : [];
        $url = is_string($instance['url'] ?? null) ? trim($instance['url']) : '';

        return $url === '' ? null : $url;
    }

    /**
     * @return array{rows: int, skipped: int, detail: string, undo?: list<array<string, mixed>>}
     */
    private function applySection(Account $account, string $name, mixed $value, ?string $sourceInstance): array
    {
        $rows = is_array($value) ? $value : [];

        return match ($name) {
            'preferences' => $this->applyPreferences($account->id, is_array($value) ? $value : []),
            'followed_hashtags' => $this->applyHashtags($account->id, $rows),
            'filters' => $this->applyFilters($account->id, $rows),
            'featured_tags' => $this->applyFeaturedTags($account->id, $rows),
            'mutes' => $this->applyMutes($account->id, $rows),
            'blocks' => $this->applyBlocks($account->id, $rows),
            'following' => $this->applyFollows($account->id, $rows),
            'favourites' => $this->applyFavourites($account, $rows, $sourceInstance),
            'bookmarks' => $this->applyBookmarks($account, $rows, $sourceInstance),
            'pinned_posts' => $this->applyPinnedPosts($account, $rows, $sourceInstance),
            'archived_posts' => $this->applyArchivedPosts($account, $rows, $sourceInstance),
            'drafts' => $this->applyDrafts($account, $rows, $sourceInstance),
            'scheduled_posts' => $this->applyScheduledPosts($account, $rows, $sourceInstance),
            'followers' => $this->applyFollowers($account, $rows),
            'follow_requests' => $this->applyFollowRequests($account, $rows),
            'lists' => $this->applyLists($account, $rows, $sourceInstance),
            'collections' => $this->applyCollections($account, $rows, $sourceInstance),
            'starter_packs' => $this->applyStarterPacks($account, $rows, $sourceInstance),
            'announcements' => $this->applyAnnouncements($account, $rows),
            'kokua_posts' => $this->applyKokuaPosts($account, $rows),
            'kokua_responses' => $this->applyKokuaResponses($account, $rows),
            default => throw CommunityException::invalid('This section cannot be imported.', [
                'section' => 'Only local and mapped sections are applicable.',
            ]),
        };
    }

    /**
     * @param array<string, mixed> $preferences
     *
     * @return array{rows: int, skipped: int, detail: string}
     */
    private function applyPreferences(string $accountId, array $preferences): array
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
    private function applyHashtags(string $accountId, array $rows): array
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
    private function applyFilters(string $accountId, array $rows): array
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
    private function applyFeaturedTags(string $accountId, array $rows): array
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
    private function applyMutes(string $accountId, array $rows): array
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
    private function applyBlocks(string $accountId, array $rows): array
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
    private function applyFollows(string $accountId, array $rows): array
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
    private function rowTime(mixed $value): \DateTimeImmutable
    {
        if (is_string($value) && trim($value) !== '') {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Throwable) {
                // Fall through to the current time.
            }
        }

        return $this->clock->now();
    }

    /**
     * The local post id a row's post reference resolves to on this instance,
     * or null when the target does not host the canonical object. Rows carry
     * either `post_url` (the canonical `{instance}/api/v1/posts/{id}` object
     * id), `url`, or a bare source-local `post_id` that is rebuilt through
     * the export's `instance.url`.
     *
     * @param array<string, mixed> $row
     */
    private function localPostId(array $row, ?string $sourceInstance): ?string
    {
        foreach (['post_url', 'url', 'post_id'] as $key) {
            $ref = $row[$key] ?? null;
            if (!is_string($ref) && !is_int($ref)) {
                continue;
            }
            $ref = trim((string) $ref);
            if ($ref === '') {
                continue;
            }
            $postId = $this->resolvePostReference($ref, $sourceInstance);
            if ($postId !== null) {
                return $postId;
            }
        }

        return null;
    }

    /**
     * Resolves one post reference — an absolute object URL or a bare local
     * post id — to a post id hosted on this instance.
     */
    private function resolvePostReference(string $ref, ?string $sourceInstance): ?string
    {
        if (preg_match('~^https?://~', $ref) === 1) {
            $objectId = $ref;
        } elseif ($sourceInstance !== null && $sourceInstance !== '') {
            $objectId = rtrim($sourceInstance, '/') . '/api/v1/posts/' . rawurlencode($ref);
        } else {
            // Without the source instance URL a bare id can only be checked
            // verbatim; it resolves only when this instance hosts it.
            return $this->existingLocalPostId($ref);
        }

        $prefix = rtrim($this->config->instanceUrl, '/') . '/api/v1/posts/';
        if (!str_starts_with($objectId, $prefix)) {
            return null;
        }

        return $this->existingLocalPostId(rawurldecode(substr($objectId, strlen($prefix))));
    }

    private function existingLocalPostId(string $postId): ?string
    {
        if ($postId === '' || strlen($postId) > 64) {
            return null;
        }
        $found = $this->db->fetchValue(
            'SELECT id FROM social_post WHERE id = :id AND deleted_at IS NULL',
            ['id' => $postId],
        );

        return is_string($found) ? $found : null;
    }

    /**
     * The target-local account an actor URL belongs to, or null. An actor on
     * this instance always resolves; an actor on the source instance resolves
     * only when the export marked the edge `is_local` (the account moved with
     * the export). Remote actors never resolve — their edges belong to the
     * ActivityPub Move handshake, not to an import.
     */
    private function localAccountIdForActor(string $actorId, mixed $isLocal): ?string
    {
        $host = parse_url($actorId, PHP_URL_HOST);
        $path = parse_url($actorId, PHP_URL_PATH);
        if (!is_string($host) || $host === '' || !is_string($path)) {
            return null;
        }
        if (preg_match('~^/@([^/?#]+)$~', $path, $match) !== 1) {
            return null;
        }

        $targetHost = parse_url($this->config->instanceUrl, PHP_URL_HOST);
        $localEdge = is_string($targetHost) && $host === $targetHost;
        $movedLocal = !$localEdge
            && ($isLocal === true || $isLocal === 1 || $isLocal === '1')
            && preg_match('~^https?://~', $actorId) === 1;
        if (!$localEdge && !$movedLocal) {
            return null;
        }

        $accountId = rawurldecode($match[1]);
        if ($accountId === '' || strlen($accountId) > 64) {
            return null;
        }
        $account = $this->accounts->find($accountId);
        if ($account === null || $account->isDisabled()) {
            return null;
        }

        return $account->id;
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    private function applyFavourites(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->localPostId($row, $sourceInstance);
            if ($postId === null || $this->favourites->exists($account->id, $postId)) {
                ++$skipped;

                continue;
            }
            try {
                $this->favourites->insert(new Favourite(
                    $account->id,
                    $postId,
                    $this->rowTime($row['created_at'] ?? null),
                ));
                ++$created;
                $undo[] = ['op' => 'favourite.remove', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d favourite(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    private function applyBookmarks(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->localPostId($row, $sourceInstance);
            if ($postId === null || $this->bookmarks->exists($account->id, $postId)) {
                ++$skipped;

                continue;
            }
            try {
                $this->bookmarks->insert(new Bookmark(
                    $account->id,
                    $postId,
                    $this->rowTime($row['created_at'] ?? null),
                ));
                ++$created;
                $undo[] = ['op' => 'bookmark.remove', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d bookmark(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Pins keep the export's position order; the core service enforces the
     * five-pin cap and own-public-post rule, so rows beyond either are
     * reported as skipped rather than stored.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    private function applyPinnedPosts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->localPostId($row, $sourceInstance);
            if ($postId === null || $this->pinnedPosts->isPinned($account->id, $postId)) {
                ++$skipped;

                continue;
            }
            try {
                $this->pinnedPosts->pin($account->id, $postId);
                ++$created;
                $undo[] = ['op' => 'pin.remove', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d pin(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Only posts this account still authors can be archived; a resolved post
     * that is already archived counts as skipped so a replayed import does
     * not claim it again.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    private function applyArchivedPosts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $postId = $this->localPostId($row, $sourceInstance);
            if ($postId === null) {
                ++$skipped;

                continue;
            }
            $post = $this->postReads->find($postId);
            if ($post === null || $post->isDeleted() || $post->isArchived() || $post->authorId !== $account->id) {
                ++$skipped;

                continue;
            }
            try {
                $this->postService->archive($account->id, $postId);
                ++$created;
                $undo[] = ['op' => 'archive.revert', 'post_id' => $postId];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d post(s) archived, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * Drafts dedupe on (account, context): a context the account already has
     * a draft for is skipped rather than overwritten, and reply/quote targets
     * that do not resolve locally are dropped from the restored draft instead
     * of pointing at a post this instance does not have. Attachment ids are
     * always dropped — media never crosses the import boundary.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    private function applyDrafts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $taken = [];
        foreach ($this->drafts->forAccount($account->id) as $draft) {
            $taken[(string) ($draft['context'] ?? '')] = true;
        }

        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            // The empty context is the main composer draft, not a missing
            // one: (account, context) is the dedupe key and '' is valid.
            $context = is_string($row['context'] ?? null) ? trim($row['context']) : '';
            if (isset($taken[$context])) {
                ++$skipped;

                continue;
            }

            $payload = [
                'context' => $context,
                'content' => is_string($row['content'] ?? null) ? $row['content'] : '',
                'content_warning' => is_string($row['content_warning'] ?? null) ? $row['content_warning'] : null,
                'visibility' => is_string($row['visibility'] ?? null) ? $row['visibility'] : 'public',
                'language' => is_string($row['language'] ?? null) ? $row['language'] : null,
                'attachment_ids' => [],
                'in_reply_to_id' => $this->draftPostReference($row['in_reply_to_id'] ?? null, $sourceInstance),
                'quoted_post_id' => $this->draftPostReference($row['quoted_post_id'] ?? null, $sourceInstance),
                'poll' => $this->draftPoll($row),
            ];

            try {
                $saved = $this->drafts->save($account->id, $payload);
                $taken[$context] = true;
                ++$created;
                $undo[] = ['op' => 'draft.remove', 'draft_id' => (string) $saved['id']];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d draft(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    /**
     * A draft's reply/quote target is a bare source-local post id; it is kept
     * only when the canonical object resolves to a post this instance hosts.
     */
    private function draftPostReference(mixed $value, ?string $sourceInstance): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return $this->resolvePostReference(trim($value), $sourceInstance);
    }

    /**
     * The export stores a draft poll as columns (`poll_options` JSON plus the
     * flags); a foreign document may carry the `poll` object directly. Both
     * are normalised to the shape {@see Drafts::save()} accepts.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private function draftPoll(array $row): ?array
    {
        $poll = $row['poll'] ?? null;
        if (is_string($poll) && trim($poll) !== '') {
            $decoded = json_decode($poll, true);
            $poll = is_array($decoded) ? $decoded : null;
        }
        if (is_array($poll) && $poll !== []) {
            return $poll;
        }

        $options = $row['poll_options'] ?? null;
        if (is_string($options) && trim($options) !== '') {
            $decoded = json_decode($options, true);
            $options = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($options) || $options === []) {
            return null;
        }

        return [
            'options' => $options,
            'multiple' => ($row['poll_multiple'] ?? false) === true || (int) ($row['poll_multiple'] ?? 0) === 1,
            'hide_totals' => ($row['poll_hide_totals'] ?? false) === true || (int) ($row['poll_hide_totals'] ?? 0) === 1,
            'expires_in' => is_int($row['poll_expires_in'] ?? null) ? $row['poll_expires_in'] : 86_400,
        ];
    }

    /**
     * Only rows still `scheduled` are queued again; published, cancelled and
     * failed history stays behind. Attachment ids are dropped (media never
     * crosses the boundary) and reply targets must resolve locally, because a
     * scheduled post that cannot find its parent would publish wrong.
     * Recipient ids are source-local account ids: only ones that exist here
     * are kept. A row whose content+time+visibility already exists is a
     * replay and counts as skipped.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array{rows: int, skipped: int, detail: string, undo: list<array<string, mixed>>}
     */
    private function applyScheduledPosts(Account $account, array $rows, ?string $sourceInstance): array
    {
        $existing = [];
        foreach ($this->db->fetchAll(
            'SELECT content, visibility, scheduled_at FROM ' . ScheduledPostSchema::TABLE
            . " WHERE author_id = :author AND state = 'scheduled'",
            ['author' => $account->id],
        ) as $row) {
            $existing[$this->scheduleFingerprint(
                (string) $row['content'],
                (string) $row['visibility'],
                (string) $row['scheduled_at'],
            )] = true;
        }

        $created = 0;
        $skipped = 0;
        $undo = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                ++$skipped;

                continue;
            }
            $state = is_string($row['state'] ?? null) ? $row['state'] : 'scheduled';
            if ($state !== 'scheduled') {
                ++$skipped;

                continue;
            }

            try {
                $content = is_string($row['content'] ?? null) ? trim($row['content']) : '';
                $scheduledAt = $this->rowTime($row['scheduled_at'] ?? null);
                $visibility = Visibility::fromString(is_string($row['visibility'] ?? null) ? $row['visibility'] : 'public');
                $inReplyToId = $this->draftPostReference($row['in_reply_to_id'] ?? null, $sourceInstance);
                if (is_string($row['in_reply_to_id'] ?? null) && trim((string) $row['in_reply_to_id']) !== '' && $inReplyToId === null) {
                    ++$skipped;

                    continue;
                }
                $recipients = $this->localRecipientIds($row['recipient_ids'] ?? null);
                $rawPoll = $row['poll'] ?? null;
                $poll = $this->scheduledPoll($rawPoll);
                if ($rawPoll !== null && $rawPoll !== '' && $poll === null) {
                    ++$skipped;

                    continue;
                }

                $fingerprint = $this->scheduleFingerprint($content, $visibility->value, $scheduledAt->format('Y-m-d H:i:s'));
                if ($content === '' || isset($existing[$fingerprint])) {
                    ++$skipped;

                    continue;
                }

                $scheduled = $this->scheduledPosts->schedule(
                    $account->id,
                    new CreatePost(
                        authorId: $account->id,
                        content: $content,
                        visibility: $visibility,
                        contentWarning: is_string($row['content_warning'] ?? null) ? $row['content_warning'] : null,
                        attachmentIds: [],
                        recipientIds: $recipients,
                        inReplyToId: $inReplyToId,
                        language: is_string($row['language'] ?? null) ? $row['language'] : null,
                    ),
                    $scheduledAt,
                    poll: $poll,
                );
                $existing[$fingerprint] = true;
                ++$created;
                $undo[] = ['op' => 'scheduled.remove', 'scheduled_id' => $scheduled->id];
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return [
            'rows' => $created,
            'skipped' => $skipped,
            'detail' => sprintf('%d schedule(s) restored, %d skipped.', $created, $skipped),
            'undo' => $undo,
        ];
    }

    private function scheduleFingerprint(string $content, string $visibility, string $scheduledAt): string
    {
        return $content . '|' . $visibility . '|' . strtotime($scheduledAt);
    }

    /**
     * @return list<string>
     */
    private function localRecipientIds(mixed $value): array
    {
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            return [];
        }

        $recipients = [];
        foreach ($value as $recipient) {
            if (!is_string($recipient) || trim($recipient) === '') {
                continue;
            }
            $account = $this->accounts->find(trim($recipient));
            if ($account !== null && !$account->isDisabled()) {
                $recipients[] = $account->id;
            }
        }

        return $recipients;
    }

    private function scheduledPoll(mixed $value): ?ScheduledPoll
    {
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($value) || $value === []) {
            return null;
        }

        return ScheduledPoll::fromArray($value);
    }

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
    private function applyFollowers(Account $account, array $rows): array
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
            $followerId = $this->localAccountIdForActor($actorId, $row['is_local'] ?? null);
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
    private function applyFollowRequests(Account $account, array $rows): array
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
            $followerId = $this->localAccountIdForActor($actorId, $row['is_local'] ?? null);
            if ($followerId === null || $followerId === $account->id) {
                ++$skipped;

                continue;
            }
            $edgeActorId = $this->actorId($followerId);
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
    private function applyLists(Account $account, array $rows, ?string $sourceInstance): array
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

            return $sourceInstance === null ? null : $this->sourceActorUrl($sourceInstance, $memberId);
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
    private function sourceActorUrl(string $instanceUrl, string $accountId): string
    {
        return rtrim($instanceUrl, '/') . '/@' . rawurlencode($accountId);
    }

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
    private function applyCollections(Account $account, array $rows, ?string $sourceInstance): array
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
                $postId = is_array($item) ? $this->localPostId($item, $sourceInstance) : null;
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
    private function applyStarterPacks(Account $account, array $rows, ?string $sourceInstance): array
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
                'member_id' => $this->sourceActorUrl($sourceInstance, $memberId),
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
    private function applyAnnouncements(Account $account, array $rows): array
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
    private function applyKokuaPosts(Account $account, array $rows): array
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
    private function applyKokuaResponses(Account $account, array $rows): array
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
    public function undo(Account $account, array $operations): array
    {
        $undone = 0;
        $failed = 0;
        foreach ($operations as $operation) {
            if (!is_array($operation)) {
                ++$failed;

                continue;
            }
            try {
                if ($this->undoOperation($account, $operation)) {
                    ++$undone;
                } else {
                    ++$failed;
                }
            } catch (\Throwable) {
                ++$failed;
            }
        }

        return ['undone' => $undone, 'failed' => $failed];
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function undoOperation(Account $account, array $operation): bool
    {
        $postId = is_string($operation['post_id'] ?? null) ? $operation['post_id'] : '';

        return match ((string) ($operation['op'] ?? '')) {
            'favourite.remove' => $this->favourites->remove($account->id, $postId),
            'bookmark.remove' => $this->bookmarks->remove($account->id, $postId),
            'pin.remove' => $this->undoPin($account->id, $postId),
            'draft.remove' => $this->undoDraft($account->id, (string) ($operation['draft_id'] ?? '')),
            'scheduled.remove' => $this->undoScheduled($account->id, (string) ($operation['scheduled_id'] ?? '')),
            'archive.revert' => $this->undoArchive($account->id, $postId),
            'follower.remove' => $this->followerService->unfollowLocalByActor(
                $account->id,
                (string) ($operation['actor_id'] ?? ''),
            ),
            'follow_request.remove' => $this->undoFollowRequest(
                $account->id,
                (string) ($operation['actor_id'] ?? ''),
            ),
            'list.remove' => $this->undoList($account->id, (string) ($operation['list_id'] ?? '')),
            'collection.remove' => $this->undoCollection($account->id, (string) ($operation['collection_id'] ?? '')),
            'starter_pack.remove' => $this->undoStarterPack($account->id, (string) ($operation['pack_id'] ?? '')),
            'announcement.remove' => $this->undoAnnouncement((string) ($operation['announcement_id'] ?? '')),
            'kokua.remove' => $this->undoKokua($account->id, (string) ($operation['kokua_id'] ?? '')),
            'kokua_help.remove' => $this->undoKokuaHelp($account->id, (string) ($operation['kokua_id'] ?? '')),
            default => false,
        };
    }

    private function undoPin(string $accountId, string $postId): bool
    {
        if ($postId === '') {
            return false;
        }
        $this->pinnedPosts->unpin($accountId, $postId);

        return true;
    }

    private function undoDraft(string $accountId, string $draftId): bool
    {
        if ($draftId === '') {
            return false;
        }
        $this->drafts->delete($draftId, $accountId);

        return true;
    }

    private function undoScheduled(string $authorId, string $scheduledId): bool
    {
        if ($scheduledId === '') {
            return false;
        }
        // The queued publish job resolves the row by id; with the row gone it
        // is a no-op, so deleting is sufficient compensation.
        $this->db->execute(
            'DELETE FROM ' . ScheduledPostSchema::TABLE . ' WHERE id = :id AND author_id = :author',
            ['id' => $scheduledId, 'author' => $authorId],
        );

        return true;
    }

    private function undoArchive(string $accountId, string $postId): bool
    {
        if ($postId === '') {
            return false;
        }
        $this->postService->unarchive($accountId, $postId);

        return true;
    }

    private function undoFollowRequest(string $accountId, string $actorId): bool
    {
        if ($actorId === '') {
            return false;
        }
        $this->db->execute(
            'DELETE FROM follow_request WHERE target_account_id = :target AND actor_id = :actor',
            ['target' => $accountId, 'actor' => $actorId],
        );

        return true;
    }

    private function undoList(string $accountId, string $listId): bool
    {
        if ($listId === '') {
            return false;
        }
        $this->accountLists->delete($accountId, $listId);

        return true;
    }

    private function undoCollection(string $accountId, string $collectionId): bool
    {
        if ($collectionId === '') {
            return false;
        }
        $this->collections->delete($collectionId, $accountId);

        return true;
    }

    private function undoStarterPack(string $accountId, string $packId): bool
    {
        if ($packId === '') {
            return false;
        }
        $this->starterPacks->delete($packId, $accountId);

        return true;
    }

    private function undoAnnouncement(string $announcementId): bool
    {
        if ($announcementId === '') {
            return false;
        }
        $this->announcements->delete($announcementId);

        return true;
    }

    private function undoKokua(string $accountId, string $kokuaId): bool
    {
        if ($kokuaId === '') {
            return false;
        }
        $this->kokua->delete($kokuaId, $accountId);

        return true;
    }

    private function undoKokuaHelp(string $accountId, string $kokuaId): bool
    {
        if ($kokuaId === '') {
            return false;
        }
        $this->db->execute(
            'DELETE FROM kokua_help WHERE kokua_id = :kokua AND account_id = :account',
            ['kokua' => $kokuaId, 'account' => $accountId],
        );

        return true;
    }
}
