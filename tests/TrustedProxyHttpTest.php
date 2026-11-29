<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Exercises the trusted-proxy seam end to end (#198): real `php -S` servers
 * booted on throwaway instances, real login POSTs carrying
 * X-Forwarded-For, and the session table's ip_hash as the observable. The
 * unit suite covers TrustedProxyClientAddress::resolve() itself; this test
 * proves public/index.php wires REMOTE_ADDR + X-Forwarded-For +
 * ALOHASOCIAL_TRUSTED_PROXIES into the client address the app records.
 */
final class TrustedProxyHttpTest extends TestCase
{
    private const PASSWORD = 'proxy-smoke-password';

    /** @var list<array{process: resource, directory: string}> */
    private array $instances = [];

    protected function tearDown(): void
    {
        foreach ($this->instances as $instance) {
            if (is_resource($instance['process'])) {
                proc_terminate($instance['process']);
                $deadline = microtime(true) + 5.0;
                $status = proc_get_status($instance['process']);
                while ($status['running'] && microtime(true) < $deadline) {
                    usleep(100_000);
                    $status = proc_get_status($instance['process']);
                }
                if ($status['running']) {
                    proc_terminate($instance['process'], 9);
                }
                proc_close($instance['process']);
            }
            $this->removeDirectory($instance['directory']);
        }
        $this->instances = [];
    }

    public function testForwardedForIsHonoredOnlyWhenThePeerIsTrusted(): void
    {
        $trusted = $this->bootInstance('127.0.0.1');
        $this->signIn($trusted['port'], '203.0.113.10');
        self::assertTrue(
            $this->sessionIpHashExists($trusted['directory'], '203.0.113.10'),
            'A trusted proxy\'s X-Forwarded-For must become the recorded client address.',
        );
        self::assertFalse(
            $this->sessionIpHashExists($trusted['directory'], '127.0.0.1'),
            'The proxy peer address must not be recorded once X-Forwarded-For is honored.',
        );

        $untrusted = $this->bootInstance('');
        $this->signIn($untrusted['port'], '203.0.113.10');
        self::assertTrue(
            $this->sessionIpHashExists($untrusted['directory'], '127.0.0.1'),
            'Without ALOHASOCIAL_TRUSTED_PROXIES the direct peer is the client address.',
        );
        self::assertFalse(
            $this->sessionIpHashExists($untrusted['directory'], '203.0.113.10'),
            'A client must not forge its address through X-Forwarded-For.',
        );
    }

    /**
     * @return array{process: resource, port: int, directory: string}
     */
    private function bootInstance(string $trustedProxies): array
    {
        $root = dirname(__DIR__);
        $work = sys_get_temp_dir() . '/alohasocial-proxy-' . bin2hex(random_bytes(6));
        $instance = $work . '/instance';
        if (!mkdir($instance, 0o770, true) && !is_dir($instance)) {
            throw new RuntimeException('Cannot create ' . $instance);
        }

        $port = $this->freePort();
        $environment = $this->instanceEnvironment($instance, $port, $trustedProxies);

        self::assertSame(0, $this->runPhp($root, ['bin/migrate.php'], $environment, $output), (string) $output);
        self::assertSame(
            0,
            $this->runPhp(
                $root,
                ['bin/create-account.php', 'alice', 'alice@example.test', '--password=' . self::PASSWORD],
                $environment,
                $output,
            ),
            (string) $output,
        );

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $work . '/server.log', 'a'],
            2 => ['file', $work . '/server.log', 'a'],
        ];
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'],
            $descriptors,
            $pipes,
            $root,
            array_merge((array) getenv(), $environment),
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start php -S on port ' . $port);
        }

        $this->instances[] = ['process' => $process, 'directory' => $work];

        if (!$this->waitForHealth($port)) {
            $log = is_file($work . '/server.log') ? (string) file_get_contents($work . '/server.log') : '';
            throw new RuntimeException('Instance on port ' . $port . ' never became healthy: ' . $log);
        }

        return ['process' => $process, 'port' => $port, 'directory' => $work];
    }

    /**
     * @return array<string, string>
     */
    private function instanceEnvironment(string $directory, int $port, string $trustedProxies): array
    {
        return [
            'ALOHASOCIAL_INSTANCE_URL' => 'http://127.0.0.1:' . $port,
            'ALOHASOCIAL_INSTANCE_NAME' => 'Proxy smoke',
            'ALOHASOCIAL_DB_DSN' => 'sqlite:' . $directory . '/server.sqlite',
            'ALOHASOCIAL_VAR_DIRECTORY' => $directory,
            'ALOHASOCIAL_BLOB_DIRECTORY' => $directory . '/blobs',
            'ALOHASOCIAL_SECRET_KEY_FILE' => $directory . '/secret.key',
            'ALOHASOCIAL_ENV_FILE' => $directory . '/instance.env',
            'ALOHASOCIAL_MAIL_TRANSPORT' => 'log',
            'ALOHASOCIAL_MAIL_FROM' => 'no-reply@example.test',
            'ALOHASOCIAL_MAIL_LOG_DIR' => $directory . '/mail',
            'ALOHASOCIAL_DEBUG' => 'true',
            // Empty string reads as unset to HostConfig::pick(), which also
            // keeps a developer's exported value out of the untrusted leg.
            'ALOHASOCIAL_TRUSTED_PROXIES' => $trustedProxies,
        ];
    }

    /** @param array<string, string> $environment */
    private function runPhp(string $root, array $arguments, array $environment, ?string &$output = null): int
    {
        $process = proc_open(
            array_merge([PHP_BINARY], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            array_merge((array) getenv(), $environment),
        );
        if (!is_resource($process)) {
            $output = 'proc_open failed';

            return 1;
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $output = trim((string) $stdout . "\n" . (string) $stderr);

        return proc_close($process);
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new RuntimeException('Cannot reserve a port: ' . $errorMessage);
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        if (!is_string($name) || !str_contains($name, ':')) {
            throw new RuntimeException('Cannot read the reserved port.');
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function waitForHealth(int $port): bool
    {
        for ($attempt = 0; $attempt < 80; $attempt++) {
            [$status] = $this->http('GET', 'http://127.0.0.1:' . $port . '/healthz');
            if ($status === 200) {
                return true;
            }

            usleep(250_000);
        }

        return false;
    }

    /**
     * Full login round trip with an X-Forwarded-For header on every request,
     * like a request that really passed through a proxy.
     */
    private function signIn(int $port, string $forwardedFor): void
    {
        $base = 'http://127.0.0.1:' . $port;
        $jar = sys_get_temp_dir() . '/alohasocial-proxy-cookies-' . bin2hex(random_bytes(6));

        [$status, $html] = $this->http('GET', $base . '/login', [
            'X-Forwarded-For: ' . $forwardedFor,
        ], $jar);
        self::assertSame(200, $status, 'login form: ' . $html);
        self::assertSame(1, preg_match('/name="_csrf" value="([^"]+)"/', $html, $match), 'CSRF token missing');

        [$status] = $this->http('POST', $base . '/login', [
            'X-Forwarded-For: ' . $forwardedFor,
            'Content-Type: application/x-www-form-urlencoded',
        ], $jar, http_build_query([
            '_csrf' => html_entity_decode($match[1], ENT_QUOTES),
            'handle' => 'alice',
            'password' => self::PASSWORD,
        ]));
        self::assertSame(303, $status, 'login POST');

        @unlink($jar);
    }

    /** @return array{0: int, 1: string} status, body */
    private function http(string $method, string $url, array $headers = [], ?string $jar = null, ?string $body = null): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return [0, 'curl_init failed'];
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($jar !== null) {
            curl_setopt($handle, CURLOPT_COOKIEJAR, $jar);
            curl_setopt($handle, CURLOPT_COOKIEFILE, $jar);
        }
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        return [$status, $response === false ? '' : (string) $response];
    }

    private function sessionIpHashExists(string $work, string $ip): bool
    {
        $pdo = new PDO('sqlite:' . $work . '/instance/server.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $statement = $pdo->prepare('SELECT COUNT(*) FROM session WHERE ip_hash = :hash');
        $statement->execute(['hash' => hash('sha256', $ip)]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
