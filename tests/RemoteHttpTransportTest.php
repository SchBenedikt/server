<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Server\Federation\RemoteDirectoryException;
use AlohaSocial\Server\Federation\RemoteHttpTransport;
use AlohaSocial\Server\Federation\RemoteValues;
use AlohaSocial\Server\Tests\Support\FakeBoundedHttpClient;
use PHPUnit\Framework\TestCase;

final class RemoteHttpTransportTest extends TestCase
{
    public function testPeerErrorDetailIsRedactedBeforeItReachesTheCaller(): void
    {
        $http = new FakeBoundedHttpClient();
        $http->json('https://peer.example/actor', [
            'error' => 'POST https://user:hunter2@peer.example/x?token=abc123 failed',
        ], 500);
        $transport = new RemoteHttpTransport($http, new FederationTargetGuard(), new RemoteValues());

        try {
            $transport->fetchJson('https://peer.example/actor', RemoteHttpTransport::JSON_ACCEPT);
            self::fail('A 500 must surface as a RemoteDirectoryException.');
        } catch (RemoteDirectoryException $exception) {
            self::assertSame('remote_http_error', $exception->errorCode);
            self::assertStringNotContainsString('hunter2', $exception->getMessage());
            self::assertStringNotContainsString('abc123', $exception->getMessage());
            self::assertStringContainsString('peer.example/x', $exception->getMessage());
        }
    }

    public function testSignerFailureMessageIsNotReflectedToTheCaller(): void
    {
        $http = new FakeBoundedHttpClient();
        $transport = new RemoteHttpTransport(
            $http,
            new FederationTargetGuard(),
            new RemoteValues(),
            static function (): array {
                throw new \RuntimeException('signing key sekret-token unavailable');
            },
        );

        try {
            $transport->fetchJson('https://peer.example/actor', RemoteHttpTransport::JSON_ACCEPT);
            self::fail('A signer failure must surface as a RemoteDirectoryException.');
        } catch (RemoteDirectoryException $exception) {
            self::assertSame('remote_signature_failed', $exception->errorCode);
            self::assertStringNotContainsString('sekret-token', $exception->getMessage());
            self::assertSame([], $http->requests);
        }
    }
}
