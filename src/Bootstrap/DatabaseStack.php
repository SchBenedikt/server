<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Bootstrap;

use AlohaSocial\Server\Db\InstrumentedConnection;
use AlohaSocial\Server\Support\Metrics;

final readonly class DatabaseStack
{
    public function __construct(
        public InstrumentedConnection $database,
        public Metrics $metrics,
    ) {
    }
}