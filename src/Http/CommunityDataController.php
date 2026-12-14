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
use AlohaSocial\Server\Accounts\Account;
use AlohaSocial\Server\Accounts\AccountErasureCleanup;
use AlohaSocial\Server\Community\Exports;

use function array_filter;
use function array_values;
use function is_array;
use function preg_match;

/**
 * Account data lifecycle: export, import preview/apply/jobs and account-data erasure.
 *
 * Extracted from CommunityApiController; returns null when no route
 * in this cluster matches so the facade can try the next cluster.
 */
final class CommunityDataController implements CommunityRouteHandler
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

        if ($method === 'GET' && $path === '/api/v1/host/export') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to export your data.');
            }

            $account = $this->runtime->accountsAuth->accounts->find($userId);
            if ($account === null) {
                return $this->support->error(404, 'not_found', 'This account no longer exists.');
            }

            $stamp = $this->runtime->clock->now()->format('Ymd-His');
            $filename = 'aloha-export-' . preg_replace('/[^a-z0-9_-]+/i', '-', $account->handle) . '-' . $stamp . '.json';

            $export = $this->runtime->community->exports->build($account);
            $export['core_archive'] = $this->runtime->app->accountData?->export($userId);
            $export['linked_bluesky_account'] = $this->runtime->federation->blueskyAccounts->status($userId);

            return Response::text(
                Exports::toJson($export),
                200,
                [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                ],
            );
        }

        if ($method === 'POST' && $path === '/api/v1/host/import/preview') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to preview an import.');
            }

            return Response::json([
                'preview' => $this->runtime->community->imports->preview($this->support->jsonBody($request)),
            ]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/import/apply') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to import data.');
            }

            $account = $this->runtime->accountsAuth->accounts->find($userId);
            if ($account === null) {
                return $this->support->error(404, 'not_found', 'This account no longer exists.');
            }
            if ($account->isDisabled()) {
                return $this->support->error(403, 'account_disabled', 'This account cannot run an import.');
            }

            $body = $this->support->jsonBody($request);
            $document = is_array($body['export'] ?? null) ? $body['export'] : $body;
            $sections = is_array($body['sections'] ?? null)
                ? array_values(array_filter($body['sections'], 'is_string'))
                : null;

            return Response::json([
                'import' => $this->runtime->community->imports->apply($account, $document, $sections),
            ]);
        }

        if ($method === 'POST' && $path === '/api/v1/host/import/jobs') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to import data.');
            }

            $account = $this->runtime->accountsAuth->accounts->find($userId);
            if ($account === null) {
                return $this->support->error(404, 'not_found', 'This account no longer exists.');
            }

            $body = $this->support->jsonBody($request);
            $document = is_array($body['export'] ?? null) ? $body['export'] : $body;
            $sections = is_array($body['sections'] ?? null)
                ? array_values(array_filter($body['sections'], 'is_string'))
                : null;

            return Response::json(
                ['job' => $this->runtime->community->importJobs->create($account, $document, $sections)],
                202,
            );
        }

        if ($method === 'GET' && $path === '/api/v1/host/import/jobs') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to view imports.');
            }

            return Response::json([
                'jobs' => $this->runtime->community->importJobs->listFor($userId),
            ]);
        }

        if (preg_match('#^/api/v1/host/import/jobs/([a-f0-9]{32})(?:/(cancel|resume|rollback))?$#', $path, $matches) === 1) {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to manage imports.');
            }
            if ($method === 'GET' && ($matches[2] ?? '') === '') {
                $job = $this->runtime->community->importJobs->find($userId, $matches[1]);
                if ($job === null) {
                    return $this->support->error(404, 'not_found', 'This import job does not exist.');
                }

                return Response::json(['job' => $job]);
            }
            if ($method === 'POST' && ($matches[2] ?? '') === 'cancel') {
                return Response::json([
                    'job' => $this->runtime->community->importJobs->cancel($userId, $matches[1]),
                ]);
            }
            if ($method === 'POST' && ($matches[2] ?? '') === 'resume') {
                return Response::json([
                    'job' => $this->runtime->community->importJobs->resume($userId, $matches[1]),
                ]);
            }
            if ($method === 'POST' && ($matches[2] ?? '') === 'rollback') {
                return Response::json([
                    'job' => $this->runtime->community->importJobs->rollback($userId, $matches[1]),
                ]);
            }
        }

        if ($method === 'DELETE' && $path === '/api/v1/account/data') {
            if ($userId === null) {
                return $this->support->error(401, 'not_authenticated', 'Sign in to delete your account.');
            }

            $account = $this->runtime->accountsAuth->accounts->find($userId);
            if ($account === null) {
                return $this->support->error(404, 'not_found', 'This account no longer exists.');
            }

            if ($account->isAdmin() && $this->runtime->accountsAuth->accounts->activeAdminCount() <= 1) {
                return $this->support->error(409, 'last_active_administrator', 'Promote another administrator before deleting this account.');
            }

            if ($this->runtime->app->accountData === null) {
                return $this->support->error(503, 'account_data_unavailable', 'Account deletion is unavailable on this instance.');
            }

            $report = $this->runtime->app->accountData->erase($userId);
            $hostDataDeleted = $report->inProgress()
                ? []
                : $this->runtime->accountsAuth->accountErasureCleanup->erase($userId);
            // Core freezes access first. Keep the host session available
            // only for retrying a frozen deletion; the access guard blocks
            // every other request until the durable Core erase completes.
            // Final host cleanup and credential retirement are atomic.

            return Response::json([
                'deletion' => $report->toArray(),
                'host_data_deleted' => $hostDataDeleted,
                'host_data_retained' => AccountErasureCleanup::RETAINED_CATEGORIES,
                'account_disabled' => true,
                'remote_deletion' => 'ActivityPub and Bluesky data at remote servers may persist.',
            ], $report->inProgress() ? 202 : 200, ['Cache-Control' => 'private, no-store']);
        }

        return null;
    }
}
