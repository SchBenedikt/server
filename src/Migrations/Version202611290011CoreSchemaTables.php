<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Domain\Account\AccountEndorsementSchema;
use AlohaSocial\Core\Domain\Account\AccountNoteSchema;
use AlohaSocial\Core\Domain\Account\FeaturedTagSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventSchema;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationSchema;
use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionSchema;
use AlohaSocial\Core\Domain\Emoji\EmojiSchema;
use AlohaSocial\Core\Domain\Federation\InteractionDeliverySchema;
use AlohaSocial\Core\Domain\Federation\PeerCapabilitySchema;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCheckpointSchema;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiSchema;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsSchema;
use AlohaSocial\Core\Domain\Gif\GifSchema;
use AlohaSocial\Core\Domain\Media\MediaRenditionSchema;
use AlohaSocial\Core\Domain\Post\ReplyGrantSchema;
use AlohaSocial\Core\Domain\Preference\UserPreferenceSchema;
use AlohaSocial\Core\Domain\Tagging\PhotoTagSchema;
use AlohaSocial\Core\Domain\Team\TeamSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * Creates the core tables the preferences/moderation/AT Protocol update added.
 *
 * The vendored core gained storage for reader preferences
 * (`social_user_preference`), reply grants, account notes/endorsements and
 * featured tags, emoji/GIF/photo-tag/team/media-rendition records, remote
 * emoji and engagement totals, interaction deliveries, peer capabilities,
 * backfill checkpoints, PDS migrations, AT Protocol feed subscriptions,
 * labelers, pending events and dismissed suggestions. Every class is
 * idempotent — either through its own `upgrade()` or through the
 * table-exists guard around `create()` — so a fresh install and an upgrade
 * converge on the same schema.
 *
 * The schema fingerprint is stored by the follow-up column migration once
 * every statement the new core definitions describe has been applied.
 */
final class Version202611290011CoreSchemaTables implements Migration
{
	public function version(): string
	{
		return '202611290011';
	}

	public function description(): string
	{
		return 'Create the core tables added for preferences, moderation, AT Protocol and federation.';
	}

	public function up(Connection $connection): void
	{
		UserPreferenceSchema::upgrade($connection);
		PdsMigrationSchema::upgrade($connection);
		EmojiSchema::upgrade($connection);
		GifSchema::upgrade($connection);
		MediaRenditionSchema::upgrade($connection);
		PhotoTagSchema::upgrade($connection);
		TeamSchema::upgrade($connection);
		RemoteBackfillCheckpointSchema::upgrade($connection);

		if (!SchemaUpgrade::tableExists($connection, AccountEndorsementSchema::TABLE)) {
			AccountEndorsementSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, AccountNoteSchema::TABLE)) {
			AccountNoteSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, FeaturedTagSchema::TABLE)) {
			FeaturedTagSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, AtprotoFeedSubscriptionSchema::TABLE)) {
			AtprotoFeedSubscriptionSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, AtprotoLabelerSchema::SUBSCRIPTION_TABLE)) {
			AtprotoLabelerSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, AtprotoPendingEventSchema::TABLE)) {
			AtprotoPendingEventSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, DismissedSuggestionSchema::TABLE)) {
			DismissedSuggestionSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, InteractionDeliverySchema::TABLE)) {
			InteractionDeliverySchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, PeerCapabilitySchema::TABLE)) {
			PeerCapabilitySchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, RemoteEmojiSchema::TABLE)) {
			RemoteEmojiSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, RemoteEngagementTotalsSchema::TABLE)) {
			RemoteEngagementTotalsSchema::create($connection);
		}
		if (!SchemaUpgrade::tableExists($connection, ReplyGrantSchema::TABLE)) {
			ReplyGrantSchema::create($connection);
		}
	}

	public function down(Connection $connection): void
	{
		// Dropping these tables would lose reader preferences, reply grants,
		// label state and delivery ledgers; keeping them is harmless because
		// unused core storage costs nothing.
	}
}
