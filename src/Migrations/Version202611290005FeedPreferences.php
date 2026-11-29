<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Timeline\FeedPreferenceSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/** Per-reader persisted feed preferences (hide replies / hide boosts). */
final class Version202611290005FeedPreferences implements Migration
{
	public function version(): string
	{
		return '202611290005';
	}

	public function description(): string
	{
		return 'Create the per-user feed-preference table.';
	}

	public function up(Connection $connection): void
	{
		if (!SchemaUpgrade::tableExists($connection, FeedPreferenceSchema::TABLE)) {
			FeedPreferenceSchema::create($connection);
		}

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// Dropping the table would lose readers' feed preferences; keeping it is
		// harmless because defaults reproduce the historical behaviour.
	}
}
