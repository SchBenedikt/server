<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Accounts\Account;

use function is_array;
use function is_string;
use function json_decode;
use function max;
use function min;
use function trim;

/**
 * Shared request helpers for the community API route clusters: error
 * shaping (with the per-request id), JSON body decoding, bounded query
 * parameters, account resolution and the shared host-community rate
 * budget. Extracted verbatim from CommunityApiController.
 *
 * @internal collaborator of CommunityApiController; not a public API.
 */
final class CommunityRequestSupport
{
    private ?string $requestId = null;

    public function __construct(
        private readonly Runtime $runtime,
    ) {
    }

    public function setRequestId(?string $requestId): void
    {
        $this->requestId = $requestId;
    }

    public function account(Request $request, ?AuthenticatedSession $session, string $parameter): ?Account
    {
        $handle = trim((string) ($request->queryParam($parameter) ?? ''));
        if ($handle !== '') {
            $account = $this->runtime->accountsAuth->accounts->findByHandle($handle);

            return $account ?? $this->runtime->accountsAuth->accounts->find($handle);
        }

        $userId = $session?->userId();

        return $userId === null ? null : $this->runtime->accountsAuth->accounts->find($userId);
    }

    /**
     * Shared host-community budget. Returns a ready 429 response when the
     * caller is over budget (callers must return it) — previously the
     * attempt result was discarded and the limiter never enforced anything.
     */
    public function limit(Request $request, ?string $ip, ?AuthenticatedSession $session): ?Response
    {
        $identity = $session?->userId() ?? $ip ?? 'anonymous';
        $retryAfter = $this->runtime->rateLimiter->attempt('host.community', $identity, 120, 60);
        if ($retryAfter === null) {
            return null;
        }

        return Response::json(
            ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests. Try again later.']
                + ($this->requestId !== null ? ['request_id' => $this->requestId] : [])],
            429,
            ['Retry-After' => (string) $retryAfter],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonBody(Request $request): array
    {
        $decoded = json_decode($request->body, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function intParam(Request $request, string $key, int $default, int $min, int $max): int
    {
        $value = $request->queryParam($key);
        if (!is_string($value) || $value === '') {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    public function cursorParam(Request $request): ?string
    {
        $cursor = $request->queryParam('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /**
     * @param array<string, string> $fields
     */
    public function error(int $status, string $code, string $message, array $fields = []): Response
    {
        $error = ['code' => $code, 'message' => $message];
        if ($this->requestId !== null) {
            $error['request_id'] = $this->requestId;
        }
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return Response::json(['error' => $error], $status);
    }
}
