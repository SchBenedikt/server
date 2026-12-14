<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AlohaSocial\Server\Bootstrap\ApplicationFactory;
use AlohaSocial\Server\Config\HostConfig;
use AlohaSocial\Server\Federation\Mastodon\MastodonStreamDaemon;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

try {
    $config = HostConfig::load($root);
    if (!$config->mastodonApi) {
        fwrite(STDERR, "Mastodon stream daemon cannot start: the Mastodon-compatible API is disabled.\n");
        exit(1);
    }
    $runtime = (new ApplicationFactory($config, $root))->boot();

    $host = trim((string) (getenv('ALOHASOCIAL_MASTODON_STREAM_HOST') ?: '127.0.0.1'));
    $port = (int) (getenv('ALOHASOCIAL_MASTODON_STREAM_PORT') ?: '2585');
    $daemon = new MastodonStreamDaemon(
        $runtime,
        $host . ':' . $port,
        maxClients: max(1, (int) (getenv('ALOHASOCIAL_MASTODON_STREAM_MAX_CLIENTS') ?: '256')),
        maxPerAddress: max(1, (int) (getenv('ALOHASOCIAL_MASTODON_STREAM_MAX_PER_ADDRESS') ?: '8')),
        maxConnectionSeconds: max(0, (int) (getenv('ALOHASOCIAL_MASTODON_STREAM_MAX_SECONDS') ?: '86400')),
        allowedOrigins: array_values(array_filter(array_map(
            'trim',
            explode(',', (string) (getenv('ALOHASOCIAL_MASTODON_STREAM_ALLOWED_ORIGINS') ?: '')),
        ))),
    );

    // Graceful shutdown: SIGTERM/SIGINT flips the daemon's stopping flag so
    // run() closes every client with a 1001 close frame and releases the
    // listening socket, instead of the process dying mid-frame. Same
    // pattern as bin/worker.php.
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        $stop = static function () use ($daemon): void {
            $daemon->stop();
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
    }

    fwrite(STDOUT, 'Mastodon stream daemon listening on ' . $host . ':' . $daemon->port() . "\n");
    $daemon->run();
} catch (Throwable $exception) {
    fwrite(STDERR, 'Mastodon stream daemon cannot start: ' . $exception->getMessage() . "\n");
    exit(1);
}
