<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Real-peer interoperability: this server against a running Mastodon.
 *
 * The script signs in as a local account, resolves it on Mastodon, follows in
 * both directions, and then exercises the reference implementation's own API:
 * Create delivery, reply, Like/Undo Like, Announce/Undo Announce, inbound
 * Mastodon Create, reply, favourite and boost notifications, and the revocation
 * of outbound likes/boosts. Every assertion is read back from the other side's
 * API or this server's API; nothing is mocked.
 *
 * Usage: php bin/mastodon-interop.php
 *
 * Env:
 *   ALOHA_BASE_URL        (default https://aloha.test)
 *   ALOHA_USER            (default alice)
 *   ALOHA_PASSWORD        (default interop-password)
 *   MASTODON_BASE_URL     (default https://mastodon.test)
 *   MASTODON_USER         (default interop)
 *   MASTODON_TOKEN        token for MASTODON_USER (required)
 *   INTEROP_CA_CERT       optional CA bundle for the self-signed interop cert
 *   ALOHA_WORKER          "1" to run bin/worker.php --once after outbound
 *                         actions (default "1"); "0" uses a running worker
 */

$root = dirname(__DIR__);
$argv ??= [];

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the command line.\n");
    exit(2);
}

$alohaBase = rtrim((string) (getenv('ALOHA_BASE_URL') ?: 'https://aloha.test'), '/');
$mastodonBase = rtrim((string) (getenv('MASTODON_BASE_URL') ?: 'https://mastodon.test'), '/');
$alohaUser = (string) (getenv('ALOHA_USER') ?: 'alice');
$alohaPassword = (string) (getenv('ALOHA_PASSWORD') ?: 'interop-password');
$mastodonUser = (string) (getenv('MASTODON_USER') ?: 'interop');
$mastodonToken = (string) (getenv('MASTODON_TOKEN') ?: '');
$workerEnv = getenv('ALOHA_WORKER');
$workerEnabled = $workerEnv === false || $workerEnv !== '0';
$caCert = getenv('INTEROP_CA_CERT');
$caCert = is_string($caCert) && $caCert !== '' ? $caCert : null;

$alohaHost = (string) parse_url($alohaBase, PHP_URL_HOST);
$mastodonHost = (string) parse_url($mastodonBase, PHP_URL_HOST);

if ($alohaHost === '' || $mastodonHost === '') {
    fwrite(STDERR, "ALOHA_BASE_URL and MASTODON_BASE_URL must be absolute URLs.\n");
    exit(2);
}
if ($mastodonToken === '') {
    fwrite(STDERR, "MASTODON_TOKEN is required.\n");
    exit(2);
}

final class InteropState
{
    public static int $failures = 0;
}

function check(string $label, bool $ok, string $detail = ''): bool
{
    if (!$ok) {
        InteropState::$failures++;
    }

    fwrite(STDOUT, ($ok ? 'PASS' : 'FAIL') . ' ' . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n");

    return $ok;
}

/**
 * @param array<string, mixed> $options headers, body, jar
 *
 * @return array{0: int, 1: string, 2: string} status, body, error
 */
function httpRequest(string $method, string $url, array $options = []): array
{
    global $caCert;

    $handle = curl_init($url);
    if ($handle === false) {
        return [0, '', 'curl_init failed'];
    }

    $timeout = (int) ($options['timeout'] ?? 30);
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $options['headers'] ?? [],
    ]);

    if ($caCert !== null) {
        curl_setopt($handle, CURLOPT_CAINFO, $caCert);
    }

    if (isset($options['jar'])) {
        curl_setopt($handle, CURLOPT_COOKIEJAR, $options['jar']);
        curl_setopt($handle, CURLOPT_COOKIEFILE, $options['jar']);
    }

    if (array_key_exists('body', $options)) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $options['body']);
    }

    $body = curl_exec($handle);
    if ($body === false) {
        $error = curl_error($handle);
        curl_close($handle);

        return [0, '', $error];
    }

    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    return [$status, (string) $body, ''];
}

