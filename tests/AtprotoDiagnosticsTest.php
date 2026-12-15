<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Server\Federation\Atproto\AtprotoReadiness;
use AlohaSocial\Server\Federation\Atproto\AtprotoStatusReport;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;
use Throwable;

final class AtprotoDiagnosticsTest extends TestCase
{
	public function testMemberReadinessHidesOperatorDiagnostics(): void
	{
		$server = new TestServer([
			'instance_url' => 'https://social.example',
			'atproto_publish' => true,
			'atproto_pds' => true,
			'atproto_pds_url' => 'https://social.example',
			'atproto_pds_handle_domain' => 'social.example',
			'atproto_plc_url' => 'https://plc.example/directory?token=plc-secret',
			'atproto_jetstream' => 'wss://jetstream.example/subscribe?token=jetstream-secret',
		]);
		$server->createAccount('alice');
		$session = $server->signIn('alice');

		$response = $server->send('GET', '/api/v1/host/atproto', ['cookies' => $session['cookies']]);
		self::assertSame(200, $response->status, $response->body);
		self::assertStringNotContainsString('plc-secret', $response->body);
		self::assertStringNotContainsString('jetstream-secret', $response->body);
		self::assertStringNotContainsString('plc.example/directory', $response->body);

		$decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		$readiness = $decoded['readiness'];
		self::assertArrayNotHasKey('secret_key_available', $readiness);
		self::assertArrayNotHasKey('instance_origin', $readiness);
		self::assertArrayNotHasKey('plc_url', $readiness['pds']);
		self::assertArrayNotHasKey('url', $readiness['jetstream']);
		self::assertTrue($readiness['pds']['plc_url_configured']);
		self::assertTrue($readiness['jetstream']['configured']);
		self::assertSame('configuration_validation', $readiness['scope']);
		self::assertFalse($readiness['runtime_checked']);

		// The admin projection keeps the full operational picture.
		$full = (new AtprotoReadiness($server->runtime->config))->report();
		self::assertSame('https://plc.example/directory?token=plc-secret', $full['pds']['plc_url']);
		self::assertArrayHasKey('secret_key_available', $full);
	}

	public function testStatusReportIsUnknownWhenProbesFail(): void
	{
		$server = new TestServer(['atproto_publish' => true]);
		$server->runtime->database->execute('DROP TABLE social_atproto_publication');

		$report = $this->report($server);

		self::assertSame('unknown', $report['state']);
		self::assertFalse($report['healthy']);
		self::assertFalse($report['diagnostics']['complete']);
		self::assertContains('social_atproto_publication', $report['diagnostics']['failed_probes']);
		self::assertNull($report['publications']['total']);
		self::assertContains('atproto_status_incomplete', array_column($report['issues'], 'code'));
	}

	public function testStatusReportIsDegradedForInvalidHandleDomain(): void
	{
		$server = new TestServer([
			'instance_url' => 'https://social.example',
			'atproto_publish' => true,
			'atproto_pds' => true,
			'atproto_pds_url' => 'https://social.example',
			'atproto_pds_handle_domain' => 'nodot',
			'atproto_plc_url' => 'https://plc.directory',
		]);

		$report = $this->report($server);

		self::assertSame('degraded', $report['state']);
		self::assertFalse($report['healthy']);
		self::assertContains('atproto_handle_domain_invalid', array_column($report['issues'], 'code'));
	}

	public function testStatusReportIsUnhealthyForErrorIssuesAndDisabledWhenOff(): void
	{
		$insecure = new TestServer([
			'instance_url' => 'https://social.example',
			'atproto_publish' => true,
			'atproto_pds' => true,
			'atproto_pds_url' => 'https://pds.example',
			'atproto_pds_handle_domain' => 'social.example',
			'atproto_plc_url' => 'https://plc.directory',
		]);
		$report = $this->report($insecure);
		self::assertSame('unhealthy', $report['state']);
		self::assertFalse($report['healthy']);
		self::assertContains('atproto_pds_url_mismatch', array_column($report['issues'], 'code'));

		$off = new TestServer(['atproto_publish' => false, 'atproto_pds' => false, 'atproto_jetstream' => '']);
		$report = $this->report($off);
		self::assertSame('disabled', $report['state']);
		self::assertFalse($report['healthy']);
	}

