<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Migrations;

use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Adds the indexed job `subject_ref` the vendored core queues AT Protocol
 * publish/delete jobs with (post id + target DID), so delivery-status
 * lookups match one row in SQL instead of scanning up to 1,000 payloads.
 *
 * Existing publish/delete rows are backfilled from their payloads in
 * bounded batches; rows the backfill cannot attribute keep NULL and stay
 * readable through the delivery-status legacy fallback until they drain.
 * The column and index arrive through the core schema's own idempotent
 * upgrade, and the fingerprint store at the end is what lets the boot
 * guard accept the new core definition.
 */
final class Version202612150001JobSubjectRef implements Migration
{
	public function version(): string
	{
		return '202612150001';
	}

	public function description(): string
	{
		return 'Index AT Protocol job post/DID references for delivery-status lookups.';
	}

	public function up(Connection $connection): void
	{
		JobSchema::upgrade($connection);
		$this->backfill($connection);

		CoreSchemaFingerprint::store($connection);
	}

	public function down(Connection $connection): void
	{
		// Additive diagnostics column: keeping it on rollback loses nothing
		// and avoids invalidating the fingerprint for the older core.
	}

	private function backfill(Connection $connection): void
	{
		$lastId = '';
		do {
			$rows = $connection->fetchAll(
				'SELECT id, payload FROM ' . JobSchema::TABLE
				. ' WHERE subject_ref IS NULL AND type IN (:publish, :delete) AND id > :last'
				. ' ORDER BY id LIMIT 500',
				[
					'publish' => JobType::ATPROTO_PUBLISH,
					'delete' => JobType::ATPROTO_DELETE,
					'last' => $lastId,
				],
			);
			foreach ($rows as $row) {
				$lastId = (string) $row['id'];
				$payload = json_decode((string) ($row['payload'] ?? ''), true);
				if (!is_array($payload)
					|| !is_string($payload['post_id'] ?? null)
					|| !is_string($payload['account_did'] ?? null)
				) {
					continue;
				}
				$connection->execute(
					'UPDATE ' . JobSchema::TABLE . ' SET subject_ref = :ref WHERE id = :id AND subject_ref IS NULL',
					[
						'ref' => $payload['post_id'] . '|' . $payload['account_did'],
						'id' => (string) $row['id'],
					],
				);
			}
		} while (count($rows) === 500);
	}
}
