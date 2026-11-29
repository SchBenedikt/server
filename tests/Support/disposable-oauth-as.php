<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A disposable OAuth 2.0 authorization server for AT Protocol PAR/DPoP tests.
 *
 * It implements the slice of the AT Protocol authorization-server profile
 * that `AlohaSocial\Core\Protocol\Atproto\XrpcAtprotoOAuthClient` and
 * `AtprotoOAuthService` call over real HTTP:
 *
 *   GET  /.well-known/oauth-authorization-server  discovery metadata
 *   POST /par                                     pushed authorization request
 *   GET  /authorize                               simulated user consent; answers
 *                                                 the code/state/iss a real AS
 *                                                 would put on the redirect
 *   POST /token                                   authorization_code + refresh_token
 *   POST /revoke                                  RFC 7009 token revocation
 *
 * DPoP proofs are ES256 JWTs; the stub decodes the payload to honour the
 * `nonce` claim but does NOT verify the signature or `htu`/`htm` binding —
 * real IdP crypto is out of scope for a loopback test peer. Authorization
 * codes are single-use and refresh tokens rotate single-use, like a real AS.
 *
 * Run it as a router for the PHP built-in server:
 *
 *   DISPOSABLE_OAUTH_AS_STATE=/tmp/as-state.json \
 *       php -S 127.0.0.1:8318 tests/Support/disposable-oauth-as.php
 *
 * `/__as__/config`, `/__as__/state`, `/__as__/requests` and `/__as__/reset`
 * are control endpoints only the tests call.
 */

$stateFile = getenv('DISPOSABLE_OAUTH_AS_STATE');
if (!is_string($stateFile) || $stateFile === '') {
    http_response_code(500);
    echo '{"error":"stub_misconfigured"}';
    return true;
}

$seed = static function (): array {
    return [
        'issuer' => 'https://as.example.test',
        'did' => 'did:plc:alice123',
        // request_uri => stored PAR parameters.
        'parRequests' => [],
        // code => authorization binding (PAR params + did + used flag).
        'codes' => [],
        // refresh token => ['did' => ..., 'used' => bool, 'revoked' => bool]
        'refreshTokens' => [],
        // access token => ['used-for-revoke bookkeeping only']
        'accessTokens' => [],
        'dpopNonce' => 'as-dpop-nonce-1',
        // When true, PAR/token/revoke demand a DPoP proof carrying the
        // issued nonce and answer 401 use_dpop_nonce otherwise.
        'requireDpopNonce' => false,
        // When true, the refresh_token grant answers invalid_grant.
        'invalidGrant' => false,
        // XRPC path substring => HTTP status injected before routing.
        'failures' => [],
        'counter' => 0,
        'requests' => [],
    ];
};

$read = static function (string $file) use ($seed): array {
    if (!is_file($file)) {
        return $seed();
    }
    $raw = file_get_contents($file);
    $state = is_string($raw) ? json_decode($raw, true) : null;

    return is_array($state) ? $state + $seed() : $seed();
};

$save = static function (string $file, array $state): void {
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        return;
    }
    flock($handle, LOCK_EX);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
};

$state = $read($stateFile);

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$decodedPath = rawurldecode($requestPath);

$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
$dpopProof = $_SERVER['HTTP_DPOP'] ?? null;

$respond = static function (int $status, array|object $payload = [], array $headers = []): void {
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    echo json_encode($payload, JSON_THROW_ON_ERROR);
};

$b64urlDecode = static function (string $value): ?string {
    $value = strtr($value, '-_', '+/');
    $padding = strlen($value) % 4;
    if ($padding !== 0) {
        $value .= str_repeat('=', 4 - $padding);
    }
    $decoded = base64_decode($value, true);

    return is_string($decoded) ? $decoded : null;
};

