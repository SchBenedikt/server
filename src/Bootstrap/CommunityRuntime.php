<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Server\Community\Announcements;
use AlohaSocial\Server\Community\Archives;
use AlohaSocial\Server\Community\Collections;
use AlohaSocial\Server\Community\Drafts;
use AlohaSocial\Server\Community\Exports;
use AlohaSocial\Server\Community\FeaturedTags;
use AlohaSocial\Server\Community\FollowRequests;
use AlohaSocial\Server\Community\ImportJobs;
use AlohaSocial\Server\Community\Imports;
use AlohaSocial\Server\Community\KokuaBoard;
use AlohaSocial\Server\Community\LiveUpdates;
use AlohaSocial\Server\Community\Memories;
use AlohaSocial\Server\Community\PinnedPosts;
use AlohaSocial\Server\Community\Preferences;
use AlohaSocial\Server\Community\StarterPacks;
use AlohaSocial\Server\Community\Stories;
use AlohaSocial\Server\Community\Trends;

/**
 * The community-features slice of the runtime assembly: announcements,
 * featured tags, trends, memories, stories, collections, starter packs,
 * drafts, archives, preferences, exports/imports, follow requests,
 * pinned posts, the Kokua board and the live-update cursor.
 *
 * Grouped out of the flat {@see Runtime} bag (same pattern as
 * {@see FederationRuntime} and {@see AccountsRuntime}) so consumers
 * depend on a typed community surface via `$runtime->community`.
 */
final readonly class CommunityRuntime
{
    public function __construct(
        public Announcements $announcements,
        public FeaturedTags $featuredTags,
        public Trends $trends,
        public Memories $memories,
        public Stories $stories,
        public Collections $collections,
        public StarterPacks $starterPacks,
        public Drafts $drafts,
        public Archives $archives,
        public Preferences $preferences,
        public Exports $exports,
        public Imports $imports,
        public ImportJobs $importJobs,
        public FollowRequests $followRequests,
        public PinnedPosts $pinnedPosts,
        public KokuaBoard $kokua,
        public LiveUpdates $liveUpdates,
    ) {
    }
}
