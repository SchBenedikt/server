<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountCollectionResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoOAuthServer;
use AlohaSocial\Core\Domain\Atproto\AtprotoOAuthSession;
use AlohaSocial\Core\Domain\Atproto\AtprotoSessionRefreshException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use AlohaSocial\Core\Security\SecretBox;
use AlohaSocial\Core\Security\SecretBoxException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Protocol\Atproto\Es256DpopProofProvider;
use AlohaSocial\Core\Protocol\Atproto\DpopResourceProofProvider;
use AlohaSocial\Core\Protocol\Atproto\XrpcAtprotoOAuthClient;
use AlohaSocial\Core\Protocol\Atproto\XrpcAtprotoSessionRefresher;
use DateTimeImmutable;

use function array_filter;
use function array_map;
use function array_values;
use function base64_decode;
use function count;
use function explode;
use function hash_equals;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function parse_url;
use function preg_match;
use function rawurldecode;
use function rtrim;
use function str_ends_with;
use function str_pad;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;
use const STR_PAD_RIGHT;

/**
 * Bluesky accounts connected to local Aloha accounts.
 *
 * The host owns the login because the core's AT Protocol port is deliberately
 * credential-agnostic: it only asks "which PDS and token belong to this local
 * user". This service answers that question and keeps the tokens sealed.
 *
 * Connection uses an app password rather than interactive OAuth. An app
 * password is a scoped credential the user can revoke from Bluesky at any
 * time, it works against any PDS, and it needs no browser callback, which
 * keeps a self-hosted instance reachable from behind any domain.
 */
final class BlueskyAccounts implements AtprotoAccountCollectionResolver
{
    public const PUBLIC_API = 'https://public.api.bsky.app';

    private const REFRESH_SKEW_SECONDS = 120;

    private const TIMEOUT_SECONDS = 20;

    private const MAX_RESPONSE_BYTES = 1_048_576;

    public function __construct(
        private readonly Connection $db,
        private readonly HttpClient $http,
        private readonly SecretBox $box,
        private readonly Clock $clock,
        private readonly ?FederationTargetGuard $guard = null,
    ) {
    }

    public function resolve(string $localUserId): ?AtprotoAccount
    {
        return $this->credentials($localUserId)['account'] ?? null;
    }

    /**
     * The stored session material for one linked account.
     *
     * @return array{account: AtprotoAccount, refresh_token: string}|null
     */
    private function credentials(string $localUserId): ?array
    {
        $row = $this->row($localUserId);
        if ($row === null || (int) ($row['active'] ?? 0) !== 1) {
            return null;
        }

        $expiresAt = (int) ($row['expires_at'] ?? 0);
        if ($expiresAt > 0 && $expiresAt <= $this->clock->now()->getTimestamp() + self::REFRESH_SKEW_SECONDS) {
            if ($this->refresh($localUserId, $row) === null) {
                // The stored token is expired and the refresh was refused;
                // reporting the dead token would only fail later at the PDS.
                return null;
            }
            $row = $this->row($localUserId);
            if ($row === null || (int) ($row['active'] ?? 0) !== 1) {
                return null;
            }
        }

        try {
            $accessToken = $this->box->open((string) $row['access_token']);
            $refreshToken = $this->box->open((string) $row['refresh_token']);
        } catch (SecretBoxException) {
            return null;
        }

        $dpop = $this->oauthDpop($localUserId);
        if ($this->oauthRow($localUserId) !== null && $dpop === null) {
            return null;
        }

        try {
            $account = new AtprotoAccount(
                did: (string) $row['did'],
                handle: (string) $row['handle'],
                pdsUrl: (string) $row['pds_url'],
                accessToken: $accessToken,
                dpop: $dpop,
            );
        } catch (\InvalidArgumentException) {
            return null;
        }

        return ['account' => $account, 'refresh_token' => $refreshToken];
    }

    /** @return list<AtprotoAccount> */
    public function resolveAll(string $localUserId): array
    {
        $account = $this->resolve($localUserId);

        return $account === null ? [] : [$account];
    }

    /**
     * @return array{connected: bool, kind?: string, did?: string, handle?: string, pds_url?: string, connected_at?: string, updated_at?: string, auth_method?: string, scopes?: list<string>}
     */
    public function status(string $localUserId): array
    {
        $row = $this->row($localUserId);
        if ($row === null) {
            return ['connected' => false];
        }

        $oauth = $this->oauthRow($localUserId);
        $status = [
            'connected' => (int) ($row['active'] ?? 0) === 1,
            'kind' => 'linked',
            'did' => (string) $row['did'],
            'handle' => (string) $row['handle'],
            'pds_url' => (string) $row['pds_url'],
            'connected_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'auth_method' => $oauth === null ? 'app_password' : 'oauth',
        ];

        // The OAuth grant's scope is metadata the member is allowed to see;
        // it never contains token material. App-password sessions carry the
        // PDS's full session scope implicitly, so no list is reported for them.
        $scope = is_string($oauth['scope'] ?? null) ? trim((string) $oauth['scope']) : '';
        if ($scope !== '') {
            $status['scopes'] = array_values(array_filter(array_map('trim', explode(' ', $scope))));
        }

        return $status;
    }

