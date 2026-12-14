<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;

final readonly class CoreStack
{
    public function __construct(
        public Application $app,
        public RecommendationService $recommendationService,
        public Config $coreConfig,
    ) {
    }
}