// Decodes (does not verify) the DPoP JWT payload to read its `nonce` claim.
$dpopNonce = static function () use ($dpopProof, $b64urlDecode): ?string {
    if (!is_string($dpopProof)) {
        return null;
    }
    $parts = explode('.', $dpopProof);
    if (count($parts) !== 3) {
        return null;
    }
    $payload = $b64urlDecode($parts[1]);
    if ($payload === null) {
        return null;
    }
    $decoded = json_decode($payload, true);
    $nonce = is_array($decoded) ? ($decoded['nonce'] ?? null) : null;

    return is_string($nonce) && $nonce !== '' ? $nonce : null;
};

// Answers false after emitting the 401 challenge when the AS requires a
// nonce the proof does not carry.
$nonceAccepted = static function () use (&$state, $stateFile, $save, $respond, $dpopNonce): bool {
    if (($state['requireDpopNonce'] ?? false) !== true) {
        return true;
    }
    $issued = (string) ($state['dpopNonce'] ?? '');
    if ($issued !== '' && $dpopNonce() === $issued) {
        return true;
    }
    $save($stateFile, $state);
    $respond(401, ['error' => 'use_dpop_nonce'], ['DPoP-Nonce' => $issued !== '' ? $issued : 'as-dpop-nonce-1']);

    return false;
};

$dpopNonceHeader = static function () use (&$state): array {
    return ['DPoP-Nonce' => (string) ($state['dpopNonce'] ?? 'as-dpop-nonce-1')];
};

$body = file_get_contents('php://input');
$payload = is_string($body) && $body !== '' ? json_decode($body, true) : null;
if ($payload !== null && !is_array($payload)) {
    $payload = null;
}
$form = [];
if (is_string($body) && $body !== '') {
    parse_str($body, $form);
}

// Token-endpoint hits are enriched with the grant and the revocation hint
// so tests can tell the authorization_code exchange from the refresh
// rotation and assert which credential was revoked.
$requestEntry = [
    'method' => $requestMethod,
    'path' => $decodedPath,
    'dpop' => is_string($dpopProof) && $dpopProof !== '',
];
if ($decodedPath === '/token') {
    $requestEntry['grant_type'] = is_string($form['grant_type'] ?? null) ? $form['grant_type'] : null;
}
if ($decodedPath === '/revoke') {
    $requestEntry['token'] = is_string($form['token'] ?? null) ? $form['token'] : null;
    $requestEntry['token_type_hint'] = is_string($form['token_type_hint'] ?? null) ? $form['token_type_hint'] : null;
}
$state['requests'][] = $requestEntry;
if (count($state['requests']) > 500) {
    $state['requests'] = array_slice($state['requests'], -500);
}

// --- Control endpoints (tests only) -------------------------------------

if (str_starts_with($decodedPath, '/__as__/')) {
    if ($decodedPath === '/__as__/state' && $requestMethod === 'GET') {
        $public = $state;
        $public['requests'] = count($state['requests']);
        $respond(200, $public);
        $save($stateFile, $state);

        return true;
    }
    if ($decodedPath === '/__as__/requests' && $requestMethod === 'GET') {
        $respond(200, ['requests' => $state['requests']]);
        $save($stateFile, $state);

        return true;
    }
    if ($decodedPath === '/__as__/config' && $requestMethod === 'POST') {
        foreach (['issuer', 'did', 'dpopNonce'] as $key) {
            if (is_string($payload[$key] ?? null)) {
                $state[$key] = $payload[$key];
            }
        }
        foreach (['requireDpopNonce', 'invalidGrant'] as $key) {
            if (array_key_exists($key, (array) $payload)) {
                $state[$key] = $payload[$key];
            }
        }
        if (is_array($payload['failures'] ?? null)) {
            $state['failures'] = $payload['failures'];
        }
        $save($stateFile, $state);
        $respond(200, ['ok' => true]);

        return true;
    }
    if ($decodedPath === '/__as__/reset' && $requestMethod === 'POST') {
        $state = $seed();
        $save($stateFile, $state);
        $respond(200, ['ok' => true]);

        return true;
    }

    $respond(404, ['error' => 'UnknownControl']);

    return true;
}