/**
 * @param array<string, mixed> $options
 *
 * @return array{status: int, data: mixed, raw: string, error: string}
 */
function httpJson(string $method, string $url, array $options = []): array
{
    [$status, $body, $error] = httpRequest($method, $url, $options);
    $data = null;
    if ($body !== '') {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
    }

    return ['status' => $status, 'data' => $data, 'raw' => $body, 'error' => $error];
}

function poll(string $label, callable $check, float $seconds = 35.0): bool
{
    $deadline = microtime(true) + $seconds;
    do {
        try {
            if ($check()) {
                return true;
            }
        } catch (Throwable) {
            // retry until the deadline
        }
        usleep(300_000);
    } while (microtime(true) < $deadline);

    return false;
}

/**
 * @param array<string, mixed>|null $payload
 *
 * @return array{status: int, data: mixed, raw: string, error: string}
 */
function mastodonApi(string $method, string $path, ?array $payload = null, int $timeout = 30): array
{
    global $mastodonBase, $mastodonToken;

    $headers = [
        'Authorization: Bearer ' . $mastodonToken,
        'Accept: application/json',
    ];
    $options = ['headers' => $headers, 'timeout' => $timeout];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $options['headers'] = $headers;
        $options['body'] = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    return httpJson($method, $mastodonBase . $path, $options);
}

/**
 * @param array<string, mixed>|null $payload
 *
 * @return array{status: int, data: mixed, raw: string, error: string}
 */
function alohaApi(string $method, string $path, ?array $payload = null): array
{
    global $alohaBase, $alohaJar, $alohaCsrf;

    $headers = ['Accept: application/json'];
    $options = ['headers' => $headers, 'jar' => $alohaJar];
    if ($method !== 'GET') {
        $headers[] = 'X-CSRF-Token: ' . $alohaCsrf;
    }
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $options['body'] = json_encode($payload, JSON_THROW_ON_ERROR);
    }
    $options['headers'] = $headers;

    return httpJson($method, $alohaBase . $path, $options);
}

/**
 * @return array{0: string, 1: string} csrf, home page
 */
function signInAloha(string $jar, string $handle, string $password): array
{
    global $alohaBase;

    [$status, $html, $error] = httpRequest('GET', $alohaBase . '/login', ['jar' => $jar]);
    if ($status !== 200 || preg_match('/name="_csrf" value="([^"]+)"/', $html, $match) !== 1) {
        throw new RuntimeException('Login form missing (status ' . $status . ' ' . $error . ').');
    }

    $loginCsrf = html_entity_decode($match[1], ENT_QUOTES);
    [$loginStatus, $loginBody, $loginError] = httpRequest('POST', $alohaBase . '/login', [
        'jar' => $jar,
        'headers' => ['Content-Type: application/x-www-form-urlencoded'],
        'body' => http_build_query([
            '_csrf' => $loginCsrf,
            'handle' => $handle,
            'password' => $password,
        ]),
    ]);

    if ($loginStatus !== 303) {
        throw new RuntimeException('Login failed with ' . $loginStatus . ' ' . $loginError . ': ' . $loginBody);
    }

    [$homeStatus, $home, $homeError] = httpRequest('GET', $alohaBase . '/', ['jar' => $jar]);
    if ($homeStatus !== 200 || preg_match('/name="_csrf" value="([^"]+)"/', $home, $match) !== 1) {
        throw new RuntimeException('Signed-in home missing (status ' . $homeStatus . ' ' . $homeError . ').');
    }

    return [html_entity_decode($match[1], ENT_QUOTES), $home];
}

function runWorkerTick(): bool
{
    global $root, $workerEnabled;

    if (!$workerEnabled) {
        return true;
    }

    $process = proc_open(
        [PHP_BINARY, $root . '/bin/worker.php', '--once'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        getenv(),
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "Cannot start the worker.\n");

        return false;
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        fwrite(STDERR, "Worker tick failed (exit $code): " . trim((string) $stdout . "\n" . (string) $stderr) . "\n");

        return false;
    }

    return true;
}

