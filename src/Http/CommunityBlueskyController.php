<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Domain\Atproto\AtprotoPublishFailedException;
use AlohaSocial\Core\Service\Atproto\AtprotoFollowException;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\Atproto\AtprotoPostRejectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoPublishDisabledException;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Federation\Atproto\AtprotoPublicationDeliveryStatus;

use function array_filter;
use function array_values;
use function is_string;
use function preg_match;
use function rawurldecode;
use function trim;

/**
 * Bluesky bridge routes: connection, app passwords, sessions, follows, publish and diagnostics.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityBlueskyController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/bluesky') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your Bluesky connection.');
            }

            return Response::json([
                'account' => $this->runtime->federation->blueskyAccounts->status($userId),
                'publish_enabled' => $this->runtime->config->atprotoPublish,
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/bluesky/diagnostics') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to diagnose your Bluesky connection.');
            }

            return Response::json([
                'diagnostics' => $this->runtime->federation->blueskyAccounts->diagnose($userId),
            ]);
        }

        if ($method === 'GET' && $path === '/api/v1/host/bluesky/app-passwords') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to manage Bluesky app passwords.');
            }

            return Response::json($this->runtime->federation->blueskyAccounts->appPasswords($userId));
        }

        if ($method === 'POST' && $path === '/api/v1/host/bluesky/app-passwords') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to manage Bluesky app passwords.');
            }

            $body = $this->support->jsonBody($request);
            $password = $this->runtime->federation->blueskyAccounts->createAppPassword(
                $userId,
                is_string($body['name'] ?? null) ? $body['name'] : '',
            );

            // The plaintext password exists only in this response; it is
            // never stored, logged or echoed again.
            return Response::json(['password' => $password], 201);
        }

        if ($method === 'DELETE'
            && preg_match('#^/api/v1/host/bluesky/app-passwords/(.+)$#', $path, $matches) === 1
        ) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to manage Bluesky app passwords.');
            }

            return Response::json(
                $this->runtime->federation->blueskyAccounts->revokeAppPassword($userId, rawurldecode($matches[1])),
            );
        }

        if ($method === 'GET' && $path === '/api/v1/host/bluesky/sessions') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your Bluesky sessions.');
            }

            return Response::json($this->runtime->federation->blueskyAccounts->pdsSessions($userId));
        }

        if ($method === 'GET' && $path === '/api/v1/host/bluesky/publication-status') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your Bluesky publication status.');
            }

            $postId = trim((string) ($request->queryParam('post_id') ?? ''));
            $accountDid = trim((string) ($request->queryParam('account_did') ?? ''));
            if ($postId === '' || preg_match('/^did:[a-z0-9]+:[A-Za-z0-9._:%-]+$/', $accountDid) !== 1) {
                return $this->support->error(422, 'invalid_request', 'A post ID and linked Bluesky identity are required.');
            }

            $identity = $this->runtime->federation->pdsRepository->identityForUser($userId);
            $external = $this->runtime->federation->blueskyAccounts->status($userId);
            $allowedDids = array_values(array_filter([
                $identity?->did,
                $external['connected'] === true ? ($external['did'] ?? null) : null,
            ], 'is_string'));
            if (!in_array($accountDid, $allowedDids, true)) {
                return $this->support->error(404, 'atproto_account_not_connected', 'This Bluesky identity is not connected.');
            }

            $service = $this->runtime->app->atproto;
            if ($service === null) {
                return $this->support->error(503, 'atproto_not_configured', 'Bluesky publishing is not configured.');
            }

            try {
                $publication = $service->publicationFor($userId, $postId, $accountDid);
            } catch (PostNotFoundException) {
                return $this->support->error(404, 'not_found', 'This post does not exist.');
            }

            $defaultDid = $identity !== null ? $identity->did : null;
            if ($defaultDid === null && $external['connected'] === true && is_string($external['did'] ?? null)) {
                $defaultDid = $external['did'];
            }

            return Response::json((new AtprotoPublicationDeliveryStatus($this->runtime->database, $this->runtime->clock))->forPost(
                $userId,
                $postId,
                $accountDid,
                $defaultDid,
                $publication,
            ));
        }

        if ($method === 'POST' && $path === '/api/v1/host/bluesky/publication-status/retry') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to retry your Bluesky publication.');
            }

            $retryAfter = $this->runtime->rateLimiter->attempt('host.bluesky_publish_retry', $userId, 30, 900);
            if ($retryAfter !== null) {
                return Response::json(
                    ['error' => ['code' => 'rate_limited', 'message' => 'Too many retries. Try again later.']],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }

            $body = $this->support->jsonBody($request);
            $postId = is_string($body['post_id'] ?? null) ? trim($body['post_id']) : '';
            $accountDid = is_string($body['account_did'] ?? null) ? trim($body['account_did']) : '';
            if ($postId === '' || preg_match('/^did:[a-z0-9]+:[A-Za-z0-9._:%-]+$/', $accountDid) !== 1) {
                return $this->support->error(422, 'invalid_request', 'A post ID and linked Bluesky identity are required.');
            }

            $identity = $this->runtime->federation->pdsRepository->identityForUser($userId);
            $external = $this->runtime->federation->blueskyAccounts->status($userId);
            $allowedDids = array_values(array_filter([
                $identity?->did,
                ($external['connected'] ?? false) === true ? ($external['did'] ?? null) : null,
            ], 'is_string'));
            if (!in_array($accountDid, $allowedDids, true)) {
                return $this->support->error(404, 'atproto_account_not_connected', 'This Bluesky identity is not connected.');
            }

            $service = $this->runtime->app->atproto;
            if ($service === null) {
                return $this->support->error(503, 'atproto_not_configured', 'Bluesky publishing is not configured.');
            }

            try {
                $publication = $service->publicationFor($userId, $postId, $accountDid);
            } catch (PostNotFoundException) {
                return $this->support->error(404, 'not_found', 'This post does not exist.');
            }

            $defaultDid = $identity?->did
                ?? (($external['connected'] ?? false) === true && is_string($external['did'] ?? null)
                    ? $external['did']
                    : null);
            $status = new AtprotoPublicationDeliveryStatus($this->runtime->database, $this->runtime->clock);
            $retried = $status->retry($userId, $postId, $accountDid, $defaultDid, $publication);
            if ($retried === null) {
                return $this->support->error(409, 'not_retryable', 'This Bluesky delivery has no failed job to retry.');
            }

            return Response::json($retried);
        }

        if ($method === 'GET' && $path === '/api/v1/host/bluesky/follows') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to see your Bluesky follows.');
            }

            $subjectDid = trim((string) ($request->queryParam('did') ?? ''));
            $service = $this->runtime->app->atprotoFollows;
            if ($service === null) {
                return $this->support->error(503, 'atproto_not_configured', 'Bluesky follows are not configured.');
            }

            $follow = $subjectDid === '' ? null : $service->find($userId, $subjectDid);
            return Response::json([
                'follow' => $follow?->toArray(),
                'available' => $service->isAvailable($userId),
            ]);
        }

        if (in_array($method, ['POST', 'DELETE'], true) && $path === '/api/v1/host/bluesky/follows') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to change Bluesky follows.');
            }

            $service = $this->runtime->app->atprotoFollows;
            if ($service === null) {
                return $this->support->error(503, 'atproto_not_configured', 'Bluesky follows are not configured.');
            }

            $body = $this->support->jsonBody($request);
            $subjectDid = is_string($body['subject_did'] ?? null) ? trim($body['subject_did']) : '';
            try {
                if ($method === 'POST') {
                    return Response::json(['follow' => $service->follow($userId, $subjectDid)->toArray()], 201);
                }

                $service->unfollow($userId, $subjectDid);
                return Response::json(['unfollowed' => true]);
            } catch (AtprotoFollowException $exception) {
                $status = match ($exception->reason) {
                    AtprotoFollowException::SUBJECT_INVALID => 422,
                    AtprotoFollowException::ACCOUNT_CHANGED => 409,
                    default => 502,
                };
                return $this->support->error($status, $exception->reason, $exception->getMessage());
            } catch (AtprotoPublishDisabledException) {
                return $this->support->error(503, 'atproto_publish_disabled', 'Bluesky publishing is disabled.');
            } catch (AtprotoNotConfiguredException) {
                return $this->support->error(503, 'atproto_not_configured', 'Bluesky is not configured.');
            } catch (AtprotoAccountNotConnectedException) {
                return $this->support->error(409, 'atproto_account_not_connected', 'Connect your Bluesky account first.');
            } catch (AtprotoPublishFailedException) {
                return $this->support->error(502, 'atproto_publish_failed', 'The Bluesky follow action could not be completed. Retry the action.');
            }
        }

        if ($method === 'POST' && $path === '/api/v1/host/bluesky/connect') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = $this->support->jsonBody($request);

            return Response::json([
                'account' => $this->runtime->federation->blueskyAccounts->connect(
                    $userId,
                    is_string($body['handle'] ?? null) ? $body['handle'] : '',
                    is_string($body['app_password'] ?? null) ? $body['app_password'] : '',
                ),
            ], 201);
        }

        if ($method === 'DELETE' && $path === '/api/v1/host/bluesky') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json([
                'disconnected' => $this->runtime->federation->blueskyAccounts->disconnect($userId),
            ]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/bluesky/publish') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $service = $this->runtime->app->atproto;
            if ($service === null) {
                return $this->support->error(503, 'atproto_not_configured', 'Bluesky is not configured on this instance.');
            }

            $body = $this->support->jsonBody($request);
            $postId = is_string($body['post_id'] ?? null) ? $body['post_id'] : '';
            $accountDid = is_string($body['account_did'] ?? null) ? $body['account_did'] : null;

            try {
                return Response::json([
                    'publication' => $service->publish($userId, $postId, accountDid: $accountDid)->toArray(),
                ], 201);
            } catch (PostNotFoundException) {
                return $this->support->error(404, 'not_found', 'This post does not exist.');
            } catch (AtprotoPublishDisabledException) {
                return $this->support->error(503, 'atproto_publish_disabled', 'Mirroring to Bluesky is disabled.');
            } catch (AtprotoNotConfiguredException) {
                return $this->support->error(503, 'atproto_not_configured', 'Bluesky is not configured on this instance.');
            } catch (AtprotoAccountNotConnectedException) {
                return $this->support->error(409, 'atproto_account_not_connected', 'Connect your Bluesky account in settings first.');
            } catch (AtprotoPostRejectedException $exception) {
                return $this->support->error(
                    422,
                    'atproto_post_unsupported',
                    $exception->getMessage(),
                    ['reason' => $exception->reason],
                );
            } catch (AtprotoPublishFailedException) {
                return $this->support->error(502, 'atproto_publish_failed', 'Bluesky did not accept the post.');
            }
        }

        return null;
    }
}
