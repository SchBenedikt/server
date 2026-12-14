<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Community;

use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Filter\PdoFilterRuleRepository;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Post\PdoBookmarkRepository;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostPinRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Scheduling\PdoScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostSchema;
use AlohaSocial\Core\Domain\Timeline\PdoAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\PdoFollowedHashtagRepository;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\FollowedHashtagService;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Service\PinService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ScheduledPostService;
use AlohaSocial\Core\Support\RandomIdGenerator;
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

    private readonly ImportPostReferences $references;

    private readonly ImportGraphSections $graphSections;

    private readonly ImportPostSections $postSections;

    private readonly ImportCommunitySections $communitySections;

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
        // Section appliers extracted into collaborators (Imports was 2588
        // lines); they share the service instances built above so undo
        // below reverses exactly what apply created. This class keeps
        // document analysis, section dispatch and undo orchestration.
        $this->references = new ImportPostReferences($this->db, $this->config, $this->accounts, $this->clock);
        $this->graphSections = new ImportGraphSections(
            $this->preferences,
            $this->featuredTags,
            $this->hashtags,
            $this->filters,
            $this->mutes,
            $this->blockService,
            $this->followingService,
            $this->followerService,
            $this->followRequests,
            $this->clock,
            $this->config,
            $this->references,
        );
        $this->postSections = new ImportPostSections(
            $this->db,
            $this->favourites,
            $this->bookmarks,
            $this->pinnedPosts,
            $this->postReads,
            $this->postService,
            $this->drafts,
            $this->scheduledPosts,
            $this->accounts,
            $this->references,
        );
        $this->communitySections = new ImportCommunitySections(
            $this->db,
            $this->clock,
            $this->config,
            $this->accountLists,
            $this->collections,
            $this->starterPacks,
            $this->announcements,
            $this->kokua,
            $this->accounts,
            $this->references,
        );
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
            'actor_id' => $this->references->actorId($account->id),
            'instance_url' => $this->config->instanceUrl,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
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
            if (in_array($name, self::META_KEYS, true) || isset(self::NOT_TRANSFERRED[$name])) {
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
            'preferences' => $this->graphSections->applyPreferences($account->id, is_array($value) ? $value : []),
            'followed_hashtags' => $this->graphSections->applyHashtags($account->id, $rows),
            'filters' => $this->graphSections->applyFilters($account->id, $rows),
            'featured_tags' => $this->graphSections->applyFeaturedTags($account->id, $rows),
            'mutes' => $this->graphSections->applyMutes($account->id, $rows),
            'blocks' => $this->graphSections->applyBlocks($account->id, $rows),
            'following' => $this->graphSections->applyFollows($account->id, $rows),
            'favourites' => $this->postSections->applyFavourites($account, $rows, $sourceInstance),
            'bookmarks' => $this->postSections->applyBookmarks($account, $rows, $sourceInstance),
            'pinned_posts' => $this->postSections->applyPinnedPosts($account, $rows, $sourceInstance),
            'archived_posts' => $this->postSections->applyArchivedPosts($account, $rows, $sourceInstance),
            'drafts' => $this->postSections->applyDrafts($account, $rows, $sourceInstance),
            'scheduled_posts' => $this->postSections->applyScheduledPosts($account, $rows, $sourceInstance),
            'followers' => $this->graphSections->applyFollowers($account, $rows),
            'follow_requests' => $this->graphSections->applyFollowRequests($account, $rows),
            'lists' => $this->communitySections->applyLists($account, $rows, $sourceInstance),
            'collections' => $this->communitySections->applyCollections($account, $rows, $sourceInstance),
            'starter_packs' => $this->communitySections->applyStarterPacks($account, $rows, $sourceInstance),
            'announcements' => $this->communitySections->applyAnnouncements($account, $rows),
            'kokua_posts' => $this->communitySections->applyKokuaPosts($account, $rows),
            'kokua_responses' => $this->communitySections->applyKokuaResponses($account, $rows),
            default => throw CommunityException::invalid('This section cannot be imported.', [
                'section' => 'Only local and mapped sections are applicable.',
            ]),
        };
    }

    /**
     * @param array<mixed> $operations stored rows; malformed entries count as failed undos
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
