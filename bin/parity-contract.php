<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Differential parity contract driver (#187).
 *
 * Runs the fixed contract script in `AlohaSocial\Server\Parity\ContractRunner`
 * against a live host over HTTP and writes the canonical document. The same
 * command can target the standalone server, a Nextcloud Social instance or a
 * Core reference; `--expect` turns the document into a regression gate and
 * `--artifact-dir` preserves the failure evidence.
 *
 * Usage:
 *   php bin/parity-contract.php --base-url=http://127.0.0.1:4173 \
 *       --actor=fx-actor-0001 --password='Fixture!Passw0rd-187' \
 *       --out=/tmp/contract.json [--expect=FILE] [--artifact-dir=DIR]
 *
 * Options:
 *   --base-url=URL     required; the host under test
 *   --actor=HANDLE     fixture account used for the session (default: first fx-actor)
 *   --password=SECRET  its password; required unless --no-login
 *   --no-login         skip the session steps (public reads only; the write
 *                      contract then fails, so this is for partial diffs)
 *   --post=ID          seeded post id to exercise; default: first fxp-* post
 *                      in the public timeline not authored by --actor
 *   --limit=N          timeline page size (default 5)
 *   --label=NAME       host label recorded in provenance (e.g. standalone)
 *   --database=DRIVER  database driver label recorded in provenance
 *   --out=FILE         write the contract document here
 *   --expect=FILE      compare against a reference document; exit 1 on diff
 *   --artifact-dir=DIR on --expect failure, write expected/actual/diff JSON
 *   --ignore=PATHS     comma-separated dotted paths excluded from --expect
 *                      (`*` matches one segment); `provenance.created_at`
 *                      and `provenance.origin` are always ignored
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use AlohaSocial\Server\Parity\ContractException;
use AlohaSocial\Server\Parity\ContractRunner;
use AlohaSocial\Server\Parity\ContractTransport;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the command line.\n");
    exit(2);
}

/**
 * curl transport for ContractTransport: one request per call, cookies passed
 * explicitly so the runner stays the single owner of session state.
 */
final class CurlContractTransport implements ContractTransport
{
    public function __construct(private readonly string $baseUrl)
    {
    }

    public function request(string $method, string $path, array $options = []): array
    {
        $url = $this->baseUrl . $path;
        if (isset($options['query']) && $options['query'] !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($options['query']);
        }

        $headers = [];
        foreach ($options['headers'] ?? [] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        if (isset($options['json'])) {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Accept: application/json';
        }
        if (isset($options['form'])) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $cookieHeader = '';
        foreach ($options['cookies'] ?? [] as $name => $value) {
            $cookieHeader .= ($cookieHeader === '' ? '' : '; ') . $name . '=' . $value;
        }
        if ($cookieHeader !== '') {
            $headers[] = 'Cookie: ' . $cookieHeader;
        }

        $body = '';
        if (isset($options['json'])) {
            $body = json_encode($options['json'], JSON_THROW_ON_ERROR);
        } elseif (isset($options['form'])) {
            $body = http_build_query($options['form']);
        }

        $rawHeaders = [];
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('curl_init failed for ' . $url);
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body === '' ? null : $body,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$rawHeaders): int {
                $length = strlen($line);
                $trimmed = trim($line);
                if ($trimmed !== '' && !str_starts_with($trimmed, 'HTTP/')) {
                    $rawHeaders[] = $trimmed;
                }

                return $length;
            },
        ]);
        $responseBody = curl_exec($handle);
        if ($responseBody === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new RuntimeException('Request to ' . $url . ' failed: ' . $error);
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        $parsed = [];
        foreach ($rawHeaders as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $parsed[] = ['name' => trim($parts[0]), 'value' => trim($parts[1])];
            }
        }

        return ['status' => $status, 'headers' => $parsed, 'body' => (string) $responseBody];
    }
}

$options = getopt('', [
    'base-url::', 'actor::', 'password::', 'no-login', 'post::', 'limit::',
    'label::', 'database::', 'out::', 'expect::', 'artifact-dir::', 'ignore::', 'help',
]);
if (isset($options['help'])) {
    fwrite(STDOUT, "Usage: php bin/parity-contract.php --base-url=URL [--actor=H] [--password=P] [--no-login] [--post=ID] [--limit=N] [--label=L] [--database=D] [--out=F] [--expect=F] [--artifact-dir=D] [--ignore=a.b,c.d]\n");
    exit(0);
}

