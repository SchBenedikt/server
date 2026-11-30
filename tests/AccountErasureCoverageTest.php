<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Account\PdoAccountDataRepository;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * Every table in the schema must be classified for account erasure: either
 * the core account-data repository deletes its rows, the host cleanup does,
 * or the table is retained on purpose. A new table without a classification
 * fails here instead of silently leaking or being dropped.
 */
final class AccountErasureCoverageTest extends TestCase
{
    /**
     * Host-owned tables deleted by AccountErasureCleanup that the core
     * repository does not already cover. Tables both layers touch
     * (social_story_*, social_media_collection_*, social_post_pin) are
     * listed once under the core registry.
     */
    private const HOST_ERASED = [
        'account_import_job',
        'account_preference',
        'announcement',
        'atproto_account',
        'atproto_oauth_account',
        'atproto_oauth_flow',
        'atproto_session',
        'core_recommendation_snapshot',
        'draft',
        'email_change',
        'email_verification',
        'featured_tag',
        'follow_request',
        'kokua',
        'kokua_help',
        'mail_outbox',
        'mastodon_oauth_code',
        'mastodon_oauth_token',
        'mastodon_stream_event',
        // Recipient rows cascade when the cleanup deletes the events the
        // account received.
        'mastodon_stream_event_recipient',
        'mfa_pending',
        'mfa_recovery_code',
        'password_reset',
        'push_delivery',
        'push_subscription',
        'recommendation_feedback',
        'recommendation_impression',
        'recommendation_snapshot',
        'session',
        'social_post_delegation',
        'social_starter_pack',
        'social_starter_pack_member',
        'social_atproto_labeler_subscription',
        'social_atproto_label_preference',
        'social_photo_tag',
        'social_team_audit',
        'social_team_membership',
    ];

    /** Tables kept after erasure, with the reason they hold no erasable account data. */
    private const RETAINED = [
        'account' => 'tombstoned in place: handle and email rewritten, credentials destroyed',
        'account_invitation' => 'instance-issued registration records; created_by is an audit reference',
        'admin_audit' => 'operator audit trail',
        'installation_identity' => 'instance origin binding, not account data',
        'instance_key' => 'instance signing key',
        'instance_page' => 'instance-owned public pages, not account data',
        'login_attempt' => 'bucketed throttle counters without an account reference',
        'mastodon_oauth_app' => 'registered OAuth clients are instance configuration',
        'moderation_domain_allow' => 'instance federation policy; created_by is an audit reference',
        'moderation_media_block' => 'instance media fetch policy; created_by is an audit reference',
        'moderation_report' => 'moderation accountability record',
        'push_vapid' => 'instance push identity key, not account data',
        'rate_limit' => 'ephemeral per-bucket counters',
        'remote_engagement_request' => 'transient refresh hints keyed by remote object id',
        'runtime_error' => 'operations log',
        'runtime_state' => 'instance runtime state',
        'schema_migration' => 'migration bookkeeping',
        'social_account_deletion' => 'deletion state record that drives finalization',
        'social_activity_log' => 'audit trail',
        'social_atproto_remote_account' => 'cached remote actors are peer data',
        'social_atproto_remote_record' => 'cached remote repository records are peer data',
        'social_atproto_sync_checkpoint' => 'AT Protocol sync position',
        'social_job' => 'transient queue rows keyed by job subject',
        'social_moderation_action' => 'moderation audit trail',
        'social_pds_sequence' => 'global firehose sequence counter',
        'social_remote_actor_profile' => 'cached remote actor profiles are peer data',
        'social_remote_engagement' => 'cached remote engagement is peer data',
        'social_remote_pending_update' => 'pending remote object refreshes are peer data',
        'social_remote_poll' => 'cached remote polls are peer data',
        'social_remote_post' => 'cached remote posts are peer data',
        'social_remote_post_attachment' => 'cached remote attachments are peer data',
        'social_remote_object_tombstone' => 'deletion markers for remote objects are peer data',
        'social_remote_reply' => 'cached remote replies are peer data',
        'social_remote_thread_post' => 'cached remote thread posts are peer data',
        'social_search_trend' => 'aggregate trend counters',
        'social_emoji' => 'instance emoji catalog rows carry no account reference',
        'social_gif' => 'instance GIF catalog rows carry no account reference',
        'social_team_account' => 'team profile rows carry no account reference; membership, audit and delegation rows are erased',
        'social_atproto_pending_event' => 'buffered inbound AT Protocol events are peer data',
        'social_interaction_delivery' => 'outbound interaction delivery ledger keyed by job id',
        'social_peer_capability' => 'cached remote host capabilities are peer data',
        'social_remote_backfill_checkpoint' => 'remote backfill sync checkpoints are peer data',
        'social_remote_emoji' => 'cached remote emoji are peer data',
        'social_remote_engagement_totals' => 'cached remote engagement totals are peer data',
        'social_remote_post_tag' => 'cached remote post tags are peer data',
    ];

    public function testEveryTableIsClassifiedForAccountErasure(): void
    {
        $server = new TestServer();
        $actual = array_column(
            $server->runtime->database->fetchAll(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
            ),
            'name',
        );

        $classified = array_merge(
            PdoAccountDataRepository::erasedTables(),
            self::HOST_ERASED,
            array_keys(self::RETAINED),
        );
        sort($classified);

        self::assertSame($actual, $classified, 'Unclassified tables: ' . implode(', ', array_diff($actual, $classified)));
        self::assertSame($classified, array_values(array_unique($classified)), 'A table is classified twice.');
    }

    public function testEveryHostErasedTableIsDeletedByTheCleanup(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__) . '/src/Accounts/AccountErasureCleanup.php',
        );

        foreach (self::HOST_ERASED as $table) {
            self::assertStringContainsString(
                $table,
                $source,
                $table . ' is classified as host-erased but never appears in AccountErasureCleanup.',
            );
        }
    }
}
