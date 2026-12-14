<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Domain\Atproto\AtprotoInteractionRecord;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoInteractionRejectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoNotConfiguredException;
use AlohaSocial\Core\Service\Atproto\AtprotoPublishDisabledException;
use AlohaSocial\Server\Interactions\AtprotoRemoteInteractions;
use AlohaSocial\Server\Accounts\RegistrationException;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Auth\PasswordResetException;
use AlohaSocial\Server\Auth\SessionIssue;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Federation\RemoteDirectoryException;
use AlohaSocial\Server\Federation\RemoteReplyException;
use AlohaSocial\Server\Mail\MailException;
use AlohaSocial\Server\Setup\SetupException;
use AlohaSocial\Server\Support\Metrics;
use InvalidArgumentException;
use Throwable;

use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;

/**
 * The server's only HTTP entry point.
 *
 * Host pages (`/`, `/login`, `/logout`) are handled here; everything else is
 * the core's route manifest, served through `$app->kernel`. The controller
 * authenticates the caller, passes the resulting local id as `Request::$userId`
 * and enforces CSRF for state-changing requests that are authenticated by a
 * session cookie. Bearer-token requests (the compatibility prefix) are not
 * affected: they do not carry a session.
 */
final class FrontController
{
    private const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private readonly AdminApiController $adminApi;

    private readonly CommunityApiController $communityApi;

    private readonly FederationController $federation;

    private readonly AtprotoIdentityController $atprotoIdentity;

    private readonly AtprotoSessionController $atprotoSession;

    private readonly AtprotoOAuthController $atprotoOAuth;

    private readonly MastodonOAuthController $mastodonOAuth;

    private readonly MastodonStreamingController $mastodonStreaming;

    private readonly ClientApiCors $clientApiCors;

    private readonly MastodonInstanceController $mastodonInstance;

    private readonly RecommendationApiController $recommendationApi;

    private readonly MetricsController $metricsController;

    private readonly HostPagesController $hostPages;

    private readonly HostApisController $hostApis;

    private readonly InteractionsController $interactions;

    private readonly DispatchPipeline $pipeline;

    public function __construct(
        private readonly Runtime $runtime,
    ) {
        $this->adminApi = new AdminApiController($runtime);
        $this->communityApi = new CommunityApiController($runtime);
        $this->federation = new FederationController($runtime);
        $this->atprotoIdentity = new AtprotoIdentityController($runtime);
        $this->atprotoSession = new AtprotoSessionController($runtime);
        $this->atprotoOAuth = new AtprotoOAuthController($runtime);
        $this->mastodonOAuth = new MastodonOAuthController($runtime);
        $this->mastodonStreaming = new MastodonStreamingController($runtime);
        $this->clientApiCors = new ClientApiCors($runtime->config->mastodonPrefix);
        $this->mastodonInstance = new MastodonInstanceController($runtime);
        $this->recommendationApi = new RecommendationApiController(
            $runtime->recommendations,
            $runtime->recommendationConsent,
        );
        $this->metricsController = new MetricsController($runtime);
        $this->hostPages = new HostPagesController($runtime);
        $this->hostApis = new HostApisController($runtime);
        $this->interactions = new InteractionsController($runtime, $this->hostApis);
        $this->pipeline = new DispatchPipeline($runtime, $this->federation, $this->recommendationApi);
    }

    private ?string $requestId = null;

    /**
     * @param array<string, string> $cookies the request's cookies
     */
    public function handle(Request $request, array $cookies = [], ?string $userAgent = null, ?string $ip = null): Response
    {
        $this->requestId = $this->resolveRequestId($request);
        $request = $request->withAttribute('request_id', $this->requestId);

        if (($request->attributes['request_body_too_large'] ?? false) === true) {
            return $this->withDynamicCachePolicy(Response::json(
                ['error' => ['code' => 'payload_too_large', 'message' => 'The request body exceeds the 64 MiB limit.']],
                413,
            ))->withHeader('X-Request-Id', $this->requestId);
        }

        $started = microtime(true);
        $response = $this->withDynamicCachePolicy(
            $this->dispatch($request, $cookies, $userAgent, $ip),
        );

        if ($this->clientApiCors->isScoped($request->path)) {
            $response = $this->clientApiCors->apply($response);
        }

        $route = Metrics::routeTemplate($request->path);
        $statusClass = intdiv($response->status, 100) . 'xx';
        $this->runtime->metrics->increment('aloha_http_requests_total', [
            'method' => $request->method,
            'route' => $route,
            'status' => $statusClass,
        ]);
        $this->runtime->metrics->observe('aloha_http_request_duration_seconds', microtime(true) - $started, [
            'method' => $request->method,
            'route' => $route,
        ]);

        return $response->withHeader('X-Request-Id', $this->requestId);
    }

    /**
     * A client-supplied correlation id is echoed back only when it is a
     * bounded token — anything else is replaced so the header and error
     * payloads can never carry markup or oversized values.
     */
    private function resolveRequestId(Request $request): string
    {
        $incoming = $request->header('X-Request-Id');
        if (is_string($incoming) && preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $incoming) === 1) {
            return $incoming;
        }

