<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Federation\Mastodon\MastodonStreamPump;
use AlohaSocial\Server\Support\LogRedactor;

/** Authenticated, bounded SSE transport for the supported Mastodon channels. */
final class MastodonStreamingController
{
    public function __construct(
        private readonly Runtime $runtime,
        private readonly int $maxDurationSeconds = 25,
        private readonly int $pollIntervalMicroseconds = 1_000_000,
    ) {
    }

    public function handle(Request $request): ?Response
    {
        if (!$this->matches($request->path)) {
            return null;
        }
        if ($request->method !== 'GET') {
            return $this->error(405, 'method_not_allowed', 'Use GET to open an event stream.');
        }
        if (!$this->runtime->config->mastodonApi) {
            return $this->error(503, 'mastodon_api_disabled', 'Mastodon-compatible streaming is disabled.');
        }

        $userId = $request->userId;
        if ($userId === null || ($request->attribute('mastodon_oauth') ?? false) !== true) {
            return $this->error(401, 'unauthorized', 'A valid Mastodon OAuth bearer token is required.');
        }
        $stream = $request->queryParam('stream', 'user');
        if (!MastodonStreamPump::supports($stream)) {
            return $this->error(422, 'unsupported_stream', 'This Mastodon streaming channel is not supported.');
        }
        if (!MastodonStreamPump::scopesAllow($request->scopes, $stream)) {
            return $this->error(403, 'insufficient_scope', 'The access token needs ' . MastodonStreamPump::requiredScope($stream) . '.');
        }

        $listId = null;
        if ($stream === 'list') {
            $listId = trim((string) $request->queryParam('list', ''));
            if ($listId === '') {
                return $this->error(400, 'missing_list_id', 'The list stream requires a list id.');
            }
            $ownedList = $this->runtime->database->fetchValue(
                'SELECT id FROM social_account_list WHERE id = :list_id AND user_id = :user_id',
                ['list_id' => $listId, 'user_id' => $userId],
            );
            if (!is_string($ownedList)) {
                return $this->error(404, 'list_not_found', 'The list is not available.');
            }
        }

        $hashtags = [];
        if (str_starts_with($stream, 'hashtag')) {
            $hashtags = MastodonStreamPump::hashtagsFor((string) $request->queryParam('tag', ''));
            if ($hashtags === []) {
                return $this->error(422, 'invalid_hashtag', 'The hashtag stream requires a valid tag parameter.');
            }
        }

        $cursor = trim((string) (
            $request->header('last-event-id')
            ?? $request->queryParam('cursor')
            ?? $request->queryParam('last_event_id')
            ?? $request->queryParam('since_id', '')
        ));
        if ($cursor !== '' && preg_match('/^[a-f0-9]{24}$/D', $cursor) !== 1) {
            return $this->error(400, 'invalid_cursor', 'The Last-Event-ID cursor is invalid.');
        }

        $token = $this->bearerToken($request);
        if ($token === null) {
            return $this->error(401, 'unauthorized', 'A valid Mastodon OAuth bearer token is required.');
        }
        if (!$this->runtime->app->eventBroker instanceof EventBroker) {
            return $this->error(503, 'stream_unavailable', 'The durable event broker is not configured.');
        }

        try {
            $pump = new MastodonStreamPump(
                $this->runtime,
                $userId,
                $token,
                $stream,
                $request->scopes,
                listId: $listId,
                hashtags: $hashtags,
                cursor: $cursor === '' ? null : $cursor,
            );
        } catch (\Throwable) {
            return $this->error(503, 'stream_unavailable', 'The event broker could not open this stream.');
        }
        try {
            $cursorValid = $pump->cursorIsValid();
        } catch (\Throwable $exception) {
            error_log('Mastodon SSE cursor check failed: ' . LogRedactor::text($exception->getMessage(), 300));

            return $this->error(503, 'stream_unavailable', 'The event broker could not open this stream.');
        }
        if (!$cursorValid) {
            return $this->error(410, 'cursor_expired', 'The stream cursor is no longer available; resync over REST.');
        }

        return Response::stream(
            fn (): iterable => $this->frames($pump),
            [
                'Content-Type' => 'text/event-stream; charset=utf-8',
                'Cache-Control' => 'no-cache, no-transform',
                'Connection' => 'keep-alive',
                'X-Accel-Buffering' => 'no',
            ],
        );
    }

    /** @return iterable<string> */
    private function frames(MastodonStreamPump $pump): iterable
    {
        $deadline = hrtime(true) + max(1, $this->maxDurationSeconds) * 1_000_000_000;
        $lastHeartbeat = hrtime(true);

        while (!connection_aborted() && hrtime(true) < $deadline) {
            try {
                $messages = $pump->drain();
            } catch (\Throwable $exception) {
                // Headers are already sent; end the stream cleanly (the
                // client reconnects with Last-Event-ID) instead of letting
                // the exception abort the response mid-frame.
                error_log('Mastodon SSE stream failed: ' . LogRedactor::text($exception->getMessage(), 300));

                return;
            }
            if ($messages === null) {
                return;
            }

            foreach ($messages as $message) {
                $id = 'id: ' . $this->sseField($message->eventId) . "\n";
                if ($message->event === null) {
                    yield $id . "\n";
                    continue;
                }
                try {
                    $data = json_encode($message->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                } catch (\Throwable) {
                    yield $id . "\n";
                    continue;
                }
                yield $id . 'event: ' . $message->event . "\ndata: " . $data . "\n\n";
            }

            if ($messages !== []) {
                continue;
            }
            if (hrtime(true) - $lastHeartbeat >= 10_000_000_000) {
                $lastHeartbeat = hrtime(true);
                yield ": keepalive\n\n";
            }
            usleep(max(10_000, $this->pollIntervalMicroseconds));
        }
    }

    private function matches(string $path): bool
    {
        return $path === rtrim($this->runtime->config->mastodonPrefix, '/') . '/streaming'
            || $path === '/api/v1/streaming';
    }

    private function bearerToken(Request $request): ?string
    {
        $authorization = trim((string) $request->header('authorization'));

        return preg_match('/^Bearer\s+([A-Za-z0-9_-]{40,128})$/i', $authorization, $matches) === 1
            ? $matches[1]
            : null;
    }

    private function sseField(string $value): string
    {
        return str_replace(["\r", "\n"], '', $value);
    }

    private function error(int $status, string $code, string $message): Response
    {
        return Response::json(['error' => $message, 'error_code' => $code], $status);
    }
}