    /**
     * Read-only diagnostics: re-resolves the stored handle and DID document
     * against the public AT Protocol endpoints, checks the stored session and
     * asks the PDS whether it still answers `describeServer`. Reports drift —
     * a changed handle, a moved PDS, a dead token or an unreachable host —
     * without touching the stored credential. Safe to call on demand; never
     * returns tokens.
     *
     * @return array{connected: bool, did?: string, handle?: string, pds_url?: string, auth_method?: string, checked_at?: string, access_expires_at?: string|null, checks?: array<string, mixed>, handle_verified?: bool, healthy?: bool, summary?: array{ok: int, failed: int, total: int, failed_checks: list<string>}}
     */
    public function diagnose(string $localUserId): array
    {
        $status = $this->status($localUserId);
        if (($status['connected'] ?? false) !== true) {
            return ['connected' => false];
        }

        $did = (string) $status['did'];
        $handle = (string) $status['handle'];
        $pdsUrl = (string) $status['pds_url'];
        $row = $this->row($localUserId);
        $checks = [];

        try {
            $resolvedDid = $this->resolveHandle($handle);
            $checks['handle'] = $resolvedDid === $did
                ? ['ok' => true, 'detail' => 'Handle still resolves to the connected DID.']
                : ['ok' => false, 'code' => 'bluesky_did_mismatch', 'detail' => 'The handle now resolves to a different DID; reconnect the account.'];
        } catch (BlueskyException $exception) {
            $checks['handle'] = ['ok' => false, 'code' => $exception->errorCode, 'detail' => $exception->getMessage()];
        }

        try {
            $resolvedPds = $this->resolvePds($did);
            $checks['pds'] = $resolvedPds === $pdsUrl
                ? ['ok' => true, 'detail' => 'The DID document still names the connected PDS.']
                : ['ok' => false, 'code' => 'bluesky_pds_changed', 'detail' => 'The DID document names a different PDS (' . $resolvedPds . '); reconnect the account.'];
        } catch (BlueskyException $exception) {
            $checks['pds'] = ['ok' => false, 'code' => $exception->errorCode, 'detail' => $exception->getMessage()];
        }

        $checks['session'] = $this->diagnoseSession($localUserId, $row);
        $checks['pds_server'] = $this->diagnosePdsServer($pdsUrl);

        $failed = [];
        foreach ($checks as $kind => $check) {
            if (($check['ok'] ?? false) !== true) {
                $failed[] = $kind;
            }
        }
        $expiresAt = (int) ($row['expires_at'] ?? 0);

        return [
            'connected' => true,
            'did' => $did,
            'handle' => $handle,
            'pds_url' => $pdsUrl,
            'auth_method' => $status['auth_method'],
            'checked_at' => Time::format($this->clock->now()),
            'access_expires_at' => $expiresAt > 0 ? Time::format(new DateTimeImmutable('@' . $expiresAt)) : null,
            'checks' => $checks,
            'handle_verified' => ($checks['handle']['ok'] ?? false) === true,
            'healthy' => $failed === [],
            'summary' => [
                'ok' => count($checks) - count($failed),
                'failed' => count($failed),
                'total' => count($checks),
                'failed_checks' => $failed,
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $row
     *
     * @return array<string, mixed>
     */
    private function diagnoseSession(string $localUserId, ?array $row): array
    {
        if ($row === null || (int) ($row['active'] ?? 0) !== 1) {
            return [
                'ok' => false,
                'code' => 'bluesky_session_inactive',
                'detail' => 'The linked session is no longer active. Reconnect the account.',
            ];
        }

        try {
            $accessToken = $this->box->open((string) $row['access_token']);
            $refreshToken = $this->box->open((string) $row['refresh_token']);
        } catch (SecretBoxException) {
            return [
                'ok' => false,
                'code' => 'bluesky_session_unreadable',
                'detail' => 'The stored session could not be decrypted. Reconnect the account.',
            ];
        }

        $hasDpop = $this->oauthRow($localUserId) !== null;
        if ($hasDpop && $this->oauthDpop($localUserId) === null) {
            return [
                'ok' => false,
                'code' => 'bluesky_oauth_key_invalid',
                'detail' => 'The OAuth key for this account is missing. Reconnect the account.',
            ];
        }
        if ($accessToken === '' || $refreshToken === '') {
            return [
                'ok' => false,
                'code' => 'bluesky_session_incomplete',
                'detail' => 'The stored session is incomplete. Reconnect the account.',
            ];
        }

        $expiresAt = (int) ($row['expires_at'] ?? 0);
        $now = $this->clock->now()->getTimestamp();
        if ($expiresAt > 0 && $expiresAt <= $now) {
            return [
                'ok' => true,
                'detail' => 'The access token has expired; the refresh token will renew it on the next request.',
                'auth_method' => $hasDpop ? 'oauth' : 'app_password',
                'access_expires_at' => Time::format(new DateTimeImmutable('@' . $expiresAt)),
                'refreshable' => true,
            ];
        }

        return [
            'ok' => true,
            'detail' => $expiresAt > 0
                ? 'The stored session is valid and renews automatically before it expires.'
                : 'The stored session is present.',
            'auth_method' => $hasDpop ? 'oauth' : 'app_password',
            'access_expires_at' => $expiresAt > 0 ? Time::format(new DateTimeImmutable('@' . $expiresAt)) : null,
            'refreshable' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function diagnosePdsServer(string $pdsUrl): array
    {
        $url = rtrim($pdsUrl, '/') . '/xrpc/com.atproto.server.describeServer';
        try {
            $response = $this->request('GET', $url, ['Accept' => 'application/json']);
        } catch (BlueskyException $exception) {
            return [
                'ok' => false,
                'code' => 'bluesky_pds_unreachable',
                'detail' => 'The PDS could not be reached: ' . $exception->getMessage(),
            ];
        }

        if (!$response->isSuccessful()) {
            return [
                'ok' => false,
                'code' => 'bluesky_pds_unreachable',
                'detail' => 'The PDS answered HTTP ' . $response->status . ' on describeServer.',
            ];
        }

        try {
            $data = $this->decode($response);
        } catch (BlueskyException) {
            return [
                'ok' => false,
                'code' => 'bluesky_pds_response_invalid',
                'detail' => 'The PDS returned an invalid server description.',
            ];
        }

        $domains = [];
        foreach (is_array($data['availableUserDomains'] ?? null) ? $data['availableUserDomains'] : [] as $domain) {
            if (is_string($domain) && trim($domain) !== '') {
                $domains[] = trim($domain);
            }
        }

        return [
            'ok' => true,
            'detail' => 'The PDS answered describeServer.',
            'server_did' => is_string($data['did'] ?? null) ? $data['did'] : null,
            'available_user_domains' => array_values(array_unique($domains)),
        ];
    }

    /**
     * App passwords on the linked PDS (`com.atproto.server.listAppPasswords`).
     *
     * Only metadata is returned — a password value exists exactly once, in
     * the `createAppPassword` response — so this is safe to render in the UI
     * and to log nowhere near.
     *
     * @return array{supported: bool, passwords: list<array{name: string, created_at: string, privileged: bool}>}
     */
    public function appPasswords(string $localUserId): array
    {
        $credentials = $this->requireCredentials($localUserId);
        $response = $this->pdsRequest(
            'GET',
            $credentials['account']->pdsUrl . '/xrpc/com.atproto.server.listAppPasswords',
            $credentials['account'],
        );

        if ($response->status === 404 || $response->status === 501) {
            return ['supported' => false, 'passwords' => []];
        }
        $this->assertPdsSuccess($response, $localUserId);

        $data = $this->decode($response);
        $passwords = [];
        foreach (is_array($data['passwords'] ?? null) ? $data['passwords'] : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || $entry['name'] === '') {
                continue;
            }
            $passwords[] = [
                'name' => $entry['name'],
                'created_at' => is_string($entry['createdAt'] ?? null) ? $entry['createdAt'] : '',
                'privileged' => ($entry['privileged'] ?? null) === true,
            ];
        }

        return ['supported' => true, 'passwords' => $passwords];
    }

    /**
     * Creates an app password on the linked PDS. The returned `password` is
     * the only time the secret is ever visible; callers must not persist it.
     *
     * @return array{name: string, password: string, created_at: string, privileged: bool}
     */
    public function createAppPassword(string $localUserId, string $name): array
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 64 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new BlueskyException(422, 'bluesky_app_password_name_invalid', 'Please enter a short name for the app password.');
        }

        $credentials = $this->requireCredentials($localUserId);
        $response = $this->pdsRequest(
            'POST',
            $credentials['account']->pdsUrl . '/xrpc/com.atproto.server.createAppPassword',
            $credentials['account'],
            json_encode(['name' => $name, 'privileged' => false], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
        );
        $this->assertPdsSuccess($response, $localUserId);

        $data = $this->decode($response);
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';
        if ($password === '') {
            throw new BlueskyException(502, 'bluesky_pds_response_invalid', 'The PDS did not return the new app password.');
        }

        return [
            'name' => is_string($data['name'] ?? null) && $data['name'] !== '' ? $data['name'] : $name,
            'password' => $password,
            'created_at' => is_string($data['createdAt'] ?? null) ? $data['createdAt'] : '',
            'privileged' => ($data['privileged'] ?? null) === true,
        ];
    }

    /**
     * Revokes an app password on the linked PDS and answers the remaining list.
     *
     * @return array{supported: bool, passwords: list<array{name: string, created_at: string, privileged: bool}>}
     */
    public function revokeAppPassword(string $localUserId, string $name): array
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 64) {
            throw new BlueskyException(422, 'bluesky_app_password_name_invalid', 'Please enter a valid app password name.');
        }

        $credentials = $this->requireCredentials($localUserId);
        $response = $this->pdsRequest(
            'POST',
            $credentials['account']->pdsUrl . '/xrpc/com.atproto.server.revokeAppPassword',
            $credentials['account'],
            json_encode(['name' => $name], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
        );
        $this->assertPdsSuccess($response, $localUserId);

        return $this->appPasswords($localUserId);
    }

    /**
     * Sessions (devices and apps) on the linked PDS.
     *
     * `com.atproto.server.listSessions` is implemented by the large PDS
     * operators but is not part of the published lexicon, so a PDS without it
     * answers `supported: false` instead of an error. Only safe metadata is
     * returned — token fields the PDS may include are used solely to mark the
     * session this host holds and are never forwarded.
     *
     * @return array{supported: bool, sessions: list<array<string, mixed>>}
     */
    public function pdsSessions(string $localUserId): array
    {
        $credentials = $this->requireCredentials($localUserId);
        $account = $credentials['account'];
        $response = $this->pdsRequest(
            'GET',
            $account->pdsUrl . '/xrpc/com.atproto.server.listSessions',
            $account,
        );

        if ($response->status === 404 || $response->status === 501) {
            return ['supported' => false, 'sessions' => []];
        }
        $this->assertPdsSuccess($response, $localUserId);

        $data = $this->decode($response);
        $sessions = [];
        foreach (is_array($data['sessions'] ?? null) ? $data['sessions'] : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $session = [
                'did' => is_string($entry['did'] ?? null) ? $entry['did'] : null,
                'handle' => is_string($entry['handle'] ?? null) ? $entry['handle'] : null,
                'email' => is_string($entry['email'] ?? null) ? $entry['email'] : null,
                'email_confirmed' => ($entry['emailConfirmed'] ?? null) === true,
                'active' => ($entry['active'] ?? null) !== false,
                'created_at' => is_string($entry['createdAt'] ?? null) ? $entry['createdAt'] : null,
                'expires_at' => is_string($entry['expiresAt'] ?? null) ? $entry['expiresAt'] : null,
                'last_seen_at' => is_string($entry['lastSeenAt'] ?? null) ? $entry['lastSeenAt'] : null,
                'current' => $this->isCurrentSession($entry, $account, $credentials['refresh_token']),
            ];
            if ($session['handle'] === null && $session['did'] === null) {
                continue;
            }
            $sessions[] = $session;
        }

        return ['supported' => true, 'sessions' => $sessions];
    }

    /**
     * One authenticated request to the linked PDS.
     *
     * OAuth access tokens are DPoP-bound, so the proof header is attached
     * whenever a key is stored; exactly one `use_dpop_nonce` challenge is
     * retried, mirroring `AtprotoPdsRequest`.
     *
     * @param array<string, string> $headers
     */
    private function pdsRequest(string $method, string $url, AtprotoAccount $account, string $body = '', array $headers = []): HttpResponse
    {
        $dpop = $account->dpop;
        $nonce = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $requestHeaders = $headers;
            if ($dpop !== null) {
                $requestHeaders['Authorization'] = 'DPoP ' . $account->accessToken;
                $requestHeaders['DPoP'] = $dpop->proofForResource($method, $url, $account->accessToken, $nonce);
            } else {
                $requestHeaders['Authorization'] = 'Bearer ' . $account->accessToken;
            }

            $response = $this->request($method, $url, $requestHeaders, $body);
            if ($dpop === null || $attempt === 1) {
                return $response;
            }

            $nextNonce = $response->header('DPoP-Nonce');
            if (!is_string($nextNonce) || trim($nextNonce) === ''
                || ($response->status !== 400 && $response->status !== 401)
            ) {
                return $response;
            }
            $error = $this->decode($response);
            if (($error['error'] ?? null) !== 'use_dpop_nonce') {
                return $response;
            }
            $nonce = trim($nextNonce);
        }

        return $response;
    }

    /**
     * @return array{account: AtprotoAccount, refresh_token: string}
     */
    private function requireCredentials(string $localUserId): array
    {
        $credentials = $this->credentials($localUserId);
        if ($credentials === null) {
            throw new BlueskyException(
                409,
                'bluesky_not_connected',
                'Connect your Bluesky account first.',
            );
        }

        return $credentials;
    }

    private function assertPdsSuccess(HttpResponse $response, string $localUserId): void
    {
        if ($response->isSuccessful()) {
            return;
        }

        if ($response->status === 401 || $response->status === 403) {
            // The stored credential was refused: it was revoked on the PDS or
            // its scope is insufficient (app-password listings are refused to
            // OAuth grants). Deactivate only on an outright refusal; a scope
            // problem must not silently unlink a working connection.
            if ($response->status === 401) {
                $this->db->execute(
                    'UPDATE atproto_account SET active = 0, updated_at = :updated_at WHERE account_id = :account_id',
                    ['account_id' => $localUserId, 'updated_at' => Time::format($this->clock->now())],
                );
            }
            $data = json_decode($response->body, true);
            $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : null;
            throw new BlueskyException(
                $response->status === 401 ? 409 : 403,
                $response->status === 401 ? 'bluesky_session_expired' : 'bluesky_pds_forbidden',
                $message ?? ($response->status === 401
                    ? 'The linked Bluesky session is no longer valid. Reconnect the account.'
                    : 'The linked Bluesky account does not allow this action.'),
            );
        }

        $data = json_decode($response->body, true);
        $error = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'pds_error';
        throw new BlueskyException(502, 'bluesky_pds_' . $error, 'The PDS refused the request (' . $error . ').');
    }

    /**
     * @param array<string, mixed> $session
     */
    private function isCurrentSession(array $session, AtprotoAccount $account, string $refreshToken): bool
    {
        $refreshJwt = $session['refreshJwt'] ?? null;
        if (is_string($refreshJwt) && $refreshJwt !== '' && hash_equals($refreshToken, $refreshJwt)) {
            return true;
        }
        $accessJwt = $session['accessJwt'] ?? null;

        return is_string($accessJwt) && $accessJwt !== '' && hash_equals($account->accessToken, $accessJwt);
    }

    /** @return array{did: string, handle: string, pds_url: string} */
    public function resolveIdentity(string $handle): array
    {
        $handle = strtolower(ltrim(trim($handle), '@'));
        if (preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $handle) !== 1) {
            throw new BlueskyException(422, 'bluesky_handle_invalid', 'Please enter a valid Bluesky handle.');
        }

        $did = $this->resolveHandle($handle);

        return ['did' => $did, 'handle' => $handle, 'pds_url' => $this->resolvePds($did)];
    }