// --- Injected failures ----------------------------------------------------

foreach ($state['failures'] as $needle => $status) {
    if (is_string($needle) && str_contains($decodedPath, $needle)) {
        $save($stateFile, $state);
        $respond((int) $status, ['error' => 'StubFailure', 'message' => 'Injected failure for ' . $needle]);

        return true;
    }
}

// --- Discovery ------------------------------------------------------------

if ($decodedPath === '/.well-known/oauth-authorization-server' && $requestMethod === 'GET') {
    $issuer = (string) $state['issuer'];
    $save($stateFile, $state);
    $respond(200, [
        'issuer' => $issuer,
        'authorization_endpoint' => $issuer . '/authorize',
        'token_endpoint' => $issuer . '/token',
        'pushed_authorization_request_endpoint' => $issuer . '/par',
        'revocation_endpoint' => $issuer . '/revoke',
        'require_pushed_authorization_requests' => true,
        'authorization_response_iss_parameter_supported' => true,
        'client_id_metadata_document_supported' => true,
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'dpop_signing_alg_values_supported' => ['ES256'],
        'scopes_supported' => ['atproto'],
    ]);

    return true;
}

// --- Token minting ---------------------------------------------------------

$mintPair = static function (string $did) use (&$state): array {
    $state['counter']++;
    $access = 'as-access-' . $state['counter'];
    $refresh = 'as-refresh-' . $state['counter'];
    $state['accessTokens'][$access] = ['did' => $did];
    $state['refreshTokens'][$refresh] = ['did' => $did, 'used' => false, 'revoked' => false];

    return [
        'access_token' => $access,
        'refresh_token' => $refresh,
        'token_type' => 'DPoP',
        'scope' => 'atproto',
        'sub' => $did,
        'expires_in' => 3600,
    ];
};

// --- PAR -------------------------------------------------------------------

