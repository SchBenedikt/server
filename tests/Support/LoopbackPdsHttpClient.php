<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests\Support;

use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Http\ResponseLimitExceededException;

use function count;
use function curl_error;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt;
use function curl_setopt_array;
use function explode;
use function is_array;
use function is_string;
use function parse_url;
use function preg_match;
use function rtrim;
use function strlen;
use function strtolower;
use function trim;

use const CURLINFO_RESPONSE_CODE;
use const CURLOPT_CONNECTTIMEOUT;
use const CURLOPT_CUSTOMREQUEST;
use const CURLOPT_FOLLOWLOCATION;
use const CURLOPT_HEADERFUNCTION;
use const CURLOPT_HTTPHEADER;
use const CURLOPT_POSTFIELDS;
use const CURLOPT_PROTOCOLS;
use const CURLOPT_RETURNTRANSFER;
use const CURLOPT_TIMEOUT;
use const CURLOPT_URL;
use const CURLOPT_USERAGENT;
use const CURLOPT_WRITEFUNCTION;
use const CURLPROTO_HTTP;
use const PHP_INT_MAX;

/**
 * An {@see BoundedHttpClient} that carries AT Protocol traffic to a real
 * disposable PDS over loopback HTTP.
 *
 * `BlueskyAccounts` only accepts https:// AT Protocol URLs and always keeps
 * TLS verification on, so the production `CurlHttpClient` can never reach a
 * local stub: a self-signed loopback certificate would (correctly) be
 * rejected. This adapter is the test seam for that: it preserves the exact
 * method, path, query, headers and body of every request — the peer sees a
 * real HTTP exchange — while translating the https origin onto
 * `http://127.0.0.1:<port>`. DNS answers validated by the federation target
 * guard are intentionally ignored; the stub is the peer.
 *
 * The constructor takes either one base URL (every https origin maps onto
 * it, for stubs that answer for all AT Protocol hosts) or a map of
 * `host => base URL` for tests that run several stubs — e.g. a PDS and a
 * separate OAuth authorization server — on different loopback ports.
 */
final class LoopbackPdsHttpClient implements BoundedHttpClient
{
    /** @var array<string, string> */
    private readonly array $hosts;

    private readonly ?string $defaultBase;

    /**
     * @param string|array<string, string> $baseUrl
     */
    public function __construct(string|array $baseUrl)
    {
        if (is_string($baseUrl)) {
            $this->hosts = [];
            $this->defaultBase = rtrim($baseUrl, '/');

            return;
        }

        $hosts = [];
        foreach ($baseUrl as $host => $base) {
            $hosts[strtolower((string) $host)] = rtrim((string) $base, '/');
        }
        $this->hosts = $hosts;
        $this->defaultBase = null;
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
    ): HttpResponse {
        return $this->perform($method, $url, $headers, $body, $timeoutSeconds, PHP_INT_MAX);
    }

    public function requestBounded(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
        int $maxBytes = 1_048_576,
        array $resolvedIps = [],
    ): HttpResponse {
        return $this->perform($method, $url, $headers, $body, $timeoutSeconds, $maxBytes);
    }

    /**
     * @param array<string, string> $headers
     */
    private function perform(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutSeconds,
        int $maxBytes,
    ): HttpResponse {
        $parts = parse_url($url);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '/') : '/';
        $query = is_array($parts) && isset($parts['query']) ? '?' . $parts['query'] : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $base = $this->hosts[$host] ?? $this->defaultBase;
        if ($base === null) {
            throw new HttpClientException('No loopback mapping for host ' . $host . '.');
        }
        $target = $base . $path . $query;

        $handle = curl_init();
        if ($handle === false) {
            throw new HttpClientException('curl is not available.');
        }

        $responseHeaders = [];
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $timeout = max(1, $timeoutSeconds);
        $maxBytes = max(1, $maxBytes);
        $responseBody = '';
        $tooLarge = false;

        curl_setopt_array($handle, [
            CURLOPT_URL => $target,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_USERAGENT => 'AlohaSocial-Test/0.1',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    return strlen($line);
                }
                if (preg_match('#^HTTP/#i', $trimmed) === 1) {
                    $responseHeaders = [];

                    return strlen($line);
                }
                $parts = explode(':', $trimmed, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody, &$tooLarge, $maxBytes): int {
                if (strlen($responseBody) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;

                    return 0;
                }
                $responseBody .= $chunk;

                return strlen($chunk);
            },
        ]);

        if ($body !== '') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($handle);
        if ($tooLarge) {
            unset($handle);

            throw new ResponseLimitExceededException('The response exceeded the allowed size.');
        }
        if ($result === false) {
            $reason = curl_error($handle);
            unset($handle);

            throw new HttpClientException('Request to ' . $url . ' failed: ' . $reason);
        }

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);

        return new HttpResponse($status, $responseHeaders, $responseBody);
    }
}
