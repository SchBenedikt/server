<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Mastodon;

/**
 * One normalized stream event produced by {@see MastodonStreamPump}.
 *
 * `eventId` is the durable broker cursor and is always set: transports use it
 * for `Last-Event-ID` (SSE) or resume cursors (WebSocket). `event` is null
 * for cursor-only advances — events that stayed invisible to the subscriber,
 * lost their payload or failed serialization — which transports may collapse
 * to a bare id frame or drop entirely. `data` is the status or notification
 * array for `update`/`notification`, and the raw status id string for
 * `delete`.
 */
final readonly class StreamMessage
{
    /**
     * @param array<string, mixed>|string|null $data
     */
    public function __construct(
        public string $eventId,
        public ?string $event,
        public array|string|null $data,
    ) {
    }
}
