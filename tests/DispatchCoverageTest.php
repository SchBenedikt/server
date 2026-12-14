<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Tests;

use AlohaSocial\Server\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/**
 * Dispatch coverage for the whole core route manifest through the real
 * host stack (FrontController, session/CSRF interceptions, kernel).
 *
 * RouteParityTest only compares the manifest objects. This test sends
 * one request per manifest route and asserts the router matched it:
 * the response must not be the kernel's route-miss shape
 * (`No route matches {method} {path}.`). Handler-level outcomes (200,
 * 400 validation, 401 host auth interception, resource 404, even a
 * handler 500) all prove dispatch reached a handler; a manifest route
 * shadowed or dropped by host dispatch would answer route-miss.
 *
 * Streaming routes are excluded: their handlers return unbounded SSE
 * streams that this assertion style cannot safely consume; dedicated
 * streaming tests cover them.
 */
final class DispatchCoverageTest extends TestCase
{
    public function testEveryManifestRouteDispatchesToAHandler(): void
    {
        $server = new TestServer();
        $routes = $server->runtime->app->routes->routes();

        // Control: an unknown path really does produce the miss shape
        // this test discriminates on (otherwise the loop below is vacuous).
        $control = $server->send('GET', '/definitely-not-a-route-xyz');
        self::assertStringContainsString('No route matches GET /definitely-not-a-route-xyz.', $control->body);

        $unmatched = [];
        $checked = 0;
        foreach ($routes as $route) {
            if (str_contains($route->name, 'stream')) {
                continue;
            }
            $path = (string) preg_replace('/\{[^}]+\}/', '1', $route->path);
            $response = $server->send($route->method, $path);
            ++$checked;
            $body = implode('', iterator_to_array($response->chunks(), false));
            if (str_contains($body, 'No route matches ')) {
                $unmatched[] = $route->method . ' ' . $route->path . ' (' . $route->name . ')';
            }
        }

        self::assertGreaterThan(100, $checked, 'the manifest walk must actually cover the surface');
        self::assertSame([], $unmatched, 'routes that fell through dispatch: ' . implode(', ', $unmatched));
    }

    public function testAuthRequiredRoutesAreInterceptedByTheHostBeforeTheKernel(): void
    {
        $server = new TestServer();

        // Without a session, an auth-required route must be stopped by
        // the host (401), not answered by a handler or missed by the
        // router — proving the interception runs on the dispatch path.
        $response = $server->send('GET', '/api/v1/accounts/verify_credentials');

        self::assertSame(401, $response->status);
        self::assertStringContainsString('authentication_required', $response->body);
    }
}
