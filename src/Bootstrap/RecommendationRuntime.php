<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Server\Recommendation\ForYouAdapter;
use AlohaSocial\Server\Recommendation\RecommendationConsent;

/**
 * The recommendation slice of the runtime assembly: the core ranking
 * service, the host consent store, and the For You feed adapter that
 * binds them to the host's interest model.
 *
 * Grouped out of the flat {@see Runtime} bag (same pattern as
 * {@see FederationRuntime}, {@see AccountsRuntime},
 * {@see CommunityRuntime} and {@see MailRuntime}) so consumers depend
 * on a typed recommendation surface via `$runtime->recommendation`.
 */
final readonly class RecommendationRuntime
{
    public function __construct(
        public RecommendationService $service,
        public RecommendationConsent $consent,
        public ForYouAdapter $forYou,
    ) {
    }
}
