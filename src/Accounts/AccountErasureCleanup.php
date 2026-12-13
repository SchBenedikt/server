<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Accounts;

use AlohaSocial\Core\Domain\Account\AccountDeletionSchema;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Community\Collections;

/**
 * Removes host-owned private account data after Core has frozen the account.
 * The disabled account row remains as an irreversible tombstone; audit and
 * moderation records remain for accountability and point to that tombstone.
 */
final readonly class AccountErasureCleanup
{
    /**
     * Data categories that intentionally survive erasure, surfaced to the
     * account owner so the report states what remains rather than implying a
     * total wipe. Remote copies are listed for completeness; independent
     * peers are outside this instance's control.
     *
     * @var list<string>
     */
    public const RETAINED_CATEGORIES = [
        'account_tombstone',
        'deletion_record',
        'audit_and_moderation_records',
        'remote_copies',
    ];

    public function __construct(
        private Connection $db,
        private ActivityFactory $activities,
        private Clock $clock,
    ) {
    }

    /**
     * @return array<string, int> Deleted row counts by data group.
     */
    public function erase(string $accountId): array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            throw new \InvalidArgumentException('Account erasure cleanup needs an account id.');
        }

        $actorId = $this->activities->actorId($accountId);

        $now = Time::format($this->clock->now());

        return $this->db->transaction(function (Connection $db) use ($accountId, $actorId, $now): array {
            $account = $db->fetchOne(
                'SELECT handle, email FROM account WHERE id = :account_id',
                ['account_id' => $accountId],
            );
            if ($account === null) {
                throw new \InvalidArgumentException('Account erasure cleanup cannot find the host account.');
            }
            $token = bin2hex(random_bytes(32));
            $handle = (string) ($account['handle'] ?? '');
            $email = (string) ($account['email'] ?? '');
            if (preg_match('/^deleted-([a-f0-9]{64})$/', $handle, $match) === 1
                && $email === 'deleted+' . $match[1] . '@example.invalid'
            ) {
                $token = $match[1];
            }
            $deletedHandle = 'deleted-' . $token;
            $deletedEmail = 'deleted+' . $token . '@example.invalid';

            $deleted = [];
            $delete = static function (string $name, string $sql, array $parameters) use ($db, &$deleted): void {
                $deleted[$name] = $db->execute($sql, $parameters);
            };
            $user = ['account_id' => $accountId];

            $delete('sessions', 'DELETE FROM session WHERE account_id = :account_id', $user);
            $delete(
                'queued_mail',
                'DELETE FROM mail_outbox WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'email_verifications',
                'DELETE FROM email_verification WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'email_changes',
                'DELETE FROM email_change WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'mfa_recovery_codes',
                'DELETE FROM mfa_recovery_code WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'mfa_pending_logins',
                'DELETE FROM mfa_pending WHERE account_id = :account_id',
                $user,
            );
            $delete('atproto_sessions', 'DELETE FROM atproto_session WHERE account_id = :account_id', $user);
            $delete('push_subscriptions', 'DELETE FROM push_subscription WHERE account_id = :account_id', $user);
            $delete('push_deliveries', 'DELETE FROM push_delivery WHERE account_id = :account_id', $user);
            $delete(
                'import_jobs',
                'DELETE FROM account_import_job WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'linked_bluesky_credentials',
                'DELETE FROM atproto_account WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'linked_atproto_oauth_account',
                'DELETE FROM atproto_oauth_account WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'follow_requests',
                'DELETE FROM follow_request WHERE target_account_id = :account_id OR actor_id = :actor_id',
                ['account_id' => $accountId, 'actor_id' => $actorId],
            );
            $delete('announcements', 'DELETE FROM announcement WHERE author_id = :account_id', $user);
            $delete(
                'story_views',
                'DELETE FROM social_story_view WHERE viewer_id = :viewer_id OR story_id IN'
                    . ' (SELECT id FROM social_story WHERE owner_id = :owner_id)',
                ['viewer_id' => $accountId, 'owner_id' => $accountId],
            );
            $delete(
                'story_reactions',
                'DELETE FROM social_story_reaction WHERE user_id = :viewer_id OR story_id IN'
                    . ' (SELECT id FROM social_story WHERE owner_id = :owner_id)',
                ['viewer_id' => $accountId, 'owner_id' => $accountId],
            );
            $delete(
                'story_replies',
                'DELETE FROM social_story_reply WHERE author_id = :viewer_id OR story_id IN'
                    . ' (SELECT id FROM social_story WHERE owner_id = :owner_id)',
                ['viewer_id' => $accountId, 'owner_id' => $accountId],
            );
            $delete('stories', 'DELETE FROM social_story WHERE owner_id = :account_id', $user);
            $delete(
                'story_tombstones',
                'DELETE FROM social_story_tombstone WHERE owner_id = :account_id',
                $user,
            );
            $delete(
                'collection_items',
                'DELETE FROM social_media_collection_item WHERE collection_id IN'
                    . ' (SELECT id FROM social_media_collection'
                    . ' WHERE owner_id = :account_id OR owner_id = :private_owner)',
                ['account_id' => $accountId, 'private_owner' => Collections::PRIVATE_OWNER_PREFIX . $accountId],
            );
            $delete(
                'collections',
                'DELETE FROM social_media_collection'
                    . ' WHERE owner_id = :account_id OR owner_id = :private_owner',
                ['account_id' => $accountId, 'private_owner' => Collections::PRIVATE_OWNER_PREFIX . $accountId],
            );
            $delete(
                'starter_pack_members',
                'DELETE FROM social_starter_pack_member WHERE pack_id IN'
                    . ' (SELECT id FROM social_starter_pack WHERE owner_id = :account_id)'
                    . " OR (network = 'local' AND member_id = :member_id)",
                ['account_id' => $accountId, 'member_id' => $accountId],
            );
            $delete('starter_packs', 'DELETE FROM social_starter_pack WHERE owner_id = :account_id', $user);
            $delete(
                'kokua_replies',
                'DELETE FROM kokua_help WHERE account_id = :helper_id OR kokua_id IN'
                    . ' (SELECT id FROM kokua WHERE account_id = :owner_id)',
                ['helper_id' => $accountId, 'owner_id' => $accountId],
            );
            $delete('kokua_posts', 'DELETE FROM kokua WHERE account_id = :account_id', $user);
            $delete('drafts', 'DELETE FROM draft WHERE account_id = :account_id', $user);
            $delete('pinned_posts', 'DELETE FROM social_post_pin WHERE owner_id = :account_id', $user);
            $delete(
                'archived_posts',
                'UPDATE social_post SET archived_at = NULL WHERE author_id = :account_id',
                $user,
            );
            $delete(
                'recommendation_feedback',
                'DELETE FROM recommendation_feedback WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'recommendation_snapshots',
                'DELETE FROM recommendation_snapshot WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'recommendation_impressions',
                'DELETE FROM recommendation_impression WHERE account_id = :account_id',
                $user,
            );
            // Core recommendation state is keyed by user_id, which is the
            // same local account id.
            $delete(
                'core_recommendation_preference',
                'DELETE FROM social_recommendation_preference WHERE user_id = :account_id',
                $user,
            );
            $delete(
                'core_recommendation_feedback',
                'DELETE FROM social_recommendation_feedback WHERE user_id = :account_id',
                $user,
            );
            $delete(
                'core_recommendation_signals',
                'DELETE FROM social_recommendation_signal WHERE user_id = :account_id',
                $user,
            );
            $delete(
                'core_recommendation_snapshots',
                'DELETE FROM core_recommendation_snapshot WHERE user_id = :account_id',
                $user,
            );
            $delete('featured_tags', 'DELETE FROM featured_tag WHERE account_id = :account_id', $user);
            $delete('account_preferences', 'DELETE FROM account_preference WHERE account_id = :account_id', $user);
            $delete(
                'atproto_labeler_subscriptions',
                'DELETE FROM social_atproto_labeler_subscription WHERE user_id = :account_id',
                $user,
            );
            $delete(
                'atproto_label_preferences',
                'DELETE FROM social_atproto_label_preference WHERE user_id = :account_id',
                $user,
            );
            $delete(
                'photo_tags',
                'DELETE FROM social_photo_tag WHERE subject = :account_id OR tagged_by = :account_id',
                $user,
            );
            $delete(
                'team_memberships',
                'DELETE FROM social_team_membership WHERE user_id = :account_id',
                $user,
            );
            $delete(
                'team_audit_events',
                'DELETE FROM social_team_audit WHERE subject_user_id = :account_id OR actor_user_id = :account_id',
                $user,
            );
            $delete(
                'post_delegations',
                'DELETE FROM social_post_delegation WHERE user_id = :account_id',
                $user,
            );
            $delete('password_resets', 'DELETE FROM password_reset WHERE account_id = :account_id', $user);
            $delete(
                'atproto_oauth_flows',
                'DELETE FROM atproto_oauth_flow WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'mastodon_oauth_codes',
                'DELETE FROM mastodon_oauth_code WHERE account_id = :account_id',
                $user,
            );
            $delete(
                'mastodon_oauth_tokens',
                'DELETE FROM mastodon_oauth_token WHERE account_id = :account_id',
                $user,
            );
            // Stream copies of notifications that mention the account live in
            // other users' replay logs; the indexed notification_id column
            // finds them without decoding every stored payload.
            $delete(
                'notification_stream_events',
                "DELETE FROM mastodon_stream_event WHERE event_name = 'notification.created'"
                    . ' AND notification_id IN (SELECT id FROM social_notification'
                    . ' WHERE recipient_id = :recipient_id OR actor_id = :actor_id'
                    . ' OR post_id IN (SELECT id FROM social_post WHERE author_id = :post_author_id))',
                ['recipient_id' => $accountId, 'actor_id' => $accountId, 'post_author_id' => $accountId],
            );
            $delete(
                'mastodon_stream_events',
                'DELETE FROM mastodon_stream_event WHERE actor_id = :actor_id OR sequence IN'
                    . ' (SELECT event_sequence FROM mastodon_stream_event_recipient WHERE account_id = :recipient_account_id)',
                ['actor_id' => $accountId, 'recipient_account_id' => $accountId],
            );
            // Notifications about the erased account — received by them,
            // caused by them, or pointing at their posts — are private
            // account data and must not survive on other members' rows
            // either. (Stream copies were removed above, which this
            // subquery-free delete now follows.)
            $delete(
                'notifications',
                'DELETE FROM social_notification WHERE recipient_id = :account_id OR actor_id = :account_id'
                    . ' OR post_id IN (SELECT id FROM social_post WHERE author_id = :post_author_id)',
                ['account_id' => $accountId, 'post_author_id' => $accountId],
            );
            // Scheduled posts are account-owned future publications: if they
            // survived, the publish job would post on behalf of the erased
            // (tombstoned) account after deletion.
            $delete(
                'scheduled_posts',
                'DELETE FROM social_scheduled_post WHERE author_id = :account_id',
                $user,
            );
            $delete(
                'user_preferences',
                'DELETE FROM social_user_preference WHERE user_id = :account_id',
                $user,
            );
            $delete(
                'atproto_follows',
                'DELETE FROM social_atproto_follow WHERE local_user_id = :account_id',
                $user,
            );
            $delete(
                'atproto_interactions',
                'DELETE FROM social_atproto_interaction WHERE local_user_id = :account_id',
                $user,
            );
            // Follow graph edges in both directions (the erased account as
            // follower local_user_id, or as followed remote actor_id).
            $delete(
                'following_edges',
                'DELETE FROM social_following WHERE local_user_id = :account_id OR actor_id = :actor_id',
                ['account_id' => $accountId, 'actor_id' => $actorId],
            );
            // Invitations the erased account issued stay redeemable, but
            // must no longer point at a real person: re-attribute them to
            // the tombstone handle (column is NOT NULL).
            $delete(
                'invitations_reattributed',
                'UPDATE account_invitation SET created_by = :tombstone WHERE created_by = :account_id',
                ['tombstone' => $deletedHandle, 'account_id' => $accountId],
            );

            // Scrub every credential/PII column the tombstone row can still
            // carry: the sealed TOTP secret (and its replay guard), the
            // enabled marker, and any reserved pending email address.
            // Leaving them would keep live auth material and a plaintext
            // address on a row the system reports as anonymized.
            $db->execute(
                'UPDATE account SET handle = :handle, email = :email, display_name = NULL, password_hash = :password_hash,'
                    . ' totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = NULL, pending_email = NULL,'
                    . ' credential_version = credential_version + 1,'
                    . ' disabled_at = COALESCE(disabled_at, :disabled_at)'
                    . ' WHERE id = :account_id',
                [
                    'handle' => $deletedHandle,
                    'email' => $deletedEmail,
                    'password_hash' => '!account-erased!',
                    'disabled_at' => $now,
                    'account_id' => $accountId,
                ],
            );

            return $deleted;
        });
    }

    /**
     * Finish host-owned cleanup for Core deletions that completed after the
     * original HTTP request returned. This scan is safe to repeat: `erase()`
     * is transactional and preserves the generated tombstone on retries.
     *
     * @return array{processed: int, failed: int}
     */
    public function finalizeCompleted(int $limit = 50): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Account erasure batch size must be between 1 and 1000.');
        }

        $rows = $this->db->fetchAll(
            'SELECT deletion.user_id FROM ' . AccountDeletionSchema::TABLE . ' deletion'
            . ' INNER JOIN account ON account.id = deletion.user_id'
            . " WHERE deletion.state = 'erased' AND account.handle NOT LIKE 'deleted-%'"
            . ' ORDER BY deletion.completed_at, deletion.user_id LIMIT :limit',
            ['limit' => $limit],
        );

        $processed = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $accountId = is_string($row['user_id'] ?? null) ? trim($row['user_id']) : '';
            if ($accountId === '') {
                continue;
            }

            try {
                $this->erase($accountId);
                ++$processed;
            } catch (\Throwable) {
                // A failed account remains eligible and will be retried on a
                // later worker tick; it must not block other completed erasures.
                ++$failed;
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }
}
