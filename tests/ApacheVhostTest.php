<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the Apache vhost against the regression that made liking or
 * boosting a federated post impossible in the container image: remote post
 * ids travel percent-encoded inside the path
 * (/api/v1/posts/https%3A%2F%2F…/like), and Apache's default
 * AllowEncodedSlashes Off answers those requests with its own 404 before
 * the front controller runs. NoDecode keeps %2F and %5C encoded so PHP
 * decodes the id exactly once itself.
 */
final class ApacheVhostTest extends TestCase
{
    public function testVhostKeepsEncodedSlashesEnabled(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__) . '/docker/apache.conf');
        self::assertMatchesRegularExpression(
            '/AllowEncodedSlashes\s+NoDecode/',
            $config,
            'docker/apache.conf must set AllowEncodedSlashes NoDecode or remote like/boost URLs 404 in Apache',
        );
    }

    public function testVhostUpgradesWebSocketStreamingRequests(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__) . '/docker/apache.conf');
        self::assertMatchesRegularExpression(
            '/RewriteCond\s+%\{HTTP:Upgrade\}\s+websocket\s+\[NC\]/',
            $config,
            'the Upgrade condition must match the real websocket token; a misspelled pattern sends upgrades to PHP as plain GETs',
        );
        self::assertMatchesRegularExpression(
            '/RewriteCond\s+%\{HTTP:Connection\}\s+upgrade\s+\[NC\]/',
            $config,
        );
        self::assertMatchesRegularExpression(
            '/RewriteRule\s+"\^\(\/\.\*\?\/streaming\)\$"\s+"ws:\/\/stream:2585\$1"/',
            $config,
        );
    }
}
