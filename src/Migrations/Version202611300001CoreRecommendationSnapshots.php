<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Shared snapshot cache for the core recommendation engine.
 *
 * Core's `RecommendationSnapshotCache` port is process-local by default,
 * which cannot carry a cursor across PHP-FPM requests. This table persists
 * the short-lived (300s) ranked snapshot so page two and later re-read the
 * same ranking. It is a cache, not authoritative data: rows are owner-scoped
 * and expire on their own.
 */
final class Version202611300001CoreRecommendationSnapshots implements Migration
{
    public function version(): string
    {
        return '202611300001';
    }

    public function description(): string
    {
        return 'Create the shared snapshot cache for core recommendations.';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE core_recommendation_snapshot ('
            . ' id VARCHAR(128) NOT NULL PRIMARY KEY,'
            . ' user_id VARCHAR(64) NOT NULL,'
            . ' payload TEXT NOT NULL,'
            . ' created_at VARCHAR(20) NOT NULL,'
            . ' expires_at VARCHAR(20) NOT NULL,'
            . ' algorithm_version VARCHAR(32) NOT NULL'
            . ')',
        );
        $connection->execute(
            'CREATE INDEX core_recommendation_snapshot_owner'
            . ' ON core_recommendation_snapshot (user_id, created_at)',
        );
        $connection->execute(
            'CREATE INDEX core_recommendation_snapshot_expiry'
            . ' ON core_recommendation_snapshot (expires_at)',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute('DROP TABLE IF EXISTS core_recommendation_snapshot');
    }
}
