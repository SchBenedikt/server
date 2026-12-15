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
 * Admin diagnostics must degrade honestly: a failed probe reports unknown
 * (null + a named failed probe), never a silent zero and never a 500.
 */
final class AdminDiagnosticsHonestyTest extends TestCase
{
	public function testOverviewSurvivesAMissingErrorLogTable(): void
	{
		$server = new TestServer();
		$server->createAccount('root', 'root@example.test', TestServer::PASSWORD, true);
		$session = $server->signIn('root');
		$server->runtime->database->execute('DROP TABLE runtime_error');

		$response = $server->send('GET', '/api/v1/host/admin/overview', ['cookies' => $session['cookies']]);

		self::assertSame(200, $response->status, $response->body);
		$decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		self::assertArrayHasKey('diagnostics', $decoded);
		self::assertFalse($decoded['diagnostics']['complete']);
		self::assertContains('runtime_error', $decoded['diagnostics']['failed_probes']);
		self::assertNull($decoded['stats']['errors']['recent']);
		self::assertNull($decoded['stats']['errors']['failures']);
		// Unrelated probes keep reporting real values.
		self::assertSame(1, $decoded['stats']['accounts']['total']);
	}

	public function testReadinessReportsUnavailableWhenALaterProbeFails(): void
	{
		$server = new TestServer();
		$server->createAccount('alice');
		// SELECT 1 + fingerprint still pass; the feed probe then fails.
		$server->runtime->database->execute('DROP TABLE social_remote_post');

		$readiness = $server->runtime->administration->service->readiness();

		self::assertFalse($readiness['ready']);
		self::assertSame('unavailable', $readiness['status']);
		self::assertSame('error', $readiness['checks']['database']['status']);
	}
}