if ($decodedPath === '/par' && $requestMethod === 'POST') {
    if (!$nonceAccepted()) {
        return true;
    }

    $required = ['client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'response_type', 'dpop_jkt'];
    foreach ($required as $field) {
        if (!is_string($form[$field] ?? null) || $form[$field] === '') {
            $save($stateFile, $state);
            $respond(400, ['error' => 'invalid_request', 'error_description' => 'Missing ' . $field]);

            return true;
        }
    }
    if ($form['response_type'] !== 'code'
        || $form['code_challenge_method'] !== 'S256'
        || strpos((string) $form['scope'], 'atproto') === false
    ) {
        $save($stateFile, $state);
        $respond(400, ['error' => 'invalid_request', 'error_description' => 'Unsupported PAR parameters']);

        return true;
    }

    $state['counter']++;
    $requestUri = 'urn:ietf:params:oauth:request_uri:par-' . $state['counter'];
    $state['parRequests'][$requestUri] = [
        'client_id' => $form['client_id'],
        'redirect_uri' => $form['redirect_uri'],
        'scope' => $form['scope'],
        'state' => $form['state'],
        'code_challenge' => $form['code_challenge'],
        'login_hint' => is_string($form['login_hint'] ?? null) ? $form['login_hint'] : null,
    ];
    $save($stateFile, $state);
    $respond(201, ['request_uri' => $requestUri], $dpopNonceHeader());

    return true;
}

// --- Authorization (simulated user consent) ---------------------------------

if ($decodedPath === '/authorize' && $requestMethod === 'GET') {
    $requestUri = (string) ($_GET['request_uri'] ?? '');
    $clientId = (string) ($_GET['client_id'] ?? '');
    $par = $state['parRequests'][$requestUri] ?? null;

    $save($stateFile, $state);
    if (!is_array($par) || $par['client_id'] !== $clientId) {
        $respond(400, ['error' => 'invalid_request', 'error_description' => 'Unknown pushed authorization request']);

        return true;
    }

    $state['counter']++;
    $code = 'as-code-' . $state['counter'];
    $did = is_string($_GET['did'] ?? null) && $_GET['did'] !== ''
        ? (string) $_GET['did']
        : (string) $state['did'];
    $state['codes'][$code] = $par + ['did' => $did, 'used' => false];
    $save($stateFile, $state);

    // A real AS answers 302 to redirect_uri?code&state&iss; the test needs
    // the same three values, so they are returned as JSON instead.
    $respond(200, [
        'code' => $code,
        'state' => $par['state'],
        'iss' => $state['issuer'],
        'redirect_uri' => $par['redirect_uri'],
    ]);

    return true;
}

// --- Token endpoint -----------------------------------------------------------

if ($decodedPath === '/token' && $requestMethod === 'POST') {
    if (!$nonceAccepted()) {
        return true;
    }

    $grantType = is_string($form['grant_type'] ?? null) ? $form['grant_type'] : '';

    if ($grantType === 'authorization_code') {
        $code = is_string($form['code'] ?? null) ? $form['code'] : '';
        $binding = $code !== '' ? ($state['codes'][$code] ?? null) : null;
        $challenge = is_string($form['code_verifier'] ?? null) ? $form['code_verifier'] : '';
        $computed = $challenge !== ''
            ? rtrim(strtr(base64_encode(hash('sha256', $challenge, true)), '+/', '-_'), '=')
            : '';

        $save($stateFile, $state);
        if (!is_array($binding)
            || ($binding['used'] ?? false) === true
            || ($form['client_id'] ?? null) !== $binding['client_id']
            || ($form['redirect_uri'] ?? null) !== $binding['redirect_uri']
            || $computed === ''
            || !hash_equals((string) $binding['code_challenge'], $computed)
        ) {
            $respond(400, ['error' => 'invalid_grant', 'error_description' => 'The authorization code is invalid or expired']);

            return true;
        }

        $state['codes'][$code]['used'] = true;
        $tokens = $mintPair((string) $binding['did']);
        $save($stateFile, $state);
        $respond(200, $tokens, $dpopNonceHeader());

        return true;
    }

    if ($grantType === 'refresh_token') {
        $refresh = is_string($form['refresh_token'] ?? null) ? $form['refresh_token'] : '';
        $entry = $refresh !== '' ? ($state['refreshTokens'][$refresh] ?? null) : null;

        $save($stateFile, $state);
        if (($state['invalidGrant'] ?? false) === true
            || !is_array($entry)
            || ($entry['used'] ?? false) === true
            || ($entry['revoked'] ?? false) === true
        ) {
            $respond(400, ['error' => 'invalid_grant', 'error_description' => 'The refresh token is invalid or expired']);

            return true;
        }

        // Refresh tokens are single-use: rotate both credentials.
        $state['refreshTokens'][$refresh]['used'] = true;
        $tokens = $mintPair((string) $entry['did']);
        $save($stateFile, $state);
        $respond(200, $tokens, $dpopNonceHeader());

        return true;
    }

    $save($stateFile, $state);
    $respond(400, ['error' => 'unsupported_grant_type']);

    return true;
}

// --- Revocation (RFC 7009) -----------------------------------------------------

if ($decodedPath === '/revoke' && $requestMethod === 'POST') {
    if (!$nonceAccepted()) {
        return true;
    }

    $token = is_string($form['token'] ?? null) ? $form['token'] : '';
    if ($token !== '') {
        if (isset($state['refreshTokens'][$token])) {
            $state['refreshTokens'][$token]['revoked'] = true;
        }
        if (isset($state['accessTokens'][$token])) {
            unset($state['accessTokens'][$token]);
        }
    }
    $save($stateFile, $state);
    // RFC 7009: revoking an unknown or already-dead token is still a 200.
    $respond(200, new stdClass());

    return true;
}

// Anything else is a faithful "not implemented" answer.
$save($stateFile, $state);
$respond(501, ['error' => 'NotImplemented', 'message' => 'The disposable AS does not implement ' . $decodedPath]);

return true;
