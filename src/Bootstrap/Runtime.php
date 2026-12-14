<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Http\Router;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Server\Admin\AdminService;
use AlohaSocial\Server\Community\InstancePages;
use AlohaSocial\Server\Push\PushSender;
use AlohaSocial\Server\Push\PushService;
use AlohaSocial\Server\Recommendation\ForYouAdapter;
use AlohaSocial\Server\Recommendation\RecommendationConsent;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Federation\RemoteEngagement;
use AlohaSocial\Server\Http\RateLimiter;
use AlohaSocial\Server\Http\View;
use AlohaSocial\Server\Interactions\PostInteractions;
use AlohaSocial\Server\Mail\Mailer;
use AlohaSocial\Server\Mail\MailOutbox;
use AlohaSocial\Server\Setup\SetupService;
use AlohaSocial\Server\Support\Metrics;

/**
 * Everything one request or worker tick needs, already wired.
 *
 * The core assembly is `Application::forHost()`; the rest is host state
 * (accounts, sessions, rate limits, view). Federation-facing services are
 * grouped in the typed {@see FederationRuntime} holder (`$federation`)
 * rather than spread across this bag. No global state.
 */
final readonly class Runtime
{
    public function __construct(
        public HostConfig $config,
        public Connection $database,
        public Application $app,
        public Router $router,
        public RateLimiter $rateLimiter,
        public AccountsRuntime $accountsAuth,
        public Mailer $mailer,
        public MailOutbox $mailOutbox,
        public View $view,
        public Clock $clock,
        public PostInteractions $interactions,
        public FederationRuntime $federation,
        public CommunityRuntime $community,
        public AdminService $admin,
        public InstancePages $instancePages,
        public PushService $pushSubscriptions,
        public PushSender $pushSender,
        public ForYouAdapter $forYou,
        public SetupService $setup,
        public PostRevisionRepository $postRevisions,
        public Metrics $metrics,
        public RecommendationService $recommendations,
        public RecommendationConsent $recommendationConsent,
    ) {
    }
}
