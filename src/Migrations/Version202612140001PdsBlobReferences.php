<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Creates the native PDS blob-reference index tables the vendored core
 * gained for listMissingBlobs: `social_pds_blob_ref` (one row per
 * record-to-blob reference, maintained inside every commit) and
 * `social_pds_meta` (repository markers such as the index-ready flag).
 * Both arrive through the schema's own idempotent upgrade, so fresh
 * installs and upgrades converge; existing repositories backfill the
 * index lazily on first use. The fingerprint store at the end is what
 * lets the boot guard accept the new core definitions.
 */
final class Version202612140001PdsBlobReferences implements Migration
{
	public function version(): string
	{
		return '202612140001';
	}

	public function description(): string
	{
		return 'Create the native PDS blob-reference index and meta tables.';
	}

	public function up(Connection $connection): void
	{
		PdsSchema::upgrade($connection);

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// Dropping the index would lose nothing but lookup speed (it is
		// rebuilt lazily from records), but keeping the tables is
		// harmless and avoids a rescan surprise on re-upgrade.
	}
}
