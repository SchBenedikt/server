<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation;

use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Http\ResponseLimitExceededException;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use AlohaSocial\Server\Support\LogRedactor;
use JsonException;
use Throwable;
use function array_filter;
use function array_is_list;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function filter_var;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function mb_strlen;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function strrpos;
use function substr;
use function trim;
use const FILTER_VALIDATE_URL;

/**
 * Guarded outbound fetching for remote-directory lookups: every request
 * goes through the federation target guard, a bounded client and the
 * optional authorized-fetch signer. Extracted from RemoteDirectory so the
 * Mastodon, Bluesky and ActivityPub clients share one transport.
 *
 * @internal collaborator of RemoteDirectory; not a public API.
 */
final class RemoteHttpTransport
{
    public const ACTIVITY_ACCEPT = 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"';
    public const JSON_ACCEPT = 'application/json';
    public const JRD_ACCEPT = 'application/jrd+json, application/json';

    private const MAX_BYTES = 1_048_576;

    private const TIMEOUT_SECONDS = 10;

    private const MAX_REDIRECTS = 5;

    /** @var null|callable(string, string, string): array<string, string> */
    private $signer;

    public function __construct(
        private readonly BoundedHttpClient $http,
        private readonly FederationTargetGuard $guard,
        private readonly RemoteValues $values,
        ?callable $signer = null,
    ) {
        $this->signer = $signer;
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchJson(string $url, string $accept): array
    {
        $response = $this->fetch($url, $accept);

        try {
            $data = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RemoteDirectoryException('remote_invalid_response', 'The remote server did not return a valid JSON response.');
        }

        if (!is_array($data)) {
            throw new RemoteDirectoryException('remote_invalid_response', 'The remote server returned an unexpected response.');
        }

        return $data;
    }
    private function fetch(string $url, string $accept): HttpResponse
    {
        $current = $url;
        for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
            try {
                $addresses = $this->guard->addressesFor($current);
            } catch (RemoteFetchException $exception) {
                throw new RemoteDirectoryException($exception->reason, $this->fetchMessage($exception->reason), 403);
            }

            $headers = ['Accept' => $accept];
            if ($this->signer !== null) {
                try {
                    /** @var array<string, string> $signed */
                    $signed = ($this->signer)('GET', $current, '');
                } catch (Throwable $exception) {
                    // The signer's message can name key material; it stays
                    // in the server log (redacted), never in the API error
                    // the reader sees.
                    error_log('Outgoing federation request could not be signed: ' . LogRedactor::text($exception->getMessage(), 300));
                    throw new RemoteDirectoryException(
                        'remote_signature_failed',
                        'The outgoing federation request could not be signed.',
                        502,
                    );
                }

                foreach ($signed as $name => $value) {
                    if (!isset($headers[$name])) {
                        $headers[$name] = $value;
                    }
                }
            }

            try {
                $response = $this->http->requestBounded(
                    'GET',
                    $current,
                    $headers,
                    '',
                    self::TIMEOUT_SECONDS,
                    self::MAX_BYTES,
                    $addresses,
                );
            } catch (ResponseLimitExceededException) {
                throw new RemoteDirectoryException('remote_response_too_large', 'The remote server\'s response is too large.');
            } catch (HttpClientException) {
                throw new RemoteDirectoryException('remote_unreachable', 'The remote server is unreachable.');
            }

            if (in_array($response->status, [301, 302, 303, 307, 308], true)) {
                $location = $response->header('location');
                if ($location === null || $location === '') {
                    throw new RemoteDirectoryException('remote_redirect_invalid', 'The remote server returned an invalid redirect.');
                }

                $current = $this->resolveUrl($current, $location);
                continue;
            }

            if (!$response->isSuccessful()) {
                $detail = $this->errorDetail($response);
                throw new RemoteDirectoryException(
                    'remote_http_error',
                    'The remote server responded with HTTP ' . $response->status
                        . ($detail !== '' ? ' (' . $detail . ').' : '.'),
                    in_array($response->status, [401, 403, 404], true) ? $response->status : 502,
                );
            }

            return $response;
        }

        throw new RemoteDirectoryException('remote_redirect_loop', 'The remote server redirects too often.');
    }

    /**
     * The peer's own explanation, bounded and without an HTML dump.
     */
    private function errorDetail(HttpResponse $response): string
    {
        $body = trim($response->body);
        if ($body === '') {
            return '';
        }

        $data = json_decode($body, true);
        if (is_array($data)) {
            $parts = [];
            foreach (['error', 'message'] as $key) {
                $value = $data[$key] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $parts[] = trim($value);
                }
            }

            if ($parts !== []) {
                return LogRedactor::text(implode(': ', array_unique($parts)), 200);
            }
        }

        if (str_contains($body, '<')) {
            return '';
        }

        return LogRedactor::text($body, 200);
    }
    private function resolveUrl(string $base, string $reference): string
    {
        if (preg_match('#^https?://#i', $reference) === 1) {
            return $reference;
        }

        $parts = parse_url($base);
        if (!is_array($parts)) {
            throw new RemoteDirectoryException('remote_redirect_invalid', 'The redirect could not be resolved.');
        }

        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        if (str_starts_with($reference, '//')) {
            return $scheme . ':' . $reference;
        }

        if (str_starts_with($reference, '/')) {
            return $scheme . '://' . $host . $port . $reference;
        }

        $path = $parts['path'] ?? '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $scheme . '://' . $host . $port . $directory . $reference;
    }
    private function fetchMessage(string $reason): string
    {
        return match ($reason) {
            'ssrf_blocked' => 'This address is not allowed for security reasons.',
            'invalid_url' => 'The profile address is invalid.',
            'dns_failed' => 'The profile\'s server could not be found.',
            default => 'The profile could not be fetched.',
        };
    }
    public function collectionCount(?string $url): ?int
    {
        if ($url === null) {
            return null;
        }

        try {
            $collection = $this->fetchJson($url, self::ACTIVITY_ACCEPT);
        } catch (RemoteDirectoryException) {
            return null;
        }

        return $this->values->integer($collection['totalItems'] ?? null);
    }
}
