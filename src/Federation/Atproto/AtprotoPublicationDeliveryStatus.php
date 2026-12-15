<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoPublication;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Support\LogRedactor;

/** Reads and requeues the durable delivery state of one local post for one AT Protocol DID. */
final class AtprotoPublicationDeliveryStatus
{
	public const PUBLISHED = 'published';

	public const PENDING = 'pending';

	public const FAILED = 'failed';

	public const NOT_QUEUED = 'not_queued';

	public function __construct(
		private readonly Connection $db,
		private readonly ?Clock $clock = null,
	) {
	}

	/**
	 * @return array{state: string, publication: array<string, mixed>|null, attempts: int, retryable: bool, job_id: string|null, last_error: string|null, next_attempt_at: string|null, dead_at: string|null}
	 */
	public function forPost(
		string $userId,
		string $postId,
		string $accountDid,
		?string $defaultAccountDid,
		?AtprotoPublication $publication,
	): array {
		$job = $this->matchingJob($userId, $postId, $accountDid, $defaultAccountDid, $publication);
		if ($job === null) {
			return $this->result(
				$publication === null ? self::NOT_QUEUED : self::PUBLISHED,
				$publication,
				0,
				false,
				null,
			);
		}

		$failed = is_string($job['dead_at'] ?? null) && $job['dead_at'] !== '';

		return $this->result(
			$failed ? self::FAILED : self::PENDING,
			$publication,
			max(0, (int) ($job['attempts'] ?? 0)),
			$failed,
			$job,
		);
	}

	/**
	 * Returns one dead-lettered delivery job to the pending set.
	 *
	 * The caller has already checked ownership and identity. A post without
	 * a dead job returns null so the HTTP layer can answer 409 instead of
	 * pretending a retry was scheduled.
	 *
	 * @return array<string, mixed>|null
	 */
	public function retry(
		string $userId,
		string $postId,
		string $accountDid,
		?string $defaultAccountDid,
		?AtprotoPublication $publication,
	): ?array {
		$job = $this->matchingJob($userId, $postId, $accountDid, $defaultAccountDid, $publication);
		if ($job === null || !is_string($job['dead_at'] ?? null) || $job['dead_at'] === '') {
			return null;
		}

		$now = Time::format(($this->clock ?? new SystemClock())->now());
		$updated = $this->db->execute(
			'UPDATE social_job SET attempts = 0, dead_at = NULL, reserved_at = NULL, available_at = :now'
			. ' WHERE id = :id AND dead_at IS NOT NULL',
			['now' => $now, 'id' => (string) $job['id']],
		);
		if ($updated === 0) {
			return null;
		}

		return $this->forPost($userId, $postId, $accountDid, $defaultAccountDid, $publication);
	}

	/**
	 * @param array<string, mixed>|null $job
	 * @return array{state: string, publication: array<string, mixed>|null, attempts: int, retryable: bool, job_id: string|null, last_error: string|null, next_attempt_at: string|null, dead_at: string|null}
	 */
	private function result(
		string $state,
		?AtprotoPublication $publication,
		int $attempts,
		bool $retryable,
		?array $job,
	): array {
		$error = is_string($job['last_error'] ?? null) ? trim((string) $job['last_error']) : '';
		$deadAt = is_string($job['dead_at'] ?? null) && $job['dead_at'] !== '' ? (string) $job['dead_at'] : null;
		$availableAt = is_string($job['available_at'] ?? null) && $job['available_at'] !== '' ? (string) $job['available_at'] : null;

		return [
			'state' => $state,
			'publication' => $publication?->toArray(),
			'attempts' => $attempts,
			'retryable' => $retryable,
			'job_id' => $job === null ? null : (string) ($job['id'] ?? ''),
			// The row belongs to the caller, but a stored error can still
			// embed a credentialed URL; redact before it leaves the host.
			'last_error' => $error === '' ? null : LogRedactor::text($error, 300),
			'next_attempt_at' => $deadAt === null ? $availableAt : null,
			'dead_at' => $deadAt,
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function matchingJob(
		string $userId,
		string $postId,
		string $accountDid,
		?string $defaultAccountDid,
		?AtprotoPublication $publication,
	): ?array {
		// Indexed path: publish jobs carry post id and target DID in the
		// subject_ref column (see JobSchema), so this matches a handful of
		// rows regardless of queue size. Only rows queued before that
		// column existed fall back to the bounded payload scan below.
		$indexed = $this->db->fetchAll(
			'SELECT id, payload, attempts, available_at, dead_at, last_error FROM social_job'
			. ' WHERE type = :type AND subject_type = :subject_type AND subject_id = :user_id AND subject_ref = :ref'
			. ' ORDER BY CASE WHEN dead_at IS NULL THEN available_at ELSE dead_at END DESC, id DESC LIMIT 20',
			[
				'type' => JobType::ATPROTO_PUBLISH,
				'subject_type' => 'account',
				'user_id' => $userId,
				'ref' => $postId . '|' . $accountDid,
			],
		);
		foreach ($indexed as $job) {
			$match = $this->matchesJob($job, $userId, $postId, $accountDid, $defaultAccountDid, $publication);
			if ($match !== null) {
				return $match;
			}
		}

		$jobs = $this->db->fetchAll(
			'SELECT id, payload, attempts, available_at, dead_at, last_error FROM social_job'
			. ' WHERE type = :type AND subject_type = :subject_type AND subject_id = :user_id AND subject_ref IS NULL'
			. ' ORDER BY CASE WHEN dead_at IS NULL THEN available_at ELSE dead_at END DESC, id DESC LIMIT 1000',
			[
				'type' => JobType::ATPROTO_PUBLISH,
				'subject_type' => 'account',
				'user_id' => $userId,
			],
		);

		foreach ($jobs as $job) {
			$match = $this->matchesJob($job, $userId, $postId, $accountDid, $defaultAccountDid, $publication);
			if ($match !== null) {
				return $match;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array<string, mixed>|null
	 */
	private function matchesJob(
		array $job,
		string $userId,
		string $postId,
		string $accountDid,
		?string $defaultAccountDid,
		?AtprotoPublication $publication,
	): ?array {
		$payload = json_decode((string) ($job['payload'] ?? ''), true);
		if (!is_array($payload)
			|| ($payload['user_id'] ?? null) !== $userId
			|| ($payload['post_id'] ?? null) !== $postId
		) {
			return null;
		}

		$jobAccountDid = $payload['account_did'] ?? null;
		if (is_string($jobAccountDid)) {
			if ($jobAccountDid !== $accountDid) {
				return null;
			}
		} elseif ($defaultAccountDid !== $accountDid) {
			// Jobs queued by older Core versions did not snapshot the DID. They
			// can only be attributed to the currently selected default identity.
			return null;
		}
		$jobTime = is_string($job['dead_at'] ?? null) && $job['dead_at'] !== ''
			? $job['dead_at']
			: (string) ($job['available_at'] ?? '');
		if ($publication !== null && $jobTime !== '' && $jobTime <= Time::format($publication->publishedAt)) {
			// A later manual retry may have succeeded while the old dead letter
			// remains in the queue for operator review. It is no longer the
			// current delivery state once a newer record was confirmed.
			return null;
		}

		return $job;
	}
}
