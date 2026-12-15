<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Cutover;

use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Collection\PdoMediaCollectionRepository;
use AlohaSocial\Core\Domain\Federation\PdoActivityLog;
use AlohaSocial\Core\Domain\Federation\PdoRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\PdoAccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\PdoBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Filter\PdoFilterRuleRepository;
use AlohaSocial\Core\Domain\Interaction\PdoReactionRepository;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Moderation\PdoHeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\PdoModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\PdoReportRepository;
use AlohaSocial\Core\Domain\Notification\PdoNotificationRepository;
use AlohaSocial\Core\Domain\Post\PdoBookmarkRepository;
use AlohaSocial\Core\Domain\Post\PdoBoostRepository;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostPinRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRevisionRepository;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationRepository;
use AlohaSocial\Core\Domain\Scheduling\PdoScheduledPostRepository;
use AlohaSocial\Core\Domain\Story\PdoStoryRepository;
use AlohaSocial\Core\Domain\Timeline\PdoAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\PdoFollowedHashtagRepository;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Migration\CutoverRunner;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Server\Accounts\AccountProfileProvider;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Community\Preferences;
use AlohaSocial\Server\Config\HostConfig;

/**
 * Wires the core {@see CutoverRunner} over this host's PDO stores.
 *
 * The repositories are stateless wrappers around the runtime
 * connection, so the CLI can rebuild the same port set the
 * application stacks use without booting HTTP services. Accounts
 * stay host-owned: the export rows derive from the account table
 * (enabled accounts only, matching the directory semantics), with
 * the actor URL and signing key id following the instance's
 * /@handle convention. The delivery queue is the job table the
 * worker drains; importing into it is the importable-queue
 * capability, exporting does not enumerate it.
 */
final class CutoverRunnerFactory
{
    public static function create(
        Connection $database,
        HostConfig $config,
        AccountRepository $accounts,
        Clock $clock,
    ): CutoverRunner {
        $profileProvider = new AccountProfileProvider($accounts, new Preferences($database, $clock));

        return new CutoverRunner(
            instanceUrl: $config->instanceUrl,
            accounts: new ServerAccountSource($accounts, $config->instanceUrl),
            pds: new PdoPdsRepository($database),
            atprotoSources: ['jetstream', 'relay'],
            transactions: $database instanceof TransactionRunner ? $database : null,
            posts: new PdoPostRepository($database),
            followers: new PdoFollowerRepository($database),
            following: new PdoFollowingRepository($database),
            activityLog: new PdoActivityLog($database),
            queue: new PdoJobQueue($database, $clock, new RandomIdGenerator()),
            revisions: new PdoPostRevisionRepository($database),
            media: new PdoAttachmentRepository($database),
            reactions: new PdoReactionRepository($database),
            favourites: new PdoFavouriteRepository($database),
            boosts: new PdoBoostRepository($database),
            bookmarks: new PdoBookmarkRepository($database),
            postPins: new PdoPostPinRepository($database),
            blocks: new PdoBlockRepository($database),
            mutes: new PdoMuteRepository($database),
            accountLists: new PdoAccountListRepository($database),
            followedHashtags: new PdoFollowedHashtagRepository($database),
            notifications: new PdoNotificationRepository($database),
            scheduledPosts: new PdoScheduledPostRepository($database),
            stories: new PdoStoryRepository($database),
            mediaCollections: new PdoMediaCollectionRepository($database),
            filterRules: new PdoFilterRuleRepository($database),
            reports: new PdoReportRepository($database),
            moderationActions: new PdoModerationActionRepository($database),
            heldPosts: new PdoHeldPostRepository($database),
            profileProvider: $profileProvider,
            profileWriter: $profileProvider,
            recommendations: new PdoRecommendationRepository($database),
            atprotoPublications: new PdoAtprotoPublicationRepository($database),
            atprotoInbound: new PdoAtprotoInboundRepository($database),
            accountMoves: new PdoAccountMoveRepository($database),
            remotePosts: new PdoRemotePostRepository($database),
            remotePolls: new PdoRemotePollRepository($database),
            remotePollVotes: new PdoRemotePollVoteRepository($database),
        );
    }

}
