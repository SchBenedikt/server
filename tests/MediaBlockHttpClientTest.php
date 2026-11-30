<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Server\Admin\MediaBlockHttpClient;
use AlohaSocial\Server\Admin\MediaBlocks;
use AlohaSocial\Server\Tests\Support\FakeBoundedHttpClient;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class MediaBlockHttpClientTest extends TestCase
{
    /** Mirrors RemoteMediaFetcher::ACCEPT in the pinned core. */
    private const MEDIA_ACCEPT = 'image/jpeg, image/png, image/webp, image/gif,'
        . ' video/mp4, video/webm, audio/mpeg, audio/mp4, audio/ogg, audio/wav';

    private function client(TestServer $server, FakeBoundedHttpClient $inner): MediaBlockHttpClient
    {
        return new MediaBlockHttpClient($inner, new MediaBlocks($server->runtime->database));
    }

    public function testMediaFetchToBlockedHostIsRefused(): void
    {
        $server = new TestServer();
        $blocks = new MediaBlocks($server->runtime->database);
        $blocks->add('media.example', null, 'admin', '2026-11-30T00:00:00Z');

        $inner = new FakeBoundedHttpClient();
        $client = $this->client($server, $inner);

        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('media block list');
        $client->requestBounded(
            'GET',
            'https://media.example/files/pic.jpg',
            ['Accept' => self::MEDIA_ACCEPT],
        );
    }

    public function testBlockedHostStillServesFederationTraffic(): void
    {
        $server = new TestServer();
        $blocks = new MediaBlocks($server->runtime->database);
        $blocks->add('media.example', null, 'admin', '2026-11-30T00:00:00Z');

        $inner = new FakeBoundedHttpClient();
        $client = $this->client($server, $inner);

        // Actor resolution and thread fetches use different Accept headers.
        $client->requestBounded(
            'GET',
            'https://media.example/users/alice',
            ['Accept' => 'application/activity+json, application/ld+json'],
        );
        // Link previews negotiate HTML, not media bytes.
        $client->requestBounded(
            'GET',
            'https://media.example/page',
            ['Accept' => 'text/html,application/xhtml+xml'],
        );
        // Plain requests are never media fetches.
        $client->request('GET', 'https://media.example/anything');

        self::assertCount(3, $inner->requests);
    }

    public function testUnblockedAndLocalHostsPassThrough(): void
    {
        $server = new TestServer();
        $blocks = new MediaBlocks($server->runtime->database);
        $blocks->add('media.example', null, 'admin', '2026-11-30T00:00:00Z');

        $inner = new FakeBoundedHttpClient();
        $client = $this->client($server, $inner);

        $client->requestBounded(
            'GET',
            'https://cdn.other.example/pic.png',
            ['Accept' => self::MEDIA_ACCEPT],
        );
        // A blocked host embedded in a path or query is not the fetch target.
        $client->requestBounded(
            'GET',
            'https://cdn.other.example/redir?to=media.example',
            ['Accept' => self::MEDIA_ACCEPT],
        );

        self::assertCount(2, $inner->requests);
    }

    public function testNonGetRequestsAreNotMediaFetches(): void
    {
        $server = new TestServer();
        $blocks = new MediaBlocks($server->runtime->database);
        $blocks->add('media.example', null, 'admin', '2026-11-30T00:00:00Z');

        $inner = new FakeBoundedHttpClient();
        $client = $this->client($server, $inner);

        $client->requestBounded(
            'POST',
            'https://media.example/inbox',
            ['Accept' => self::MEDIA_ACCEPT],
            '{}',
        );

        self::assertCount(1, $inner->requests);
    }
}
