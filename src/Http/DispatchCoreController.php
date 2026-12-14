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
use AlohaSocial\Server\Auth\SessionIssue;
use AlohaSocial\Server\Bootstrap\Runtime;

/**
 * The dispatch core, extracted from FrontController: CORS preflight and
 * path rewrites, session resolution, the authenticator chain (Mastodon
 * OAuth, ATProto session, streaming), account-deletion guard, host page
 * and API delegation, CSRF enforcement, sub-controller sequence,
 * first-party scope assignment and the core-kernel hand-off via
 * {@see DispatchPipeline}.
 *
 * The facade keeps only the entry-point concerns (request id, cache
 * policy, CORS decoration of the final response, HTTP metrics) and
 * delegates here. Response rendering helpers for classic pages live
 * with the core because the dispatch admin gate still renders the
 * legacy error page.
 */
final class DispatchCoreController
{
    private const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly Runtime $runtime,
        private readonly ClientApiCors $clientApiCors,
        private readonly MastodonInstanceController $mastodonInstance,
        private readonly MetricsController $metricsController,
        private readonly MastodonOAuthController $mastodonOAuth,
        private readonly MastodonStreamingController $mastodonStreaming,
        private readonly AtprotoSessionController $atprotoSession,
        private readonly AtprotoOAuthController $atprotoOAuth,
        private readonly AtprotoIdentityController $atprotoIdentity,
        private readonly FederationController $federation,
        private readonly HostPagesController $hostPages,
        private readonly HostApisController $hostApis,
        private readonly InteractionsController $interactions,
        private readonly DispatchPipeline $pipeline,
        private readonly HostAccountController $hostAccount,
        private readonly AdminApiController $adminApi,
        private readonly CommunityApiController $communityApi,
    ) {
    }

    /**
     * @param array<string, string> $cookies the request's cookies
     */
    public function dispatch(Request $request, array $cookies = [], ?string $userAgent = null, ?string $ip = null): Response
    {
        // CORS preflights carry no credentials and must be answered before
        // any session or bearer work; the call that follows is authenticated
        // exactly as a same-origin request would be.
        if ($request->method === 'OPTIONS' && $this->clientApiCors->isScoped($request->path)) {
            return $this->clientApiCors->preflight();
        }

        // Clients probe /api/v2/instance at the instance root while the
        // compatibility surface lives under the configured prefix; rewrite
        // before routing so the core instance route answers.
        if ($request->method === 'GET' && $request->path === '/api/v2/instance') {
            $request = new Request(
                method: 'GET',
                path: rtrim($this->runtime->config->mastodonPrefix, '/') . '/instance',
                query: $request->query,
                headers: $request->headers,
                body: $request->body,
                attributes: $request->attributes,
                remoteAddress: $request->remoteAddress,
            );
        }

        $instanceSubroute = $this->mastodonInstance->handle($request);
        if ($instanceSubroute !== null) {
            return $instanceSubroute;
        }

        $cookieName = $this->runtime->config->effectiveSessionCookieName();
        $rawCookie = $cookies[$cookieName]
            ?? ($cookieName !== $this->runtime->config->sessionCookieName
                ? ($cookies[$this->runtime->config->sessionCookieName] ?? null)
                : null);
        $rawCookie = is_string($rawCookie) && $rawCookie !== '' ? $rawCookie : null;

        $session = $this->runtime->accountsAuth->sessions->resolve($rawCookie);
        $sessionUserId = $session?->userId();

        if ($request->method === 'GET' && $request->path === '/metrics') {
            return $this->metricsController->handle($request, $session);
        }

        $request = $this->mastodonOAuth->authenticate($request);

        $streamingResponse = $this->mastodonStreaming->handle($request);
        if ($streamingResponse !== null) {
            return $streamingResponse;
        }

        // The native API owns this path for first-party clients, but a
        // Mastodon OAuth client expects the Mastodon status-list response.
        // Keep native sessions on the neutral contract and route bearer tokens
        // through the configured compatibility handler.
        if ($sessionUserId === null
            && ($request->attributes['mastodon_oauth'] ?? false) === true
            && $request->path === '/api/v1/timelines/home'
        ) {
            $request = new Request(
                method: $request->method,
                path: rtrim($this->runtime->config->mastodonPrefix, '/') . '/timelines/home',
                query: $request->query,
                headers: $request->headers,
                body: $request->body,
                attributes: $request->attributes,
                remoteAddress: $request->remoteAddress,
                userId: $request->userId,
                scopes: $request->scopes,
            );
        }

        $atprotoSessionResponse = $this->atprotoSession->handle($request);
        if ($atprotoSessionResponse !== null) {
            return $atprotoSessionResponse;
        }

        $request = $this->atprotoSession->authenticate($request);

        $deletionResponse = $this->pipeline->rejectAccountDeletionAccess($request, $session);
        if ($deletionResponse !== null) {
            return $deletionResponse;
        }

        if ($request->method === 'GET' && $request->path === '/oauth/atproto/client-metadata.json') {
            return $this->atprotoOAuth->handle($request, $session) ?? Response::json([]);
        }

        // Public ActivityPub/NodeInfo documents the core does not route. This
        // must run before the compatibility API so a post URL can negotiate
        // between its internal JSON shape and its Note document.
        $federationResponse = $this->federation->handle($request);
        if ($federationResponse !== null) {
            return $federationResponse;
        }

        if ($request->method === 'GET' && $request->path === '/readyz') {
            $readiness = $this->runtime->administration->service->readiness();

            return Response::json($readiness, ($readiness['ready'] ?? false) ? 200 : 503);
        }

        if ($request->path === '/setup' && in_array($request->method, ['GET', 'POST'], true)) {
            return $request->method === 'GET'
                ? $this->hostPages->setupForm($request, $session, $rawCookie, $userAgent, $ip)
                : $this->hostPages->setupSubmit($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'GET' && $request->path === '/login') {
            $notice = null;
            if ($request->queryParam('registered') === '1') {
                $notice = 'Your account is ready. You can sign in now.';
            } elseif ($request->queryParam('verify') === '1') {
                $notice = 'Check your email for a verification link to activate your account.';
            } elseif ($request->queryParam('pending') === '1') {
                $notice = 'Your account was created. An administrator still has to approve it.';
            } elseif ($request->queryParam('reset') === '1') {
                $notice = 'Your password was changed. Please sign in again.';
            } elseif ($request->queryParam('setup') === '1') {
                $notice = 'The instance is configured. Sign in with the administrator account you created.';
            }

            return $this->hostPages->loginForm(
                $session,
                $rawCookie,
                $userAgent,
                $ip,
                $notice,
                $this->safeReturnPath($request->queryParam('next')),
            );
        }

        if ($request->method === 'POST' && $request->path === '/login') {
            return $this->hostPages->login($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'POST' && $request->path === '/login/mfa') {
            return $this->hostPages->loginMfa($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->path === '/signup' && in_array($request->method, ['GET', 'POST'], true)) {
            // The form stays reachable while registration is closed: an
            // invitation code is the administrator's way back in, and the
            // service — not this route — decides whether a submission is
            // allowed.
            return $request->method === 'GET'
                ? $this->hostPages->signupForm($session, $rawCookie, $userAgent, $ip)
                : $this->hostPages->signup($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'POST' && $request->path === '/logout') {
            return $this->hostPages->logout($request, $session, $rawCookie);
        }

        if ($request->method === 'GET' && $request->path === '/') {
            return $this->hostPages->home($session);
        }

        if ($request->method === 'GET' && $request->path === '/forgot-password') {
            return $this->hostPages->forgotPasswordForm($session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'POST' && $request->path === '/forgot-password') {
            return $this->hostPages->forgotPassword($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'GET' && $request->path === '/reset-password') {
            return $this->hostPages->resetPasswordForm($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'POST' && $request->path === '/reset-password') {
            return $this->hostPages->resetPassword($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'GET' && $request->path === '/verify-email') {
            return $this->hostPages->verifyEmail($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'POST' && $request->path === '/verify-email/resend') {
            return $this->hostPages->resendVerification($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'GET' && $request->path === '/verify-email-change') {
            return $this->hostPages->verifyEmailChange($request, $session, $rawCookie, $userAgent, $ip);
        }

        if ($request->method === 'GET' && $request->path === '/app') {
            return $this->hostPages->appPage($session);
        }

        if ($request->method === 'GET' && $request->path === '/admin') {
            if ($session?->account?->isAdmin() !== true) {
                // An anonymous session cookie is still a session object. It
                // must be sent to the login page, not shown a misleading 403
                // after the instance moves to a real domain and its old
                // cookie can no longer identify the administrator.
                return $session?->account === null ? $this->redirect('/login?next=%2Fadmin') : $this->page('error', [
                    'message' => 'This page is reserved for the administration.',
                ], 'No access', 403);
            }

            // The standalone HTML console remains the primary admin UI.
            // The SPA admin stays available at /app#/admin.
            return $this->hostPages->adminConsole($session);
        }

        if ($request->method === 'GET' && $request->path === '/favicon.ico') {
            return Response::empty(204);
        }

        // Read-only host APIs (profiles, live updates, remote lookups,
        // batched interactions/posts, federated timeline, quoted posts)
        // live in HostApisController; null means "not a host API route".
        if (($hostApiResponse = $this->hostApis->handle($request, $session, $ip)) !== null) {
            return $hostApiResponse;
        }

        // A successfully authenticated bearer credential (Mastodon OAuth or
        // AT Protocol session) is the identity the caller presented: it wins
        // over an ambient session cookie, whose owner may be a different
        // account (shared browser, stale cookie). Letting the session
        // silently upgrade a scoped token to full access would defeat the
        // token's scopes, and the session CSRF check would then refuse the
        // request for the wrong reason instead of running it as the token.
        $bearerUserId = $request->userId;
        $sessionWins = $sessionUserId !== null && $bearerUserId === null;
        $userId = $bearerUserId ?? $sessionUserId;

        $protocolEndpoint = in_array($request->path, ['/api/v1/apps', '/oauth/token', '/oauth/revoke'], true);
        if (!$protocolEndpoint && $sessionWins && in_array($request->method, self::MUTATING_METHODS, true)) {
            $token = $this->csrfToken($request);
            if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $token)) {
                return Response::json(
                    [
                        'error' => [
                            'code' => 'csrf_token_invalid',
                            'message' => 'The CSRF token is missing or invalid.',
                        ],
                    ],
                    403,
                );
            }
        }

        $request = $this->pipeline->linkDirectConversation($request, $userId);

        // Remote replies and like/boost interceptions live in
        // InteractionsController; null means "not an interaction route".
        if (($interactionResponse = $this->interactions->handle($request, $userId)) !== null) {
            return $interactionResponse;
        }

        $mastodonOAuthResponse = $this->mastodonOAuth->handle($request, $session);
        if ($mastodonOAuthResponse !== null) {
            return $mastodonOAuthResponse;
        }

        $oauthResponse = $this->atprotoOAuth->handle($request, $session);
        if ($oauthResponse !== null) return $oauthResponse;

        $atprotoResponse = $this->atprotoIdentity->handle($request, $session);
        if ($atprotoResponse !== null) {
            return $atprotoResponse;
        }

        $adminResponse = $this->adminApi->handle($request, $session);
        if ($adminResponse !== null) {
            return $adminResponse;
        }

        $communityResponse = $this->communityApi->handle($request, $session, $ip);
        if ($communityResponse !== null) {
            return $communityResponse;
        }

        // Follow-request handling for locked accounts, profile updates,
        // email changes, session management and TOTP enrollment live in
        // HostAccountController; null means "not an account route".
        if (($accountResponse = $this->hostAccount->handle($request, $session, $userId)) !== null) {
            return $accountResponse;
        }



        $rateLimited = $this->pipeline->enforceRateLimit($request, $userId);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        // A first-party session (and no bearer credential) is full access, so
        // the compatibility routes' scope middleware sees every scope.
        // Bearer-token requests keep the identity and scopes their
        // authenticator supplied, even when a session cookie rides along.
        $authenticated = $sessionWins
            ? $request->withUserId($sessionUserId)->withScopes(['*'])
            : $request;

        // The account's "show boosts" preference applies to every client of
        // the first-party home timeline, not only the bundled UI.
        if ($authenticated->userId !== null
            && $request->method === 'GET'
            && $request->path === '/api/v1/timelines/home'
            && $this->runtime->community->preferences->forAccount($authenticated->userId)['show_boosts'] === false
        ) {
            $authenticated = $authenticated->withQuery(
                array_merge($authenticated->query, ['hide_boosts' => '1']),
            );
        }

        return $this->pipeline->dispatchCore($request, $authenticated, $userId, $sessionUserId);
    }

    private function safeReturnPath(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = trim($value);
        if ($value === '' || $value[0] !== '/' || str_starts_with($value, '//') || str_contains($value, '\\')) {
            return '';
        }

        if (preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            return '';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $overrides
     */
    private function page(
        string $template,
        array $data,
        string $title,
        int $status = 200,
        ?SessionIssue $issue = null,
        array $overrides = [],
    ): Response {
        $data['title'] = $title;
        $data['instance'] = $data['instance'] ?? $this->runtime->config->instanceName;
        $data['content'] = $this->runtime->view->render($template, $data);

        $body = $this->runtime->view->render('layout', $data);

        $headers = array_merge([
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ], $overrides);

        if ($issue !== null) {
            $headers['Set-Cookie'] = $this->cookie($issue);
        }

        return new Response($status, $headers, $body);
    }


    private function redirect(string $location, ?SessionIssue $issue = null, bool $clearCookie = false): Response
    {
        $headers = [
            'Location' => $location,
            'Cache-Control' => 'no-store',
        ];

        if ($issue !== null) {
            $headers['Set-Cookie'] = $this->cookie($issue);
        }

        if ($clearCookie) {
            $headers['Set-Cookie'] = $this->expiredCookie();
        }

        return new Response(303, $headers);
    }

    private function cookie(SessionIssue $issue): string
    {
        $parts = [
            $this->runtime->config->effectiveSessionCookieName() . '=' . $issue->rawId,
            'Path=/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=' . max(0, $issue->expiresAt - time()),
        ];

        if ($this->runtime->config->secureCookies) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    private function expiredCookie(): string
    {
        $parts = [
            $this->runtime->config->effectiveSessionCookieName() . '=',
            'Path=/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=0',
        ];

        if ($this->runtime->config->secureCookies) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    private function csrfToken(Request $request): string
    {
        $header = $request->header('x-csrf-token');
        if (is_string($header) && $header !== '') {
            return $header;
        }

        $value = $this->formParams($request)['_csrf'] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function formParams(Request $request): array
    {
        $contentType = strtolower((string) $request->header('content-type'));

        if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            parse_str($request->body, $params);

            return $params;
        }

        return [];
    }
}
