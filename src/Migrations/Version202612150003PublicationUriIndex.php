<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationSchema;
use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Adds the publication URI index the vendored core schema gained, so the
 * AT Protocol reconciler resolves replies/likes/reposts to local posts
 * with an indexed lookup instead of loading the publication table (the
 * previous 10,000-row map silently dropped older publications).
 */
final class Version202612150003PublicationUriIndex implements Migration
{
	public function version(): string
	{
		return '202612150003';
	}

	public function description(): string
	{
		return 'Index AT Protocol publication URIs for reconciler lookups.';
	}

	public function up(Connection $connection): void
	{
		AtprotoPublicationSchema::upgrade($connection);

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// The index is additive; keeping it on rollback loses nothing.
	}
}
