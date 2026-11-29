<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Federation\HiddenDomainSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/** Private per-user domain hides from the Core social-domain-hide feature. */
final class Version202611290004HiddenDomainHides implements Migration
{
	public function version(): string
	{
		return '202611290004';
	}

	public function description(): string
	{
		return 'Create the per-user hidden-domain table.';
	}

	public function up(Connection $connection): void
	{
		if (!SchemaUpgrade::tableExists($connection, HiddenDomainSchema::TABLE)) {
			HiddenDomainSchema::create($connection);
		}

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// Dropping the table would lose the readers' hide lists; keeping it is
		// harmless because the core treats an absent row as "not hidden".
	}
}