/** @return list<array<string, mixed>> */
function alohaNotifications(): array
{
    $response = alohaApi('GET', '/api/v1/notifications?limit=40');
    if ($response['status'] !== 200 || !is_array($response['data'])) {
        return [];
    }

    $notifications = $response['data']['notifications'] ?? [];

    return is_array($notifications) ? array_values(array_filter($notifications, 'is_array')) : [];
}

/**
 * @param list<array<string, mixed>> $baseline
 */
function hasNewNotification(string $type, array $baseline, ?callable $extra = null): bool
{
    $known = [];
    foreach ($baseline as $entry) {
        if (isset($entry['id']) && is_string($entry['id'])) {
            $known[$entry['id']] = true;
        }
    }

    foreach (alohaNotifications() as $entry) {
        $id = $entry['id'] ?? null;
        if (!is_string($id) || isset($known[$id])) {
            continue;
        }
        if (($entry['type'] ?? null) !== $type) {
            continue;
        }
        if ($extra !== null && !$extra($entry)) {
            continue;
        }

        return true;
    }

    return false;
}

/**
 * @return list<array<string, mixed>>
 */
function mastodonStatuses(string $aliceId): array
{
    $response = mastodonApi('GET', '/api/v1/accounts/' . rawurlencode($aliceId) . '/statuses?limit=40');
    if ($response['status'] !== 200 || !is_array($response['data'])) {
        return [];
    }

    return array_values(array_filter($response['data'], 'is_array'));
}

/**
 * @param list<array<string, mixed>> $statuses
 * @return array<string, mixed>|null
 */
function findStatusByText(array $statuses, string $needle): ?array
{
    foreach ($statuses as $status) {
        $content = strip_tags((string) ($status['content'] ?? ''));
        $text = (string) ($status['text'] ?? '');
        if (str_contains($content, $needle) || str_contains($text, $needle)) {
            return $status;
        }
    }

    return null;
}

/** @return array<string, mixed>|null */
function mastodonStatus(string $id): ?array
{
    $response = mastodonApi('GET', '/api/v1/statuses/' . rawurlencode($id));
    if ($response['status'] !== 200 || !is_array($response['data'])) {
        return null;
    }

    return $response['data'];
}

/** @return list<array<string, mixed>> */
function mastodonFollowers(string $accountId): array
{
    $response = mastodonApi('GET', '/api/v1/accounts/' . rawurlencode($accountId) . '/followers?limit=80');
    if ($response['status'] !== 200 || !is_array($response['data'])) {
        return [];
    }

    return array_values(array_filter($response['data'], 'is_array'));
}

fwrite(STDOUT, "Mastodon interop — Aloha Social against the reference implementation\n");
fwrite(STDOUT, 'Aloha: ' . $alohaBase . "\n");
fwrite(STDOUT, 'Mastodon: ' . $mastodonBase . "\n");

$health = httpRequest('GET', $alohaBase . '/healthz');
$instance = mastodonApi('GET', '/api/v1/instance');
check('Aloha health endpoint answers', $health[0] === 200, 'status ' . $health[0] . ' ' . $health[2]);
check(
    'Mastodon instance endpoint answers',
    $instance['status'] === 200 && is_array($instance['data']),
    'status ' . $instance['status'] . ' ' . $instance['error'],
);
$mastodonVersion = is_array($instance['data']) ? (string) ($instance['data']['version'] ?? 'unknown') : 'unknown';
fwrite(STDOUT, 'Mastodon version: ' . $mastodonVersion . "\n");

if (InteropState::$failures > 0) {
    exit(1);
}

$alohaJar = tempnam(sys_get_temp_dir(), 'aloha-interop-cookie-');
$alohaCsrf = '';
try {
    [$alohaCsrf] = signInAloha($alohaJar, $alohaUser, $alohaPassword);
    check('Aloha account signed in', $alohaCsrf !== '');
} catch (Throwable $exception) {
    check('Aloha account signed in', false, $exception->getMessage());
    exit(1);
}