$baseUrl = $options['base-url'] ?? null;
if (!is_string($baseUrl) || $baseUrl === '') {
    fwrite(STDERR, "--base-url is required.\n");
    exit(2);
}
$baseUrl = rtrim($baseUrl, '/');
$noLogin = array_key_exists('no-login', $options);

$transport = new CurlContractTransport($baseUrl);

$provenance = [
    'tool' => 'bin/parity-contract.php',
    'host' => ['label' => $options['label'] ?? 'unspecified'],
];
if (isset($options['database']) && is_string($options['database'])) {
    $provenance['database'] = ['driver' => $options['database']];
}
$installed = json_decode((string) @file_get_contents($root . '/vendor/composer/installed.json'), true);
foreach (($installed['packages'] ?? []) as $package) {
    if (($package['name'] ?? null) === 'alohasocial/core') {
        $provenance['core'] = [
            'package_version' => $package['version'] ?? null,
            'reference' => $package['dist']['reference'] ?? $package['source']['reference'] ?? null,
        ];
        break;
    }
}
$provenance['php'] = PHP_VERSION;

$runner = new ContractRunner($transport, $baseUrl, $provenance);

try {
    $document = $runner->run([
        'actor' => $options['actor'] ?? 'fx-actor-0001',
        'password' => $options['password'] ?? '',
        'login' => !$noLogin,
        'post' => $options['post'] ?? null,
        'limit' => isset($options['limit']) ? (int) $options['limit'] : 5,
        'dataset' => array_filter([
            'seed_fixture' => true,
        ]),
    ]);
} catch (ContractException $exception) {
    fwrite(STDERR, 'Contract failed: ' . $exception->getMessage() . "\n");
    exit(2);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Contract error: ' . $exception->getMessage() . "\n");
    exit(2);
}

$canonical = ContractRunner::canonical($document);

$out = $options['out'] ?? null;
if (is_string($out) && $out !== '') {
    if (file_put_contents($out, $canonical) === false) {
        fwrite(STDERR, "Cannot write contract document to {$out}\n");
        exit(2);
    }
    fwrite(STDOUT, "contract document written to {$out}\n");
} else {
    fwrite(STDOUT, $canonical);
}

$expect = $options['expect'] ?? null;
if (!is_string($expect) || $expect === '') {
    exit(0);
}
if (!is_file($expect)) {
    fwrite(STDERR, "Reference document {$expect} not found.\n");
    exit(2);
}

$expected = json_decode((string) file_get_contents($expect), true);
if (!is_array($expected)) {
    fwrite(STDERR, "Reference document {$expect} is not valid JSON.\n");
    exit(2);
}

$ignore = ['provenance.created_at', 'provenance.origin'];
if (isset($options['ignore']) && is_string($options['ignore']) && $options['ignore'] !== '') {
    foreach (explode(',', $options['ignore']) as $path) {
        $path = trim($path);
        if ($path !== '') {
            $ignore[] = $path;
        }
    }
}

$differences = ContractRunner::diff($expected, $document, $ignore);
if ($differences === []) {
    fwrite(STDOUT, "contract matches {$expect}\n");
    exit(0);
}

$artifactDir = $options['artifact-dir'] ?? null;
if (is_string($artifactDir) && $artifactDir !== '') {
    if (!is_dir($artifactDir) && !mkdir($artifactDir, 0o770, true) && !is_dir($artifactDir)) {
        fwrite(STDERR, "Cannot create artifact directory {$artifactDir}\n");
    } else {
        file_put_contents($artifactDir . '/expected.json', ContractRunner::canonical($expected));
        file_put_contents($artifactDir . '/actual.json', $canonical);
        file_put_contents(
            $artifactDir . '/diff.json',
            json_encode(['differences' => $differences], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        );
        fwrite(STDOUT, "failure artifacts written to {$artifactDir}\n");
    }
}

fwrite(STDERR, sprintf("contract diverges from %s in %d place(s):\n", $expect, count($differences)));
foreach (array_slice($differences, 0, 20) as $difference) {
    fwrite(STDERR, '  ' . $difference['path'] . "\n");
}
if (count($differences) > 20) {
    fwrite(STDERR, '  … ' . (count($differences) - 20) . " more\n");
}

exit(1);
