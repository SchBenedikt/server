<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Api\CreateRecommendationFeedbackHandler;
use AlohaSocial\Core\Api\CreateRecommendationSignalHandler;
use AlohaSocial\Core\Api\DeleteRecommendationDataHandler;
use AlohaSocial\Core\Api\ExportRecommendationDataHandler;
use AlohaSocial\Core\Api\GetRecommendationPreferencesHandler;
use AlohaSocial\Core\Api\GetRecommendationsHandler;
use AlohaSocial\Core\Api\UpdateRecommendationPreferencesHandler;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use Throwable;

/**
 * Serves the core recommendation routes with the host-wired service.
 *
 * `Application::forHost()` assembles its own `RecommendationService` with a
 * process-local snapshot cache and no host eligibility hook, which cannot
 * work under PHP-FPM. The host therefore builds the service itself — PDO
 * repositories, the shared snapshot cache and the discoverability decorator —
 * and dispatches the seven core routes to the unchanged core handlers, so the
 * request/response contract stays exactly the core one. CSRF and the route
 * rate limits still run in the front controller before this point.
 *
 * Consent note (step 2 of the unification): the core
 * `social_recommendation_preference` row is authoritative for these routes.
 * The legacy `account_preference.recommendations_opt_out` flag still governs
 * only the host `/api/v1/host/for-you*` endpoints; mapping the two onto each
 * other is the pending dual-write of the next migration step.
 */
final class RecommendationApiController
{
    /**
     * @var array<string, class-string<Handler>>
     */
    private const ROUTES = [
        'GET /api/v1/recommendations' => GetRecommendationsHandler::class,
        'GET /api/v1/recommendations/preferences' => GetRecommendationPreferencesHandler::class,
        'PATCH /api/v1/recommendations/preferences' => UpdateRecommendationPreferencesHandler::class,
        'POST /api/v1/recommendations/feedback' => CreateRecommendationFeedbackHandler::class,
        'POST /api/v1/recommendations/signals' => CreateRecommendationSignalHandler::class,
        'GET /api/v1/recommendations/export' => ExportRecommendationDataHandler::class,
        'DELETE /api/v1/recommendations/data' => DeleteRecommendationDataHandler::class,
    ];

    public function __construct(
        private readonly RecommendationService $recommendations,
    ) {
    }

    public function handle(Request $request): ?Response
    {
        $handler = self::ROUTES[$request->method . ' ' . $request->path] ?? null;
        if ($handler === null) {
            return null;
        }

        try {
            return $this->handler($handler)->handle($request);
        } catch (HttpException $exception) {
            return $exception->toResponse();
        } catch (Throwable $exception) {
            // Same shape the core kernel answers unexpected failures with.
            return Response::json(
                [
                    'error' => [
                        'code' => 'internal_error',
                        'message' => 'Internal server error.',
                    ],
                ],
                500,
            );
        }
    }

    /**
     * @param class-string<Handler> $handler
     */
    private function handler(string $handler): Handler
    {
        return new $handler($this->recommendations);
    }
}
