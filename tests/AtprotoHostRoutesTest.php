<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Http\ResponseLimitExceededException;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function parse_str;
use function rtrim;
use function str_contains;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * Fake AppView/PDS transport for the host-level AT Protocol routes.
 *
 * The fake answers only the endpoints the labeler, search and connection
 * handshake use, so an unexpected outbound request fails visibly instead of
 * silently reaching the network.
 */
final class FakeAtprotoHostHttpClient implements BoundedHttpClient
{
    /** @var list<string> */
    public array $requests = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $searchPages = [];

    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
    ): HttpResponse {
        $this->requests[] = $url;

        if (str_contains($url, 'com.atproto.identity.resolveHandle')) {
            return $this->json(['did' => 'did:plc:alice123']);
        }

        if (str_starts_with($url, 'https://plc.directory/')) {
            return $this->json([
                'id' => 'did:plc:alice123',
                'service' => [[
                    'id' => '#atproto_pds',
                    'type' => 'AtprotoPersonalDataServer',
                    'serviceEndpoint' => 'https://pds.example.test',
                ]],
            ]);
        }

        if (str_contains($url, 'com.atproto.server.createSession')) {
            return $this->json([
                'did' => 'did:plc:alice123',
                'handle' => 'alice.bsky.social',
                'accessJwt' => $this->jwt('access', time() + 3600),
                'refreshJwt' => $this->jwt('refresh', time() + 86400),
            ]);
        }

        if (str_contains($url, 'app.bsky.feed.searchPosts')) {
            $parts = parse_url($url);
            $query = [];
            if (is_array($parts) && is_string($parts['query'] ?? null)) {
                parse_str($parts['query'], $query);
            }
            $q = is_string($query['q'] ?? null) ? $query['q'] : '';

            return $this->json([
                'posts' => $this->searchPages[$q] ?? [],
                'cursor' => 'page-2',
            ]);
        }

        return new HttpResponse(404, ['content-type' => 'text/plain'], 'not found');
    }

    public function requestBounded(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
        int $maxBytes = 1_048_576,
        array $resolvedIps = [],
    ): HttpResponse {
        $response = $this->request($method, $url, $headers, $body, $timeoutSeconds);
        if (strlen($response->body) > $maxBytes) {
            throw new ResponseLimitExceededException('The fake response exceeded the test limit.');
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): HttpResponse
    {
        return new HttpResponse(
            200,
            ['content-type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }

    private function jwt(string $label, int $expiresAt): string
    {
        $encode = static fn (array $value): string => rtrim(strtr(base64_encode(
            json_encode($value, JSON_THROW_ON_ERROR),
        ), '+/', '-_'), '=');

        return $encode(['alg' => 'none']) . '.' . $encode(['sub' => $label, 'exp' => $expiresAt]) . '.signature';
    }
}

/**
 * The host exposes the core AT Protocol routes on the real HTTP stack.
 *
 * Core owns the labeler policy, the moderated search and the checkpointed PDS
 * migration state machine; the standalone host must resolve the member's
 * linked identity and pass the request through with its session.
 */
final class AtprotoHostRoutesTest extends TestCase
{
    /** @var array{server: TestServer, http: FakeAtprotoHostHttpClient} */
    private array $fixture;

    protected function setUp(): void
    {
        $http = new FakeAtprotoHostHttpClient();
        $server = new TestServer([], $http, new class implements HostResolver {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'public.api.bsky.app' => ['8.8.8.8'],
                    'plc.directory' => ['1.1.1.1'],
                    'pds.example.test' => ['9.9.9.9'],
                    default => [],
                };
            }
        });
        $server->createAccount('alice', 'alice@example.test');
        $server->createAccount('bob', 'bob@example.test');
        $this->fixture = ['server' => $server, 'http' => $http];
    }

    public function testMigrationRoutesAreWiredThroughTheHostWhenThePdsIsOff(): void
    {
        $server = $this->fixture['server'];
        $alice = $server->signIn('alice');

        $list = $server->json('GET', '/api/v1/atproto/migrations', [], $alice['cookies']);
        self::assertSame(503, $list->status, $list->body);
        self::assertStringContainsString('atproto_migrations_not_configured', $list->body);

        $moveIn = $server->json('POST', '/api/v1/atproto/migrations/move-in', [
            'did' => 'did:plc:abcdefghijklmnopqrstuvwx',
            'handle' => 'newuser.social.example',
            'peer' => 'https://source.example',
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(503, $moveIn->status, $moveIn->body);
    }

    public function testMigrationRoutesAreWiredThroughTheHostWhenThePdsIsOn(): void
    {
        $server = new TestServer([
            'atproto_pds' => true,
            'atproto_pds_url' => 'https://social.example',
            'atproto_pds_handle_domain' => 'social.example',
            'atproto_plc_url' => 'https://plc.example',
        ]);
        $server->createAccount('alice', 'alice@example.test');
        $server->createAccount('bob', 'bob@example.test');
        $alice = $server->signIn('alice');
        $bob = $server->signIn('bob');

        $empty = $server->json('GET', '/api/v1/atproto/migrations', [], $alice['cookies']);
        self::assertSame(200, $empty->status, $empty->body);
        self::assertSame([], json_decode($empty->body, true, 512, JSON_THROW_ON_ERROR)['migrations']);

        $created = $server->json('POST', '/api/v1/atproto/migrations/move-in', [
            'did' => 'did:plc:abcdefghijklmnopqrstuvwx',
            'handle' => 'newuser.social.example',
            'peer' => 'https://source.example',
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(201, $created->status, $created->body);
        $migration = json_decode($created->body, true, 512, JSON_THROW_ON_ERROR)['migration'];
        self::assertSame('move_in', $migration['direction']);
        self::assertSame('awaiting_confirmation', $migration['state']);
        $id = (string) $migration['id'];

        $shown = $server->json('GET', '/api/v1/atproto/migrations/' . $id, [], $alice['cookies']);
        self::assertSame(200, $shown->status, $shown->body);

        // A foreign account cannot read or cancel the migration.
        $foreign = $server->json('GET', '/api/v1/atproto/migrations/' . $id, [], $bob['cookies']);
        self::assertSame(404, $foreign->status, $foreign->body);

        $list = $server->json('GET', '/api/v1/atproto/migrations', [], $alice['cookies']);
        self::assertCount(1, json_decode($list->body, true, 512, JSON_THROW_ON_ERROR)['migrations']);

        $cancelled = $server->json('POST', '/api/v1/atproto/migrations/' . $id . '/cancel', [], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $cancelled->status, $cancelled->body);
        self::assertSame('cancelled', json_decode($cancelled->body, true, 512, JSON_THROW_ON_ERROR)['migration']['state']);

        // Move-out for an account without a repository fails with the core's
        // stable validation error, proving the route reaches the service.
        $moveOut = $server->json('POST', '/api/v1/atproto/migrations/move-out', [], $alice['cookies'], $alice['csrf']);
        self::assertSame(400, $moveOut->status, $moveOut->body);
        self::assertStringContainsString('invalid_migration_request', $moveOut->body);
    }

    public function testLabelerAndSearchRoutesRequireALinkedIdentity(): void
    {
        $server = $this->fixture['server'];
        $alice = $server->signIn('alice');

        $labelers = $server->json('GET', '/api/v1/atproto/labelers', [], $alice['cookies']);
        self::assertSame(409, $labelers->status, $labelers->body);
        self::assertStringContainsString('atproto_account_not_connected', $labelers->body);

        $withQuery = $server->send('GET', '/api/v1/atproto/search', [
            'query' => ['q' => 'hello'],
            'cookies' => $alice['cookies'],
        ]);
        self::assertSame(409, $withQuery->status, $withQuery->body);
        self::assertStringContainsString('atproto_account_not_connected', $withQuery->body);
    }

    public function testHostModerationPolicyFiltersBlockedAtprotoAuthorsThroughSearch(): void
    {
        $server = $this->fixture['server'];
        $http = $this->fixture['http'];
        $alice = $server->signIn('alice');
        $server->runtime->federation->blueskyAccounts->connect(
            'alice',
            'alice.bsky.social',
            'abcd-efgh-ijkl-mnop',
        );
        $now = Time::format($server->runtime->clock->now());
        $server->runtime->database->execute(
            'INSERT INTO social_moderation_action'
            . ' (id, kind, target, moderator_id, note, created_at)'
            . " VALUES ('mod-blocked-did', 'suspend_actor', 'did:plc:blocked', 'admin', NULL, :now)",
            ['now' => $now],
        );
        $server->runtime->database->execute(
            'INSERT INTO social_moderation_action'
            . ' (id, kind, target, moderator_id, note, created_at)'
            . " VALUES ('mod-blocked-web', 'block_domain', 'blocked.example', 'admin', NULL, :now)",
            ['now' => $now],
        );
        $http->searchPages['moderated'] = [
            [
                'uri' => 'at://did:plc:blocked/app.bsky.feed.post/1',
                'cid' => 'bafy-blocked',
                'author' => ['did' => 'did:plc:blocked', 'handle' => 'blocked.bsky.social'],
                'text' => 'suspended author',
                'createdAt' => '2026-12-01T10:00:00Z',
            ],
            [
                'uri' => 'at://did:web:blocked.example/app.bsky.feed.post/2',
                'cid' => 'bafy-web',
                'author' => ['did' => 'did:web:blocked.example', 'handle' => 'web.blocked.example'],
                'text' => 'blocked domain',
                'createdAt' => '2026-12-01T10:01:00Z',
            ],
            [
                'uri' => 'at://did:plc:allowed/app.bsky.feed.post/3',
                'cid' => 'bafy-allowed',
                'author' => ['did' => 'did:plc:allowed', 'handle' => 'allowed.bsky.social'],
                'text' => 'allowed author',
                'createdAt' => '2026-12-01T10:02:00Z',
            ],
        ];

        $search = $server->send('GET', '/api/v1/atproto/search', [
            'query' => ['q' => 'moderated'],
            'cookies' => $alice['cookies'],
        ]);
        self::assertSame(200, $search->status, $search->body);
        $body = json_decode($search->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $body['posts']);
        self::assertSame('allowed author', $body['posts'][0]['text']);
    }

    public function testLabelerPreferencesFilterSearchResultsThroughTheHost(): void
    {
        $server = $this->fixture['server'];
        $http = $this->fixture['http'];
        $alice = $server->signIn('alice');

        $status = $server->runtime->federation->blueskyAccounts->connect(
            'alice',
            'alice.bsky.social',
            'abcd-efgh-ijkl-mnop',
        );
        self::assertTrue($status['connected']);

        $http->searchPages['hello'] = [
            [
                'uri' => 'at://did:plc:bob/app.bsky.feed.post/1',
                'cid' => 'bafy1',
                'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.bsky.social'],
                'text' => 'hidden by label',
                'createdAt' => '2026-12-01T10:00:00Z',
                'indexedAt' => '2026-12-01T10:00:01Z',
                'labels' => [[
                    'val' => 'spam',
                    'src' => 'did:plc:labeler',
                    'neg' => false,
                ]],
            ],
            [
                'uri' => 'at://did:plc:bob/app.bsky.feed.post/2',
                'cid' => 'bafy2',
                'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.bsky.social'],
                'text' => 'visible result',
                'createdAt' => '2026-12-01T10:01:00Z',
                'indexedAt' => '2026-12-01T10:01:01Z',
            ],
        ];

        $subscribed = $server->json('POST', '/api/v1/atproto/labelers', [
            'labeler_did' => 'did:plc:labeler',
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(201, $subscribed->status, $subscribed->body);

        $preference = $server->json('PUT', '/api/v1/atproto/label-preferences', [
            'label' => 'spam',
            'action' => 'hide',
        ], $alice['cookies'], $alice['csrf']);
        self::assertSame(200, $preference->status, $preference->body);
        self::assertSame('hide', json_decode($preference->body, true, 512, JSON_THROW_ON_ERROR)['preference']['action']);

        $listed = $server->json('GET', '/api/v1/atproto/labelers', [], $alice['cookies']);
        self::assertSame(200, $listed->status, $listed->body);
        self::assertCount(1, json_decode($listed->body, true, 512, JSON_THROW_ON_ERROR)['labelers']);

        $search = $server->send('GET', '/api/v1/atproto/search', [
            'query' => ['q' => 'hello'],
            'cookies' => $alice['cookies'],
        ]);
        self::assertSame(200, $search->status, $search->body);
        $body = json_decode($search->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $body['posts']);
        self::assertSame('visible result', $body['posts'][0]['text']);
        self::assertSame('page-2', $body['cursor']);
        $searched = false;
        foreach ($http->requests as $url) {
            if (str_contains($url, 'app.bsky.feed.searchPosts')) {
                $searched = true;
                break;
            }
        }
        self::assertTrue($searched);
    }
}
