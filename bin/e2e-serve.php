<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Boot a disposable instance for the Playwright suite and serve it.
 *
 * Creates a throwaway SQLite instance under the system temp dir, applies
 * migrations, seeds two accounts and then runs `php -S` in the foreground so
 * Playwright's `webServer` can treat this script as the server command.
 *
 * Usage: php bin/e2e-serve.php [port]
 * Env:   ALOHASOCIAL_E2E_PORT (default 4173), ALOHASOCIAL_E2E_KEEP=1 keeps the
 *        instance directory for inspection, ALOHASOCIAL_E2E_DB_DSN swaps the
 *        throwaway SQLite database for another PDO DSN (CI uses it to run the
 *        same journeys against PostgreSQL; pair it with ALOHASOCIAL_DB_USER
 *        and ALOHASOCIAL_DB_PASSWORD, which pass through to the instance),
 *        ALOHASOCIAL_E2E_NO_SEED=1 skips the fixture accounts so the instance
 *        stays fresh enough for the one-time web setup, and
 *        ALOHASOCIAL_E2E_SETUP_TOKEN=1 prints a `SETUP_URL=` line with the
 *        one-time setup link for specs that drive the /setup wizard. The
 *        instance always sets ALOHASOCIAL_DISABLE_RATE_LIMITS=1: the suite
 *        shares three accounts, so declared per-account budgets would make
 *        spec order matter (enforcement stays covered by the PHP suite).
 */

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the command line.\n");
    exit(2);
}

$port = (int) ($argv[1] ?? getenv('ALOHASOCIAL_E2E_PORT') ?: 4173);
$dbDsn = getenv('ALOHASOCIAL_E2E_DB_DSN');
$work = sys_get_temp_dir() . '/aloha-e2e-' . getmypid();
$dir = $work . '/instance';
if (!mkdir($dir, 0o770, true) && !is_dir($dir)) {
    fwrite(STDERR, 'Cannot create ' . $dir . "\n");
    exit(2);
}

$env = [
    // The TLS harness (e2e/scripts/tls-serve.mjs) serves the same instance
    // behind a TLS-terminating proxy; the instance URL then names the https
    // origin users actually reach, like a production deployment.
    'ALOHASOCIAL_INSTANCE_URL' => getenv('ALOHASOCIAL_E2E_INSTANCE_URL') ?: 'http://127.0.0.1:' . $port,
    'ALOHASOCIAL_INSTANCE_NAME' => 'E2E smoke',
    'ALOHASOCIAL_DB_DSN' => is_string($dbDsn) && $dbDsn !== ''
        ? $dbDsn
        : 'sqlite:' . $dir . '/server.sqlite',
    'ALOHASOCIAL_VAR_DIRECTORY' => $dir,
    'ALOHASOCIAL_BLOB_DIRECTORY' => $dir . '/blobs',
    'ALOHASOCIAL_SECRET_KEY_FILE' => $dir . '/secret.key',
    'ALOHASOCIAL_MAIL_TRANSPORT' => 'log',
    'ALOHASOCIAL_MAIL_FROM' => 'no-reply@example.test',
    // Transactional mail only leaves the outbox when the worker ticks, and
    // tests need to read the logged messages, so both get stable locations.
    'ALOHASOCIAL_MAIL_LOG_DIR' => sys_get_temp_dir() . '/aloha-e2e-mail-' . $port,
    'ALOHASOCIAL_DEBUG' => 'true',
    'ALOHASOCIAL_REGISTRATIONS' => 'true',
    'ALOHASOCIAL_REGISTRATION_EMAIL_VERIFY' => 'true',
    // Admin settings writes land in this file instead of the checkout's
    // .env, so tests can toggle registrations and the change is picked up
    // by the next request (and the worker's config reload) like production.
    'ALOHASOCIAL_ENV_FILE' => $dir . '/instance.env',
    // The whole suite shares alice/bob/admin, so the declared per-account
    // budgets (e.g. 30 posts per 15 minutes) would make journey order matter.
    // Rate-limit enforcement stays covered by the PHP suite; the disposable
    // instance lifts it so e2e specs stay deterministic.
    'ALOHASOCIAL_DISABLE_RATE_LIMITS' => '1',
    'PHP_CLI_SERVER_WORKERS' => '4',
];

$run = static function (array $arguments) use ($root, $env): int {
    $process = proc_open(
        array_merge([PHP_BINARY], $arguments),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        array_merge((array) getenv(), $env),
    );
    if (!is_resource($process)) {
        fwrite(STDERR, 'Cannot start ' . implode(' ', $arguments) . "\n");

        return 1;
    }
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    $code = proc_close($process);
    if ($code !== 0) {
        fwrite(STDERR, $output);
    }

    return $code;
};

if ($run(['bin/migrate.php']) !== 0) {
    fwrite(STDERR, 'Migrations failed.\n');
    exit(1);
}

if (getenv('ALOHASOCIAL_E2E_NO_SEED') !== '1') {
    $password = 'e2e-smoke-password';
    foreach ([['alice', 'alice@example.test', ''], ['bob', 'bob@example.test', ''], ['admin', 'admin@example.test', '--admin']] as [$handle, $email, $role]) {
        $arguments = ['bin/create-account.php', $handle, $email, '--password=' . $password];
        if ($role !== '') {
            $arguments[] = $role;
        }
        if ($run($arguments) !== 0) {
            fwrite(STDERR, 'Account creation failed for ' . $handle . ".\n");
            exit(1);
        }
    }
}

if (getenv('ALOHASOCIAL_E2E_SETUP_TOKEN') === '1') {
    // setup-token.php prints the one-time /setup URL on stdout; forward just
    // that line in a form specs can parse deterministically.
    $process = proc_open(
        [PHP_BINARY, 'bin/setup-token.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        array_merge((array) getenv(), $env),
    );
    if (is_resource($process)) {
        $output = stream_get_contents($pipes[1]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
        foreach (preg_split('/\R/', (string) $output) ?: [] as $line) {
            if (str_contains($line, '/setup?token=')) {
                fwrite(STDOUT, 'SETUP_URL=' . trim($line) . "\n");
            }
        }
    }
}

fwrite(STDOUT, 'E2E instance ready on http://127.0.0.1:' . $port . "\n");
fwrite(STDOUT, 'Instance dir: ' . $dir . "\n");

$serverEnv = array_merge((array) getenv(), $env);
$process = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR],
    $pipes,
    $root,
    $serverEnv,
);

if (!is_resource($process)) {
    fwrite(STDERR, 'Cannot start the PHP server.\n');
    exit(1);
}

// Transactional mail (verification links, approval notices) is only
// delivered by the worker, so the disposable instance runs one alongside
// the web server like a production deployment does.
$worker = proc_open(
    [PHP_BINARY, 'bin/worker.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR],
    $workerPipes,
    $root,
    $serverEnv,
);

register_shutdown_function(static function () use ($process, $worker, $work): void {
    foreach ([$process, $worker] as $child) {
        if (is_resource($child)) {
            proc_terminate($child);
            proc_close($child);
        }
    }
    if (getenv('ALOHASOCIAL_E2E_KEEP') !== '1') {
        // Best-effort cleanup of the throwaway instance.
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($work);
    }
});

// proc_close blocks until the PHP server exits (Playwright stops the
// webServer command with SIGTERM, which runs the shutdown cleanup above).
exit(proc_close($process));
