<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Server\Admin\AdminException;
use AlohaSocial\Server\Admin\AdminService;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Core\Migration\CutoverRunner;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Cutover\CutoverRunnerFactory;
use AlohaSocial\Server\Federation\Atproto\AtprotoStatusReport;
use AlohaSocial\Server\Community\CommunityException;
use Throwable;

use function array_key_exists;
use function array_values;
use function explode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function preg_match;
use function preg_quote;
use function rawurldecode;
use function str_starts_with;
use function trim;

/**
 * The host's administration and reporting API.
 *
 * Admin routes live under `/api/v1/host/admin` and require an admin session.
 * `/api/v1/host/reports` is the only write every signed-in reader may use.
 * CSRF has already been checked by the front controller before this class is
 * called, so every mutation here is a deliberate, authenticated request.
 */
final class AdminApiController
{
    private const PREFIX = '/api/v1/host/admin';

    /**
     * Admin mutations are privileged writes; a compromised or buggy client
     * must not be able to flood the audit trail or the moderation queue.
     * Reads stay unlimited — the console polls them.
     */
    private const ADMIN_MUTATION_LIMIT = 240;

    private const ADMIN_MUTATION_WINDOW = 3600;

    private const REPORT_APPEAL_LIMIT = 20;

    private const REPORT_APPEAL_WINDOW = 3600;

    private ?string $requestId = null;

    public function __construct(
        private readonly Runtime $runtime,
    ) {
    }

