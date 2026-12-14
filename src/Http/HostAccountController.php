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
 * Inline host account routes that used to live in the front controller's
 * dispatch: follow-request handling for locked accounts, profile display
 * name updates, verified email changes, session listing/revocation and
 * TOTP enrollment endpoints. Returns null for non-matching paths so the
 * core kernel keeps owning the neutral follow/profile contracts.
 *
 * Extracted from FrontController behind the unchanged routing.
 */
final class HostAccountController
{
    private ?string $requestId = null;

    public function __construct(
        private readonly Runtime $runtime,
        private readonly DispatchPipeline $pipeline,
    ) {
    }

    public function handle(Request $request, ?AuthenticatedSession $session, ?string $userId): ?Response
    {
        $requestId = $request->attribute('request_id');
        $this->requestId = is_string($requestId) ? $requestId : null;

        if (preg_match('#^/api/v1/accounts/([^/]+)/follow$#', $request->path, $matches) === 1
            && in_array($request->method, ['POST', 'DELETE'], true)
        ) {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $targetId = rawurldecode($matches[1]);
            $target = $this->runtime->accountsAuth->accounts->find($targetId)
                ?? $this->runtime->accountsAuth->accounts->findByHandle($targetId);

            if ($target !== null) {
                if ($request->method === 'DELETE') {
                    // Withdrawing a request must also clear the pending row; the
                    // core unfollow below handles an already accepted edge.
                    $this->runtime->community->followRequests->withdraw($target->id, $userId);
                } elseif ($this->runtime->community->preferences->forAccount($target->id)['locked'] === true) {
                    $request = $this->runtime->community->followRequests->requestFromLocal($target->id, $userId);

                    return Response::json([
                        'requested' => true,
                        'request' => $request,
                        'relationship' => [
                            'id' => $target->id,
                            'following' => false,
                            'followed_by' => false,
                            'blocking' => false,
                            'muting' => false,
                            'requested' => true,
                        ],
                    ]);
                }
            }
        }

        if ($request->method === 'PATCH' && $request->path === '/api/v1/host/profile') {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $body = json_decode($request->body, true);
            if (!is_array($body) || !array_key_exists('display_name', $body) || !is_string($body['display_name'])) {
                return $this->apiError(422, 'invalid_profile', 'The display name is missing.', ['display_name' => 'Please enter a display name.']);
            }

            $displayName = trim($body['display_name']);
            if (mb_strlen($displayName) > 80) {
                return $this->apiError(422, 'invalid_profile', 'The display name is too long.', ['display_name' => 'At most 80 characters.']);
            }

            $this->runtime->accountsAuth->accounts->updateDisplayName($userId, $displayName === '' ? null : $displayName);
            try {
                $this->runtime->app->profileUpdates?->publish($userId);
            } catch (Throwable) {
                // The local edit stays; a peer update is retried on the next
                // profile change instead of failing the member's request.
            }
            $account = $this->runtime->accountsAuth->accounts->find($userId);

            return Response::json([
                'account' => [
                    'handle' => $userId,
                    'display_name' => $account?->name() ?? $userId,
                ],
            ]);
        }

        if ($request->method === 'POST' && $request->path === '/api/v1/host/email-change') {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $rateLimited = $this->pipeline->enforceIdentityRateLimit('host.email_change', $userId, 5, 900);
            if ($rateLimited !== null) {
                return $rateLimited;
            }

            $body = json_decode($request->body, true);
            $email = is_array($body) && is_string($body['email'] ?? null) ? $body['email'] : '';
            $password = is_array($body) && is_string($body['password'] ?? null) ? $body['password'] : '';

            $error = $this->runtime->accountsAuth->emailChange->request($userId, $email, $password);
            if ($error !== null) {
                return match ($error) {
                    'invalid_password' => $this->apiError(403, 'invalid_password', 'The password is incorrect.'),
                    'email_taken' => $this->apiError(409, 'email_taken', 'This email address is already in use.'),
                    'email_unchanged' => $this->apiError(422, 'email_unchanged', 'This is already the account email address.'),
                    default => $this->apiError(422, 'invalid_email', 'Please enter a valid email address.'),
                };
            }

            return Response::json(['pending_email' => strtolower(trim($email))]);
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/email-change') {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $account = $this->runtime->accountsAuth->accounts->find($userId);
            if ($account === null) {
                return $this->apiError(404, 'not_found', 'The account was not found.');
            }

            return Response::json([
                'email' => $account->email,
                'pending' => $this->runtime->accountsAuth->emailChange->pendingFor($userId),
            ]);
        }

        if ($request->method === 'DELETE' && $request->path === '/api/v1/host/email-change') {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $this->runtime->accountsAuth->emailChange->cancelForAccount($userId);

            return Response::json(['cancelled' => true]);
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/sessions') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $current = $session->session->idHash;
            $sessions = [];
            foreach ($this->runtime->accountsAuth->sessions->listForAccount((string) $session->userId()) as $row) {
                $sessions[] = [
                    'id' => $row['id_hash'],
                    'created_at' => $row['created_at'],
                    'expires_at' => $row['expires_at'],
                    'user_agent' => $row['user_agent'],
                    'ip' => $row['ip_hash'] === null ? null : substr((string) $row['ip_hash'], 0, 12),
                    'current' => $row['id_hash'] === $current,
                ];
            }

            return Response::json(['sessions' => $sessions]);
        }

        if ($request->method === 'POST' && $request->path === '/api/v1/host/sessions/revoke-others') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $revoked = $this->runtime->accountsAuth->sessions->revokeOtherSessions(
                (string) $session->userId(),
                $session->session->idHash,
            );

            return Response::json(['revoked' => $revoked]);
        }

