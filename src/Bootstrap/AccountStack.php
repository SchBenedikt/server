<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Protocol\Atproto\PlcDirectoryClient;
use AlohaSocial\Core\Domain\Federation\PdoActivityLog;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Server\Federation\Atproto\AtprotoBackoff;
use AlohaSocial\Server\Federation\Atproto\JetstreamEventSource;
use AlohaSocial\Server\Federation\Atproto\RemoteInteractionTargetPolicy;
use AlohaSocial\Server\Federation\BlueskyAccounts;
use AlohaSocial\Server\Federation\RemoteActorProfiles;
use AlohaSocial\Server\Federation\RemotePostImporter;
use AlohaSocial\Server\Federation\Mastodon\PdoEventBroker;
use AlohaSocial\Server\Accounts\AccountDirectory;
use AlohaSocial\Server\Accounts\AccountRepository;
use AlohaSocial\Server\Community\FeaturedTags;
use AlohaSocial\Server\Community\Preferences;
use AlohaSocial\Server\Community\SocialGraph;
use AlohaSocial\Server\Push\PushService;
use AlohaSocial\Server\Recommendation\RecommendationConsent;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccountCollectionResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublisher;
use AlohaSocial\Core\Platform\Storage\BlobStore;
use AlohaSocial\Server\Storage\HostStorage;
final readonly class AccountStack
{
    public function __construct(
        public AccountRepository $accounts,
        public AccountDirectory $directory,
        public PdoJobQueue $queue,
        public PdoActivityLog $activityLog,
        public HostStorage $storage,
        public BlobStore $blobStore,
        public BlueskyAccounts $blueskyAccounts,
        public PdoPdsRepository $pdsRepository,
        public ?PlcDirectoryClient $pdsDirectory,
        public ?NativePdsService $nativePds,
        public AtprotoAccountCollectionResolver $atprotoAccounts,
        public AtprotoPublisher $atprotoPublisher,
        public RecommendationConsent $recommendationConsent,
        public Preferences $preferences,
        public FeaturedTags $featuredTags,
        public SocialGraph $socialGraph,
        public RemoteActorProfiles $remoteActorProfiles,
        public ?JetstreamEventSource $atprotoJetstream,
        public ?AtprotoBackoff $atprotoBackoff,
        public ?AtprotoBackoff $atprotoReconcileBackoff,
        public PdoAtprotoFollowRepository $atprotoFollowRepository,
        public PdoAtprotoInboundRepository $atprotoInboundRepository,
        public RemoteInteractionTargetPolicy $atprotoTargetPolicy,
        public PdoEventBroker $mastodonEventBroker,
        public RemotePostImporter $remotePostImporter,
        public PushService $pushSubscriptions,
    ) {
    }
}