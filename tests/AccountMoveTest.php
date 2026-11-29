<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Server\Tests\Support\FakeBoundedHttpClient;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The outbound half of the move workflow: status reads and starting an
 * ActivityPub account move are core kernel routes, exercised here through
 * the real front controller with a faked remote actor fetch.
 */
final class AccountMoveTest extends TestCase
{
    private const TARGET_ACTOR = 'https://new.example/@bob';

    private TestServer $server;

    private FakeBoundedHttpClient $http;

    /** @var array<string, string> */
    private array $cookies;

    private string $csrf;

    protected function setUp(): void
    {
        $this->http = new FakeBoundedHttpClient();
        $this->server = new TestServer([], $this->http, new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'new.example' ? ['8.8.8.8'] : [];
            }
        });
        $this->server->createAccount('alice', 'alice@example.test', TestServer::PASSWORD, true);
        $login = $this->server->signIn('alice');
        $this->cookies = $login['cookies'];
        $this->csrf = $login['csrf'];
    }

    /**
     * Registers the reciprocating target actor document the move handshake
     * requires: the target must advertise the origin in `alsoKnownAs`.
     */
    private function stubTargetActor(): void
    {
        $this->http->json(self::TARGET_ACTOR, [
            'id' => self::TARGET_ACTOR,
            'type' => 'Person',
            'preferredUsername' => 'bob',
            'inbox' => 'https://new.example/@bob/inbox',
            'publicKey' => [
                'id' => self::TARGET_ACTOR . '#main-key',
                'publicKeyPem' => RsaKeyPair::generate()->publicKeyPem(),
            ],
            'alsoKnownAs' => ['http://localhost:3000/@alice'],
        ]);
    }

    public function testMoveStatusRequiresAuthentication(): void
    {
        $response = $this->server->send('GET', '/api/v1/accounts/me/move');
        self::assertSame(401, $response->status);
    }

    public function testMoveStatusIsNullBeforeAnyMove(): void
    {
        $response = $this->server->json('GET', '/api/v1/accounts/me/move', [], $this->cookies);
        self::assertSame(200, $response->status, $response->body);
        self::assertNull(json_decode($response->body, true)['move']);
    }

    public function testStartMoveRejectsInvalidTargets(): void
    {
        $missing = $this->server->json('POST', '/api/v1/accounts/me/move', [], $this->cookies, $this->csrf);
        self::assertSame(422, $missing->status);

        $insecure = $this->server->json(
            'POST',
            '/api/v1/accounts/me/move',
            ['target_actor_id' => 'http://new.example/@bob'],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(422, $insecure->status);
        self::assertSame('invalid_target', json_decode($insecure->body, true)['error']['code']);

        $self = $this->server->json(
            'POST',
            '/api/v1/accounts/me/move',
            ['target_actor_id' => 'http://localhost:3000/@alice'],
            $this->cookies,
            $this->csrf,
        );
        // The origin actor id is http on this test instance, so it fails the
        // https target check before any fetch.
        self::assertSame(422, $self->status);
        self::assertSame('invalid_target', json_decode($self->body, true)['error']['code']);
    }

    public function testStartMoveQueuesTheHandshakeAndStatusReportsIt(): void
    {
        $this->stubTargetActor();

        $response = $this->server->json(
            'POST',
            '/api/v1/accounts/me/move',
            ['target_actor_id' => self::TARGET_ACTOR],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(202, $response->status, $response->body);
        $move = json_decode($response->body, true)['move'];
        self::assertSame(self::TARGET_ACTOR, $move['target_actor_id']);
        self::assertSame('outbound', $move['direction']);

        // The target actor document was fetched once; the move row is stored
        // and any follower deliveries are queued jobs, not sent in-request.
        self::assertContains(self::TARGET_ACTOR, $this->http->requests);
        self::assertSame(1, (int) $this->server->runtime->database->fetchValue(
            'SELECT COUNT(*) FROM social_account_move WHERE target_actor_id = :target',
            ['target' => self::TARGET_ACTOR],
        ));

        $status = $this->server->json('GET', '/api/v1/accounts/me/move', [], $this->cookies);
        self::assertSame(200, $status->status, $status->body);
        $reported = json_decode($status->body, true)['move'];
        self::assertSame(self::TARGET_ACTOR, $reported['target_actor_id']);
        self::assertSame($move['event_id'], $reported['event_id']);

        // A second start for the same target replays the stored move.
        $again = $this->server->json(
            'POST',
            '/api/v1/accounts/me/move',
            ['target_actor_id' => self::TARGET_ACTOR],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(202, $again->status, $again->body);
    }

    public function testStartMoveRejectsANonReciprocatingTarget(): void
    {
        // The actor document exists but does not advertise the origin in
        // alsoKnownAs, so the handshake must refuse before any state is kept.
        $this->http->json(self::TARGET_ACTOR, [
            'id' => self::TARGET_ACTOR,
            'type' => 'Person',
            'inbox' => 'https://new.example/@bob/inbox',
            'publicKey' => [
                'id' => self::TARGET_ACTOR . '#main-key',
                'publicKeyPem' => RsaKeyPair::generate()->publicKeyPem(),
            ],
            'alsoKnownAs' => [],
        ]);

        $response = $this->server->json(
            'POST',
            '/api/v1/accounts/me/move',
            ['target_actor_id' => self::TARGET_ACTOR],
            $this->cookies,
            $this->csrf,
        );
        self::assertSame(422, $response->status, $response->body);
        self::assertSame('move_not_reciprocated', json_decode($response->body, true)['error']['code']);

        $status = $this->server->json('GET', '/api/v1/accounts/me/move', [], $this->cookies);
        self::assertNull(json_decode($status->body, true)['move']);
    }
}
