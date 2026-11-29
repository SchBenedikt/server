<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\PendingRemoteUpdateSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * Columns the vendored Core added to two existing tables.
 *
 * `social_following` gains the follow-delivery diagnostics columns
 * (`delivery_state`, `delivery_attempts`, `delivery_last_error`,
 * `delivery_updated_at`) via the schema's own idempotent upgrade. The
 * pending remote-update buffer gains `revision`, which lets a held remote
 * `Update` keep the typed revision it claims until its Create arrives; it
 * stays nullable so rows buffered before the column existed simply report
 * no claim. The step refreshes the schema fingerprint because the schema
 * statements changed.
 */
final class Version202611290006CoreSchemaColumns implements Migration
{
	public function version(): string
	{
		return '202611290006';
	}

	public function description(): string
	{
		return 'Add follow-delivery diagnostics and the pending-update revision column.';
	}

	public function up(Connection $connection): void
	{
		FollowingSchema::upgrade($connection);

		SchemaUpgrade::addColumnIfMissing(
			$connection,
			PendingRemoteUpdateSchema::TABLE,
			'revision',
			'TEXT NULL',
		);

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// Dropping the columns would lose delivery diagnostics and held
		// revision claims; keeping them is harmless because the core treats
		// NULL as "no data".
	}
}