    public function handle(Request $request, ?AuthenticatedSession $session): ?Response
    {
        $requestId = $request->attribute('request_id');
        $this->requestId = is_string($requestId) ? $requestId : null;

        $path = $request->path;
        $isAdmin = str_starts_with($path, self::PREFIX);
        $isReport = $path === '/api/v1/host/reports'
            || str_starts_with($path, '/api/v1/host/reports/');

        if (!$isAdmin && !$isReport) {
            return null;
        }

        $userId = $session?->userId();
        if ($userId === null) {
            return $this->error(401, 'not_authenticated', 'You must be signed in for this action.');
        }

        $account = $session?->account;
        if ($isAdmin
            && $account?->isAdmin() !== true
            && !($account?->isModerator() === true && self::moderatorRoute($request->method, $path))
        ) {
            return $this->error(403, 'admin_required', 'This page is reserved for the administration.');
        }

        try {
            if ($isReport) {
                if ($path === '/api/v1/host/reports/categories') {
                    if ($request->method !== 'GET') {
                        return $this->error(405, 'method_not_allowed', 'This route only accepts GET.');
                    }

                    return Response::json(['categories' => $this->runtime->administration->service->reportCategories()]);
                }

                if ($path === '/api/v1/host/reports/mine') {
                    if ($request->method !== 'GET') {
                        return $this->error(405, 'method_not_allowed', 'This route only accepts GET.');
                    }

                    return Response::json($this->runtime->administration->service->myReports($userId));
                }

                if (preg_match('#^/api/v1/host/reports/([^/]+)/appeal$#', $path, $match) === 1) {
                    if ($request->method !== 'POST') {
                        return $this->error(405, 'method_not_allowed', 'This route only accepts POST.');
                    }

                    // Appeals re-open the queue; cap them like report spam.
                    $retryAfter = $this->runtime->rateLimiter->attempt(
                        'host.report_appeals',
                        $userId,
                        self::REPORT_APPEAL_LIMIT,
                        self::REPORT_APPEAL_WINDOW,
                    );
                    if ($retryAfter !== null) {
                        return Response::json(
                            ['error' => ['code' => 'rate_limited', 'message' => 'Too many appeals. Please wait before appealing again.']],
                            429,
                            ['Retry-After' => (string) $retryAfter],
                        );
                    }

                    $body = $this->jsonBody($request);

                    return Response::json([
                        'report' => $this->runtime->administration->service->appealReport(
                            $userId,
                            rawurldecode($match[1]),
                            $this->optionalText($body, 'note'),
                        ),
                    ]);
                }

                if ($path !== '/api/v1/host/reports') {
                    return $this->error(404, 'report_route_not_found', 'This report route does not exist.');
                }

                if ($request->method !== 'POST') {
                    return $this->error(405, 'method_not_allowed', 'This route only accepts POST.');
                }

                $body = $this->jsonBody($request);

                // Report spam would flood the moderation queue; cap each
                // account generously — legitimate reporters never notice.
                $retryAfter = $this->runtime->rateLimiter->attempt('host.reports', $userId, 20, 3600);
                if ($retryAfter !== null) {
                    return Response::json(
                        ['error' => ['code' => 'rate_limited', 'message' => 'Too many reports. Please wait before reporting again.']],
                        429,
                        ['Retry-After' => (string) $retryAfter],
                    );
                }

                return Response::json([
                    'report' => $this->runtime->administration->service->createReport(
                        $userId,
                        $this->text($body, 'target_type'),
                        $this->text($body, 'target_id'),
                        $this->text($body, 'category'),
                        $this->optionalText($body, 'comment'),
                    ),
                ], 201);
            }

            // Every admin write is rate limited per administrator; a stuck
            // client or a compromised session cannot spam mutations.
            if (in_array($request->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $retryAfter = $this->runtime->rateLimiter->attempt(
                    'host.admin.mutations',
                    $userId,
                    self::ADMIN_MUTATION_LIMIT,
                    self::ADMIN_MUTATION_WINDOW,
                );
                if ($retryAfter !== null) {
                    return Response::json(
                        ['error' => ['code' => 'rate_limited', 'message' => 'Too many admin actions. Please wait before trying again.']],
                        429,
                        ['Retry-After' => (string) $retryAfter],
                    );
                }
            }

            return $this->admin($request, $userId, $account?->isModerator() === true && $account->isAdmin() !== true);
        } catch (CommunityException $exception) {
            return $this->error(
                $exception->status,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->fields,
            );
        } catch (AdminException $exception) {
            return $this->error(
                $exception->status,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->fields,
            );
        } catch (Throwable) {
            return $this->error(500, 'admin_action_failed', 'The action could not be completed.');
        }
    }

    /**
     * The moderation console is the only admin surface a moderator may use:
     * reports, actor/domain actions, reversals and bulk actions, plus the
     * read-only domain block/allow and media block lists for context. Writing
     * the allow list changes what the whole instance may federate with and
     * writing the media block list changes which remote bytes it downloads,
     * so both stay administrator-only together with settings, accounts,
     * pages, invitations, audit, federation and bulk imports.
     */
    private static function moderatorRoute(string $method, string $path): bool
    {
        $prefix = self::PREFIX;

        if ($method === 'GET' && ($path === $prefix . '/reports' || $path === $prefix . '/moderation' || $path === $prefix . '/domain-blocks' || $path === $prefix . '/domain-allows' || $path === $prefix . '/media-blocks')) {
            return true;
        }

        if ($method === 'POST' && ($path === $prefix . '/moderation' || $path === $prefix . '/moderation/bulk')) {
            return true;
        }

        if ($method === 'POST' && preg_match(
            '#^' . preg_quote($prefix, '#') . '/(?:reports/[^/]+/(?:resolve|assign|reopen)|moderation/[^/]+/reverse)$#',
            $path,
        ) === 1) {
            return true;
        }

        return false;
    }

    private function admin(Request $request, string $userId, bool $isModerator = false): Response
    {
        $path = $request->path;
        $method = $request->method;

        if ($method === 'GET' && $path === self::PREFIX . '/overview') {
            return Response::json($this->runtime->administration->service->overview());
        }

        if ($method === 'GET' && $path === self::PREFIX . '/atproto') {
            return Response::json([
                'atproto' => (new AtprotoStatusReport($this->runtime->database, $this->runtime->config, $this->runtime->clock))->build(),
            ]);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/preflight') {
            $external = $request->queryParam('external');
            return Response::json(
                $this->runtime->federation->preflight->run(!in_array($external, ['0', 'false'], true)),
            );
        }

        if ($method === 'GET' && $path === self::PREFIX . '/users') {
            return Response::json($this->runtime->administration->service->users(
                (string) ($request->queryParam('query') ?? ''),
                $this->intParam($request, 'page', 1, 1, 100000),
                $this->intParam($request, 'per_page', 20, 5, 100),
            ));
        }

        if ($method === 'POST' && $path === self::PREFIX . '/users') {
            $body = $this->jsonBody($request);

            return Response::json([
                'user' => $this->runtime->administration->service->createUser(
                    $userId,
                    $this->text($body, 'handle'),
                    $this->text($body, 'email'),
                    $this->text($body, 'password'),
                    $this->optionalText($body, 'role') ?? 'user',
                    $this->optionalText($body, 'display_name'),
                ),
            ], 201);
        }

        if ($method === 'PATCH' && preg_match('#^' . self::PREFIX . '/users/([^/]+)$#', $path, $match) === 1) {
            $body = $this->jsonBody($request);

            return Response::json([
                'user' => $this->runtime->administration->service->updateUser(
                    $userId,
                    rawurldecode($match[1]),
                    array_key_exists('display_name', $body) ? $this->optionalText($body, 'display_name') : null,
                    array_key_exists('role', $body) ? $this->optionalText($body, 'role') : null,
                ),
            ]);
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/users/([^/]+)/(disable|enable)$#', $path, $match) === 1) {
            $id = rawurldecode($match[1]);
            $user = $match[2] === 'disable'
                ? $this->runtime->administration->service->disableUser($userId, $id)
                : $this->runtime->administration->service->enableUser($userId, $id);

            return Response::json(['user' => $user]);
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/users/([^/]+)/password$#', $path, $match) === 1) {
            $body = $this->jsonBody($request);
            $revoked = $this->runtime->administration->service->resetPassword(
                $userId,
                rawurldecode($match[1]),
                $this->text($body, 'password'),
            );

            return Response::json(['revoked_sessions' => $revoked]);
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/users/([^/]+)/sessions$#', $path, $match) === 1) {
            return Response::json([
                'revoked_sessions' => $this->runtime->administration->service->revokeSessions($userId, rawurldecode($match[1])),
            ]);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/invitations') {
            return Response::json($this->runtime->administration->service->invitations());
        }

        if ($method === 'POST' && $path === self::PREFIX . '/invitations') {
            $body = $this->jsonBody($request);
            $maxUses = $body['max_uses'] ?? 1;
            $expiresInDays = $body['expires_in_days'] ?? null;
            if (!is_int($maxUses) || !is_int($expiresInDays) && $expiresInDays !== null) {
                throw AdminException::invalid('max_uses and expires_in_days must be integers.', [
                    'max_uses' => 'Whole numbers only.',
                ]);
            }

            return Response::json($this->runtime->administration->service->createInvitation(
                $userId,
                $maxUses,
                $expiresInDays,
                $this->optionalText($body, 'note'),
            ), 201);
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/invitations/([^/]+)/revoke$#', $path, $match) === 1) {
            return Response::json(
                $this->runtime->administration->service->revokeInvitation($userId, rawurldecode($match[1])),
            );
        }

        if ($method === 'GET' && $path === self::PREFIX . '/reports') {
            return Response::json($this->runtime->administration->service->reports(
                (string) ($request->queryParam('state') ?? 'open'),
                $this->intParam($request, 'limit', 50, 1, 100),
            ));
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/reports/([^/]+)/resolve$#', $path, $match) === 1) {
            $body = $this->jsonBody($request);

            return Response::json([
                'report' => $this->runtime->administration->service->resolveReport(
                    $userId,
                    rawurldecode($match[1]),
                    $this->text($body, 'state'),
                    $this->optionalText($body, 'note'),
                ),
            ]);
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/reports/([^/]+)/assign$#', $path, $match) === 1) {
            $body = $this->jsonBody($request);

            return Response::json([
                'report' => $this->runtime->administration->service->assignReport(
                    $userId,
                    rawurldecode($match[1]),
                    $this->optionalText($body, 'assigned_to'),
                ),
            ]);
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/reports/([^/]+)/reopen$#', $path, $match) === 1) {
            return Response::json([
                'report' => $this->runtime->administration->service->reopenReport($userId, rawurldecode($match[1])),
            ]);
        }

        if ($method === 'DELETE' && preg_match('#^' . self::PREFIX . '/posts/([^/]+)$#', $path, $match) === 1) {
            $this->runtime->administration->service->deletePost($userId, rawurldecode($match[1]));

            return Response::empty(204);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/jobs') {
            return Response::json($this->runtime->administration->service->jobs(
                (string) ($request->queryParam('state') ?? 'all'),
                $this->intParam($request, 'limit', 100, 1, 200),
            ));
        }

        if ($method === 'POST' && $path === self::PREFIX . '/jobs/retry-dead') {
            return Response::json(['retried' => $this->runtime->administration->service->retryDeadJobs($userId)]);
        }

        if ($method === 'POST' && $path === self::PREFIX . '/jobs/purge') {
            return Response::json(['purged' => $this->runtime->administration->service->purgeDeadJobs($userId)]);
        }

        if ($method === 'POST' && $path === self::PREFIX . '/queue/run') {
            return Response::json(['handled' => $this->runtime->administration->service->runQueue($userId)]);
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/jobs/([^/]+)/retry$#', $path, $match) === 1) {
            return Response::json(['job' => $this->runtime->administration->service->retryJob($userId, rawurldecode($match[1]))]);
        }

        if ($method === 'DELETE' && preg_match('#^' . self::PREFIX . '/jobs/([^/]+)$#', $path, $match) === 1) {
            $this->runtime->administration->service->deleteJob($userId, rawurldecode($match[1]));

            return Response::empty(204);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/communications') {
            return Response::json($this->runtime->administration->service->communications(
                $this->intParam($request, 'limit', 100, 1, 200),
            ));
        }

        if ($method === 'GET' && $path === self::PREFIX . '/moderation') {
            return Response::json($this->runtime->administration->service->moderation(
                $this->intParam($request, 'limit', 100, 1, 250),
            ));
        }

        if ($method === 'POST' && $path === self::PREFIX . '/moderation') {
            $body = $this->jsonBody($request);

            // Domain blocks are instance policy (like the domain-block
            // import below): moderators may moderate actors, but writing
            // federation-wide blocks stays administrator-only on BOTH the
            // single and bulk surfaces.
            if ($isModerator && strtolower($this->text($body, 'kind')) === 'block_domain') {
                return $this->error(403, 'forbidden', 'Domain blocks are instance policy: administrators only.');
            }

            return Response::json([
                'action' => $this->runtime->administration->service->applyModeration(
                    $userId,
                    $this->text($body, 'kind'),
                    $this->text($body, 'target'),
                    $this->optionalText($body, 'note'),
                    $this->optionalText($body, 'public_comment'),
                ),
            ], 201);
        }

        if ($method === 'POST' && $path === self::PREFIX . '/moderation/bulk') {
            $body = $this->jsonBody($request);
            $targets = $body['targets'] ?? null;
            if (!is_array($targets)) {
                throw AdminException::invalid('targets must be a list of actor URLs or domains.', [
                    'targets' => 'Provide an array of strings.',
                ]);
            }
            $apply = $body['apply'] ?? false;
            if (!is_bool($apply)) {
                throw AdminException::invalid('apply must be a boolean.', ['apply' => 'true or false']);
            }

            if ($isModerator && strtolower($this->text($body, 'kind')) === 'block_domain') {
                return $this->error(403, 'forbidden', 'Domain blocks are instance policy: administrators only.');
            }

            return Response::json($this->runtime->administration->service->bulkModeration(
                $userId,
                $this->text($body, 'kind'),
                array_values($targets),
                $this->optionalText($body, 'note'),
                $this->optionalText($body, 'public_comment'),
                $apply,
            ), $apply ? 201 : 200);
        }

        if ($method === 'POST' && $path === self::PREFIX . '/mail/test') {
            return Response::json($this->runtime->administration->service->sendTestMail($userId));
        }

        if ($method === 'GET' && $path === self::PREFIX . '/domain-blocks') {
            return Response::json(['blocks' => $this->runtime->administration->service->domainBlocks()]);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/domain-allows') {
            return Response::json($this->runtime->administration->service->domainAllows());
        }

        if ($method === 'GET' && $path === self::PREFIX . '/media-blocks') {
            return Response::json($this->runtime->administration->service->mediaBlocks());
        }

        if ($method === 'POST' && $path === self::PREFIX . '/media-blocks') {
            $body = $this->jsonBody($request);

            return Response::json([
                'domain' => $this->runtime->administration->service->addMediaBlock(
                    $userId,
                    $this->text($body, 'domain'),
                    $this->optionalText($body, 'note'),
                ),
            ], 201);
        }

        if ($method === 'DELETE' && preg_match('#^' . self::PREFIX . '/media-blocks/([^/]+)$#', $path, $match) === 1) {
            $this->runtime->administration->service->removeMediaBlock($userId, rawurldecode($match[1]));

            return Response::json(['removed' => true]);
        }

        if ($method === 'POST' && $path === self::PREFIX . '/domain-allows') {
            $body = $this->jsonBody($request);

            return Response::json([
                'domain' => $this->runtime->administration->service->addDomainAllow(
                    $userId,
                    $this->text($body, 'domain'),
                    $this->optionalText($body, 'note'),
                ),
            ], 201);
        }

        if ($method === 'DELETE' && preg_match('#^' . self::PREFIX . '/domain-allows/([^/]+)$#', $path, $match) === 1) {
            $this->runtime->administration->service->removeDomainAllow($userId, rawurldecode($match[1]));

            return Response::json(['removed' => true]);
        }

        if ($method === 'POST' && $path === self::PREFIX . '/domain-blocks/import') {
            $body = $this->jsonBody($request);
            $apply = $body['apply'] ?? false;
            if (!is_bool($apply)) {
                throw AdminException::invalid('apply must be a boolean.', ['apply' => 'true or false']);
            }

            $entries = $body['entries'] ?? null;
            if (!is_array($entries)) {
                // File uploads arrive as raw content plus a format hint; the
                // service parses lines/CSV/JSON into the same entry shape.
                $content = $body['content'] ?? null;
                $format = $body['format'] ?? 'lines';
                if (!is_string($content) || !is_string($format)) {
                    throw AdminException::invalid(
                        'entries must be a list of domains or {domain, comment} objects, or content plus format.',
                        ['entries' => 'Provide a JSON array, or content with format lines|csv|json.'],
                    );
                }
                $entries = AdminService::parseDomainBlockImport($content, $format);
            }

            return Response::json($this->runtime->administration->service->importDomainBlocks($userId, $entries, $apply));
        }

        if ($method === 'POST' && preg_match('#^' . self::PREFIX . '/moderation/([^/]+)/reverse$#', $path, $match) === 1) {
            $body = $this->jsonBody($request);

            return Response::json([
                'action' => $this->runtime->administration->service->reverseModeration(
                    $userId,
                    rawurldecode($match[1]),
                    $this->optionalText($body, 'note'),
                ),
            ]);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/federation') {
            return Response::json($this->runtime->administration->service->federation());
        }

        if ($method === 'GET' && $path === self::PREFIX . '/instance') {
            return Response::json($this->runtime->administration->service->instance());
        }

        if ($method === 'GET' && $path === self::PREFIX . '/pages') {
            return Response::json(['pages' => $this->runtime->administration->service->instancePages()]);
        }

        if ($method === 'PUT' && preg_match('#^' . self::PREFIX . '/pages/([^/]+)$#', $path, $match) === 1) {
            $body = $this->jsonBody($request);

            return Response::json([
                'page' => $this->runtime->administration->service->saveInstancePage(
                    $userId,
                    rawurldecode($match[1]),
                    $body['title'] ?? null,
                    $body['body'] ?? null,
                    $body['published'] ?? false,
                ),
            ]);
        }

        if ($method === 'DELETE' && preg_match('#^' . self::PREFIX . '/pages/([^/]+)$#', $path, $match) === 1) {
            $this->runtime->administration->service->deleteInstancePage($userId, rawurldecode($match[1]));

            return Response::json(['deleted' => true]);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/settings') {
            return Response::json($this->runtime->administration->service->settings());
        }

        if ($method === 'POST' && $path === self::PREFIX . '/settings') {
            return Response::json($this->runtime->administration->service->updateSettings($userId, $this->jsonBody($request)));
        }

        if ($method === 'GET' && $path === self::PREFIX . '/cutover') {
            $runner = $this->cutoverRunner();
            $export = $runner->export(new \DateTimeImmutable());
            $validation = $runner->validate(json_encode($export->dataset, JSON_THROW_ON_ERROR));
            $violations = [];
            foreach (array_slice($validation->violations(), 0, 20) as $violation) {
                $violations[] = [
                    'record' => $violation->record,
                    'field' => $violation->field,
                    'message' => $violation->message,
                ];
            }

            return Response::json([
                'version' => $export->dataset['version'],
                'counts' => $export->counts(),
                'omitted' => $export->omittedSections,
                'validation' => $validation->status(),
                'violations' => $violations,
            ]);
        }

        if ($method === 'POST' && $path === self::PREFIX . '/cutover/verify') {
            // The round trip re-imports the instance's own export:
            // on a healthy instance every row skips, and any gap the
            // export just produced is healed by the same guarded
            // writes the CLI uses. Deliberate admin action, CSRF-bound
            // like every other mutation here.
            $roundTrip = $this->cutoverRunner()->verifyRoundTrip(new \DateTimeImmutable());

            return Response::json([
                'passed' => $roundTrip->passed(),
                'validation' => $roundTrip->validation->status(),
                'import_status' => $roundTrip->import->status(),
                'imported' => $roundTrip->import->imported,
                'skipped' => $roundTrip->import->skipped,
                'conflicts' => $roundTrip->import->conflicts,
                'deferred' => $roundTrip->import->deferredSections,
                'omitted' => $roundTrip->export->omittedSections,
            ]);
        }

        if ($method === 'GET' && $path === self::PREFIX . '/cutover/export') {
            return new Response(200, [
                'Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="cutover-export.json"',
                'Cache-Control' => 'no-store',
            ], $this->cutoverRunner()->exportJson(new \DateTimeImmutable()));
        }

        if ($method === 'GET' && $path === self::PREFIX . '/audit') {
            return Response::json([
                'entries' => $this->runtime->administration->service->audit($this->intParam($request, 'limit', 100, 1, 500)),
            ]);
        }

        return $this->error(404, 'admin_route_not_found', 'This admin route does not exist.');
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(Request $request): array
    {
        $decoded = json_decode($request->body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function text(array $body, string $key): string
    {
        $value = $body[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @param array<string, mixed> $body
     */
    private function optionalText(array $body, string $key): ?string
    {
        if (!array_key_exists($key, $body) || $body[$key] === null) {
            return null;
        }

        $value = $body[$key];

        return is_string($value) ? trim($value) : null;
    }

    private function cutoverRunner(): CutoverRunner
    {
        return CutoverRunnerFactory::create(
            $this->runtime->database,
            $this->runtime->config,
            $this->runtime->accountsAuth->accounts,
            $this->runtime->clock,
        );
    }

    private function intParam(Request $request, string $key, int $default, int $min, int $max): int
    {
        $value = $request->queryParam($key);
        if (is_int($value)) {
            return max($min, min($max, $value));
        }
        if (!is_string($value) || $value === '') {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    /**
     * @param array<string, string> $fields
     */
    private function error(int $status, string $code, string $message, array $fields = []): Response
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
