<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * A disposable ATProto PDS + public AppView stub for PHPUnit feature tests.
 *
 * It implements just enough of the XRPC surface that
 * `AlohaSocial\Server\Federation\BlueskyAccounts` calls — handle resolution,
 * DID-document discovery, session create/refresh/delete/list and app
 * passwords — with the same JSON shapes a real PDS returns, including
 * single-use refresh tokens. Tests drive it over real HTTP through
 * `LoopbackPdsHttpClient`, which maps the mandatory-HTTPS AT Protocol URLs
 * onto this plain-HTTP loopback server (production TLS verification stays
 * on; a loopback stub cannot present a publicly trusted certificate).
 *
 * Run it as a router for the PHP built-in server:
 *
 *   DISPOSABLE_PDS_STATE=/tmp/pds-state.json \
 *       php -S 127.0.0.1:8317 tests/Support/disposable-pds.php
 *
 * State lives in the JSON file named by DISPOSABLE_PDS_STATE so it survives
 * across requests. `/__pds__/config`, `/__pds__/state` and
 * `/__pds__/requests` are control endpoints only the tests call.
 */

$stateFile = getenv('DISPOSABLE_PDS_STATE');
if (!is_string($stateFile) || $stateFile === '') {
    http_response_code(500);
    echo '{"error":"stub_misconfigured"}';
    return true;
}

