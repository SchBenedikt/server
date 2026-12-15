<?php

declare(strict_types=1);

/** SPDX-License-Identifier: AGPL-3.0-or-later */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Domain\Atproto\AtprotoOAuthException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Federation\BlueskyException;
use Throwable;

use function in_array;
use function json_decode;
use function rawurlencode;
use function stripos;
use function trim;

final class AtprotoOAuthController
{
    public function __construct(private readonly Runtime $runtime) {}

    public function handle(Request $request, ?AuthenticatedSession $session): ?Response
    {
        if ($request->method === 'GET' && $request->path === '/oauth/atproto/client-metadata.json') {
            return Response::json($this->runtime->federation->atprotoOAuth->clientMetadata(), 200, ['Cache-Control' => 'public, max-age=300']);
        }
        if ($request->method === 'POST' && $request->path === '/api/v1/host/bluesky/oauth') {
            $userId = $session?->userId();
            if ($userId === null) return Response::json(['error' => ['code' => 'not_authenticated', 'message' => 'Sign in first.']], 401);
            $retryAfter = $this->runtime->rateLimiter->attempt('host.bluesky_oauth_begin', $userId, 10, 900);
            if ($retryAfter !== null) {
                return Response::json(
                    ['error' => ['code' => 'rate_limited', 'message' => 'Too many Bluesky sign-in attempts. Try again later.']],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }
            $body = json_decode($request->body, true);
            $handle = is_array($body) && is_string($body['handle'] ?? null) ? $body['handle'] : '';
            try {
                $url = $this->runtime->federation->atprotoOAuth->begin($userId, $session->session->idHash, $handle);
                return Response::json(['authorization_url' => $url]);
            } catch (BlueskyException $error) {
                return Response::json(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->status);
            } catch (AtprotoOAuthException $error) {
                return self::oauthStartFailure($error);
            } catch (Throwable) {
                return Response::json(['error' => ['code' => 'bluesky_oauth_unavailable', 'message' => 'Bluesky authorization could not be started.']], 502);
            }
        }
        if ($request->method === 'GET' && $request->path === '/oauth/atproto/callback') {
            $userId = $session?->userId();
            if ($userId === null) {
                // The flow is bound to the browser session, so an anonymous
                // callback can never succeed. Send the member back to the
                // settings page after signing in instead of landing on a
                // nonexistent /settings route.
                return new Response(303, [
                    'Location' => '/login?next=' . rawurlencode('/app#/settings'),
                    'Cache-Control' => 'no-store',
                ]);
            }
            $denial = $request->queryParam('error');
            try {
                if ($denial !== null) {
                    throw new BlueskyException(400, 'bluesky_oauth_denied', 'Bluesky authorization was cancelled.');
                }
                $this->runtime->federation->atprotoOAuth->complete(
                    $userId,
                    $session->session->idHash,
                    (string) $request->queryParam('state', ''),
                    (string) $request->queryParam('code', ''),
                    (string) $request->queryParam('iss', ''),
                );
                return new Response(303, [
                    'Location' => '/app?atproto=connected#/settings',
                    'Cache-Control' => 'no-store',
                ]);
            } catch (Throwable $error) {
                // The SPA shows a localized message per stable reason code so
                // the member knows whether to retry, sign in again or pick a
                // different handle. Never echo provider internals in the URL.
                return new Response(303, [
                    'Location' => '/app?atproto=error&atproto_error='
                        . rawurlencode(self::failureReason($error, $denial !== null))
                        . '#/settings',
                    'Cache-Control' => 'no-store',
                ]);
            }
        }
        return null;
    }

    private static function oauthStartFailure(AtprotoOAuthException $error): Response
    {
        if ($error->errorCode === 'oauth_client_not_configured') {
            return Response::json(['error' => ['code' => 'bluesky_oauth_not_configured', 'message' => 'Bluesky sign-in is not configured on this instance.']], 503);
        }
        if ($error->errorCode === 'access_denied') {
            return Response::json(['error' => ['code' => 'bluesky_oauth_denied', 'message' => 'Bluesky authorization was denied.']], 403);
        }
        if ($error->errorCode === 'transport_error' || $error->errorCode === 'invalid_response' || $error->errorCode === 'dpop_nonce_missing') {
            return Response::json(['error' => ['code' => 'bluesky_oauth_unreachable', 'message' => 'Bluesky authorization could not be reached. Try again.']], 502);
        }
        if ($error->errorCode === 'oauth_unsupported') {
            return Response::json(['error' => ['code' => 'bluesky_oauth_unsupported', 'message' => 'This server does not support the required Bluesky sign-in method.']], 502);
        }

        return Response::json(['error' => ['code' => 'bluesky_oauth_refused', 'message' => 'Bluesky refused the authorization request. Try again.']], 502);
    }

    private static function failureReason(Throwable $error, bool $denied): string
    {
        if ($denied) {
            return 'denied';
        }
        if ($error instanceof AtprotoOAuthException) {
            if ($error->errorCode === 'invalid_response' && stripos($error->getMessage(), 'issuer does not match') !== false) {
                return 'invalid';
            }
            if ($error->errorCode === 'access_denied') {
                return 'denied';
            }
            if (in_array($error->errorCode, ['transport_error', 'invalid_response', 'dpop_nonce_missing', 'oauth_unsupported', 'oauth_client_not_configured'], true)) {
                return 'unavailable';
            }

            return 'exchange';
        }
        if (!$error instanceof BlueskyException) {
            return 'unavailable';
        }

        return match ($error->errorCode) {
            'bluesky_oauth_state_invalid' => 'expired',
            'bluesky_oauth_callback_invalid' => 'incomplete',
            'bluesky_oauth_flow_invalid' => 'invalid',
            'bluesky_identity_mismatch' => 'mismatch',
            'bluesky_handle_invalid' => 'invalid_handle',
            'bluesky_handle_unknown' => 'unknown_handle',
            'bluesky_oauth_denied' => 'denied',
            'bluesky_oauth_issuer_mismatch' => 'invalid',
            'bluesky_oauth_unreachable', 'bluesky_oauth_invalid_response',
            'bluesky_oauth_unsupported', 'bluesky_oauth_not_configured' => 'unavailable',
            'bluesky_oauth_refused' => 'exchange',
            default => 'exchange',
        };
    }
}
