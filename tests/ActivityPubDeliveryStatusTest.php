<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class ActivityPubDeliveryStatusTest extends TestCase
{
	public function testOwnerCanSeeAndRetryOnlyTheirPostDeliveryFailures(): void
	{
		$server = new TestServer();
		$server->createAccount('alice', 'alice@example.test');
		$server->createAccount('bob', 'bob@example.test');
		$alice = $server->signIn('alice');
		$bob = $server->signIn('bob');
		$server->runtime->database->execute(
			'INSERT INTO social_follower (id, local_user_id, actor_id, inbox_url, followed_at, is_local, state)'
			. " VALUES ('f-remote', 'alice', 'https://remote.example/users/reader', 'https://remote.example/inbox', '2026-11-24T00:00:00Z', 0, 'accepted')",
		);
		$post = $server->runtime->app->posts->create(new CreatePost('alice', 'A federated post', Visibility::Public));
		$bobPost = $server->runtime->app->posts->create(new CreatePost('bob', 'Another account post', Visibility::Public));
		$path = '/api/v1/host/posts/' . rawurlencode($post->id) . '/activitypub-delivery';

		$anonymous = $server->send('GET', $path);
		self::assertSame(401, $anonymous->status);
		$foreign = $server->send('GET', $path, ['cookies' => $bob['cookies']]);
		self::assertSame(404, $foreign->status, 'Another account cannot inspect this post\'s queue state.');
		$otherPost = $server->send('GET', '/api/v1/host/posts/' . rawurlencode($bobPost->id) . '/activitypub-delivery', [
			'cookies' => $bob['cookies'],
		]);
		self::assertSame(200, $otherPost->status);
		self::assertSame(0, json_decode($otherPost->body, true, 32, JSON_THROW_ON_ERROR)['pending']);

		$pending = $server->send('GET', $path, ['cookies' => $alice['cookies']]);
		self::assertSame(200, $pending->status, $pending->body);
		$pendingData = json_decode($pending->body, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('pending', $pendingData['state']);
		self::assertSame(1, $pendingData['pending']);

		$server->runtime->database->execute(
			"UPDATE social_job SET attempts = 10, dead_at = '2026-11-24T00:01:00Z' WHERE subject_id = 'alice' AND type = 'federation.deliver'",
		);
		$failed = $server->send('GET', $path, ['cookies' => $alice['cookies']]);
		$failedData = json_decode($failed->body, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('failed', $failedData['state']);
		self::assertSame(1, $failedData['failed']);
		self::assertTrue($failedData['retryable']);

		$retried = $server->json('POST', $path . '/retry', [], $alice['cookies'], $alice['csrf']);
		self::assertSame(200, $retried->status, $retried->body);
		$retriedData = json_decode($retried->body, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame(1, $retriedData['retried']);
		self::assertSame('pending', $retriedData['state']);
		self::assertSame(1, $retriedData['pending']);
		self::assertSame(0, $retriedData['failed']);
	}

	public function testDeliveryStatusMatchesQuoteRequestsAndEmbeddedUndoWrappers(): void
	{
		$server = new TestServer();
		$server->createAccount('alice', 'alice@example.test');
		$alice = $server->signIn('alice');
		$server->runtime->database->execute(
			'INSERT INTO social_follower (id, local_user_id, actor_id, inbox_url, followed_at, is_local, state)'
			. " VALUES ('f-remote', 'alice', 'https://remote.example/users/reader', 'https://remote.example/inbox', '2026-11-24T00:00:00Z', 0, 'accepted')",
		);
		$post = $server->runtime->app->posts->create(new CreatePost('alice', 'Quoted post', Visibility::Public));
		$factory = new ActivityFactory($server->runtime->config->coreConfig());
		$noteId = $factory->noteIdFor($post->id);
		$base = [
			'inbox' => 'https://remote.example/inbox',
			'key_id' => 'https://app.test/@alice#main-key',
		];
		$queue = $server->runtime->app->queue;
		$queue->push(JobType::FEDERATION_DELIVER, $base + ['activity' => [
			'id' => 'https://app.test/quote-requests/1',
			'type' => 'QuoteRequest',
			'actor' => 'https://app.test/@alice',
			'object' => 'https://remote.example/posts/1',
			'instrument' => $noteId,
		]], subject: JobSubject::account('alice'));
		$queue->push(JobType::FEDERATION_DELIVER, $base + ['activity' => [
			'id' => 'https://app.test/boosts/1/undo',
			'type' => 'Undo',
			'actor' => 'https://app.test/@alice',
			'object' => [
				'id' => 'https://app.test/boosts/1/activity',
				'type' => 'Announce',
				'object' => $noteId,
			],
		]], subject: JobSubject::account('alice'));
		$queue->push(JobType::FEDERATION_DELIVER, $base + ['activity' => [
			'id' => 'https://app.test/likes/1',
			'type' => 'Like',
			'actor' => 'https://app.test/@alice',
			'object' => 'https://remote.example/posts/2',
		]], subject: JobSubject::account('alice'));
		$server->runtime->database->execute(
			"UPDATE social_job SET attempts = 3, dead_at = '2026-11-24T00:01:00Z' WHERE subject_id = 'alice' AND type = 'federation.deliver'",
		);

		$path = '/api/v1/host/posts/' . rawurlencode($post->id) . '/activitypub-delivery';
		$status = $server->send('GET', $path, ['cookies' => $alice['cookies']]);
		self::assertSame(200, $status->status, $status->body);
		$data = json_decode($status->body, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('failed', $data['state']);
		self::assertSame(3, $data['failed'], 'Create, QuoteRequest and Undo(Announce) all belong to the post.');

		$retried = $server->json('POST', $path . '/retry', [], $alice['cookies'], $alice['csrf']);
		self::assertSame(200, $retried->status, $retried->body);
		$retriedData = json_decode($retried->body, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame(3, $retriedData['retried']);
		self::assertSame('pending', $retriedData['state']);
	}

	public function testStatusFindsThePostsJobsAmongManyUnrelatedDeliveries(): void
	{
		$server = new TestServer();
		$server->createAccount('alice', 'alice@example.test');
		$alice = $server->signIn('alice');
		$post = $server->runtime->app->posts->create(new CreatePost('alice', 'Target post', Visibility::Public));
		$factory = new ActivityFactory($server->runtime->config->coreConfig());
		$db = $server->runtime->database;

		// 600 unrelated dead deliveries for the same account, all newer than
		// the target job: status must still report only the target post's
		// delivery (the SQL note-id prefilter, not a full payload scan).
		$insert = static function (string $id, string $noteId, string $availableAt, ?string $deadAt) use ($db): void {
			$db->execute(
				'INSERT INTO social_job (id, type, payload, available_at, attempts, reserved_at, dead_at, subject_type, subject_id)'
				. ' VALUES (:id, :type, :payload, :available, 2, NULL, :dead, :subject_type, :subject_id)',
				[
					'id' => $id,
					'type' => JobType::FEDERATION_DELIVER,
					// Mirror the queue's storage encoding (unescaped slashes),
					// which the SQL prefilter relies on.
					'payload' => json_encode([
						'inbox' => 'https://remote.example/inbox',
						'key_id' => 'https://app.test/@alice#main-key',
						'activity' => ['id' => $id . '/activity', 'type' => 'Create', 'object' => ['id' => $noteId]],
					], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
					'available' => $availableAt,
					'dead' => $deadAt,
					'subject_type' => 'account',
					'subject_id' => 'alice',
				],
			);
		};
		$db->transaction(function () use ($insert, $factory, $post): void {
			for ($i = 0; $i < 600; $i++) {
				$insert(
					'filler-' . $i,
					$factory->noteIdFor('other-post-' . $i),
					'2026-11-24T12:00:00Z',
					'2026-11-24T12:01:00Z',
				);
			}
			$insert('target-job', $factory->noteIdFor($post->id), '2026-11-24T11:00:00Z', '2026-11-24T11:01:00Z');
		});
		// The post creation above queued its own delivery job for alice;
		// remove every job except the seeded target and fillers.
		$db->execute("DELETE FROM social_job WHERE id NOT LIKE 'filler-%' AND id != 'target-job'");

		$path = '/api/v1/host/posts/' . rawurlencode($post->id) . '/activitypub-delivery';
		$status = $server->send('GET', $path, ['cookies' => $alice['cookies']]);

		self::assertSame(200, $status->status, $status->body);
		$data = json_decode($status->body, true, 32, JSON_THROW_ON_ERROR);
		self::assertSame('failed', $data['state']);
		self::assertSame(1, $data['failed']);
		self::assertSame(0, $data['pending']);
	}
}
