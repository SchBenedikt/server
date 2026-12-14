<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Http;

use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Accounts\RegistrationException;
use AlohaSocial\Server\Auth\AuthenticatedSession;
use AlohaSocial\Server\Auth\PasswordResetException;
use AlohaSocial\Server\Auth\SessionIssue;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Mail\MailException;
use AlohaSocial\Server\Setup\SetupException;
use AlohaSocial\Server\Support\CoreVersion;
use Throwable;

/**
 * Classic host pages: setup wizard, signup, login (incl. MFA challenge),
 * logout, password reset/verification flows, the dashboard home, the
 * legacy admin console redirect and the shared-app mount page.
 *
 * Extracted from FrontController, which keeps routing/auth/CSRF and the
 * core-kernel dispatch and delegates page routes here. Behavior is
 * unchanged; the Auth/MFA/PasswordReset/Setup suites are the spec.
 */
final class HostPagesController
{
    public function __construct(
        private readonly Runtime $runtime,
    ) {
    }

    public function setupForm(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        if (!$this->runtime->setup->enabled()) {
            return $this->page('error', [
                'message' => 'Web setup is closed. On an empty instance run bin/setup-token.php; '
                    . 'only use bin/reset.php when you deliberately want to delete the installation.',
            ], 'Setup closed', 404);
        }

        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);
        $token = (string) ($request->queryParam('token') ?? '');
        $valid = $this->runtime->setup->verifyToken($token);