        return 'req_' . bin2hex(random_bytes(8));
    }

    /**
     * Every response from this controller is generated per request: profiles,
     * counts, relationship lists and ActivityPub documents change as soon as
     * somebody follows or posts. A CDN in front of the instance must not keep
     * them, or a profile can show a previous domain and an empty following
     * list for hours. The explicit Cloudflare header has the highest
     * precedence for zones that cache API paths by page rule.
     */
    private function withDynamicCachePolicy(Response $response): Response
    {
        if ($response->header('Cache-Control') === null) {
            $response = $response->withHeader('Cache-Control', 'no-store, max-age=0');
        }

        return $response
            ->withHeader('CDN-Cache-Control', 'no-store')
            ->withHeader('Cloudflare-CDN-Cache-Control', 'no-store');
    }

    /**
     * Prometheus-compatible scrape endpoint. Delegates to
     * {@see MetricsController}, which owns authorization and gauge
     * collection; this class only routes here.
     */
    private function metrics(Request $request, ?AuthenticatedSession $session): Response
    {
        return $this->metricsController->handle($request, $session);
    }

    /**
     * @param array<string, string> $cookies the request's cookies
     */
    private function dispatch(Request $request, array $cookies = [], ?string $userAgent = null, ?string $ip = null): Response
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

        $cookieName = $this->runtime->config->sessionCookieName;
        $rawCookie = $cookies[$cookieName] ?? null;
        $rawCookie = is_string($rawCookie) && $rawCookie !== '' ? $rawCookie : null;

        $session = $this->runtime->sessions->resolve($rawCookie);
        $sessionUserId = $session?->userId();

        if ($request->method === 'GET' && $request->path === '/metrics') {
            return $this->metrics($request, $session);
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
            $readiness = $this->runtime->admin->readiness();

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

        $userId = $sessionUserId ?? $request->userId;

        $protocolEndpoint = in_array($request->path, ['/api/v1/apps', '/oauth/token', '/oauth/revoke'], true);
        if (!$protocolEndpoint && $sessionUserId !== null && in_array($request->method, self::MUTATING_METHODS, true)) {
            $token = $this->csrfToken($request);
            if (!$this->runtime->sessions->csrfMatches($session, $token)) {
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

        if (preg_match('#^/api/v1/accounts/([^/]+)/follow$#', $request->path, $matches) === 1
            && in_array($request->method, ['POST', 'DELETE'], true)
        ) {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $targetId = rawurldecode($matches[1]);
            $target = $this->runtime->accounts->find($targetId)
                ?? $this->runtime->accounts->findByHandle($targetId);

            if ($target !== null) {
                if ($request->method === 'DELETE') {
                    // Withdrawing a request must also clear the pending row; the
                    // core unfollow below handles an already accepted edge.
                    $this->runtime->followRequests->withdraw($target->id, $userId);
                } elseif ($this->runtime->preferences->forAccount($target->id)['locked'] === true) {
                    $request = $this->runtime->followRequests->requestFromLocal($target->id, $userId);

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

            $this->runtime->accounts->updateDisplayName($userId, $displayName === '' ? null : $displayName);
            try {
                $this->runtime->app->profileUpdates?->publish($userId);
            } catch (Throwable) {
                // The local edit stays; a peer update is retried on the next
                // profile change instead of failing the member's request.
            }
            $account = $this->runtime->accounts->find($userId);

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

            $error = $this->runtime->emailChange->request($userId, $email, $password);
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

            $account = $this->runtime->accounts->find($userId);
            if ($account === null) {
                return $this->apiError(404, 'not_found', 'The account was not found.');
            }

            return Response::json([
                'email' => $account->email,
                'pending' => $this->runtime->emailChange->pendingFor($userId),
            ]);
        }

        if ($request->method === 'DELETE' && $request->path === '/api/v1/host/email-change') {
            if ($userId === null) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $this->runtime->emailChange->cancelForAccount($userId);

            return Response::json(['cancelled' => true]);
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/sessions') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $current = $session->session->idHash;
            $sessions = [];
            foreach ($this->runtime->sessions->listForAccount((string) $session->userId()) as $row) {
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

            $revoked = $this->runtime->sessions->revokeOtherSessions(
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

            $revoked = $this->runtime->sessions->revokeSession((string) $session->userId(), $matches[1]);
            if (!$revoked) {
                return $this->apiError(404, 'session_not_found', 'No such session.');
            }

            return Response::json(['revoked' => true]);
        }

        if ($request->method === 'GET' && $request->path === '/api/v1/host/mfa') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            return Response::json(['mfa' => $this->runtime->mfa->status((string) $session->userId())]);
        }

        if ($request->method === 'POST' && $request->path === '/api/v1/host/mfa/totp/begin') {
            if ($session === null || !$session->isSignedIn()) {
                return $this->apiError(401, 'not_authenticated', 'You must be signed in for this action.');
            }

            $enrollment = $this->runtime->mfa->begin((string) $session->userId());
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
                $result = $this->runtime->mfa->confirm((string) $session->userId(), $code);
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

            if (!$this->runtime->mfa->disable((string) $session->userId(), $code)) {
                return $this->apiError(403, 'invalid_code', 'A current authenticator code is required to disable two-factor sign-in.');
            }

            return Response::json(['disabled' => true]);
        }



        $rateLimited = $this->pipeline->enforceRateLimit($request, $userId);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        // A first-party session is full access, so the compatibility routes'
        // scope middleware sees every scope. Bearer-token requests keep the
        // scopes their authenticator supplied.
        $authenticated = $sessionUserId !== null
            ? $request->withUserId($sessionUserId)->withScopes(['*'])
            : $request;

        // The account's "show boosts" preference applies to every client of
        // the first-party home timeline, not only the bundled UI.
        if ($authenticated->userId !== null
            && $request->method === 'GET'
            && $request->path === '/api/v1/timelines/home'
            && ($this->runtime->preferences->forAccount($authenticated->userId)['show_boosts'] ?? true) === false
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

    /**
     * @param array<string, string> $fields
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
            $this->runtime->config->sessionCookieName . '=' . $issue->rawId,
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
            $this->runtime->config->sessionCookieName . '=',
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

            return is_array($params) ? $params : [];
        }

        return [];
    }
}
