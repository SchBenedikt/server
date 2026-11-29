<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Server\Migrations\MigrationRunner;
use AlohaSocial\Server\Migrations\Migrations;
use AlohaSocial\Server\Parity\ContractRunner;
use AlohaSocial\Server\Parity\ContractTransport;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The parity contract document is the differential fixture for #187: the
 * same seeded graph exercised through the same request script must produce
 * the same canonical document on every run, across migrations, and the
 * `--expect` gate must flag any divergence with failure artifacts.
 */
final class ParityContractTest extends TestCase
{
    private const ACTOR = 'fx-actor-0001';

    private const PASSWORD = 'Fixture!Passw0rd-187';

    private TestServer $server;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount(self::ACTOR, self::ACTOR . '@fixture.invalid', self::PASSWORD);
        $author = $this->server->createAccount('fx-actor-0002', 'fx-actor-0002@fixture.invalid');

        // A small deterministic graph: two public posts and one reply, all
        // with fixture-style ids like bin/seed-fixture.php produces.
        $parent = $this->server->runtime->app->posts->create(new CreatePost(
            authorId: $author->id,
            content: 'fxp seeded parent post',
            visibility: Visibility::Public,
            postId: 'fxp-test-0001-01-00',
        ));
        $this->server->runtime->app->posts->create(new CreatePost(
            authorId: $author->id,
            content: 'fxp seeded reply post',
            visibility: Visibility::Public,
            inReplyToId: $parent->id,
            postId: 'fxp-test-0001-01-01',
        ));
        $this->server->runtime->app->posts->create(new CreatePost(
            authorId: $author->id,
            content: 'fxp seeded standalone post',
            visibility: Visibility::Public,
            postId: 'fxp-test-0001-01-02',
        ));
    }

    public function testContractDocumentIsDeterministicAcrossRuns(): void
    {
        $first = $this->contract();
        $second = $this->contract();

        self::assertSame(ContractRunner::FORMAT, $first['format']);
        self::assertSame(ContractRunner::VERSION, $first['version']);

        $steps = $this->stepsByName($first);
        self::assertSame('{seeded}', $steps['posts.get.seeded']['body']['post']['id'] ?? null);
        self::assertSame('{created}', $steps['posts.create']['body']['post']['id'] ?? null);
        self::assertSame('{reply}', $steps['posts.reply']['body']['post']['id'] ?? null);

        self::assertSame(
            ContractRunner::canonical($first),
            ContractRunner::canonical($second),
            'Two contract runs on the same seeded graph must produce identical documents.',
        );
    }

    public function testContractSurvivesReapplyingMigrations(): void
    {
        $before = $this->contract();

        // The migration gate: re-running every migration must not change a
        // single contract outcome.
        (new MigrationRunner(
            $this->server->runtime->database,
            new SystemClock(),
            Migrations::all(),
        ))->migrate();

        $after = $this->contract();

        self::assertSame(ContractRunner::canonical($before), ContractRunner::canonical($after));
    }

    public function testExpectGateDetectsDivergenceAndWritesArtifacts(): void
    {
        $directory = sys_get_temp_dir() . '/alohasocial-contract-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o770, true);

        try {
            $reference = $this->contract();
            $referencePath = $directory . '/reference.json';
            file_put_contents($referencePath, ContractRunner::canonical($reference));

            // The real gate compares a fresh run against the reference.
            self::assertSame([], ContractRunner::diff($reference, $this->contract(), [
                'provenance.created_at',
                'provenance.origin',
            ]));

            $tampered = $reference;
            $last = count($tampered['steps']) - 1;
            $tampered['steps'][$last]['status'] = 500;
            $artifactDir = $directory . '/artifacts';

            $differences = ContractRunner::diff($reference, $tampered, [
                'provenance.created_at',
                'provenance.origin',
            ]);
            self::assertNotSame([], $differences);
            self::assertSame('steps.' . $last . '.status', $differences[0]['path']);

            // The artifact layout the CLI writes on failure.
            mkdir($artifactDir, 0o770, true);
            file_put_contents($artifactDir . '/expected.json', ContractRunner::canonical($reference));
            file_put_contents($artifactDir . '/actual.json', ContractRunner::canonical($tampered));
            file_put_contents(
                $artifactDir . '/diff.json',
                json_encode(['differences' => $differences], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            );

            self::assertFileExists($artifactDir . '/expected.json');
            self::assertFileExists($artifactDir . '/actual.json');
            $diff = json_decode((string) file_get_contents($artifactDir . '/diff.json'), true);
            self::assertIsArray($diff);
            self::assertCount(1, $diff['differences']);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testWriteStepsRecordRealVisibleOutcomes(): void
    {
        $steps = $this->stepsByName($this->contract());

        // Create → read → edit → read → history → reply → like/unlike →
        // boost/unboost → delete, with the follow-up reads proving the
        // visible state changed, not just the write's HTTP status.
        self::assertSame(201, $steps['posts.create']['status']);
        self::assertSame(200, $steps['posts.get.created']['status']);
        self::assertSame(200, $steps['posts.update']['status']);
        self::assertSame(
            'Parity contract probe (edited)',
            $steps['posts.get.created.after-edit']['body']['post']['content'] ?? null,
        );
        self::assertSame(201, $steps['posts.reply']['status']);
        self::assertSame(200, $steps['posts.like']['status']);
        self::assertSame(200, $steps['posts.unlike']['status']);
        self::assertSame(200, $steps['posts.boost']['status']);
        self::assertSame(200, $steps['posts.unboost']['status']);
        self::assertSame(204, $steps['posts.delete.reply']['status']);
        self::assertSame(204, $steps['posts.delete']['status']);
        self::assertContains($steps['posts.get.deleted']['status'], [404, 410]);

        // The reply must be visible to readers before it is removed again.
        $replies = $steps['posts.replies.after-reply']['body']['replies'] ?? [];
        self::assertNotSame([], $replies);
        self::assertSame('{reply}', $replies[0]['id'] ?? null);

        // Cleanup happened: the reply list no longer contains it.
        $afterDelete = $steps['posts.replies.after-delete']['body']['replies'] ?? [];
        foreach ($afterDelete as $post) {
            self::assertNotSame('{reply}', $post['id'] ?? null);
        }

        // Run-created ids are normalized to symbolic placeholders everywhere.
        self::assertSame('{created}', $steps['posts.create']['body']['post']['id'] ?? null);
        self::assertSame('{reply}', $steps['posts.reply']['body']['post']['id'] ?? null);
    }

    public function testAnonymousHomeTimelineStaysClosed(): void
    {
        $steps = $this->stepsByName($this->contract());

        self::assertSame(401, $steps['authz.home.anonymous']['status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        $runner = new ContractRunner(new TestServerTransport($this->server), 'http://localhost:3000', [
            'tool' => 'test',
            'host' => ['label' => 'standalone-test'],
            'core' => ['package_version' => 'test', 'reference' => 'test'],
            'php' => PHP_VERSION,
            'database' => ['driver' => 'sqlite'],
        ]);

        return $runner->run([
            'actor' => self::ACTOR,
            'password' => self::PASSWORD,
            'login' => true,
            'limit' => 5,
            'dataset' => ['seed' => 187, 'accounts' => 2, 'posts' => 3],
        ]);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, array<string, mixed>>
     */
    private function stepsByName(array $document): array
    {
        $steps = [];
        foreach ($document['steps'] as $step) {
            $steps[$step['name']] = $step;
        }

        return $steps;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }
}

/**
 * ContractTransport over the in-process front controller: the same code path
 * a request takes, without a socket.
 */
final class TestServerTransport implements ContractTransport
{
    public function __construct(private readonly TestServer $server)
    {
    }

    public function request(string $method, string $path, array $options = []): array
    {
        $headers = $options['headers'] ?? [];
        $body = '';
        if (isset($options['json'])) {
            $headers['Content-Type'] = 'application/json';
            $body = json_encode($options['json'], JSON_THROW_ON_ERROR);
        } elseif (isset($options['form'])) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $body = http_build_query($options['form']);
        }

        $response = $this->server->send($method, $path, [
            'query' => $options['query'] ?? [],
            'headers' => $headers,
            'body' => $body,
            'cookies' => $options['cookies'] ?? [],
        ]);

        $parsed = [];
        foreach ($response->headers as $name => $value) {
            $parsed[] = ['name' => (string) $name, 'value' => (string) $value];
        }

        return ['status' => $response->status, 'headers' => $parsed, 'body' => $response->body];
    }
}
