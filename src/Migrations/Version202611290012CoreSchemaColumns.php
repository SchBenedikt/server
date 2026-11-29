<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Atproto\AtprotoInboundSchema;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Media\AttachmentSchema;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceSchema;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * Columns and indexes the vendored core added to existing tables.
 *
 * The core update extends the AT Protocol inbound store with retained
 * `labels_json`, the remote-post store with media URLs, reply policy,
 * hashtags, per-link alt text and quote/trend indexes plus the remote tag
 * table, the attachment store with processing state, caption keys and
 * remote-source validators, the post store with reply rules, grantees,
 * mention actor ids and the normalized link index, feed preferences with
 * thread sort and reply mode, and the job queue with retry audit columns.
 * Every step goes through the schema's own idempotent upgrade or the
 * catalogue helpers, so a fresh install and an upgrade converge.
 */
final class Version202611290012CoreSchemaColumns implements Migration
{
	public function version(): string
	{
		return '202611290012';
	}

	public function description(): string
	{
		return 'Add the core columns, indexes and link/tag tables from the schema bump.';
	}

	public function up(Connection $connection): void
	{
		AtprotoInboundSchema::upgrade($connection);

		SchemaUpgrade::addColumnIfMissing(
			$connection,
			RemotePostSchema::TABLE,
			'media_urls',
			'TEXT NULL',
		);
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			RemotePostSchema::TABLE,
			'reply_policy',
			'TEXT NULL',
		);
		RemotePostSchema::upgradeAttachmentAltText($connection);
		RemotePostSchema::upgradeQuoteIndex($connection);
		RemotePostSchema::upgradeTrendIndex($connection);
		RemotePostSchema::upgradeHashtags($connection);

		foreach ([
			'processing_state' => "VARCHAR(16) NOT NULL DEFAULT 'ready'",
			'processing_error' => 'VARCHAR(255) NULL',
			'processing_attempts' => 'INTEGER NOT NULL DEFAULT 0',
			'captions_key' => 'VARCHAR(512) NULL',
			'caption_language' => 'VARCHAR(35) NULL',
		] as $column => $definition) {
			SchemaUpgrade::addColumnIfMissing($connection, AttachmentSchema::TABLE, $column, $definition);
		}
		AttachmentSchema::upgradeRemoteSourceValidators($connection);

		SchemaUpgrade::addColumnIfMissing(
			$connection,
			PostSchema::TABLE,
			'reply_rule',
			"VARCHAR(64) NOT NULL DEFAULT 'everyone'",
		);
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			PostSchema::TABLE,
			'reply_grantees',
			'TEXT NULL',
		);
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			PostSchema::TABLE,
			'mention_actor_ids',
			'TEXT NULL',
		);
		PostSchema::upgradeLinks($connection);

		FeedPreferenceSchema::upgrade($connection);
		JobSchema::upgrade($connection);

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// Dropping the columns would lose reply rules, delivery diagnostics and
		// processing state; keeping them is harmless because the core treats
		// NULL/default as "no data".
	}
}
