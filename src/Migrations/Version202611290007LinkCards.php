<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\LinkCard\LinkCardSchema;
use AlohaSocial\Core\Platform\Db\Connection;

/** Link preview cards fetched for posts that contain URLs. */
final class Version202611290007LinkCards implements Migration
{
	public function version(): string
	{
		return '202611290007';
	}

	public function description(): string
	{
		return 'Create the link-preview card table.';
	}

	public function up(Connection $connection): void
	{
		LinkCardSchema::upgrade($connection);

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// Dropping the table would lose fetched previews; keeping it is
		// harmless because the core treats an absent row as "no card".
	}
}