    /** @return array<string, mixed> */
    public function storeOAuth(
        string $localUserId,
        string $handle,
        string $pdsUrl,
        string $issuer,
        AtprotoOAuthSession $session,
        string $dpopPrivateKey,
    ): array {
        if ($session->did === '' || $dpopPrivateKey === '' || $issuer === '') {
            throw new BlueskyException(502, 'bluesky_oauth_session_invalid', 'The OAuth session could not be stored.');
        }

        $this->db->transaction(function () use ($localUserId, $handle, $pdsUrl, $issuer, $session, $dpopPrivateKey): void {
            $this->store(
                $localUserId,
                $session->did,
                strtolower($handle),
                $pdsUrl,
                $session->accessToken,
                $session->refreshToken,
                $session->expiresAt->getTimestamp(),
            );

            $parameters = [
                'account_id' => $localUserId,
                'issuer' => $issuer,
                'token_endpoint' => $session->tokenEndpoint,
                'client_id' => $session->clientId,
                'scope' => $session->scope,
                'dpop_private_key' => $this->box->seal($dpopPrivateKey),
            ];
            if ($this->oauthRow($localUserId) !== null) {
                $this->db->execute(
                    'UPDATE atproto_oauth_account SET issuer = :issuer, token_endpoint = :token_endpoint,'
                    . ' client_id = :client_id, scope = :scope, dpop_private_key = :dpop_private_key'
                    . ' WHERE account_id = :account_id',
                    $parameters,
                );
            } else {
                $this->db->execute(
                    'INSERT INTO atproto_oauth_account'
                    . ' (account_id, issuer, token_endpoint, client_id, scope, dpop_private_key)'
                    . ' VALUES (:account_id, :issuer, :token_endpoint, :client_id, :scope, :dpop_private_key)',
                    $parameters,
                );
            }
        });

        return $this->status($localUserId) + ['connected' => true];
    }

