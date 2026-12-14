<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the installer's service templates: the worker, the Mastodon
 * streaming daemon and the AT Protocol firehose relay must each ship a
 * unit, the nginx template must proxy the WebSocket paths to them, and
 * the templates must never silently run as root under sudo.
 */
final class SystemdUnitsTest extends TestCase
{
    private string $installer;

    protected function setUp(): void
    {
        $this->installer = (string) file_get_contents(dirname(__DIR__) . '/scripts/install.sh');
    }

    public function testInstallerWritesStreamAndFirehoseUnits(): void
    {
        self::assertStringContainsString('aloha-stream.service', $this->installer);
        self::assertStringContainsString('aloha-firehose.service', $this->installer);
        self::assertStringContainsString('bin/mastodon-stream.php', $this->installer);
        self::assertStringContainsString('bin/pds-firehose.php', $this->installer);
        self::assertStringContainsString('bin/worker.php', $this->installer);
    }

    public function testNginxTemplateProxiesTheWebSocketPaths(): void
    {
        self::assertStringContainsString('proxy_pass http://127.0.0.1:2585;', $this->installer);
        self::assertStringContainsString('location /api/v1/streaming', $this->installer);
        self::assertStringContainsString('location /api/mastodon/v1/streaming', $this->installer);
        self::assertStringContainsString('location /xrpc/com.atproto.sync.subscribeRepos', $this->installer);
        self::assertStringContainsString('proxy_pass http://127.0.0.1:2584;', $this->installer);
        // Escaped in the heredoc source; lands as $http_upgrade in the written template.
        self::assertStringContainsString('proxy_set_header Upgrade \\$http_upgrade;', $this->installer);
    }

    public function testServiceUserNeverDefaultsToRootUnderSudo(): void
    {
        self::assertStringContainsString('SUDO_USER', $this->installer);
        self::assertStringContainsString('www-data', $this->installer);
        self::assertStringNotContainsString('service_user="$(id -un)"' . "\n    service_group=", $this->installer);
    }
}
