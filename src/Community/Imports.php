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
use AlohaSocial\Core\Domain\Timeline\PdoFollowedHashtagRepository;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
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

use function array_key_exists;
use function array_fill_keys;
use function array_map;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function rawurlencode;
use function sprintf;
use function str_starts_with;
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
 * follower edges and follow requests). It deliberately does not cover the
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
    ];

    /**
     * Why a section cannot be applied verbatim on the target instance.
     *
     * @var array<string, string>
     */
    private const DEFERRED_REASONS = [
        'posts' => 'Post content needs the core archive/Move semantics, including media and revision history.',
        'lists' => 'Lists reference source-instance accounts and posts.',
        'collections' => 'Collections reference source-instance posts.',
        'starter_packs' => 'Packs reference source-instance accounts.',
        'recommendation_feedback' => 'Rows reference source-instance post ids and behavioral signals.',
        'recommendation_impressions' => 'Rows reference source-instance post ids and behavioral signals.',
        'kokua_posts' => 'Kokua entries need re-creation semantics on the target.',
        'kokua_responses' => 'Kokua entries need re-creation semantics on the target.',
        'announcements' => 'Announcements are authored content and need re-creation semantics.',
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
}
