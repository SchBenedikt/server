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
use AlohaSocial\Server\Community\CommunityException;
use AlohaSocial\Server\Federation\BlueskyException;
use Throwable;

use function is_string;

/**
 * First-party community routes: announcements, featured tags, trends,
 * memories, stories, collections and post revisions.
 *
 * GET routes are public unless they read the viewer's own data. Mutations are
 * authenticated and pass through the front controller's CSRF check before
 * this class runs, exactly like the admin API.
 *
 * The route chain itself lives in typed cluster controllers (see
 * CommunityRouteHandler); this facade owns the request id, the shared
 * request support and the exception mapping, and tries the clusters in
 * the original route order.
 */
final class CommunityApiController
{
    private readonly CommunityRequestSupport $support;

    /** @var list<CommunityRouteHandler> */
    private readonly array $handlers;

    public function __construct(
        private readonly Runtime $runtime,
    ) {
        $support = new CommunityRequestSupport($runtime);
        $this->support = $support;
        $this->handlers = [
            new CommunityPostDeliveryController($runtime, $support),
            new CommunityKokuaController($runtime, $support),
            new CommunityAnnouncementsController($runtime, $support),
            new CommunityPagesPushController($runtime, $support),
            new CommunityDiscoveryController($runtime, $support),
            new CommunityStoriesController($runtime, $support),
            new CommunityStarterPacksController($runtime, $support),
            new CommunityCollectionsController($runtime, $support),
            new CommunityPostContentController($runtime, $support),
            new CommunityBlueskyController($runtime, $support),
            new CommunityPreferencesController($runtime, $support),
            new CommunityDataController($runtime, $support),
            new CommunityForYouController($runtime, $support),
        ];
    }

    public function handle(Request $request, ?AuthenticatedSession $session, ?string $ip = null): ?Response
    {
        $requestId = $request->attribute('request_id');
        $this->support->setRequestId(is_string($requestId) ? $requestId : null);

        try {
            foreach ($this->handlers as $handler) {
                $response = $handler->handle($request, $session, $ip);
                if ($response !== null) {
                    return $response;
                }
            }
        } catch (CommunityException $exception) {
            return $this->support->error($exception->status, $exception->errorCode, $exception->getMessage(), $exception->fields);
        } catch (BlueskyException $exception) {
            return $this->support->error($exception->status, $exception->errorCode, $exception->getMessage());
        } catch (Throwable) {
            return $this->support->error(500, 'community_failed', 'The request could not be processed.');
        }

        return null;
    }
}
