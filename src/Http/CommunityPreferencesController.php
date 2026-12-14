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
use Throwable;

/**
 * Per-account host preferences.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityPreferencesController implements CommunityRouteHandler
{
    public function __construct(
        private readonly Runtime $runtime,
        private readonly CommunityRequestSupport $support,
    ) {
    }

    public function handle(Request $request, ?AuthenticatedSession $session, ?string $ip = null): ?Response
    {
        $path = $request->path;
        $method = $request->method;
        $userId = $session?->userId();

        if ($method === 'GET' && $path === '/api/v1/host/preferences') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your settings.');
            }

            return Response::json(['preferences' => $this->runtime->community->preferences->forAccount($userId)]);
        }

        if (in_array($method, ['PATCH', 'PUT'], true) && $path === '/api/v1/host/preferences') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $payload = $this->support->jsonBody($request);
            $cleanupPending = [];
            $preferences = $this->runtime->community->preferences->update($userId, $payload);
            foreach ([
                'mirror_likes_to_atproto' => 'like',
                'mirror_boosts_to_atproto' => 'repost',
            ] as $setting => $kind) {
                if (($payload[$setting] ?? null) !== false) {
                    continue;
                }
                try {
                    $this->runtime->app->atprotoInteractions?->removeAllForUser($userId, $kind);
                    $cleanupPending[$setting] = false;
                } catch (Throwable) {
                    // Disabling mirroring takes effect immediately. Keep
                    // the ledger row so another settings save can retry.
                    $cleanupPending[$setting] = true;
                }
            }
            try {
                $this->runtime->app->profileUpdates?->publish($userId);
            } catch (\Throwable) {
                // Keep the local preference even when a peer update cannot
                // be queued; the next edit publishes the current document.
            }

            return Response::json([
                'preferences' => $preferences,
                'mirror_cleanup_pending' => $cleanupPending,
            ]);
        }

        return null;
    }
}
