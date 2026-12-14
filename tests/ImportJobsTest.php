<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * Import jobs are the resumable half of the move-in workflow: the export
 * document is validated up front, stored sealed, then applied section by
 * section with a checkpoint the worker can resume after a crash, a failure
 * or a cancel request.
 */
final class ImportJobsTest extends TestCase
{
    private TestServer $server;

    /** @var array<string, string> */
    private array $cookies;

    private string $csrf;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount('alice', 'alice@example.test', TestServer::PASSWORD, true);
        $login = $this->server->signIn('alice');
        $this->cookies = $login['cookies'];
        $this->csrf = $login['csrf'];
    }

    /**
     * @return array<string, mixed>
     */
    private function importDocument(): array
    {
        return [
            'format' => 'aloha-account-export',
            'version' => 1,
            'exported_at' => '2026-11-20T10:00:00+00:00',
            'instance' => ['url' => 'https://old.example', 'name' => 'Old instance'],
            'profile' => ['id' => 'alice-old', 'handle' => 'alice@old.example', 'actor_id' => 'https://old.example/@alice'],
            'preferences' => ['default_visibility' => 'unlisted', 'notify_follows' => false],
            'followed_hashtags' => [
                ['hashtag' => 'php', 'created_at' => '2026-11-20T10:00:00+00:00'],
                ['hashtag' => 'fediverse', 'created_at' => '2026-11-20T10:00:00+00:00'],
            ],
            'mutes' => [
                [
                    'actor_id' => 'https://mastodon.example/users/spammer',
                    'notifications' => true,
                    'created_at' => '2026-11-20T10:00:00+00:00',
                    'expires_at' => null,
                ],
            ],
            'blocks' => [
                ['actor_id' => 'https://mastodon.example/users/abuser', 'blocked_at' => '2026-11-20T10:00:00+00:00'],
            ],
            'following' => [
                [
                    'actor_id' => 'https://mastodon.example/users/friend',
                    'inbox_url' => 'https://mastodon.example/users/friend/inbox',
                    'followed_at' => '2026-11-20T10:00:00+00:00',
                    'state' => 'accepted',
                ],
            ],
            'posts' => [['id' => 'post-1', 'content' => 'hello']],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function createJob(array $payload): array
    {
        $response = $this->server->json('POST', '/api/v1/host/import/jobs', $payload, $this->cookies, $this->csrf);
        self::assertSame(202, $response->status, $response->body);
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        return $body['job'];
    }

    public function testJobLifecycleRunsToCompletion(): void
    {
        $job = $this->createJob($this->importDocument());
        self::assertSame('queued', $job['status']);
        self::assertSame(6, $job['progress']['total']);
        self::assertSame(0, $job['progress']['done']);

        $processed = $this->server->runtime->community->importJobs->runBatch();
        self::assertSame(1, $processed);

        $detail = $this->server->json(
            'GET',
            '/api/v1/host/import/jobs/' . $job['id'],
            [],
            $this->cookies,
        );
        self::assertSame(200, $detail->status, $detail->body);
        $full = json_decode($detail->body, true, 512, JSON_THROW_ON_ERROR)['job'];
        self::assertSame('completed', $full['status']);
        self::assertSame(6, $full['progress']['done']);
        self::assertArrayHasKey('report', $full);

        $byName = [];
        foreach ($full['report']['results'] as $result) {
            $byName[$result['name']] = $result;
        }
        self::assertSame('applied', $byName['followed_hashtags']['status']);
        self::assertSame('applied', $byName['following']['status']);
        self::assertSame('skipped', $byName['posts']['status']);

        // The explicit local/remote mapping is part of the report.
        self::assertSame('alice', $full['report']['target']['account_id']);
        self::assertSame('http://localhost:3000/@alice', $full['report']['target']['actor_id']);
        self::assertSame('alice-old', $full['report']['source']['local_id']);
        self::assertSame('https://old.example/@alice', $full['report']['source']['actor_id']);

        // The import actually wrote: hashtags and the re-requested follow.
        $db = $this->server->runtime->database;
        self::assertSame(2, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_followed_hashtag WHERE user_id = :id',
            ['id' => 'alice'],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_following WHERE local_user_id = :id',
            ['id' => 'alice'],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_mute WHERE user_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testDocumentIsStoredSealed(): void
    {
        $job = $this->createJob($this->importDocument());
        $sealed = $this->server->runtime->database->fetchValue(
            'SELECT document FROM account_import_job WHERE id = :id',
            ['id' => $job['id']],
        );
        self::assertIsString($sealed);
        self::assertStringNotContainsString('alice@example.test', $sealed);
        self::assertStringNotContainsString('old.example', $sealed);
    }

    public function testCreateValidatesTheArchiveAndRejectsUnknownSections(): void
    {
        $foreign = $this->server->json('POST', '/api/v1/host/import/jobs', [
            'format' => 'something-else',
            'version' => 1,
        ], $this->cookies, $this->csrf);
        self::assertSame(422, $foreign->status);

        $unknown = $this->server->json('POST', '/api/v1/host/import/jobs', [
            'export' => $this->importDocument(),
            'sections' => ['filters', 'not_a_section'],
        ], $this->cookies, $this->csrf);
        self::assertSame(422, $unknown->status);
    }

    public function testOneActiveJobPerAccount(): void
    {
        $this->createJob($this->importDocument());
        $second = $this->server->json('POST', '/api/v1/host/import/jobs', $this->importDocument(), $this->cookies, $this->csrf);
        self::assertSame(409, $second->status);
        self::assertSame('import_running', json_decode($second->body, true)['error']['code']);
    }

    public function testCancelQueuedJobAndResume(): void
    {
        $job = $this->createJob($this->importDocument());

        $cancelled = $this->server->json(
            'POST',
            '/api/v1/host/import/jobs/' . $job['id'] . '/cancel',
            [],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $cancelled->status, $cancelled->body);
        self::assertSame('cancelled', json_decode($cancelled->body, true)['job']['status']);

        // A cancelled job is never picked up by the worker.
        self::assertSame(0, $this->server->runtime->community->importJobs->runBatch());
        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM social_followed_hashtag WHERE user_id = :id',
            ['id' => 'alice'],
        ));

        $resumed = $this->server->json(
            'POST',
            '/api/v1/host/import/jobs/' . $job['id'] . '/resume',
            [],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $resumed->status, $resumed->body);
        self::assertSame('queued', json_decode($resumed->body, true)['job']['status']);

        self::assertSame(1, $this->server->runtime->community->importJobs->runBatch());
        $detail = json_decode($this->server->json(
            'GET',
            '/api/v1/host/import/jobs/' . $job['id'],
            [],
            $this->cookies,
        )->body, true)['job'];
        self::assertSame('completed', $detail['status']);
    }

    public function testResumeContinuesFromCheckpoint(): void
    {
        $job = $this->createJob($this->importDocument());

        // Simulate a worker that recorded the first sections and died before
        // the rest: checkpoint keeps finished sections, the run picks up at
        // the next pending one.
        $order = ['preferences', 'followed_hashtags', 'mutes', 'blocks', 'following', 'posts'];
        $checkpoint = [
            'order' => $order,
            'results' => [
                'preferences' => ['name' => 'preferences', 'disposition' => 'local', 'status' => 'applied', 'rows' => 2, 'skipped_rows' => 0, 'detail' => 'done earlier'],
                'followed_hashtags' => ['name' => 'followed_hashtags', 'disposition' => 'local', 'status' => 'applied', 'rows' => 2, 'skipped_rows' => 0, 'detail' => 'done earlier'],
            ],
            'source' => ['handle' => 'alice@old.example'],
            'not_transferred' => [],
        ];
        $this->server->runtime->database->execute(
            "UPDATE account_import_job SET status = 'failed', checkpoint = :checkpoint, error = 'worker_died' WHERE id = :id",
            ['checkpoint' => json_encode($checkpoint), 'id' => $job['id']],
        );

        $this->server->json('POST', '/api/v1/host/import/jobs/' . $job['id'] . '/resume', [], $this->cookies, $this->csrf);
        self::assertSame(1, $this->server->runtime->community->importJobs->runBatch());

        $detail = json_decode($this->server->json(
            'GET',
            '/api/v1/host/import/jobs/' . $job['id'],
            [],
            $this->cookies,
        )->body, true)['job'];
        self::assertSame('completed', $detail['status']);
        self::assertSame(6, $detail['progress']['done']);

        // The two checkpointed sections were not applied twice: their stored
        // results are the ones recorded before the crash.
        $names = array_column($detail['report']['results'], 'name');
        self::assertSame($order, $names);
        self::assertSame('done earlier', $detail['report']['results'][0]['detail']);

        // The checkpointed sections were not replayed, so their rows were
        // never written a second time — here the fixture faked them, leaving
        // zero hashtags while the remaining sections really ran.
        self::assertSame(0, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM social_followed_hashtag WHERE user_id = :id',
            ['id' => 'alice'],
        ));
        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM social_mute WHERE user_id = :id',
            ['id' => 'alice'],
        ));
    }

    public function testStaleRunningJobIsRequeued(): void
    {
        $job = $this->createJob($this->importDocument());

        // A worker that died mid-import leaves the row `running` forever
        // without the stale sweep; the next batch requeues and finishes it.
        $this->server->runtime->database->execute(
            "UPDATE account_import_job SET status = 'running', started_at = '2020-01-01 00:00:00',"
            . " updated_at = '2020-01-01 00:00:00' WHERE id = :id",
            ['id' => $job['id']],
        );

        self::assertSame(1, $this->server->runtime->community->importJobs->runBatch());
        $row = $this->server->runtime->database->fetchOne(
            'SELECT status FROM account_import_job WHERE id = :id',
            ['id' => $job['id']],
        );
        self::assertSame('completed', $row['status']);
    }

    public function testDisabledAccountCannotCreateOrFinishAnImport(): void
    {
        $this->server->createAccount('bob', 'bob@example.test', TestServer::PASSWORD, false);
        $bobLogin = $this->server->signIn('bob');
        $bobCookies = $bobLogin['cookies'];
        $bobCsrf = $bobLogin['csrf'];

        $job = $this->createJobFor($bobCookies, $bobCsrf, $this->importDocument());

        // Suspending the account mid-import fails the job instead of
        // writing into a disabled account. A disabled session cannot read
        // the job back over HTTP, so the row itself is the evidence.
        $this->server->runtime->accountsAuth->accounts->disable('bob', 'admin');
        self::assertSame(1, $this->server->runtime->community->importJobs->runBatch());

        $row = $this->server->runtime->database->fetchOne(
            'SELECT status, error FROM account_import_job WHERE id = :id',
            ['id' => $job['id']],
        );
        self::assertSame('failed', $row['status']);
        self::assertSame('account_unavailable', $row['error']);

        // The service itself refuses a disabled account even if a stale
        // session or a caller reaches it directly.
        $bob = $this->server->runtime->accountsAuth->accounts->find('bob');
        self::assertNotNull($bob);
        try {
            $this->server->runtime->community->importJobs->create($bob, $this->importDocument());
            self::fail('A disabled account must not queue an import.');
        } catch (\AlohaSocial\Server\Community\CommunityException $exception) {
            self::assertSame(403, $exception->status);
            self::assertSame('account_disabled', $exception->errorCode);
        }
    }

    public function testListJobsAndForeignJobIsInvisible(): void
    {
        $job = $this->createJob($this->importDocument());

        $list = $this->server->json('GET', '/api/v1/host/import/jobs', [], $this->cookies);
        self::assertSame(200, $list->status, $list->body);
        $jobs = json_decode($list->body, true)['jobs'];
        self::assertCount(1, $jobs);
        self::assertSame($job['id'], $jobs[0]['id']);

        // Another account sees neither the list entry nor the job itself.
        $this->server->createAccount('carol', 'carol@example.test', TestServer::PASSWORD, false);
        $carol = $this->server->signIn('carol');
        $foreign = $this->server->json('GET', '/api/v1/host/import/jobs/' . $job['id'], [], $carol['cookies']);
        self::assertSame(404, $foreign->status);
        $foreignCancel = $this->server->json(
            'POST',
            '/api/v1/host/import/jobs/' . $job['id'] . '/cancel',
            [],
            $carol['cookies'],
            $carol['csrf'],
        );
        self::assertSame(404, $foreignCancel->status);
    }

    public function testRollbackReversesMappedSectionWrites(): void
    {
        $post = $this->server->runtime->app->posts->create(
            new \AlohaSocial\Core\Service\CreatePost('alice', 'rollback target', \AlohaSocial\Core\Domain\Post\Visibility::Public),
        );
        $document = $this->importDocument();
        $document['favourites'] = [
            [
                'post_id' => $post->id,
                'created_at' => '2026-11-20T10:00:00+00:00',
                'post_url' => 'http://localhost:3000/api/v1/posts/' . $post->id,
            ],
        ];
        $document['drafts'] = [
            [
                'context' => 'rollback',
                'content' => 'draft to reverse',
                'content_warning' => null,
                'visibility' => 'public',
                'language' => null,
                'attachment_ids' => '[]',
                'in_reply_to_id' => null,
                'quoted_post_id' => null,
                'poll_options' => null,
                'poll_multiple' => 0,
                'poll_hide_totals' => 0,
                'poll_expires_in' => null,
                'updated_at' => '2026-11-20T10:00:00+00:00',
            ],
        ];

        $job = $this->createJob($document);
        self::assertSame(1, $this->server->runtime->community->importJobs->runBatch());

        $db = $this->server->runtime->database;
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_favourite WHERE user_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $post->id],
        ));
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM draft WHERE account_id = :id AND context = :context',
            ['id' => 'alice', 'context' => 'rollback'],
        ));

        $rollback = $this->server->json(
            'POST',
            '/api/v1/host/import/jobs/' . $job['id'] . '/rollback',
            [],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(200, $rollback->status, $rollback->body);
        $full = json_decode($rollback->body, true, 512, JSON_THROW_ON_ERROR)['job'];
        self::assertSame('completed', $full['status']);
        self::assertSame(2, $full['rollback']['undone']);
        self::assertSame(0, $full['rollback']['failed']);

        self::assertSame(0, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_favourite WHERE user_id = :id AND post_id = :post',
            ['id' => 'alice', 'post' => $post->id],
        ));
        self::assertSame(0, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM draft WHERE account_id = :id AND context = :context',
            ['id' => 'alice', 'context' => 'rollback'],
        ));
        // Local graph sections are not covered by rollback: the re-requested
        // follow and the mute stay, exactly as documented.
        self::assertSame(1, (int) $db->fetchValue(
            'SELECT COUNT(*) FROM social_following WHERE local_user_id = :id',
            ['id' => 'alice'],
        ));

        // A second rollback is refused: the recorded operations are consumed.
        $again = $this->server->json(
            'POST',
            '/api/v1/host/import/jobs/' . $job['id'] . '/rollback',
            [],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(409, $again->status);
        self::assertSame('import_already_rolled_back', json_decode($again->body, true)['error']['code']);
    }

    public function testRollbackRefusesAnUnfinishedJob(): void
    {
        $job = $this->createJob($this->importDocument());
        $response = $this->server->json(
            'POST',
            '/api/v1/host/import/jobs/' . $job['id'] . '/rollback',
            [],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(409, $response->status);
        self::assertSame('import_still_running', json_decode($response->body, true)['error']['code']);
    }

    /**
     * @param array<string, string> $cookies
     *
     * @return array<string, mixed>
     */
    private function createJobFor(array $cookies, string $csrf, array $document): array
    {
        $response = $this->server->json('POST', '/api/v1/host/import/jobs', $document, $cookies, $csrf);
        self::assertSame(202, $response->status, $response->body);

        return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['job'];
    }
}
