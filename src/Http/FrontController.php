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
    private readonly ClientApiCors $clientApiCors;

    private readonly MetricsController $metricsController;

    private readonly DispatchCoreController $dispatchCore;

    public function __construct(
        private readonly Runtime $runtime,
    ) {
        $this->clientApiCors = new ClientApiCors($runtime->config->mastodonPrefix);
        $this->metricsController = new MetricsController($runtime);

        $federation = new FederationController($runtime);
        $recommendationApi = new RecommendationApiController(
            $runtime->recommendation->service,
            $runtime->recommendation->consent,
        );
        $hostApis = new HostApisController($runtime);
        $pipeline = new DispatchPipeline($runtime, $federation, $recommendationApi);

        $this->dispatchCore = new DispatchCoreController(
            $runtime,
            $this->clientApiCors,
            new MastodonInstanceController($runtime),
            $this->metricsController,
            new MastodonOAuthController($runtime),
            new MastodonStreamingController($runtime),
            new AtprotoSessionController($runtime),
            new AtprotoOAuthController($runtime),
            new AtprotoIdentityController($runtime),
            $federation,
            new HostPagesController($runtime),
            $hostApis,
            new InteractionsController($runtime, $hostApis),
            $pipeline,
            new HostAccountController($runtime, $pipeline),
            new AdminApiController($runtime),
            new CommunityApiController($runtime),
        );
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
            $this->dispatchCore->dispatch($request, $cookies, $userAgent, $ip),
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

        // Defense in depth on every API/ActivityPub/JSON response, not only
        // the HTML host pages that already set a CSP: browsers must never
        // MIME-sniff a document into HTML, and must not leak instance URLs
        // (which can carry post/token paths) to federated link targets.
        if ($response->header('X-Content-Type-Options') === null) {
            $response = $response->withHeader('X-Content-Type-Options', 'nosniff');
        }

        if ($response->header('Referrer-Policy') === null) {
            $response = $response->withHeader('Referrer-Policy', 'no-referrer');
        }

        return $response
            ->withHeader('CDN-Cache-Control', 'no-store')
            ->withHeader('Cloudflare-CDN-Cache-Control', 'no-store');
    }
}
