<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The reconciler must never advance its sequence cursor past a batch it
 * could not project: a failed follow/local/publication load aborts the
 * run (cursor untouched, batch replays next tick), and publications past
 * the old 10,000-row map cap still resolve their replies/likes.
 */
final class AtprotoReconcilerIntegrityTest extends TestCase
{
	private TestServer $server;

	private Connection $db;

	protected function setUp(): void
	{
		$this->server = new TestServer(['atproto_jetstream' => 'wss://relay.example/subscribe']);
		$this->db = $this->server->runtime->database;
	}

	public function testFailedFollowLoadAbortsRunWithoutAdvancingCursor(): void
	{
		$this->record(
			'at://did:plc:fan/app.bsky.feed.like/3klike',
			'did:plc:fan',
			'app.bsky.feed.like',
			'3klike',
			['subject' => ['uri' => 'at://did:plc:local/app.bsky.feed.post/3klocal', 'cid' => 'bafylocal'], 'createdAt' => '2026-11-18T10:05:00.000Z'],
			7,
		);
		$cursorKey = 'atproto_reconciler_cursor:jetstream';
		$this->db->execute('DROP TABLE social_following');

		$thrown = null;
		try {
			$this->server->runtime->federation->atprotoReconciler?->run();
		} catch (Throwable $error) {
			$thrown = $error;
		}

		self::assertNotNull($thrown, 'A failed follow load must abort the run instead of projecting with an empty set.');
		$cursor = $this->db->fetchValue('SELECT value FROM runtime_state WHERE name = :name', ['name' => $cursorKey]);
		self::assertNull($cursor, 'The cursor must not advance past the failed batch.');
	}

	public function testLikeOnPublicationBeyondTheOldMapCapIsProjected(): void
	{
		$alice = $this->server->createAccount('alice');
		$post = $this->server->runtime->app->posts->create(
			new CreatePost($alice->id, 'Old local post', Visibility::Public),
		);
		$now = Time::format($this->server->runtime->clock->now());
		$targetUri = 'at://did:plc:local/app.bsky.feed.post/3koldtarget';

		$this->db->transaction(function (Connection $db) use ($alice, $post, $now, $targetUri): void {
			$db->execute(
				'INSERT INTO social_atproto_publication (local_user_id, account_did, post_id, rkey, uri, published_at)'
				. ' VALUES (:local, :did, :post, :rkey, :uri, :now)',
				['local' => $alice->id, 'did' => 'did:plc:local', 'post' => $post->id, 'rkey' => '3koldtarget', 'uri' => $targetUri, 'now' => '2026-01-01T00:00:00Z'],
			);
			for ($i = 0; $i < 10005; $i++) {
				$db->execute(
					'INSERT INTO social_atproto_publication (local_user_id, account_did, post_id, rkey, uri, published_at)'
					. ' VALUES (:local, :did, :post, :rkey, :uri, :now)',
					[
						'local' => $alice->id,
						'did' => 'did:plc:local',
						'post' => 'filler-post-' . $i,
						'rkey' => sprintf('3k%011d', $i),
						'uri' => 'at://did:plc:local/app.bsky.feed.post/' . sprintf('3k%011d', $i),
						'now' => '2026-11-18T10:00:00Z',
					],
				);
			}
		});
		$this->record(
			'at://did:plc:fan/app.bsky.feed.like/3koldlike',
			'did:plc:fan',
			'app.bsky.feed.like',
			'3koldlike',
			['subject' => ['uri' => $targetUri, 'cid' => 'bafyold'], 'createdAt' => '2026-11-18T10:05:00.000Z'],
			11,
		);

		$result = $this->server->runtime->federation->atprotoReconciler?->run();

		self::assertNotNull($result);
		self::assertSame(1, $result['projected']);
		$reaction = $this->db->fetchOne(
			'SELECT local_post_id FROM social_reaction WHERE activity_id = :activity',
			['activity' => 'at://did:plc:fan/app.bsky.feed.like/3koldlike'],
		);
		self::assertNotNull($reaction);
		self::assertSame($post->id, $reaction['local_post_id']);
	}

	public function testInvalidStoredRecordIsSkippedAndCursorAdvances(): void
	{
		$alice = $this->server->createAccount('alice');
		$now = Time::format($this->server->runtime->clock->now());
		$this->db->execute(
			'INSERT INTO social_following'
			. ' (id, local_user_id, actor_id, inbox_url, followed_at, state, follow_activity_id)'
			. " VALUES ('follow-poison', :local, 'did:plc:followed', 'https://remote.example/inbox', :now, 'accepted', NULL)",
			['local' => $alice->id, 'now' => $now],
		);
		// A stored row whose identifiers the domain rejects: hydrating it
		// into AtprotoRemoteRecord throws InvalidArgumentException.
		$this->record(
			'at://not-a-did/app.bsky.feed.post/3kpoison',
			'not-a-did',
			'app.bsky.feed.post',
			'3kpoison',
			['text' => 'poison', 'createdAt' => '2026-11-18T10:00:00.000Z'],
			3,
		);
		$this->record(
			'at://did:plc:followed/app.bsky.feed.post/3kgood',
			'did:plc:followed',
			'app.bsky.feed.post',
			'3kgood',
			['text' => 'good after poison', 'createdAt' => '2026-11-18T10:01:00.000Z'],
			7,
		);

		$result = $this->server->runtime->federation->atprotoReconciler?->run();

		self::assertNotNull($result);
		self::assertGreaterThanOrEqual(1, $result['projected'], 'records after the poison row must still project');
		self::assertGreaterThanOrEqual(1, $result['skipped'], 'the poison row must be counted skipped');
		self::assertSame('7', (string) $this->db->fetchValue(
			"SELECT value FROM runtime_state WHERE name = 'atproto_reconciler_cursor:jetstream'",
		), 'the cursor must advance past the poison row instead of wedging on it');
		self::assertNotNull($this->db->fetchOne(
			"SELECT activity_id FROM social_remote_post WHERE activity_id = 'at://did:plc:followed/app.bsky.feed.post/3kgood'",
		));
	}

	/** @param array<string, mixed> $body */
	private function record(
		string $uri,
		string $did,
		string $collection,
		string $rkey,
		array $body,
		int $sequence,
	): void {
		$now = Time::format($this->server->runtime->clock->now());
		$this->db->execute(
			'INSERT INTO social_atproto_remote_record'
			. ' (source, uri, did, collection, rkey, cid, rev, sequence, record_json, deleted,'
			. ' published_at, received_at, updated_at)'
			. " VALUES ('jetstream', :uri, :did, :collection, :rkey, 'bafyrecord', NULL, :sequence,"
			. ' :record_json, 0, NULL, :now, :now)',
			[
				'uri' => $uri,
				'did' => $did,
				'collection' => $collection,
				'rkey' => $rkey,
				'sequence' => $sequence,
				'record_json' => json_encode($body, JSON_THROW_ON_ERROR),
				'now' => $now,
			],
		);
	}
}