$seed = static function (): array {
    return [
        'users' => [
            'alice.bsky.social' => [
                'password' => 'abcd-efgh-ijkl-mnop',
                'did' => 'did:plc:alice123',
                'handle' => 'alice.bsky.social',
            ],
        ],
        'handles' => ['alice.bsky.social' => 'did:plc:alice123'],
        'didPds' => ['did:plc:alice123' => 'https://pds.example.test'],
        'defaultPds' => 'https://pds.example.test',
        'didWebDoc' => null,
        // When set, the protected-resource document names this authorization
        // server so OAuth discovery (AtprotoOAuthMetadataResolver) can run.
        'oauthAs' => null,
        'sessions' => [],
        'appPasswords' => [],
        // XRPC path substring => HTTP status injected before routing.
        'failures' => [],
        'rejectAuth' => false,
        // Seconds added to now for minted JWT exp claims; negative mints an
        // already-expired access token, like a nearly-dead session.
        'sessionTtl' => 3600,
        // When set, createSession reports this DID instead of the user's.
        'sessionDidOverride' => null,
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
if (!is_string($authorization) && function_exists('getallheaders')) {
    $allHeaders = getallheaders();
    if (is_array($allHeaders)) {
        foreach ($allHeaders as $name => $value) {
            if (strtolower((string) $name) === 'authorization' && is_string($value)) {
                $authorization = $value;
                break;
            }
        }
    }
}

// Every hit is logged so tests can assert which credential the host sent.
$state['requests'][] = [
    'method' => $requestMethod,
    'path' => $decodedPath,
    'authorization' => is_string($authorization) ? $authorization : null,
];
if (count($state['requests']) > 500) {
    $state['requests'] = array_slice($state['requests'], -500);
}

$respond = static function (int $status, array|object $payload = [], array $headers = []): void {
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    echo json_encode($payload, JSON_THROW_ON_ERROR);
};

$b64 = static function (array $value): string {
    return rtrim(strtr(base64_encode(json_encode($value, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
};

$jwt = static function (string $label, int $ttl) use ($b64): string {
    $now = time();

    return $b64(['alg' => 'none', 'typ' => 'JWT']) . '.'
        . $b64(['sub' => $label, 'iat' => $now, 'exp' => $now + $ttl]) . '.signature';
};

$body = file_get_contents('php://input');
$payload = is_string($body) && $body !== '' ? json_decode($body, true) : null;
if ($payload !== null && !is_array($payload)) {
    $payload = null;
}

// --- Control endpoints (tests only) -------------------------------------

if (str_starts_with($decodedPath, '/__pds__/')) {
    if ($decodedPath === '/__pds__/state' && $requestMethod === 'GET') {
        $public = $state;
        $public['requests'] = count($state['requests']);
        $respond(200, $public);
        $save($stateFile, $state);

        return true;
    }
    if ($decodedPath === '/__pds__/requests' && $requestMethod === 'GET') {
        $respond(200, ['requests' => $state['requests']]);
        $save($stateFile, $state);

        return true;
    }
    if ($decodedPath === '/__pds__/config' && $requestMethod === 'POST') {
        foreach (['handles', 'didPds', 'users'] as $key) {
            if (is_array($payload[$key] ?? null)) {
                $state[$key] = array_merge($state[$key], $payload[$key]);
            }
        }
        // Failures replace wholesale so a test can clear an injected status.
        if (is_array($payload['failures'] ?? null)) {
            $state['failures'] = $payload['failures'];
        }
        foreach (['defaultPds', 'didWebDoc', 'sessionDidOverride', 'oauthAs'] as $key) {
            if (array_key_exists($key, (array) $payload)) {
                $state[$key] = $payload[$key];
            }
        }
        foreach (['rejectAuth', 'sessionTtl'] as $key) {
            if (array_key_exists($key, (array) $payload)) {
                $state[$key] = $payload[$key];
            }
        }
        $save($stateFile, $state);
        $respond(200, ['ok' => true]);

        return true;
    }
    if ($decodedPath === '/__pds__/reset' && $requestMethod === 'POST') {
        $fresh = $seed();
        // Keep the file path itself; everything else returns to seed values.
        $state = $fresh;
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

// --- Public AppView: handle resolution ------------------------------------

if ($decodedPath === '/xrpc/com.atproto.identity.resolveHandle') {
    $handle = strtolower((string) ($_GET['handle'] ?? ''));
    $handle = ltrim($handle, '@');
    $did = $state['handles'][$handle] ?? null;
    $save($stateFile, $state);
    if (!is_string($did) || $did === '') {
        $respond(400, ['error' => 'InvalidRequest', 'message' => 'Unable to resolve handle']);

        return true;
    }
    $respond(200, ['did' => $did]);

    return true;
}

// --- Server description (diagnostics) ------------------------------------

if ($decodedPath === '/xrpc/com.atproto.server.describeServer') {
    $save($stateFile, $state);
    $respond(200, [
        'did' => 'did:web:pds.example.test',
        'availableUserDomains' => ['bsky.social'],
        'inviteCodeRequired' => false,
    ]);

    return true;
}

// --- DID documents (plc.directory shape and did:web) ----------------------

if (str_starts_with($decodedPath, '/did:')) {
    $did = substr($decodedPath, 1);
    $pds = $state['didPds'][$did] ?? $state['defaultPds'];
    $save($stateFile, $state);
    $respond(200, [
        '@context' => ['https://www.w3.org/ns/did/v1'],
        'id' => $did,
        'service' => [[
            'id' => '#atproto_pds',
            'type' => 'AtprotoPersonalDataServer',
            'serviceEndpoint' => $pds,
        ]],
    ]);

    return true;
}

if ($decodedPath === '/.well-known/did.json') {
    $save($stateFile, $state);
    if (is_array($state['didWebDoc'])) {
        $respond(200, $state['didWebDoc']);

        return true;
    }
    $respond(404, ['error' => 'did_not_found']);

    return true;
}

// --- OAuth protected-resource metadata --------------------------------------

if ($decodedPath === '/.well-known/oauth-protected-resource') {
    $save($stateFile, $state);
    $as = $state['oauthAs'] ?? null;
    if (is_string($as) && $as !== '') {
        $respond(200, [
            'resource' => 'https://pds.example.test',
            'authorization_servers' => [$as],
        ]);

        return true;
    }
    $respond(404, ['error' => 'not_found']);

    return true;
}

// --- PDS session endpoints -------------------------------------------------

$bearerToken = static function () use ($authorization): ?string {
    if (!is_string($authorization) || !str_starts_with($authorization, 'Bearer ')) {
        return null;
    }

    return substr($authorization, 7);
};

$findSessionByToken = static function (string $token, string $field) use (&$state): ?int {
    foreach ($state['sessions'] as $index => $session) {
        if (($session[$field] ?? null) === $token && ($session['active'] ?? true)) {
            return $index;
        }
    }

    return null;
};

// Tokens are minted lazily so refresh rotation produces fresh JWT strings:
// sessions store stable ids and the token strings are derived per request.
$tokenFor = static function (array $session, string $kind, int $ttl) use ($jwt): string {
    return $jwt($kind . '-' . $session['id'] . '-' . (int) ($session['rotations'] ?? 0), $ttl);
};

$sessionView = static function (array $session) use (&$state, $tokenFor): array {
    return [
        'did' => $session['did'],
        'handle' => $session['handle'],
        'email' => $session['email'] ?? null,
        'emailConfirmed' => true,
        'active' => true,
        'createdAt' => $session['createdAt'],
        'expiresAt' => $session['expiresAt'],
        'lastSeenAt' => $session['createdAt'],
        'accessJwt' => $tokenFor($session, 'access', (int) $state['sessionTtl']),
        'refreshJwt' => $tokenFor($session, 'refresh', 86400),
    ];
};

$authenticatedSessionIndex = static function () use ($bearerToken, $findSessionByToken): ?int {
    $token = $bearerToken();
    if ($token === null) {
        return null;
    }

    return $findSessionByToken($token, 'accessToken');
};

if ($decodedPath === '/xrpc/com.atproto.server.createSession' && $requestMethod === 'POST') {
    $identifier = strtolower(trim((string) ($payload['identifier'] ?? '')));
    $identifier = ltrim($identifier, '@');
    $password = (string) ($payload['password'] ?? '');
    $user = $state['users'][$identifier] ?? null;

    $save($stateFile, $state);
    if (!is_array($user) || !hash_equals((string) $user['password'], $password)) {
        $respond(401, ['error' => 'AuthenticationRequired', 'message' => 'Invalid identifier or password']);

        return true;
    }

    $state['counter']++;
    $did = is_string($state['sessionDidOverride'] ?? null) && $state['sessionDidOverride'] !== ''
        ? $state['sessionDidOverride']
        : (string) $user['did'];
    $state['sessions'][] = [
        'id' => $state['counter'],
        'did' => $did,
        'handle' => (string) $user['handle'],
        'email' => null,
        'rotations' => 0,
        'active' => true,
        'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
        'expiresAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() + 3600),
    ];
    $index = count($state['sessions']) - 1;
    // Materialize tokens once so refresh rotation can compare against them.
    $state['sessions'][$index]['accessToken'] = $tokenFor($state['sessions'][$index], 'access', (int) $state['sessionTtl']);
    $state['sessions'][$index]['refreshToken'] = $tokenFor($state['sessions'][$index], 'refresh', 86400);

    $session = $sessionView($state['sessions'][$index]);
    $save($stateFile, $state);
    $respond(200, $session);

    return true;
}

if ($decodedPath === '/xrpc/com.atproto.server.refreshSession' && $requestMethod === 'POST') {
    $token = $bearerToken();
    $index = $token === null ? null : $findSessionByToken($token, 'refreshToken');

    $save($stateFile, $state);
    if ($index === null) {
        $respond(401, ['error' => 'ExpiredToken', 'message' => 'Refresh token is expired or unknown']);

        return true;
    }

    // Refresh tokens are single-use: rotate both credentials.
    $state['sessions'][$index]['rotations']++;
    $state['sessions'][$index]['accessToken'] = $tokenFor($state['sessions'][$index], 'access', (int) $state['sessionTtl']);
    $state['sessions'][$index]['refreshToken'] = $tokenFor($state['sessions'][$index], 'refresh', 86400);

    $session = $sessionView($state['sessions'][$index]);
    $save($stateFile, $state);
    $respond(200, $session);

    return true;
}

if ($decodedPath === '/xrpc/com.atproto.server.deleteSession' && $requestMethod === 'POST') {
    $token = $bearerToken();
    $index = $token === null ? null : $findSessionByToken($token, 'refreshToken');

    if ($index !== null) {
        $state['sessions'][$index]['active'] = false;
    }
    $save($stateFile, $state);
    $respond(200, new stdClass());

    return true;
}

if ($decodedPath === '/xrpc/com.atproto.server.listSessions' && $requestMethod === 'GET') {
    if (($state['rejectAuth'] ?? false) === true) {
        $save($stateFile, $state);
        $respond(401, ['error' => 'ExpiredToken', 'message' => 'Authentication required']);

        return true;
    }
    $index = $authenticatedSessionIndex();
    if ($index === null) {
        $save($stateFile, $state);
        $respond(401, ['error' => 'ExpiredToken', 'message' => 'Authentication required']);

        return true;
    }

    $sessions = [];
    foreach ($state['sessions'] as $session) {
        if (($session['active'] ?? true) !== true) {
            continue;
        }
        $sessions[] = $sessionView($session);
    }
    $save($stateFile, $state);
    $respond(200, ['sessions' => $sessions]);

    return true;
}

// --- App passwords -----------------------------------------------------------

$requireAuth = static function () use ($authenticatedSessionIndex, $state, $save, $stateFile, $respond): ?array {
    if (($state['rejectAuth'] ?? false) === true || $authenticatedSessionIndex() === null) {
        $save($stateFile, $state);
        $respond(401, ['error' => 'ExpiredToken', 'message' => 'Authentication required']);

        return null;
    }

    return $state;
};

if ($decodedPath === '/xrpc/com.atproto.server.createAppPassword' && $requestMethod === 'POST') {
    if ($requireAuth() === null) {
        return true;
    }
    $name = trim((string) ($payload['name'] ?? ''));
    $state['counter']++;
    $entry = [
        'name' => $name,
        'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
        'privileged' => ($payload['privileged'] ?? null) === true,
        'password' => 'app-password-' . $state['counter'] . '-abcd-efgh',
    ];
    $state['appPasswords'][] = $entry;
    $save($stateFile, $state);
    $respond(200, $entry);

    return true;
}

if ($decodedPath === '/xrpc/com.atproto.server.listAppPasswords' && $requestMethod === 'GET') {
    if ($requireAuth() === null) {
        return true;
    }
    $passwords = array_map(
        static fn (array $entry): array => [
            'name' => $entry['name'],
            'createdAt' => $entry['createdAt'],
            'privileged' => $entry['privileged'],
        ],
        $state['appPasswords'],
    );
    $save($stateFile, $state);
    $respond(200, ['passwords' => $passwords]);

    return true;
}

if ($decodedPath === '/xrpc/com.atproto.server.revokeAppPassword' && $requestMethod === 'POST') {
    if ($requireAuth() === null) {
        return true;
    }
    $name = trim((string) ($payload['name'] ?? ''));
    $state['appPasswords'] = array_values(array_filter(
        $state['appPasswords'],
        static fn (array $entry): bool => $entry['name'] !== $name,
    ));
    $save($stateFile, $state);
    $respond(200, new stdClass());

    return true;
}

// Anything else is a faithful "not implemented" answer.
$save($stateFile, $state);
$respond(501, ['error' => 'NotImplemented', 'message' => 'The disposable PDS does not implement ' . $decodedPath]);

return true;
