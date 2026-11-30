<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Admin;

use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;

use function is_string;
use function parse_url;
use function str_starts_with;
use function strcasecmp;
use function strtolower;
use function ltrim;

/**
 * Host-side remote-media block enforced on the shared bounded client.
 *
 * Core fetches remote media through `RemoteMediaFetcher`, which is the only
 * bounded-GET caller that advertises the media `Accept` signature
 * (`image/jpeg, image/png, …`). Every other bounded consumer — actor and
 * inbox resolution, thread context, link-preview documents, delivery
 * receipts — sends a different `Accept`, so decorating `requestBounded()`
 * refuses media byte downloads (post media, emoji art, link-card images)
 * from {@see MediaBlocks}-listed hosts without touching federation
 * traffic to the same domains. Redirect hops re-enter
 * the fetcher with the same headers, so each hop is checked against the
 * list as well.
 *
 * The refusal surfaces to core as a transport failure, which the remote
 * media pipeline already records as a skipped fetch — no core change is
 * required for the policy to take effect.
 */
final class MediaBlockHttpClient implements BoundedHttpClient
{
    /**
     * The `Accept` prefix core's RemoteMediaFetcher sends for every media
     * kind (image, video, audio). Kept in sync with that constant; a core
     * bump that changes the signature must update this prefix.
     */
    private const MEDIA_ACCEPT_PREFIX = 'image/jpeg, image/png, image/webp, image/gif';

    public function __construct(
        private readonly BoundedHttpClient $inner,
        private readonly MediaBlocks $blocks,
    ) {
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSeconds = 10,
    ): HttpResponse {
        return $this->inner->request($method, $url, $headers, $body, $timeoutSeconds);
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
        if ($this->isBlockedMediaFetch($method, $url, $headers)) {
            throw new HttpClientException('Remote media fetch refused: the host is on the instance media block list.');
        }

        return $this->inner->requestBounded(
            $method,
            $url,
            $headers,
            $body,
            $timeoutSeconds,
            $maxBytes,
            $resolvedIps,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function isBlockedMediaFetch(string $method, string $url, array $headers): bool
    {
        if ($method !== 'GET') {
            return false;
        }

        $accept = null;
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Accept') === 0) {
                $accept = is_string($value) ? $value : null;
                break;
            }
        }
        if ($accept === null || !str_starts_with(strtolower(ltrim($accept)), self::MEDIA_ACCEPT_PREFIX)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }

        $normalized = MediaBlocks::normalize($host);

        return $normalized !== null && $this->blocks->has($normalized);
    }
}