        return $this->page(
            'setup',
            $this->setupData($session, $token, $valid),
            'Set up your instance',
            $valid ? 200 : 403,
            $issue,
        );
    }

    public function setupSubmit(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);
        $params = $this->formParams($request);
        $token = (string) ($params['token'] ?? '');
        $valid = $this->runtime->setup->verifyToken($token);

        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $this->csrfToken($request))) {
            return $this->page(
                'setup',
                $this->setupData($session, $token, $valid, 'Your session has expired. Please try again.', $params),
                'Set up your instance',
                403,
                $issue,
            );
        }

        try {
            $result = $this->runtime->setup->install($params);
        } catch (SetupException $exception) {
            return $this->page(
                'setup',
                $this->setupData($session, $token, $valid, $exception->getMessage(), $params, $exception->fields),
                'Set up your instance',
                $valid ? 422 : 403,
                $issue,
            );
        }

        return $this->redirect($result['url'] . '/login?setup=1');
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     *
     * @return array<string, mixed>
     */
    private function setupData(
        ?AuthenticatedSession $session,
        string $token,
        bool $tokenValid,
        ?string $error = null,
        array $values = [],
        array $errors = [],
    ): array {
        $defaults = [
            'url' => $this->runtime->config->instanceUrl,
            'name' => $this->runtime->config->instanceName,
            'description' => $this->runtime->config->instanceDescription,
            'contact' => $this->runtime->config->contactEmail,
            'handle' => '',
            'email' => '',
            'display_name' => '',
            'mail_transport' => 'log',
            'smtp_host' => '',
            'smtp_port' => '',
            'smtp_encryption' => 'starttls',
            'smtp_user' => '',
            'mail_from' => '',
            'atproto_pds' => '',
            'atproto_pds_handle_domain' => '',
            'atproto_plc_url' => '',
        ];

        foreach ($defaults as $key => $default) {
            $value = $values[$key] ?? null;
            $defaults[$key] = is_string($value) ? $value : $default;
        }

        // Local readiness only: external origin checks need the instance to
        // be reachable already, which a first-run wizard cannot assume. The
        // locked view never shows the form, so it skips the checks entirely.
        $checks = $tokenValid ? $this->runtime->federation->preflight->run(false)['checks'] : [];

        return [
            'instance' => $this->runtime->config->instanceName,
            'csrf' => $session?->session->csrfToken ?? '',
            'token' => $token,
            'tokenValid' => $tokenValid,
            'tokenExpiresAt' => $this->runtime->setup->tokenExpiresAt(),
            'effectiveUrl' => $this->runtime->config->instanceUrl,
            'envFile' => $this->runtime->config->envFile,
            'environmentWarnings' => $this->runtime->setup->environmentWarnings(),
            'checks' => $checks,
            'error' => $error,
            'errors' => $errors,
            'values' => $defaults,
        ];
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $values
     */
    public function signupForm(
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
        array $errors = [],
        array $values = [],
        int $status = 200,
    ): Response {
        if ($session?->isSignedIn() === true) {
            return $this->redirect('/');
        }

        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);

        return $this->page('signup', [
            'session' => $session,
            'csrf' => $session->session->csrfToken,
            'errors' => $errors,
            'values' => $values,
            'open' => $this->runtime->accountsAuth->registration->enabled(),
            'approval' => $this->runtime->accountsAuth->registration->approvalRequired(),
            'verify' => $this->runtime->accountsAuth->registration->emailVerificationRequired(),
        ], 'Create account', $status, $issue);
    }

    public function signup(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        $params = $this->formParams($request);
        $values = [
            'handle' => trim((string) ($params['handle'] ?? '')),
            'email' => trim((string) ($params['email'] ?? '')),
            'display_name' => trim((string) ($params['display_name'] ?? '')),
            'invite' => trim((string) ($params['invite'] ?? '')),
        ];

        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, (string) ($params['_csrf'] ?? ''))) {
            return $this->signupForm($session, $rawCookie, $userAgent, $ip, [
                '_form' => 'Your session has expired. Please try again.',
            ], $values, 403);
        }

        if ($ip !== null && $this->runtime->rateLimiter->attempt('host.signup', $ip, 5, 3600) !== null) {
            return $this->signupForm($session, $rawCookie, $userAgent, $ip, [
                '_form' => 'Too many registration attempts. Please try again later.',
            ], $values, 429);
        }

        try {
            $this->runtime->accountsAuth->registration->register(
                $values['handle'],
                $values['email'],
                (string) ($params['password'] ?? ''),
                $values['display_name'] === '' ? null : $values['display_name'],
                $values['invite'] === '' ? null : $values['invite'],
            );
        } catch (RegistrationException $exception) {
            $errors = $exception->fields;
            if ($errors === []) {
                $errors['_form'] = $exception->getMessage();
            }

            return $this->signupForm($session, $rawCookie, $userAgent, $ip, $errors, $values, $exception->status);
        }

        if ($this->runtime->accountsAuth->registration->emailVerificationRequired()) {
            return $this->redirect('/login?verify=1');
        }

        // A redeemed invitation is the administrator's pre-approval, so it
        // skips the pending-review notice (email verification still applies).
        $approved = $values['invite'] !== '';

        return $this->redirect($this->runtime->accountsAuth->registration->approvalRequired() && !$approved
            ? '/login?pending=1'
            : '/login?registered=1');
    }

    public function loginForm(
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
        ?string $notice = null,
        string $returnTo = '',
    ): Response {
        if ($session?->isSignedIn() === true) {
            return $this->redirect('/');
        }

        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);

        return $this->loginResponse($session, null, 200, $issue, $notice, $returnTo);
    }

    public function login(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        $params = $this->formParams($request);
        $csrf = (string) ($params['_csrf'] ?? '');
        $handle = trim((string) ($params['handle'] ?? ''));
        $password = (string) ($params['password'] ?? '');
        $returnTo = $this->safeReturnPath($params['return_to'] ?? null);

        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $csrf)) {
            $issue = null;
            if ($session === null) {
                $issue = $this->runtime->accountsAuth->sessions->issue(null, $rawCookie, $userAgent, $ip);
                $session = new AuthenticatedSession($issue->session, null);
            }

            return $this->loginResponse($session, 'Your session has expired. Please try again.', 403, $issue, null, $returnTo);
        }

        if ($handle === '' || $password === '') {
            return $this->loginResponse($session, 'Handle and password are required.', 422, null, null, $returnTo);
        }

        if ($this->runtime->accountsAuth->throttle->isLimited($handle, $ip)) {
            return $this->loginResponse($session, 'Too many failed attempts. Please try again in 15 minutes.', 429, null, null, $returnTo);
        }

        $account = $this->runtime->accountsAuth->accounts->findByHandle($handle)
            ?? $this->runtime->accountsAuth->accounts->findByEmail($handle);
        $deletionStatus = $account === null
            ? null
            : $this->runtime->app->accountData?->deletionStatus($account->id)->blockedStatus();

        $passwordValid = false;
        if ($account !== null && $deletionStatus === null) {
            $passwordValid = $this->runtime->accountsAuth->passwordHasher->verify($password, $account->passwordHash);
        } else {
            // No account (or one whose deletion is pending): spend the same
            // verification a wrong password would, so timing cannot reveal
            // whether the handle exists.
            $this->runtime->accountsAuth->passwordHasher->verifyDummy($password);
        }

        // A correct password on a disabled account earns the reason —
        // verification, approval or suspension — instead of the generic
        // credential error. Wrong passwords still get one answer for every
        // account state, so the message cannot enumerate accounts. Verifying
        // before the disabled check also removes the timing difference a
        // disabled account used to have.
        if ($account !== null && $account->isDisabled() && $passwordValid) {
            return $this->loginResponse(
                $session,
                $this->disabledAccountMessage($account->disabledReason),
                403,
                null,
                null,
                $returnTo,
            );
        }

        $valid = $passwordValid && !$account->isDisabled();

        if (!$valid) {
            $this->runtime->accountsAuth->throttle->recordFailure($handle, $ip);

            return $this->loginResponse($session, 'Handle or password is incorrect.', 401, null, null, $returnTo);
        }

        if ($this->runtime->accountsAuth->passwordHasher->needsRehash($account->passwordHash)) {
            $this->runtime->accountsAuth->accounts->rehashPasswordHash($account->id, $this->runtime->accountsAuth->passwordHasher->hash($password));
        }

        $this->runtime->accountsAuth->throttle->clear($handle, $ip);

        if ($this->runtime->accountsAuth->mfa->isEnabled($account->id)) {
            // The password alone no longer signs in: a short-lived pending
            // challenge carries the member to the second-factor form.
            $token = $this->runtime->accountsAuth->mfa->beginLogin($account->id, $returnTo);

            return $this->mfaChallenge($session, $token, null);
        }

        // Session fixation: the anonymous session is replaced, not upgraded.
        $issue = $this->runtime->accountsAuth->sessions->issue($account, $rawCookie, $userAgent, $ip);

        // A signed-in member expects the interface, not the technical
        // overview page. Keep an explicit `next` target for deep links.
        return $this->redirect($returnTo !== '' ? $returnTo : '/app', $issue);
    }

    public function loginMfa(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        $params = $this->formParams($request);
        $csrf = (string) ($params['_csrf'] ?? '');
        $token = (string) ($params['token'] ?? '');
        $code = (string) ($params['code'] ?? '');

        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $csrf) || $token === '') {
            return $this->loginResponse($session, 'Your session has expired. Please try again.', 403, null, null, '');
        }

        $retryAfter = $this->runtime->rateLimiter->attempt(
            'host.mfa_login',
            $ip ?? $request->remoteAddress ?? 'unknown',
            20,
            300,
        );
        if ($retryAfter !== null) {
            return $this->mfaChallenge(
                $session,
                $token,
                'Too many attempts. Please try again in ' . $retryAfter . ' seconds.',
                429,
            );
        }

        $result = $this->runtime->accountsAuth->mfa->completeLogin($token, $code);
        if ($result === null) {
            return $this->mfaChallenge($session, $token, 'That code is incorrect or the challenge expired. Sign in again.');
        }

        $account = $this->runtime->accountsAuth->accounts->find($result['account_id']);
        if ($account === null || $account->isDisabled()) {
            return $this->loginResponse($session, 'Handle or password is incorrect.', 401, null, null, '');
        }

        $this->runtime->accountsAuth->throttle->clear($account->handle, $ip);

        // Same fixation rule as password login: replace, never upgrade.
        $issue = $this->runtime->accountsAuth->sessions->issue($account, $rawCookie, $userAgent, $ip);

        return $this->redirect($result['return_to'] !== '' ? $result['return_to'] : '/app', $issue);
    }

    private function mfaChallenge(?AuthenticatedSession $session, string $token, ?string $error, int $status = 200): Response
    {
        return $this->page('mfa', [
            'instance' => $this->runtime->config->instanceName,
            'csrf' => $session?->session->csrfToken ?? '',
            'token' => $token,
            'error' => $error,
        ], 'Two-factor sign-in', $status);
    }

    public function logout(Request $request, ?AuthenticatedSession $session, ?string $rawCookie): Response
    {
        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $this->csrfToken($request))) {
            return $this->page('error', ['message' => 'The CSRF token is invalid.'], 'Sign out', 403);
        }

        $this->runtime->accountsAuth->sessions->logout($rawCookie);

        return $this->redirect('/login', null, true);
    }

    public function home(?AuthenticatedSession $session): Response
    {
        if ($session?->account === null) {
            return $this->redirect('/login');
        }

        $account = $session->account;

        return $this->page('home', [
            'instance' => $this->runtime->config->instanceName,
            'instanceUrl' => $this->runtime->config->instanceUrl,
            'handle' => $account->handle,
            'name' => $account->name(),
            'isAdmin' => $account->isAdmin(),
            'actorUrl' => $this->runtime->config->instanceUrl . '/@' . rawurlencode($account->id),
            'csrf' => $session->session->csrfToken,
            'version' => \AlohaSocial\Server\Support\CoreVersion::current(),
        ], 'Overview');
    }

    /**
     * Routes outside the core need a session only for CSRF. A visitor without
     * a cookie gets an anonymous one, exactly like the login form does.
     *
     * @return array{0: AuthenticatedSession, 1: ?SessionIssue}
     */
    private function anonymousSession(
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): array {
        if ($session !== null) {
            return [$session, null];
        }

        $issue = $this->runtime->accountsAuth->sessions->issue(null, $rawCookie, $userAgent, $ip);

        return [new AuthenticatedSession($issue->session, null), $issue];
    }

    public function forgotPasswordForm(
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);

        return $this->page('forgot-password', [
            'instance' => $this->runtime->config->instanceName,
            'csrf' => $session->session->csrfToken,
            'sent' => false,
            'error' => null,
            'value' => '',
        ], 'Reset password', 200, $issue);
    }

    public function forgotPassword(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);
        $params = $this->formParams($request);
        $value = trim((string) ($params['identifier'] ?? ''));

        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $this->csrfToken($request))) {
            return $this->page('forgot-password', [
                'instance' => $this->runtime->config->instanceName,
                'csrf' => $session->session->csrfToken,
                'sent' => false,
                'error' => 'Your session has expired. Please try again.',
                'value' => $value,
            ], 'Reset password', 403, $issue);
        }

        $retryAfter = $this->runtime->rateLimiter->attempt(
            'host.password_reset',
            $ip ?? $request->remoteAddress ?? 'unknown',
            5,
            900,
        );

        if ($retryAfter !== null) {
            return $this->page('forgot-password', [
                'instance' => $this->runtime->config->instanceName,
                'csrf' => $session->session->csrfToken,
                'sent' => false,
                'error' => 'Too many requests. Please try again in ' . $retryAfter . ' seconds.',
                'value' => $value,
            ], 'Reset password', 429, $issue);
        }

        $error = null;
        try {
            $this->runtime->accountsAuth->passwordReset->request($value);
        } catch (MailException) {
            $error = 'The email could not be sent. Please try again later.';
        }

        return $this->page('forgot-password', [
            'instance' => $this->runtime->config->instanceName,
            'csrf' => $session->session->csrfToken,
            'sent' => $error === null,
            'error' => $error,
            'value' => $value,
        ], 'Reset password', $error === null ? 200 : 503, $issue);
    }

    /**
     * GET /verify-email?token=… consumes the mailed link. The token itself is
     * the capability, so no form round-trip or session is required.
     */
    public function verifyEmail(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        $token = (string) $request->queryParam('token', '');
        $ok = $this->runtime->accountsAuth->emailVerification->verify(
            $token,
            !$this->runtime->accountsAuth->registration->approvalRequired(),
        );

        // A failed link offers a resend form, which needs a session CSRF.
        $params = ['instance' => $this->runtime->config->instanceName, 'ok' => $ok];
        $issue = null;
        if (!$ok) {
            [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);
            $params['csrf'] = $session->session->csrfToken;
        }

        return $this->page('verify-email', $params, $ok ? 'Email verified' : 'Verification failed', $ok ? 200 : 400, $issue);
    }

    /**
     * GET /verify-email-change?token=… consumes the mailed confirmation
     * link. The token itself is the capability, so no form round-trip or
     * session is required.
     */
    public function verifyEmailChange(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        $token = (string) $request->queryParam('token', '');
        $ok = $this->runtime->accountsAuth->emailChange->confirm($token);

        return $this->page(
            'verify-email-change',
            ['instance' => $this->runtime->config->instanceName, 'ok' => $ok],
            $ok ? 'Email changed' : 'Confirmation failed',
            $ok ? 200 : 400,
        );
    }

    /**
     * POST /verify-email/resend issues a fresh link for an unverified
     * account. The response is identical for unknown and verified
     * identifiers so the endpoint cannot enumerate accounts.
     */
    public function resendVerification(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);
        $params = $this->formParams($request);

        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $this->csrfToken($request))) {
            return $this->page('verify-email', [
                'instance' => $this->runtime->config->instanceName,
                'ok' => false,
                'error' => 'Your session has expired. Please try again.',
            ], 'Verification failed', 403, $issue);
        }

        if ($ip !== null && $this->runtime->rateLimiter->attempt('host.email_verify_resend', $ip, 5, 900) !== null) {
            return $this->page('verify-email', [
                'instance' => $this->runtime->config->instanceName,
                'ok' => false,
                'error' => 'Too many requests. Please try again later.',
            ], 'Verification failed', 429, $issue);
        }

        if ($this->runtime->accountsAuth->registration->emailVerificationRequired()) {
            $this->runtime->accountsAuth->emailVerification->resend((string) ($params['identifier'] ?? ''));
        }

        return $this->page('verify-email', [
            'instance' => $this->runtime->config->instanceName,
            'ok' => true,
            'sent' => true,
            'csrf' => $session->session->csrfToken,
        ], 'Verification email', 200, $issue);
    }

    public function resetPasswordForm(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);
        $token = (string) ($request->queryParam('token') ?? '');
        $valid = $token !== '' && $this->runtime->accountsAuth->passwordReset->isValid($token);

        return $this->page('reset-password', [
            'instance' => $this->runtime->config->instanceName,
            'csrf' => $session->session->csrfToken,
            'token' => $token,
            'valid' => $valid,
            'error' => $valid ? null : 'The link is invalid or expired. Please request a new one.',
        ], 'New password', $valid ? 200 : 400, $issue);
    }

    public function resetPassword(
        Request $request,
        ?AuthenticatedSession $session,
        ?string $rawCookie,
        ?string $userAgent,
        ?string $ip,
    ): Response {
        [$session, $issue] = $this->anonymousSession($session, $rawCookie, $userAgent, $ip);
        $params = $this->formParams($request);
        $token = (string) ($params['token'] ?? '');
        $password = (string) ($params['password'] ?? '');
        $confirm = (string) ($params['password_confirm'] ?? '');

        $render = function (string $error, int $status) use ($session, $issue, $token): Response {
            return $this->page('reset-password', [
                'instance' => $this->runtime->config->instanceName,
                'csrf' => $session->session->csrfToken,
                'token' => $token,
                'valid' => false,
                'error' => $error,
            ], 'New password', $status, $issue);
        };

        if (!$this->runtime->accountsAuth->sessions->csrfMatches($session, $this->csrfToken($request))) {
            return $render('Your session has expired. Please try again.', 403);
        }

        if ($password !== $confirm) {
            return $render('The passwords do not match.', 422);
        }

        try {
            $this->runtime->accountsAuth->passwordReset->reset($token, $password);
        } catch (PasswordResetException $exception) {
            return $render($exception->getMessage(), 422);
        }

        return $this->redirect('/login?reset=1');
    }

    public function adminConsole(AuthenticatedSession $session): Response
    {
        $body = $this->runtime->view->render('admin', [
            'csrf' => $session->session->csrfToken,
            'handle' => $session->account->handle,
            'instance' => $this->runtime->config->instanceName,
        ]);

        return new Response(200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
        ], $body);
    }

    public function appPage(?AuthenticatedSession $session): Response
    {
        $account = $session?->account;
        $uiLocale = $account === null
            ? null
            : ($this->runtime->community->preferences->forAccount($account->id)['ui_locale'] ?? null);

        return $this->page('app', [
            'instance' => $this->runtime->config->instanceName,
            'lang' => is_string($uiLocale) && $uiLocale !== '' ? $uiLocale : 'en',
            'locale' => $uiLocale,
            'csrf' => $session?->session->csrfToken ?? '',
            'handle' => $account?->handle ?? '',
            'displayName' => $account?->name() ?? '',
            'isAdmin' => $account?->isAdmin() === true,
            'isModerator' => $account?->isModerator() === true,
            'media' => $this->runtime->app->media !== null,
            // A configured publisher is not enough: only advertise this
            // action when this signed-in account has an active Bluesky link.
            // A native PDS alone does not make external publishing available.
            'atproto' => $account !== null
                && $this->runtime->config->atprotoPublish
                && $this->runtime->federation->blueskyAccounts->status($account->id)['connected'] === true,
            'appShell' => true,
        ], 'App', 200, null, [
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; media-src 'self' blob: https:; connect-src 'self'; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    private function disabledAccountMessage(?string $reason): string
    {
        return match ($reason) {
            'verification', 'invite_verification' => 'Your account is still waiting for email verification. Open the link we sent you, then sign in again.',
            'approval' => 'Your account is waiting for approval by an administrator. You can sign in once it is approved.',
            default => 'This account has been suspended. If you believe this is a mistake, contact an administrator.',
        };
    }

    private function loginResponse(
        ?AuthenticatedSession $session,
        ?string $error,
        int $status,
        ?SessionIssue $issue = null,
        ?string $notice = null,
        string $returnTo = '',
    ): Response {
        return $this->page('login', [
            'instance' => $this->runtime->config->instanceName,
            'csrf' => $session?->session->csrfToken ?? '',
            'error' => $error,
            'notice' => $notice,
            'handle' => '',
            'return_to' => $returnTo,
            'registrations' => $this->runtime->accountsAuth->registration->enabled(),
        ], 'Sign in', $status, $issue);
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