$aliceActor = $alohaBase . '/@' . rawurlencode($alohaUser);
$search = mastodonApi(
    'GET',
    '/api/v2/search?q=' . rawurlencode($aliceActor) . '&resolve=true&type=accounts&limit=5',
);
$aliceRemote = null;
foreach (is_array($search['data']['accounts'] ?? null) ? $search['data']['accounts'] : [] as $account) {
    if (is_array($account) && ($account['acct'] ?? '') === $alohaUser . '@' . $alohaHost) {
        $aliceRemote = $account;
        break;
    }
}
if ($aliceRemote === null && is_array($search['data']['accounts'] ?? null)) {
    foreach ($search['data']['accounts'] as $account) {
        if (is_array($account) && str_ends_with((string) ($account['acct'] ?? ''), '@' . $alohaHost)) {
            $aliceRemote = $account;
            break;
        }
    }
}
$aliceRemoteId = is_array($aliceRemote) ? (string) ($aliceRemote['id'] ?? '') : '';
check(
    'Mastodon resolves the local actor over WebFinger/actor fetch',
    $aliceRemoteId !== '',
    'status ' . $search['status'] . ' ' . $search['raw'],
);

if ($aliceRemoteId === '') {
    exit(1);
}

$lookup = mastodonApi('GET', '/api/v1/accounts/lookup?acct=' . rawurlencode($mastodonUser));
$mastodonAccount = $lookup['status'] === 200 && is_array($lookup['data']) ? $lookup['data'] : null;
$mastodonId = is_array($mastodonAccount) ? (string) ($mastodonAccount['id'] ?? '') : '';
check('Mastodon peer account exists', $mastodonId !== '', 'status ' . $lookup['status'] . ' ' . $lookup['raw']);

if ($mastodonId === '') {
    exit(1);
}

// Fetch the Mastodon actor document directly to learn its advertised inbox.
$actorResponse = httpRequest('GET', $mastodonBase . '/users/' . rawurlencode($mastodonUser), [
    'headers' => ['Accept: application/activity+json'],
]);
$actorDoc = json_decode($actorResponse[1], true);
$mastodonActorUrl = is_array($actorDoc) && is_string($actorDoc['id'] ?? null)
    ? $actorDoc['id']
    : $mastodonBase . '/users/' . rawurlencode($mastodonUser);
$mastodonInbox = is_array($actorDoc) && is_string($actorDoc['inbox'] ?? null) ? $actorDoc['inbox'] : '';
check(
    'Mastodon actor document advertises an inbox',
    $actorResponse[0] === 200 && $mastodonInbox !== '',
    'status ' . $actorResponse[0] . ' ' . $actorResponse[2],
);

// Direction 1: local account follows the Mastodon account.
$follow = alohaApi('POST', '/api/v1/following', [
    'actor' => $mastodonActorUrl,
    'inbox' => $mastodonInbox,
]);
check(
    'Aloha queues a signed Follow to Mastodon',
    $follow['status'] === 201 || $follow['status'] === 200,
    'status ' . $follow['status'] . ' ' . $follow['raw'],
);
check('Worker delivers the Follow', runWorkerTick());

$followAccepted = poll(
    'follow accepted',
    static function () use ($mastodonId, $aliceRemoteId): bool {
        foreach (mastodonFollowers($mastodonId) as $follower) {
            if ((string) ($follower['id'] ?? '') === $aliceRemoteId) {
                return true;
            }
        }

        return false;
    },
);
check('Mastodon records the local account as follower', $followAccepted);

// Direction 2: Mastodon follows the local account.
$followBack = mastodonApi('POST', '/api/v1/accounts/' . rawurlencode($aliceRemoteId) . '/follow');
check(
    'Mastodon accepts a follow request for the local account',
    $followBack['status'] === 200,
    'status ' . $followBack['status'] . ' ' . $followBack['raw'],
);
check('Worker delivers the Accept back to Mastodon', runWorkerTick());
$accepted = poll(
    'Mastodon follow accepted',
    static function () use ($aliceRemoteId): bool {
        $relationship = mastodonApi(
            'GET',
            '/api/v1/accounts/relationships?id[]=' . rawurlencode($aliceRemoteId),
        );
        $first = is_array($relationship['data']) ? ($relationship['data'][0] ?? null) : null;

        return is_array($first) && ($first['following'] ?? false) === true;
    },
);
check('Mastodon marks the local account follow accepted', $accepted);

