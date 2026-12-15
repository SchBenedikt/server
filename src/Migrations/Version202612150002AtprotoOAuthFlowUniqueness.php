<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * One pending AT Protocol OAuth handshake per (account, browser session).
 *
 * The service already replaced the previous flow in a transaction; this
 * unique index is the database-level backstop so parallel starts cannot
 * leave two live flows even if a future code path forgets the delete.
 * Existing duplicates keep the flow with the latest expiry (ties broken
 * by the lexicographically greatest state hash, deterministically).
 */
final class Version202612150002AtprotoOAuthFlowUniqueness implements Migration
{
	public function version(): string
	{
		return '202612150002';
	}

	public function description(): string
	{
		return 'Keep one pending AT Protocol OAuth flow per account and browser session.';
	}

	public function up(Connection $connection): void
	{
		$rows = $connection->fetchAll(
			'SELECT state_hash, account_id, browser_session_hash, expires_at FROM atproto_oauth_flow'
			. ' ORDER BY expires_at DESC, state_hash DESC',
		);
		$seen = [];
		foreach ($rows as $row) {
			$key = (string) $row['account_id'] . "\n" . (string) $row['browser_session_hash'];
			if (!isset($seen[$key])) {
				$seen[$key] = true;
				continue;
			}
			$connection->execute(
				'DELETE FROM atproto_oauth_flow WHERE state_hash = :state',
				['state' => (string) $row['state_hash']],
			);
		}
		$connection->execute(
			'CREATE UNIQUE INDEX atproto_oauth_flow_session'
			. ' ON atproto_oauth_flow (account_id, browser_session_hash)',
		);
	}

	public function down(Connection $connection): void
	{
		$connection->execute('DROP INDEX IF EXISTS atproto_oauth_flow_session');
	}
}
