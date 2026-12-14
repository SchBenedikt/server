<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Server\Recommendation\PdoRecommendationSnapshotCache;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

use function array_intersect;
use function array_values;
use function is_array;
use function is_string;
use function str_starts_with;

/**
 * The core recommendation routes served through the host assembly.
 *
 * `Application::forHost()` cannot inject the PDO snapshot cache or the
 * discoverability eligibility the host needs, so the front controller
 * dispatches these seven routes to the unchanged core handlers with a
 * host-wired `RecommendationService`. These tests exercise that path
 * end to end: seeded posts, consent, discoverability and cursor paging.
 */
final class RecommendationApiTest extends TestCase
{
    private TestServer $server;

    /** @var array<string, string> */
    private array $aliceCookies;

    /** @var array<string, string> */
    private array $bobCookies;

    private string $aliceCsrf;

    protected function setUp(): void
    {
        $this->server = new TestServer();
        $this->server->createAccount('alice', 'alice@example.test', TestServer::PASSWORD, false);
        $this->server->createAccount('bob', 'bob@example.test', TestServer::PASSWORD, false);
        $this->server->createAccount('carol', 'carol@example.test', TestServer::PASSWORD, false);

        $alice = $this->server->signIn('alice');
        $this->aliceCookies = $alice['cookies'];
        $this->aliceCsrf = $alice['csrf'];
        $this->bobCookies = $this->server->signIn('bob')['cookies'];
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(Response $response): array
    {
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string> candidate contents of the feed items
     */
    private function contents(array $body): array
    {
        $contents = [];
        foreach ($body['items'] ?? [] as $item) {
            $candidate = is_array($item) ? ($item['candidate'] ?? null) : null;
            if (is_array($candidate) && is_string($candidate['content'] ?? null)) {
                $contents[] = $candidate['content'];
            }
        }

        return $contents;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string> candidate ids of the feed items
     */
    private function candidateIds(array $body): array
    {
        $ids = [];
        foreach ($body['items'] ?? [] as $item) {
            $candidate = is_array($item) ? ($item['candidate'] ?? null) : null;
            if (is_array($candidate) && is_string($candidate['candidate_id'] ?? null)) {
                $ids[] = $candidate['candidate_id'];
            }
        }

        return $ids;
    }

    public function testFeedRequiresAuthentication(): void
    {
        $response = $this->server->send('GET', '/api/v1/recommendations');
        self::assertSame(401, $response->status);
    }

    public function testFeedReturnsSeededCandidates(): void
    {
        $this->server->runtime->app->posts->create(
            new CreatePost('bob', 'A public recommendation candidate', Visibility::Public),
        );
        $this->server->runtime->app->posts->create(
            new CreatePost('carol', 'Another public candidate', Visibility::Public),
        );
        // The reader's own posts never enter their feed.
        $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'Alice own post', Visibility::Public),
        );
        $this->server->runtime->app->posts->create(
            new CreatePost('bob', 'A followers-only post', Visibility::Followers),
        );

        $response = $this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $this->aliceCookies,
        ]);

        self::assertSame(200, $response->status, $response->body);
        $body = $this->decoded($response);
        self::assertTrue($body['enabled']);
        self::assertSame('for-you-v2', $body['algorithm_version']);
        self::assertNotEmpty($body['items']);

        foreach ($this->candidateIds($body) as $candidateId) {
            self::assertTrue(str_starts_with($candidateId, 'local:'), $candidateId);
        }

