<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * The admin cutover panel reads are admin-only and read-only:
 * status computes a live export + validation without writing,
 * and the export endpoint downloads the same document the CLI
 * writes. Import deliberately has no UI route.
 */
final class AdminCutoverTest extends TestCase
{
    public function testCutoverEndpointsRequireAdminAndNeverImport(): void
    {
        $server = new TestServer();
        $server->createAccount('alice');
        $admin = $server->createAccount('root', 'root@example.test', TestServer::PASSWORD, true);
        $session = $server->signIn('alice');
        $adminSession = $server->signIn('root');

        self::assertSame(401, $server->send('GET', '/api/v1/host/admin/cutover')->status);
        self::assertSame(403, $server->send('GET', '/api/v1/host/admin/cutover', ['cookies' => $session['cookies']])->status);
        self::assertSame(403, $server->send('GET', '/api/v1/host/admin/cutover/export', ['cookies' => $session['cookies']])->status);

        $server->createAccount('mod', 'mod@example.test', TestServer::PASSWORD, false, Account::ROLE_MODERATOR);
        $modSession = $server->signIn('mod');
        self::assertSame(403, $server->send('GET', '/api/v1/host/admin/cutover', ['cookies' => $modSession['cookies']])->status);

        // No import route exists in the admin API at all: with a
        // valid CSRF token the request reaches the router and 404s.
        self::assertSame(404, $server->send('POST', '/api/v1/host/admin/cutover/import', [
            'cookies' => $adminSession['cookies'],
            'headers' => ['X-CSRF-Token' => $adminSession['csrf']],
        ])->status);

        $posts = new PdoPostRepository($server->runtime->database);
        $posts->insert(new Post('post-1', 'alice', 'Hello from the old instance', Visibility::Public, Time::parse('2026-11-11T10:00:00Z')));

        $console = $server->send('GET', '/admin', ['cookies' => $adminSession['cookies']]);
        self::assertSame(200, $console->status);
        self::assertStringContainsString('data-section="cutover"', $console->body);

        $status = $server->send('GET', '/api/v1/host/admin/cutover', ['cookies' => $adminSession['cookies']]);
        self::assertSame(200, $status->status);
        $body = json_decode($status->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(24, $body['version']);
        self::assertSame('pass', $body['validation']);
        self::assertSame([], $body['violations']);
        self::assertSame([], $body['omitted']);
        self::assertSame(1, $body['counts']['posts'] ?? null);
        self::assertSame(3, $body['counts']['accounts'] ?? null);

        // Round-trip verify is an admin-only POST (CSRF-bound like
        // every mutation); members and moderators stay out.
        self::assertSame(403, $server->send('POST', '/api/v1/host/admin/cutover/verify', [
            'cookies' => $session['cookies'],
            'headers' => ['X-CSRF-Token' => $session['csrf']],
        ])->status);
        self::assertSame(403, $server->send('POST', '/api/v1/host/admin/cutover/verify', [
            'cookies' => $modSession['cookies'],
            'headers' => ['X-CSRF-Token' => $modSession['csrf']],
        ])->status);

        $verify = $server->send('POST', '/api/v1/host/admin/cutover/verify', [
            'cookies' => $adminSession['cookies'],
            'headers' => ['X-CSRF-Token' => $adminSession['csrf']],
        ]);
        self::assertSame(200, $verify->status);
        $verifyBody = json_decode($verify->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($verifyBody['passed']);
        self::assertSame('pass', $verifyBody['validation']);
        self::assertSame([], $verifyBody['conflicts']);
        self::assertSame([], $verifyBody['omitted']);
        self::assertSame(1, $verifyBody['skipped']['posts'] ?? null);

        $download = $server->send('GET', '/api/v1/host/admin/cutover/export', ['cookies' => $adminSession['cookies']]);
        self::assertSame(200, $download->status);
        self::assertStringContainsString('cutover-export.json', $download->headers['Content-Disposition'] ?? '');
        $document = json_decode($download->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(24, $document['version']);
        self::assertSame('post-1', $document['posts'][0]['id']);
        self::assertSame($admin->id, $document['accounts'][2]['local_user_id'] ?? $document['accounts'][0]['local_user_id']);
    }
}