	public function testStatusReportRedactsSecretsFromFailureErrors(): void
	{
		$server = new TestServer(['atproto_publish' => true]);
		$server->createAccount('alice');
		$server->runtime->database->execute(
			'INSERT INTO social_job'
			. ' (id, type, payload, available_at, attempts, reserved_at, dead_at, subject_type, subject_id, last_error)'
			. ' VALUES (:id, :type, :payload, :available, 3, NULL, :dead, :subject_type, :subject_id, :last_error)',
			[
				'id' => 'job-redaction',
				'type' => JobType::ATPROTO_PUBLISH,
				'payload' => json_encode([
					'user_id' => 'alice',
					'post_id' => 'post-9',
					'account_did' => 'did:plc:alice123',
				], JSON_THROW_ON_ERROR),
				'available' => '2026-11-24T11:00:00Z',
				'dead' => '2026-11-24T12:00:00Z',
				'subject_type' => 'account',
				'subject_id' => 'alice',
				'last_error' => 'POST https://user:hunter2@pds.example/x?token=abc123 Authorization: Bearer sekret-token',
			],
		);

		$report = $this->report($server);

		self::assertSame('degraded', $report['state']);
		self::assertCount(1, $report['failures']);
		self::assertStringNotContainsString('hunter2', $report['failures'][0]['last_error']);
		self::assertStringNotContainsString('abc123', $report['failures'][0]['last_error']);
		self::assertStringNotContainsString('sekret-token', $report['failures'][0]['last_error']);
	}

	public function testDeliveryStatusFindsIndexedJobBeyondTheLegacyScanLimit(): void
	{
		$server = new TestServer(['atproto_publish' => true]);
		$server->createAccount('alice');
		$session = $server->signIn('alice');
		$post = $server->runtime->app->posts->create(new CreatePost('alice', 'Old queued post', Visibility::Public));
		$server->runtime->database->execute(
			'INSERT INTO atproto_account'
			. ' (account_id, did, handle, pds_url, access_token, refresh_token, expires_at, active, created_at, updated_at)'
			. ' VALUES (:account_id, :did, :handle, :pds_url, :access, :refresh, 0, 1, :created, :updated)',
			[
				'account_id' => 'alice',
				'did' => 'did:plc:alice123',
				'handle' => 'alice.bsky.social',
				'pds_url' => 'https://pds.example',
				'access' => 'sealed-access-token',
				'refresh' => '',
				'created' => '2026-11-24T10:00:00Z',
				'updated' => '2026-11-24T10:00:00Z',
			],
		);
		$db = $server->runtime->database;
		$this->insertPublishJob($db, $post->id, 'target-old-job', '2026-11-20T11:00:00Z', $post->id . '|did:plc:alice123');
		for ($i = 0; $i < 1005; $i++) {
			$this->insertPublishJob($db, 'filler-' . $i, 'filler-job-' . $i, '2026-11-24T11:00:00Z', 'filler-' . $i . '|did:plc:other');
		}

		$response = $server->send('GET', '/api/v1/host/bluesky/publication-status', [
			'cookies' => $session['cookies'],
			'query' => ['post_id' => $post->id, 'account_did' => 'did:plc:alice123'],
		]);

		self::assertSame(200, $response->status, $response->body);
		$decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('pending', $decoded['state']);
		self::assertSame('target-old-job', $decoded['job_id']);
	}

	public function testOAuthFlowTableRejectsASecondLiveFlowForOneBrowserSession(): void
	{
		$server = new TestServer();
		$server->createAccount('alice');
		$db = $server->runtime->database;
		$insert = static function (string $state) use ($db): void {
			$db->execute(
				'INSERT INTO atproto_oauth_flow (state_hash, account_id, browser_session_hash, payload, created_at, expires_at)'
				. ' VALUES (:state, :account, :session, :payload, :created, :expires)',
				[
					'state' => $state,
					'account' => 'alice',
					'session' => str_repeat('a', 64),
					'payload' => 'sealed',
					'created' => '2026-11-24T10:00:00Z',
					'expires' => '2026-11-24T10:10:00Z',
				],
			);
		};
		$insert(str_repeat('b', 64));

		$thrown = null;
		try {
			$insert(str_repeat('c', 64));
		} catch (Throwable $error) {
			$thrown = $error;
		}
		self::assertNotNull($thrown, 'A second flow for the same account and browser session must be rejected.');
	}

	/** @return array<string, mixed> */
	private function report(TestServer $server): array
	{
		return (new AtprotoStatusReport(
			$server->runtime->database,
			$server->runtime->config,
			$server->runtime->clock,
		))->build();
	}

	private function insertPublishJob(
		\AlohaSocial\Core\Platform\Db\Connection $db,
		string $postId,
		string $id,
		string $availableAt,
		string $subjectRef,
	): void {
		$db->execute(
			'INSERT INTO social_job'
			. ' (id, type, payload, available_at, attempts, reserved_at, dead_at, subject_type, subject_id, subject_ref)'
			. ' VALUES (:id, :type, :payload, :available, 1, NULL, NULL, :subject_type, :subject_id, :ref)',
			[
				'id' => $id,
				'type' => JobType::ATPROTO_PUBLISH,
				'payload' => json_encode([
					'user_id' => 'alice',
					'post_id' => $postId,
					'account_did' => 'did:plc:alice123',
				], JSON_THROW_ON_ERROR),
				'available' => $availableAt,
				'subject_type' => 'account',
				'subject_id' => 'alice',
				'ref' => $subjectRef,
			],
		);
	}
}