        if ($request->method === 'DELETE'
            && preg_match('#^/api/v1/host/sessions/([0-9a-f]{64})$#', $request->path, $matches) === 1
        ) {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $revoked = $this->runtime->accountsAuth->sessions->revokeSession((string) $session->userId(), $matches[1]);
            if (!$revoked) {
                return $this->apiError(404, 'session_not_found', 'No such session.');
            }

            return Response::json(['revoked' => true]);
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/mfa') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json(['mfa' => $this->runtime->accountsAuth->mfa->status((string) $session->userId())]);
        }

        if ($request->method === 'POST' && $request->path === '/api/v1/host/mfa/totp/begin') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $enrollment = $this->runtime->accountsAuth->mfa->begin((string) $session->userId());
            if ($enrollment === null) {
                return $this->apiError(409, 'mfa_already_enabled', 'Two-factor sign-in is already enabled. Disable it first to enroll a new authenticator.');
            }

            return Response::json($enrollment);
        }

        if ($request->method === 'POST' && $request->path === '/api/v1/host/mfa/totp/confirm') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $rateLimited = $this->pipeline->enforceIdentityRateLimit('host.mfa_confirm', (string) $session->userId(), 10, 900);
            if ($rateLimited !== null) {
                return $rateLimited;
            }

            $body = json_decode($request->body, true);
            $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : '';

            try {
                $result = $this->runtime->accountsAuth->mfa->confirm((string) $session->userId(), $code);
            } catch (Throwable) {
                return $this->apiError(409, 'no_pending_enrollment', 'No two-factor enrollment is in progress.');
            }
            if ($result === null) {
                return $this->apiError(422, 'invalid_code', 'That code is incorrect. Check your authenticator and try again.');
            }

            return Response::json($result);
        }

        if ($request->method === 'POST' && $request->path === '/api/v1/host/mfa/totp/disable') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $rateLimited = $this->pipeline->enforceIdentityRateLimit('host.mfa_disable', (string) $session->userId(), 10, 900);
            if ($rateLimited !== null) {
                return $rateLimited;
            }

            $body = json_decode($request->body, true);
            $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : '';

            if (!$this->runtime->accountsAuth->mfa->disable((string) $session->userId(), $code)) {
                return $this->apiError(403, 'invalid_code', 'A current authenticator code is required to disable two-factor sign-in.');
            }

            return Response::json(['disabled' => true]);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function apiError(int $status, string $code, string $message, array $fields = []): Response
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