        $contents = $this->contents($body);
        self::assertContains('A public recommendation candidate', $contents);
        self::assertContains('Another public candidate', $contents);
        self::assertNotContains('Alice own post', $contents);
        self::assertNotContains('A followers-only post', $contents);
    }

    public function testPreferencesDefaultAndUpdate(): void
    {
        $initial = $this->server->send('GET', '/api/v1/recommendations/preferences', [
            'cookies' => $this->aliceCookies,
        ]);
        self::assertSame(200, $initial->status, $initial->body);
        $preference = $this->decoded($initial)['preference'];
        self::assertTrue($preference['enabled']);
        self::assertFalse($preference['behavioral_consent']);

        $updated = $this->server->json('PATCH', '/api/v1/recommendations/preferences', [
            'interests' => ['#Travel', '#photo'],
            'languages' => ['en'],
        ], $this->aliceCookies, $this->aliceCsrf);
        self::assertSame(200, $updated->status, $updated->body);
        $preference = $this->decoded($updated)['preference'];
        self::assertSame(['travel', 'photo'], $preference['interests']);
        self::assertSame(['en'], $preference['languages']);
    }

    public function testDisabledFeedAnswersEmptyPage(): void
    {
        $this->server->runtime->app->posts->create(
            new CreatePost('bob', 'A candidate behind a disabled feed', Visibility::Public),
        );

        $disabled = $this->server->json('PATCH', '/api/v1/recommendations/preferences', [
            'enabled' => false,
        ], $this->aliceCookies, $this->aliceCsrf);
        self::assertSame(200, $disabled->status, $disabled->body);

        $response = $this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $this->aliceCookies,
        ]);
        self::assertSame(200, $response->status, $response->body);
        $body = $this->decoded($response);
        self::assertFalse($body['enabled']);
        self::assertSame([], $body['items']);
        self::assertNull($body['next_cursor']);
    }

    public function testSignalsRequireExplicitConsent(): void
    {
        $this->server->runtime->app->posts->create(
            new CreatePost('bob', 'A signal candidate', Visibility::Public),
        );
        $feed = $this->decoded($this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $this->aliceCookies,
        ]));
        $candidateId = $this->candidateIds($feed)[0] ?? null;
        self::assertNotNull($candidateId);

        $denied = $this->server->json('POST', '/api/v1/recommendations/signals', [
            'candidate_id' => $candidateId,
            'kind' => 'impression',
        ], $this->aliceCookies, $this->aliceCsrf);
        self::assertSame(403, $denied->status);
        self::assertSame('recommendation_consent_required', $this->decoded($denied)['error']['code']);

        $consented = $this->server->json('PATCH', '/api/v1/recommendations/preferences', [
            'behavioral_consent' => true,
        ], $this->aliceCookies, $this->aliceCsrf);
        self::assertSame(200, $consented->status, $consented->body);

        $accepted = $this->server->json('POST', '/api/v1/recommendations/signals', [
            'candidate_id' => $candidateId,
            'kind' => 'impression',
        ], $this->aliceCookies, $this->aliceCsrf);
        self::assertSame(201, $accepted->status, $accepted->body);
    }

    public function testUndiscoverableAuthorIsExcludedForOtherReaders(): void
    {
        $this->server->runtime->app->posts->create(
            new CreatePost('bob', 'Hidden author post', Visibility::Public),
        );
        $this->server->runtime->app->posts->create(
            new CreatePost('carol', 'Discoverable author post', Visibility::Public),
        );
        // A control post Carol may see, proving her feed is not simply empty.
        $this->server->runtime->app->posts->create(
            new CreatePost('alice', 'Control post for carol', Visibility::Public),
        );

        // Bob turns "Profile discoverable" off through the host preference.
        $this->server->runtime->community->preferences->update('bob', ['discoverable' => false]);

        $aliceFeed = $this->decoded($this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $this->aliceCookies,
        ]));
        $contents = $this->contents($aliceFeed);
        self::assertNotContains('Hidden author post', $contents);
        self::assertContains('Discoverable author post', $contents);

        // A third reader must not see Bob's post either.
        $carol = $this->server->signIn('carol');
        $carolFeed = $this->decoded($this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $carol['cookies'],
        ]));
        $carolContents = $this->contents($carolFeed);
        self::assertNotContains('Hidden author post', $carolContents);
        self::assertContains('Control post for carol', $carolContents);
    }

    public function testCursorPageReadsTheSharedSnapshotCache(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->server->runtime->app->posts->create(
                new CreatePost('bob', 'Paged candidate ' . $i, Visibility::Public),
            );
        }

        $firstResponse = $this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $this->aliceCookies,
            'query' => ['limit' => '2'],
        ]);
        self::assertSame(200, $firstResponse->status, $firstResponse->body);
        $first = $this->decoded($firstResponse);
        self::assertCount(2, $first['items']);
        $cursor = $first['next_cursor'] ?? null;
        self::assertIsString($cursor);
        self::assertNotSame('', $cursor);

        // The snapshot must be durable: a fresh PDO cache instance on the
        // same database finds it, which a process-local cache could not do.
        $snapshotId = $first['snapshot_id'] ?? null;
        self::assertIsString($snapshotId);
        $cache = new PdoRecommendationSnapshotCache($this->server->runtime->database);
        $snapshot = $cache->get($snapshotId, $this->server->runtime->clock->now());
        self::assertNotNull($snapshot);
        self::assertSame('alice', $snapshot->userId);
        self::assertNotEmpty($snapshot->items);

        // A second request continues the same ranking instead of restarting.
        $secondResponse = $this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $this->aliceCookies,
            'query' => ['limit' => '2', 'cursor' => $cursor],
        ]);
        self::assertSame(200, $secondResponse->status, $secondResponse->body);
        $second = $this->decoded($secondResponse);
        self::assertSame($snapshotId, $second['snapshot_id']);
        self::assertNotEmpty($second['items']);

        self::assertSame([], array_values(array_intersect(
            $this->candidateIds($first),
            $this->candidateIds($second),
        )));
    }

    public function testExportAndResetAreOwnerScoped(): void
    {
        $export = $this->server->send('GET', '/api/v1/recommendations/export', [
            'cookies' => $this->aliceCookies,
        ]);
        self::assertSame(200, $export->status, $export->body);
        $body = $this->decoded($export);
        self::assertArrayHasKey('preferences', $body);
        self::assertArrayHasKey('feedback', $body);
        self::assertArrayHasKey('signals', $body);

        $this->server->runtime->app->posts->create(
            new CreatePost('bob', 'Feedback candidate', Visibility::Public),
        );
        $feed = $this->decoded($this->server->send('GET', '/api/v1/recommendations', [
            'cookies' => $this->aliceCookies,
        ]));
        $candidateId = $this->candidateIds($feed)[0] ?? null;
        self::assertNotNull($candidateId);

        $feedback = $this->server->json('POST', '/api/v1/recommendations/feedback', [
            'candidate_id' => $candidateId,
            'action' => 'more',
        ], $this->aliceCookies, $this->aliceCsrf);
        self::assertSame(200, $feedback->status, $feedback->body);

        // Bob cannot see Alice's feedback.
        $bobExport = $this->decoded($this->server->send('GET', '/api/v1/recommendations/export', [
            'cookies' => $this->bobCookies,
        ]));
        self::assertSame([], $bobExport['feedback']);

        $reset = $this->server->send('DELETE', '/api/v1/recommendations/data', [
            'cookies' => $this->aliceCookies,
            'headers' => ['X-CSRF-Token' => $this->aliceCsrf],
        ]);
        self::assertSame(204, $reset->status);

        $after = $this->decoded($this->server->send('GET', '/api/v1/recommendations/export', [
            'cookies' => $this->aliceCookies,
        ]));
        self::assertSame([], $after['feedback']);
        self::assertSame([], $after['signals']);
    }
}