// Local post -> Mastodon Create.
$createMarker = 'interop-create-' . bin2hex(random_bytes(4));
$created = alohaApi('POST', '/api/v1/posts', [
    'content' => $createMarker,
    'visibility' => 'public',
]);
$alicePostId = is_array($created['data']) && is_array($created['data']['post'] ?? null)
    ? (string) ($created['data']['post']['id'] ?? '')
    : '';
check(
    'Aloha creates a public post',
    $created['status'] === 201 && $alicePostId !== '',
    'status ' . $created['status'] . ' ' . $created['raw'],
);
check('Worker delivers the Create to Mastodon', runWorkerTick());

$aliceStatus = null;
$createdOnMastodon = poll(
    'Create on Mastodon',
    static function () use ($aliceRemoteId, $createMarker, &$aliceStatus): bool {
        $found = findStatusByText(mastodonStatuses($aliceRemoteId), $createMarker);
        if ($found !== null) {
            $aliceStatus = $found;

            return true;
        }

        return false;
    },
);
$aliceStatusId = is_array($aliceStatus) ? (string) ($aliceStatus['id'] ?? '') : '';
check('Mastodon stores the Create and exposes it via its API', $createdOnMastodon && $aliceStatusId !== '');

// Mastodon public status -> local home timeline.
$mastodonMarker = 'interop-inbound-' . bin2hex(random_bytes(4));
$mastodonPost = mastodonApi('POST', '/api/v1/statuses', [
    'status' => $mastodonMarker,
    'visibility' => 'public',
]);
$mastodonStatusId = is_array($mastodonPost['data']) ? (string) ($mastodonPost['data']['id'] ?? '') : '';
check(
    'Mastodon publishes a public status',
    $mastodonPost['status'] === 200 && $mastodonStatusId !== '',
    'status ' . $mastodonPost['status'] . ' ' . $mastodonPost['raw'],
);

