<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class MediaStoriesTest extends TestCase
{
    private const PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function testMediaStoryLifecycle(): void
    {
        $server = new TestServer();
        $server->createAccount();
        $session = $server->signIn();

        $png = base64_decode(self::PIXEL_PNG, true);
        self::assertIsString($png);

        $upload = $server->send('POST', '/api/v1/media', [
            'cookies' => $session['cookies'],
            'headers' => [
                'Content-Type' => $this->multipartContentType(),
                'X-CSRF-Token' => $session['csrf'],
            ],
            'body' => $this->multipartBody($png),
        ]);
        self::assertSame(201, $upload->status, $upload->body);

        /** @var array{attachment: array{id: string}} $uploadBody */
        $uploadBody = json_decode($upload->body, true, 512, JSON_THROW_ON_ERROR);
        $attachmentId = $uploadBody['attachment']['id'];

        $created = $server->json('POST', '/api/v1/stories', [
            'attachment_id' => $attachmentId,
            'caption' => 'A federated story',
        ], $session['cookies'], $session['csrf']);
        self::assertSame(201, $created->status, $created->body);

        /** @var array{story: array{id: string, media: array{url: string, kind: string}}} $storyBody */
        $storyBody = json_decode($created->body, true, 512, JSON_THROW_ON_ERROR);
        $storyId = $storyBody['story']['id'];
        self::assertNotSame('', $storyId);
        self::assertSame('image', $storyBody['story']['media']['kind']);
        self::assertSame('/api/v1/stories/' . $storyId . '/media', $storyBody['story']['media']['url']);

        $feed = $server->json('GET', '/api/v1/stories', [], $session['cookies']);
        self::assertSame(200, $feed->status, $feed->body);
        self::assertStringContainsString($storyId, $feed->body);

        $media = $server->send('GET', '/api/v1/stories/' . $storyId . '/media', [
            'cookies' => $session['cookies'],
        ]);
        self::assertSame(200, $media->status, $media->body);
        self::assertSame($png, $media->body);

        $view = $server->json('POST', '/api/v1/stories/' . $storyId . '/views', [], $session['cookies'], $session['csrf']);
        self::assertContains($view->status, [200, 204], $view->body);

        // The expiry job is queued at the story's expiry, and a follower
        // fan-out would enqueue federation deliveries for remote followers.
        $jobs = $server->runtime->database->fetchAll(
            "SELECT type, payload FROM social_job WHERE type IN ('story.expire', 'federation.deliver')",
        );
        $types = array_map(static fn (array $row): string => (string) $row['type'], $jobs);
        self::assertContains('story.expire', $types);

        $deleted = $server->json('DELETE', '/api/v1/stories/' . $storyId, [], $session['cookies'], $session['csrf']);
        self::assertSame(204, $deleted->status, $deleted->body);

        $gone = $server->send('GET', '/api/v1/stories/' . $storyId . '/media', [
            'cookies' => $session['cookies'],
        ]);
        self::assertSame(404, $gone->status, $gone->body);
    }

    public function testHostTextStoriesStayOutOfTheFederatedFeed(): void
    {
        $server = new TestServer();
        $server->createAccount();
        $session = $server->signIn();

        $created = $server->json('POST', '/api/v1/host/stories', [
            'content' => 'Just a text story',
            'background' => 'ocean',
        ], $session['cookies'], $session['csrf']);
        self::assertSame(201, $created->status, $created->body);

        /** @var array{story: array{id: string}} $storyBody */
        $storyBody = json_decode($created->body, true, 512, JSON_THROW_ON_ERROR);
        $textStoryId = $storyBody['story']['id'];

        $feed = $server->json('GET', '/api/v1/stories', [], $session['cookies']);
        self::assertSame(200, $feed->status, $feed->body);
        self::assertStringNotContainsString($textStoryId, $feed->body);
        self::assertStringNotContainsString('host-story:', $feed->body);

        // The host surface still serves it.
        $hostFeed = $server->json('GET', '/api/v1/host/stories', [], $session['cookies']);
        self::assertSame(200, $hostFeed->status, $hostFeed->body);
        self::assertStringContainsString($textStoryId, $hostFeed->body);
    }

    public function testStoryReactionsRepliesAndUnreact(): void
    {
        $server = new TestServer();
        $server->createAccount();
        $session = $server->signIn();
        $storyId = $this->createMediaStory($server, $session);

        $react = $server->json('POST', '/api/v1/stories/' . $storyId . '/reactions', [
            'emoji' => '❤️',
        ], $session['cookies'], $session['csrf']);
        self::assertSame(201, $react->status, $react->body);

        $reactions = $server->json('GET', '/api/v1/stories/' . $storyId . '/reactions', [], $session['cookies']);
        self::assertSame(200, $reactions->status, $reactions->body);
        self::assertStringContainsString('❤️', $reactions->body);

        $unreact = $server->json(
            'DELETE',
            '/api/v1/stories/' . $storyId . '/reactions/' . rawurlencode('❤️'),
            [],
            $session['cookies'],
            $session['csrf'],
        );
        self::assertSame(204, $unreact->status, $unreact->body);

        $reactions = $server->json('GET', '/api/v1/stories/' . $storyId . '/reactions', [], $session['cookies']);
        self::assertStringNotContainsString('❤️', $reactions->body);

        // Removing an absent reaction is a successful no-op.
        $again = $server->json(
            'DELETE',
            '/api/v1/stories/' . $storyId . '/reactions/' . rawurlencode('❤️'),
            [],
            $session['cookies'],
            $session['csrf'],
        );
        self::assertSame(204, $again->status, $again->body);

        $reply = $server->json('POST', '/api/v1/stories/' . $storyId . '/replies', [
            'content' => 'Love this one',
        ], $session['cookies'], $session['csrf']);
        self::assertSame(201, $reply->status, $reply->body);

        $replies = $server->json('GET', '/api/v1/stories/' . $storyId . '/replies', [], $session['cookies']);
        self::assertSame(200, $replies->status, $replies->body);
        self::assertStringContainsString('Love this one', $replies->body);
    }

    public function testStoriesCanBeDisabled(): void
    {
        $server = new TestServer(['stories_enabled' => false]);
        $server->createAccount();
        $session = $server->signIn();

        $feed = $server->json('GET', '/api/v1/stories', [], $session['cookies']);
        self::assertSame(503, $feed->status, $feed->body);
        self::assertStringContainsString('stories_disabled', $feed->body);
    }

    /**
     * @param array{cookies: array<string, string>, csrf: string} $session
     */
    private function createMediaStory(TestServer $server, array $session): string
    {
        $png = base64_decode(self::PIXEL_PNG, true);
        self::assertIsString($png);

        $upload = $server->send('POST', '/api/v1/media', [
            'cookies' => $session['cookies'],
            'headers' => [
                'Content-Type' => $this->multipartContentType(),
                'X-CSRF-Token' => $session['csrf'],
            ],
            'body' => $this->multipartBody($png),
        ]);
        self::assertSame(201, $upload->status, $upload->body);

        /** @var array{attachment: array{id: string}} $uploadBody */
        $uploadBody = json_decode($upload->body, true, 512, JSON_THROW_ON_ERROR);

        $created = $server->json('POST', '/api/v1/stories', [
            'attachment_id' => $uploadBody['attachment']['id'],
            'caption' => 'A federated story',
        ], $session['cookies'], $session['csrf']);
        self::assertSame(201, $created->status, $created->body);

        /** @var array{story: array{id: string}} $storyBody */
        $storyBody = json_decode($created->body, true, 512, JSON_THROW_ON_ERROR);

        return $storyBody['story']['id'];
    }

    private function multipartContentType(): string
    {
        return 'multipart/form-data; boundary=' . self::boundary();
    }

    private function multipartBody(string $bytes): string
    {
        $boundary = self::boundary();

        return '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"alt_text\"\r\n\r\n"
            . "A single pixel\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"pixel.png\"\r\n"
            . "Content-Type: image/png\r\n\r\n"
            . $bytes . "\r\n"
            . '--' . $boundary . "--\r\n";
    }

    private static function boundary(): string
    {
        return '----AlohaSocialPHPUnitBoundary';
    }
}