    /**
     * Resolves the handle, discovers its PDS and creates a session there.
     *
     * @return array{connected: bool, did: string, handle: string, pds_url: string, connected_at: string, updated_at: string}
     */
    public function connect(string $localUserId, string $handle, string $appPassword): array
    {
        $handle = strtolower(ltrim(trim($handle), '@'));
        $appPassword = trim($appPassword);

        if (preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $handle) !== 1) {
            throw new BlueskyException(
                422,
                'bluesky_handle_invalid',
                'Please enter a valid Bluesky handle, for example name.bsky.social.',
            );
        }

        if ($appPassword === '') {
            throw new BlueskyException(
                422,
                'bluesky_password_missing',
                'A Bluesky app password is required. Create one in Bluesky settings under “App Passwords”.',
            );
        }

        if (strlen($appPassword) > 512) {
            throw new BlueskyException(422, 'bluesky_password_invalid', 'The app password is too long.');
        }

        $did = $this->resolveHandle($handle);
        $pdsUrl = $this->resolvePds($did);
        $session = $this->createSession($pdsUrl, $handle, $appPassword);

        $sessionDid = is_string($session['did'] ?? null) ? $session['did'] : $did;
        if ($sessionDid !== $did) {
            throw new BlueskyException(
                502,
                'bluesky_identity_mismatch',
                'The PDS session belongs to a different DID than the resolved identity.',
            );
        }
        $sessionHandle = is_string($session['handle'] ?? null) ? strtolower($session['handle']) : $handle;
        $accessToken = is_string($session['accessJwt'] ?? null) ? $session['accessJwt'] : '';
        $refreshToken = is_string($session['refreshJwt'] ?? null) ? $session['refreshJwt'] : '';
        if ($accessToken === '' || $refreshToken === '') {
            throw new BlueskyException(502, 'bluesky_session_failed', 'Bluesky did not issue a complete session.');
        }

