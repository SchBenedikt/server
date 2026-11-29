<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Timeline\FeedMarkerSchema;
use AlohaSocial\Core\Platform\Db\Connection;

/** Persist per-account read anchors for named feeds. */
final class Version202611290001FeedMarkers implements Migration
{
	public function version(): string
	{
		return '202611290001';
	}

	public function description(): string
	{
		return 'Add per-account feed read markers.';
	}

	public function up(Connection $connection): void
	{
		FeedMarkerSchema::create($connection);
		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		$connection->execute('DROP TABLE ' . FeedMarkerSchema::TABLE);
		CoreSchemaFingerprint::store($connection);
	}
}