$inbound = null;
$deliveredToAloha = poll(
    'inbound Create on Aloha',
    static function () use ($mastodonMarker, &$inbound): bool {
        global $alohaBase;

        $timeline = alohaApi('GET', '/api/v1/timelines/home');
        if ($timeline['status'] !== 200 || !is_array($timeline['data'])) {
            return false;
        }
        foreach ($timeline['data']['posts'] ?? [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $content = (string) ($entry['content'] ?? '');
            if (!str_contains($content, $mastodonMarker) && !str_contains((string) ($entry['object_id'] ?? ''), $mastodonMarker)) {
                continue;
            }
            $objectId = $entry['object_id'] ?? null;
            if (!is_string($objectId) || $objectId === '') {
                continue;
            }
            $inbound = $entry;

            return true;
        }

        return false;
    },
);
$remoteObjectId = is_array($inbound) && is_string($inbound['object_id'] ?? null) ? $inbound['object_id'] : '';
check('Local instance receives the Mastodon Create in the home timeline', $deliveredToAloha && $remoteObjectId !== '');

if ($remoteObjectId !== '') {
    // Local Like of a Mastodon status -> Mastodon observes the favourite, then
    // the Undo removes it.
    $like = alohaApi('POST', '/api/v1/posts/' . rawurlencode($remoteObjectId) . '/like', []);
    check('Aloha queues a Like on the Mastodon status', $like['status'] === 200, 'status ' . $like['status'] . ' ' . $like['raw']);
    check('Worker delivers the Like', runWorkerTick());
    $liked = poll(
        'Like visible on Mastodon',
        static function () use ($mastodonStatusId): bool {
            $status = mastodonStatus($mastodonStatusId);

            return $status !== null && (int) ($status['favourites_count'] ?? 0) >= 1;
        },
    );
    check('Mastodon records the Like', $liked);

    $unlike = alohaApi('DELETE', '/api/v1/posts/' . rawurlencode($remoteObjectId) . '/like');
    check('Aloha queues Undo Like', $unlike['status'] === 200 || $unlike['status'] === 204, 'status ' . $unlike['status'] . ' ' . $unlike['raw']);
    check('Worker delivers Undo Like', runWorkerTick());
    $unliked = poll(
        'Undo Like visible on Mastodon',
        static function () use ($mastodonStatusId): bool {
            $status = mastodonStatus($mastodonStatusId);

            return $status !== null && (int) ($status['favourites_count'] ?? 0) === 0;
        },
    );
    check('Mastodon applies Undo Like', $unliked);

    // Local Announce -> Mastodon observes the boost, then the Undo removes it.
    $boost = alohaApi('POST', '/api/v1/posts/' . rawurlencode($remoteObjectId) . '/boost', []);
    check('Aloha queues an Announce on the Mastodon status', $boost['status'] === 200, 'status ' . $boost['status'] . ' ' . $boost['raw']);
    check('Worker delivers the Announce', runWorkerTick());
    $boosted = poll(
        'Announce visible on Mastodon',
        static function () use ($mastodonStatusId): bool {
            $status = mastodonStatus($mastodonStatusId);

            return $status !== null && (int) ($status['reblogs_count'] ?? 0) >= 1;
        },
    );
    check('Mastodon records the Announce', $boosted);

    $unboost = alohaApi('DELETE', '/api/v1/posts/' . rawurlencode($remoteObjectId) . '/boost');
    check('Aloha queues Undo Announce', $unboost['status'] === 200 || $unboost['status'] === 204, 'status ' . $unboost['status'] . ' ' . $unboost['raw']);
    check('Worker delivers Undo Announce', runWorkerTick());
    $unboosted = poll(
        'Undo Announce visible on Mastodon',
        static function () use ($mastodonStatusId): bool {
            $status = mastodonStatus($mastodonStatusId);

            return $status !== null && (int) ($status['reblogs_count'] ?? 0) === 0;
        },
    );
    check('Mastodon applies Undo Announce', $unboosted);

    // Local reply -> Mastodon stores it in the thread.
    $replyMarker = 'interop-reply-' . bin2hex(random_bytes(4));
    $reply = alohaApi('POST', '/api/v1/posts', [
        'content' => '@' . $mastodonUser . '@' . $mastodonHost . ' ' . $replyMarker,
        'visibility' => 'public',
        'in_reply_to_id' => $remoteObjectId,
    ]);
    check(
        'Aloha creates a reply to the Mastodon status',
        $reply['status'] === 201,
        'status ' . $reply['status'] . ' ' . $reply['raw'],
    );
    check('Worker delivers the reply', runWorkerTick());
    $replied = poll(
        'reply visible on Mastodon',
        static function () use ($mastodonStatusId, $replyMarker): bool {
            $context = mastodonApi('GET', '/api/v1/statuses/' . rawurlencode($mastodonStatusId) . '/context');
            $descendants = is_array($context['data']['descendants'] ?? null) ? $context['data']['descendants'] : [];

            return findStatusByText(array_values(array_filter($descendants, 'is_array')), $replyMarker) !== null;
        },
    );
    check('Mastodon stores the reply in the status thread', $replied);

    // Mastodon replies to the local post -> mention notification.
    $baseline = alohaNotifications();
    $inboundReplyMarker = 'interop-inbound-reply-' . bin2hex(random_bytes(4));
    $mastodonReply = mastodonApi('POST', '/api/v1/statuses', [
        'status' => '@' . $alohaUser . '@' . $alohaHost . ' ' . $inboundReplyMarker,
        'in_reply_to_id' => $aliceStatusId,
        'visibility' => 'public',
    ]);
    check(
        'Mastodon replies to the local post',
        $mastodonReply['status'] === 200,
        'status ' . $mastodonReply['status'] . ' ' . $mastodonReply['raw'],
    );
    $mentionArrived = poll(
        'mention notification on Aloha',
        static function () use ($baseline, $inboundReplyMarker): bool {
            return hasNewNotification('mention', $baseline, static function (array $entry) use ($inboundReplyMarker): bool {
                $postId = $entry['post_id'] ?? null;
                if (!is_string($postId) || $postId === '') {
                    return false;
                }
                $post = alohaApi('GET', '/api/v1/remote-posts/' . rawurlencode($postId));
                $data = is_array($post['data']) ? ($post['data']['post'] ?? $post['data']) : null;

                return is_array($data) && str_contains((string) ($data['content'] ?? ''), $inboundReplyMarker);
            });
        },
    );
    check('Aloha stores the Mastodon reply and records a mention notification', $mentionArrived);

    // Mastodon favourite of the local post -> favourite notification.
    $baselineFavourite = alohaNotifications();
    $favourite = mastodonApi('POST', '/api/v1/statuses/' . rawurlencode($aliceStatusId) . '/favourite');
    check(
        'Mastodon favourites the local post',
        $favourite['status'] === 200,
        'status ' . $favourite['status'] . ' ' . $favourite['raw'],
    );
    $favourited = poll(
        'favourite notification on Aloha',
        static function () use ($baselineFavourite): bool {
            return hasNewNotification('favourite', $baselineFavourite);
        },
    );
    check('Aloha records the Mastodon favourite notification', $favourited);

    // Mastodon boost of the local post -> reblog notification.
    $baselineReblog = alohaNotifications();
    $reblog = mastodonApi('POST', '/api/v1/statuses/' . rawurlencode($aliceStatusId) . '/reblog');
    check(
        'Mastodon boosts the local post',
        $reblog['status'] === 200,
        'status ' . $reblog['status'] . ' ' . $reblog['raw'],
    );
    $reblogged = poll(
        'reblog notification on Aloha',
        static function () use ($baselineReblog): bool {
            return hasNewNotification('reblog', $baselineReblog);
        },
    );
    check('Aloha records the Mastodon boost notification', $reblogged);

    // Local edit -> Mastodon applies the signed Update.
    $editedMarker = $createMarker . '-edited';
    $edit = alohaApi('PATCH', '/api/v1/posts/' . rawurlencode($alicePostId), [
        'content' => $editedMarker,
    ]);
    check(
        'Aloha edits the local post',
        $edit['status'] === 200 || $edit['status'] === 204,
        'status ' . $edit['status'] . ' ' . $edit['raw'],
    );
    check('Worker delivers the Update', runWorkerTick());
    $updated = poll(
        'edit visible on Mastodon',
        static function () use ($aliceStatusId, $editedMarker): bool {
            $status = mastodonStatus($aliceStatusId);

            return $status !== null && str_contains(strip_tags((string) ($status['content'] ?? '')), $editedMarker);
        },
    );
    check('Mastodon reflects the edited status', $updated);

    // Local delete -> Mastodon removes the remote status.
    $delete = alohaApi('DELETE', '/api/v1/posts/' . rawurlencode($alicePostId));
    check(
        'Aloha deletes the local post',
        $delete['status'] === 200 || $delete['status'] === 204,
        'status ' . $delete['status'] . ' ' . $delete['raw'],
    );
    check('Worker delivers the Delete', runWorkerTick());
    $deletedOnMastodon = poll(
        'Delete visible on Mastodon',
        static function () use ($aliceStatusId): bool {
            $response = mastodonApi('GET', '/api/v1/statuses/' . rawurlencode($aliceStatusId));

            return $response['status'] === 404 || $response['status'] === 410;
        },
    );
    check('Mastodon removes the deleted status', $deletedOnMastodon);
}

if (is_string($alohaJar) && is_file($alohaJar)) {
    @unlink($alohaJar);
}

fwrite(
    STDOUT,
    InteropState::$failures === 0
        ? "MASTODON INTEROP PASS\n"
        : 'MASTODON INTEROP FAIL (' . InteropState::$failures . ")\n",
);

exit(InteropState::$failures === 0 ? 0 : 1);