        $this->store(
            $localUserId,
            $sessionDid,
            $sessionHandle,
            $pdsUrl,
            $accessToken,
            $refreshToken,
            $this->expiresAt($accessToken),
        );
        $this->db->execute('DELETE FROM atproto_oauth_account WHERE account_id = :account_id', ['account_id' => $localUserId]);

        return $this->status($localUserId) + ['connected' => true];
    }

    public function disconnect(string $localUserId): bool
    {
        $this->revokePdsSession($localUserId);

        return $this->db->transaction(function () use ($localUserId): bool {
            $account = $this->db->fetchOne(
                'SELECT did FROM atproto_account WHERE account_id = :account_id',
                ['account_id' => $localUserId],
            );
            if ($account === null) {
                $this->db->execute('DELETE FROM atproto_oauth_account WHERE account_id = :account_id', ['account_id' => $localUserId]);
                return false;
            }

            $did = is_string($account['did'] ?? null) ? $account['did'] : '';
            if ($did !== '') {
                $this->db->execute(
                    'DELETE FROM social_atproto_follow WHERE local_user_id = :account_id AND account_did = :did',
                    ['account_id' => $localUserId, 'did' => $did],
                );
                $this->db->execute(
                    'DELETE FROM social_atproto_interaction WHERE local_user_id = :account_id AND account_did = :did',
                    ['account_id' => $localUserId, 'did' => $did],
                );
            }

            $this->db->execute('DELETE FROM atproto_oauth_account WHERE account_id = :account_id', ['account_id' => $localUserId]);

            return $this->db->execute(
                'DELETE FROM atproto_account WHERE account_id = :account_id',
                ['account_id' => $localUserId],
            ) > 0;
        });
    }

    /**
     * Tells the PDS to delete the session this host holds, so disconnecting
     * also revokes the credential server-side instead of leaving a live
     * session behind. Best-effort: an unreachable or refusing PDS must never
     * block the local unlink, and no token is ever logged or returned.
     */
    private function revokePdsSession(string $localUserId): void
    {
        if ($this->oauthRow($localUserId) !== null) {
            // An OAuth-linked account holds an authorization-server grant,
            // not a PDS session: com.atproto.server.deleteSession does not
            // apply, so the refresh token is revoked at the AS instead.
            $this->revokeOAuthGrant($localUserId);

            return;
        }

        $row = $this->row($localUserId);
        if ($row === null) {
            return;
        }

        try {
            $refreshToken = $this->box->open((string) $row['refresh_token']);
        } catch (SecretBoxException) {
            return;
        }
        if ($refreshToken === '') {
            return;
        }

        try {
            // The lexicon authenticates deleteSession with the refresh token,
            // not the access token; expired tokens simply fail and the local
            // disconnect proceeds regardless.
            $this->request(
                'POST',
                rtrim((string) $row['pds_url'], '/') . '/xrpc/com.atproto.server.deleteSession',
                ['Authorization' => 'Bearer ' . $refreshToken, 'Accept' => 'application/json'],
            );
        } catch (\Throwable) {
            // Revocation is best-effort; local state is authoritative here.
        }
    }

    /**
     * Revokes the OAuth refresh token at the authorization server so
     * disconnecting also kills the grant server-side. The AS metadata is
     * re-read at disconnect time because only issuer, token endpoint, client
     * id, scope and the DPoP key are stored. Best-effort like the PDS
     * session revocation: an unreachable AS must never block the unlink,
     * and no token is ever logged or returned.
     */
    private function revokeOAuthGrant(string $localUserId): void
    {
        $oauth = $this->oauthRow($localUserId);
        if ($oauth === null) {
            return;
        }

        try {
            $row = $this->db->fetchOne(
                'SELECT did, access_token, refresh_token FROM atproto_account WHERE account_id = :account_id',
                ['account_id' => $localUserId],
            );
            if ($row === null) {
                return;
            }

            $issuer = rtrim((string) $oauth['issuer'], '/');
            $refreshToken = $this->box->open((string) $row['refresh_token']);
            $accessToken = $this->box->open((string) $row['access_token']);
            $pem = $this->box->open((string) $oauth['dpop_private_key']);
            if ($issuer === '' || $refreshToken === '' || $accessToken === '' || $pem === '') {
                return;
            }

            $metadata = $this->request(
                'GET',
                $issuer . '/.well-known/oauth-authorization-server',
                ['Accept' => 'application/json'],
            );
            if (!$metadata->isSuccessful()) {
                return;
            }
            $document = $this->decode($metadata);

            $authorization = $document['authorization_endpoint'] ?? null;
            $tokenEndpoint = $document['token_endpoint'] ?? null;
            $parEndpoint = $document['pushed_authorization_request_endpoint'] ?? null;
            $revocation = $document['revocation_endpoint'] ?? null;
            if (!is_string($authorization) || $authorization === ''
                || !is_string($tokenEndpoint) || $tokenEndpoint === ''
                || !is_string($parEndpoint) || $parEndpoint === ''
                || !is_string($revocation) || $revocation === ''
            ) {
                return;
            }

            $server = new AtprotoOAuthServer($issuer, $authorization, $tokenEndpoint, $parEndpoint, $revocation);
            $session = new AtprotoOAuthSession(
                did: (string) $row['did'],
                tokenEndpoint: (string) $oauth['token_endpoint'],
                clientId: (string) $oauth['client_id'],
                accessToken: $accessToken,
                refreshToken: $refreshToken,
                scope: (string) $oauth['scope'],
                // Revocation never inspects expiry; any future instant works.
                expiresAt: new DateTimeImmutable('+1 hour'),
            );

            $clientId = (string) $oauth['client_id'];
            // revoke() never uses the redirect URI; derive the sibling
            // callback this host registered next to its client metadata.
            $redirectUri = str_ends_with($clientId, '/oauth/atproto/client-metadata.json')
                ? substr($clientId, 0, -strlen('client-metadata.json')) . 'callback'
                : $issuer;

            (new XrpcAtprotoOAuthClient(
                $this->http,
                new Es256DpopProofProvider($pem, $this->clock),
                $this->clock,
                $clientId,
                $redirectUri,
                'atproto',
                $this->guard,
            ))->revoke($server, $session);
        } catch (\Throwable) {
            // Revocation is best-effort; local state is authoritative here.
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $localUserId): ?array
    {
        return $this->db->fetchOne(
            'SELECT connected.* FROM atproto_account AS connected'
            . ' INNER JOIN account AS host_account ON host_account.id = connected.account_id'
            . ' WHERE connected.account_id = :account_id AND host_account.disabled_at IS NULL',
            ['account_id' => $localUserId],
        );
    }

    /** @return array<string, mixed>|null */
    private function oauthRow(string $localUserId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM atproto_oauth_account WHERE account_id = :account_id', ['account_id' => $localUserId]);
    }

    private function oauthDpop(string $localUserId): ?DpopResourceProofProvider
    {
        $row = $this->oauthRow($localUserId);
        if ($row === null) return null;
        try {
            return new Es256DpopProofProvider($this->box->open((string) $row['dpop_private_key']), $this->clock);
        } catch (SecretBoxException|\InvalidArgumentException) {
            return null;
        }
    }

    private function resolveHandle(string $handle): string
    {
        $response = $this->request(
            'GET',
            self::PUBLIC_API . '/xrpc/com.atproto.identity.resolveHandle?handle=' . rawurlencode($handle),
        );

        if ($response->status === 400 || $response->status === 404) {
            throw new BlueskyException(
                422,
                'bluesky_handle_unknown',
                'This Bluesky handle does not exist. Check the spelling.',
            );
        }
        if (!$response->isSuccessful()) {
            throw new BlueskyException(502, 'bluesky_unreachable', 'Bluesky could not resolve the handle.');
        }

        $data = $this->decode($response);
        $did = $data['did'] ?? null;
        if (!is_string($did) || preg_match('/^did:[a-z0-9]+:[A-Za-z0-9._:%-]+$/', $did) !== 1) {
            throw new BlueskyException(502, 'bluesky_identity_invalid', 'Bluesky did not return a valid DID.');
        }

        return $did;
    }

    private function resolvePds(string $did): string
    {
        if (str_starts_with($did, 'did:plc:')) {
            $url = 'https://plc.directory/' . rawurlencode($did);
        } elseif (str_starts_with($did, 'did:web:')) {
            $host = rawurldecode(substr($did, 8));
            if (preg_match('/^[a-z0-9.-]+(?::[0-9]+)?$/', $host) !== 1) {
                throw new BlueskyException(502, 'bluesky_identity_invalid', 'The DID does not contain a valid web host.');
            }
            $url = 'https://' . $host . '/.well-known/did.json';
        } else {
            throw new BlueskyException(422, 'bluesky_identity_unsupported', 'This DID type is not supported.');
        }

        $response = $this->request('GET', $url);
        if (!$response->isSuccessful()) {
            throw new BlueskyException(502, 'bluesky_identity_unavailable', 'The Bluesky identity document is unreachable.');
        }

        $document = $this->decode($response);
        $service = is_array($document['service'] ?? null) ? $document['service'] : [];
        foreach ($service as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
            $type = is_string($entry['type'] ?? null) ? $entry['type'] : '';
            $endpoint = is_string($entry['serviceEndpoint'] ?? null) ? $entry['serviceEndpoint'] : '';
            if (($id === '#atproto_pds' || $type === 'AtprotoPersonalDataServer') && $this->isPdsUrl($endpoint)) {
                return rtrim($endpoint, '/');
            }
        }

        throw new BlueskyException(502, 'bluesky_pds_missing', 'The Bluesky profile does not specify a PDS.');
    }

    /**
     * @return array<string, mixed>
     */
    private function createSession(string $pdsUrl, string $handle, string $appPassword): array
    {
        $response = $this->request(
            'POST',
            $pdsUrl . '/xrpc/com.atproto.server.createSession',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            json_encode(['identifier' => $handle, 'password' => $appPassword], JSON_THROW_ON_ERROR),
        );

        if ($response->status === 401) {
            throw new BlueskyException(
                422,
                'bluesky_credentials_invalid',
                'Handle or app password is incorrect. Use an app password, not your regular password.',
            );
        }
        if (!$response->isSuccessful()) {
            throw new BlueskyException(502, 'bluesky_session_failed', 'Bluesky rejected the sign-in.');
        }

        return $this->decode($response);
    }

    /**
     * Refreshes an expired access token and returns the new token.
     *
     * Refresh tokens are single-use. Lock the account row before sending one
     * so concurrent requests wait for the rotated token instead of consuming
     * the same credential twice. Retryable PDS failures leave the account
     * connected; terminal client errors require the user to reconnect.
     *
     * @param array<string, mixed> $row
     */
    private function refresh(string $localUserId, array $row): ?string
    {
        return $this->db->transaction(function () use ($localUserId, $row): ?string {
            if ($this->db->driver() === 'sqlite') {
                // SQLite has no SELECT FOR UPDATE; a no-op write obtains its
                // database write lock before the token is read again.
                $this->db->execute(
                    'UPDATE atproto_account SET updated_at = updated_at WHERE account_id = :account_id',
                    ['account_id' => $localUserId],
                );
            } else {
                $this->db->fetchOne(
                    'SELECT account_id FROM atproto_account WHERE account_id = :account_id FOR UPDATE',
                    ['account_id' => $localUserId],
                );
            }

            $current = $this->row($localUserId);
            if ($current === null || (int) ($current['active'] ?? 0) !== 1) {
                return null;
            }

            $expiresAt = (int) ($current['expires_at'] ?? 0);
            if ($expiresAt > $this->clock->now()->getTimestamp() + self::REFRESH_SKEW_SECONDS) {
                try {
                    return $this->box->open((string) $current['access_token']);
                } catch (SecretBoxException) {
                    return null;
                }
            }

            try {
                $refreshToken = $this->box->open((string) $current['refresh_token']);
            } catch (SecretBoxException) {
                return null;
            }

            $oauth = $this->oauthRow($localUserId);
            if ($oauth !== null) {
                try {
                    $dpop = new Es256DpopProofProvider($this->box->open((string) $oauth['dpop_private_key']), $this->clock);
                    $session = new AtprotoOAuthSession(
                        did: (string) $current['did'],
                        tokenEndpoint: (string) $oauth['token_endpoint'],
                        clientId: (string) $oauth['client_id'],
                        accessToken: $this->box->open((string) $current['access_token']),
                        refreshToken: $refreshToken,
                        scope: (string) $oauth['scope'],
                        expiresAt: new DateTimeImmutable('@' . $expiresAt),
                    );
                    $rotated = (new XrpcAtprotoSessionRefresher($this->http, $dpop, $this->clock, $this->guard))->refresh($session);
                } catch (SecretBoxException|\InvalidArgumentException $exception) {
                    $this->db->execute(
                        'UPDATE atproto_account SET active = 0, updated_at = :updated_at WHERE account_id = :account_id',
                        ['account_id' => $localUserId, 'updated_at' => Time::format($this->clock->now())],
                    );
                    return null;
                } catch (AtprotoSessionRefreshException $exception) {
                    if (!$exception->retryable) {
                        $this->db->execute(
                            'UPDATE atproto_account SET active = 0, updated_at = :updated_at WHERE account_id = :account_id',
                            ['account_id' => $localUserId, 'updated_at' => Time::format($this->clock->now())],
                        );
                    }
                    return null;
                }
                $this->db->execute(
                    'UPDATE atproto_account SET access_token = :access_token, refresh_token = :refresh_token, expires_at = :expires_at, updated_at = :updated_at WHERE account_id = :account_id',
                    [
                        'account_id' => $localUserId,
                        'access_token' => $this->box->seal($rotated->accessToken),
                        'refresh_token' => $this->box->seal($rotated->refreshToken),
                        'expires_at' => $rotated->expiresAt->getTimestamp(),
                        'updated_at' => Time::format($this->clock->now()),
                    ],
                );
                return $rotated->accessToken;
            }

            try {
                $response = $this->request(
                    'POST',
                    rtrim((string) $current['pds_url'], '/') . '/xrpc/com.atproto.server.refreshSession',
                    ['Authorization' => 'Bearer ' . $refreshToken, 'Accept' => 'application/json'],
                );
            } catch (BlueskyException) {
                return null;
            }

            if (!$response->isSuccessful()) {
                if ($response->status !== 429 && $response->status < 500) {
                    $this->db->execute(
                        'UPDATE atproto_account SET active = 0, updated_at = :updated_at'
                        . ' WHERE account_id = :account_id AND refresh_token = :refresh_token',
                        [
                            'account_id' => $localUserId,
                            'refresh_token' => (string) $current['refresh_token'],
                            'updated_at' => Time::format($this->clock->now()),
                        ],
                    );
                }

                return null;
            }

            try {
                $data = $this->decode($response);
            } catch (BlueskyException) {
                return null;
            }
            $accessToken = is_string($data['accessJwt'] ?? null) ? $data['accessJwt'] : '';
            $newRefresh = is_string($data['refreshJwt'] ?? null) ? $data['refreshJwt'] : '';
            if ($accessToken === '' || $newRefresh === '') {
                return null;
            }

            $this->store(
                $localUserId,
                (string) $current['did'],
                (string) $current['handle'],
                (string) $current['pds_url'],
                $accessToken,
                $newRefresh,
                $this->expiresAt($accessToken),
            );

            return $accessToken;
        });
    }

    private function store(
        string $localUserId,
        string $did,
        string $handle,
        string $pdsUrl,
        string $accessToken,
        string $refreshToken,
        int $expiresAt,
    ): void {
        $now = Time::format($this->clock->now());

        $this->db->transaction(function () use ($localUserId, $did, $handle, $pdsUrl, $accessToken, $refreshToken, $expiresAt, $now): void {
            $previous = $this->db->fetchOne(
                'SELECT did FROM atproto_account WHERE account_id = :account_id',
                ['account_id' => $localUserId],
            );
            $previousDid = is_string($previous['did'] ?? null) ? $previous['did'] : null;
            try {
                $this->db->execute(
                    'INSERT INTO atproto_account (account_id, did, handle, pds_url, access_token, refresh_token, expires_at, active, created_at, updated_at)'
                    . ' VALUES (:account_id, :did, :handle, :pds_url, :access_token, :refresh_token, :expires_at, 1, :created_at, :updated_at)'
                    . ' ON CONFLICT (account_id) DO UPDATE SET'
                    . ' did = excluded.did,'
                    . ' handle = excluded.handle,'
                    . ' pds_url = excluded.pds_url,'
                    . ' access_token = excluded.access_token,'
                    . ' refresh_token = excluded.refresh_token,'
                    . ' expires_at = excluded.expires_at,'
                    . ' active = 1,'
                    . ' updated_at = excluded.updated_at',
                    [
                        'account_id' => $localUserId,
                        'did' => $did,
                        'handle' => $handle,
                        'pds_url' => $pdsUrl,
                        'access_token' => $this->box->seal($accessToken),
                        'refresh_token' => $this->box->seal($refreshToken),
                        'expires_at' => $expiresAt,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );
            } catch (\PDOException) {
                throw new BlueskyException(
                    409,
                    'bluesky_already_connected',
                    'This Bluesky account is already connected to another Aloha account.',
                );
            }

            if ($previousDid !== null && $previousDid !== $did) {
                $parameters = ['account_id' => $localUserId, 'did' => $previousDid];
                $this->db->execute(
                    'DELETE FROM social_atproto_follow WHERE local_user_id = :account_id AND account_did = :did',
                    $parameters,
                );
                $this->db->execute(
                    'DELETE FROM social_atproto_interaction WHERE local_user_id = :account_id AND account_did = :did',
                    $parameters,
                );
            }
        });
    }

    private function expiresAt(string $jwt): int
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return 0;
        }

        $payload = $parts[1];
        $remainder = strlen($payload) % 4;
        if ($remainder !== 0) {
            $payload .= str_pad('', 4 - $remainder, '=', STR_PAD_RIGHT);
        }

        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        if ($decoded === false) {
            return 0;
        }

        $claims = json_decode($decoded, true);
        if (!is_array($claims) || !is_numeric($claims['exp'] ?? null)) {
            return 0;
        }

        return (int) $claims['exp'];
    }

    private function isPdsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        return strtolower((string) $parts['scheme']) === 'https'
            && (string) $parts['host'] !== ''
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment']);
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new BlueskyException(
                422,
                'bluesky_target_insecure',
                'AT Protocol endpoints must use HTTPS.',
            );
        }

        $addresses = [];
        try {
            $addresses = $this->guard?->addressesFor($url) ?? [];
        } catch (RemoteFetchException $exception) {
            throw new BlueskyException(422, 'bluesky_target_blocked', $exception->getMessage());
        }

        try {
            // Pinning the validated IPs prevents a second DNS answer from
            // redirecting an app password or bearer token to a private host.
            // The bounded path also stops an oversized response before it can
            // exhaust worker memory.
            if ($this->http instanceof BoundedHttpClient) {
                return $this->http->requestBounded(
                    $method,
                    $url,
                    $headers,
                    $body,
                    self::TIMEOUT_SECONDS,
                    self::MAX_RESPONSE_BYTES,
                    $addresses,
                );
            }

            return $this->http->request($method, $url, $headers, $body, self::TIMEOUT_SECONDS);
        } catch (HttpClientException $exception) {
            throw new BlueskyException(
                502,
                'bluesky_unreachable',
                'Bluesky is unreachable: ' . $exception->getMessage(),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(HttpResponse $response): array
    {
        try {
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BlueskyException(502, 'bluesky_response_invalid', 'Bluesky returned an invalid response.');
        }

        if (!is_array($data)) {
            throw new BlueskyException(502, 'bluesky_response_invalid', 'Bluesky returned an invalid response.');
        }

        return $data;
    }
}
