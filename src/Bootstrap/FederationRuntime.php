<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Server\Community\FederatedTimeline;
use AlohaSocial\Server\Federation\Atproto\AtprotoBackoff;
use AlohaSocial\Server\Federation\Atproto\AtprotoReconciler;
use AlohaSocial\Server\Federation\Atproto\HandleVerifier;
use AlohaSocial\Server\Federation\AtprotoOAuthService;
use AlohaSocial\Server\Federation\BlueskyAccounts;
use AlohaSocial\Server\Federation\RemoteActorProfiles;
use AlohaSocial\Server\Federation\RemoteDirectory;
use AlohaSocial\Server\Federation\RemoteEngagement;
use AlohaSocial\Server\Federation\RemoteEngagementRefresher;
use AlohaSocial\Server\Federation\RemoteReactions;
use AlohaSocial\Server\Federation\RemoteReplies;
use AlohaSocial\Server\Interactions\AtprotoRemoteInteractions;
use AlohaSocial\Server\Setup\FederationPreflight;

/**
 * The federation-facing slice of the runtime assembly: remote directory
 * and engagement caches, remote reactions/replies, AT Protocol
 * accounts/OAuth/reconciliation and the optional native PDS.
 *
 * Grouped out of the flat {@see Runtime} bag so consumers depend on a
 * typed federation surface (`$runtime->federation`) instead of reaching
 * across the whole host wiring. Instances are constructed once in
 * {@see ApplicationFactory::boot()}.
 */
final readonly class FederationRuntime
{
    public function __construct(
        public RemoteDirectory $remoteDirectory,
        public RemotePostAccess $remotePostAccess,
        public RemoteEngagement $remoteEngagement,
        public RemoteEngagementRefresher $remoteEngagementRefresher,
        public RemoteReactions $remoteReactions,
        public RemoteReplies $remoteReplies,
        public RemoteActorProfiles $remoteActorProfiles,
        public FederatedTimeline $federatedTimeline,
        public BlueskyAccounts $blueskyAccounts,
        public FederationPreflight $preflight,
        public AtprotoOAuthService $atprotoOAuth,
        public ?NativePdsService $pds,
        public PdsRepository $pdsRepository,
        public ?AtprotoReconciler $atprotoReconciler = null,
        public ?AtprotoBackoff $atprotoBackoff = null,
        public ?AtprotoBackoff $atprotoReconcileBackoff = null,
        public ?AtprotoRemoteInteractions $atprotoRemoteInteractions = null,
        public ?HandleVerifier $atprotoHandleVerifier = null,
    ) {
    }
}
