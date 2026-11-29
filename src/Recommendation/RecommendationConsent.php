<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;

/**
 * Keeps the two recommendation consent stores consistent.
 *
 * The host settings page exposes a single `recommendations_opt_out` flag on
 * `account_preference`; the core engine stores `enabled` and
 * `behavioral_consent` on `social_recommendation_preference`. The core row is
 * the source of truth going forward: host writes mirror onto it, core writes
 * mirror back onto the flag, and the migration backfilled every existing
 * account. Reads still honour a stale opt-out flag so an un-migrated row can
 * never re-enable a feed the reader turned off.
 *
 * The legacy flag conflates "feed off" and "no behavioral signals", so an
 * opt-out maps to `enabled = false` + `behavioral_consent = false` (which
 * also erases retained signals, matching the legacy cleanup), and opting back
 * in restores both — the legacy feed learned from impressions whenever the
 * reader had not opted out.
 */
final class RecommendationConsent
{
    private const SNAPSHOT_TABLE = 'core_recommendation_snapshot';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly PdoRecommendationRepository $store,
    ) {
    }

    /**
     * Whether the account turned personalized recommendations off through the
     * host settings flag. The core table is checked separately by callers
     * that serve the core routes; this flag is the host-side mirror.
     */
    public function optedOut(string $accountId): bool
    {
        return (bool) $this->db->fetchValue(
            'SELECT recommendations_opt_out FROM account_preference WHERE account_id = :account_id',
            ['account_id' => $accountId],
        );
    }

    /**
     * The stored core preference, or null when the account never touched the
     * recommendation surfaces.
     */
    public function preference(string $accountId): ?RecommendationPreference
    {
        return $this->store->preference($accountId);
    }

    /**
     * Returns the stored preference, creating the implicit-consent row the
     * legacy feed had: every account that never opted out was learning from
     * impressions, so the first host-side signal write materializes
     * `enabled` + `behavioral_consent` instead of silently dropping them.
     * Callers check {@see optedOut()} first; an opted-out account gets a
     * disabled row so no surface can serve it by accident.
     */
    public function ensurePreference(string $accountId): RecommendationPreference
    {
        $stored = $this->store->preference($accountId);
        if ($stored !== null) {
            return $stored;
        }

        $optedOut = $this->optedOut($accountId);
        $preference = new RecommendationPreference(
            $accountId,
            !$optedOut,
            !$optedOut,
            [],
            [],
            Time::toSecondPrecision($this->clock->now()),
        );
        $this->store->savePreference($preference);

        return $preference;
    }

    /**
     * Mirrors a host `recommendations_opt_out` write onto the core store.
     * Opting out disables the feed and behavioral consent and erases the
     * derived core state exactly like the legacy cleanup did; opting back in
     * restores both while keeping declared interests and languages.
     */
    public function syncOptOut(string $accountId, bool $optedOut): void
    {
        $stored = $this->store->preference($accountId);
        $now = Time::toSecondPrecision($this->clock->now());

        $this->store->savePreference(new RecommendationPreference(
            $accountId,
            !$optedOut,
            !$optedOut,
            $stored?->interests ?? [],
            $stored?->languages ?? [],
            $now,
        ));

        if ($optedOut) {
            $this->store->deleteSignalsFor($accountId);
            $this->store->deleteFeedbackFor($accountId);
            $this->db->execute(
                'DELETE FROM ' . self::SNAPSHOT_TABLE . ' WHERE user_id = :user_id',
                ['user_id' => $accountId],
            );
        }
    }

    /**
     * Mirrors a core preference write back onto the host flag so
     * `GET /api/v1/host/preferences` keeps reporting the same on/off state
     * the core routes enforce. Only `enabled` maps onto the flag;
     * `behavioral_consent` has no host-side counterpart.
     */
    public function syncLegacyFlag(string $accountId, bool $enabled): void
    {
        $now = Time::format($this->clock->now());
        $updated = $this->db->execute(
            'UPDATE account_preference SET recommendations_opt_out = :opt_out, updated_at = :updated_at'
            . ' WHERE account_id = :account_id',
            [
                'opt_out' => $enabled ? 0 : 1,
                'updated_at' => $now,
                'account_id' => $accountId,
            ],
        );

        if ($updated === 0) {
            // Every account_preference column but updated_at has a default or
            // is nullable, so a minimal row is a valid preference record.
            $this->db->execute(
                'INSERT INTO account_preference (account_id, recommendations_opt_out, updated_at)'
                . ' VALUES (:account_id, :opt_out, :updated_at)',
                [
                    'opt_out' => $enabled ? 0 : 1,
                    'updated_at' => $now,
                    'account_id' => $accountId,
                ],
            );
        }
    }
}
