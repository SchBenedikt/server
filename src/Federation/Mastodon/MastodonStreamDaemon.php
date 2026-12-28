<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Server\Federation\Mastodon;

use AlohaSocial\Core\Support\Time;
use AlohaSocial\Server\Auth\MastodonOAuthRepository;
use AlohaSocial\Server\Bootstrap\Runtime;
use AlohaSocial\Server\Support\LogRedactor;
use Throwable;

/**
 * Dependency-free WebSocket daemon for the Mastodon-compatible stream.
 *
 * Apache (or any reverse proxy) forwards `Upgrade: websocket` requests on the
 * streaming path here; plain requests keep flowing to the PHP SSE controller.
 * The daemon owns only the socket and the per-connection subscription state —
 * every event decision comes from {@see MastodonStreamPump} over the durable
 * Core event broker, so WS and SSE can never disagree about visibility.
 *
 * Wire protocol (the Nextcloud daemon reference contract):
 *  - client text frames: {"type":"subscribe"|"unsubscribe","stream":name,
 *    "list"?, "tag"?, "cursor"?} and {"type":"ping"}
 *  - server text frames: {"stream":[name],"event":"update"|"delete"|
 *    "notification"|"error","payload":<json string>,"id":<cursor>}
 *  - WS ping frames every PING_INTERVAL; {"type":"pong"} answers text pings.
 */
final class MastodonStreamDaemon
{
    private const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    private const REQUEST_LIMIT = 16_384;

    private const FRAME_LIMIT = 65_536;

    private const HANDSHAKE_TIMEOUT = 10.0;

    private const PING_INTERVAL = 20.0;

    private const TOKEN_RECHECK = 60.0;

    private const MAX_SUBSCRIPTIONS_PER_STREAM = 20;

    private const OUTPUT_LIMIT = 4 * 1024 * 1024;

    private const OPCODE_CONTINUATION = 0x0;

    private const OPCODE_TEXT = 0x1;

    private const OPCODE_BINARY = 0x2;

    private const OPCODE_CLOSE = 0x8;

    private const OPCODE_PING = 0x9;

    private const OPCODE_PONG = 0xA;

    /** @var resource */
    private $server;

    /** @var array<int, array<string, mixed>> */
    private array $clients = [];

    private bool $stopping = false;

    private readonly MastodonOAuthRepository $oauth;

    /**
     * @param list<string> $allowedOrigins
     */
    public function __construct(
        private readonly Runtime $runtime,
        string $bind = '127.0.0.1:2585',
        private readonly int $maxClients = 256,
        private readonly int $maxPerAddress = 8,
        private readonly int $maxConnectionSeconds = 86_400,
        private readonly int $pollIntervalMicroseconds = 1_000_000,
        private readonly int $outputLimitBytes = self::OUTPUT_LIMIT,
        private readonly int $sendBufferBytes = 0,
        private readonly array $allowedOrigins = [],
    ) {
        $this->oauth = new MastodonOAuthRepository($runtime->database);
        $socket = @stream_socket_server('tcp://' . $bind, $errno, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
        if ($socket === false) {
            throw new \RuntimeException('The Mastodon stream daemon cannot listen on ' . $bind . ': ' . $errorMessage);
        }
        stream_set_blocking($socket, false);
        $this->server = $socket;
    }

    public function port(): int
    {
        $name = stream_socket_get_name($this->server, false);
        $port = is_string($name) ? (int) substr($name, strrpos($name, ':') + 1) : 0;

        return $port;
    }


    public function stop(): void
    {
        $this->stopping = true;
    }

    /** One event-loop pass; waits up to $waitSeconds for socket activity. */
    public function tick(float $waitSeconds = 0.0): void
    {
        $read = [$this->server];
        $write = [];
        foreach ($this->clients as $client) {
            if (is_resource($client['stream'])) {
                $read[] = $client['stream'];
            }
            if (($client['output'] ?? '') !== '') {
                $write[] = $client['stream'];
            }
        }
        $except = null;
        // The cast must wrap the product: (int) binds tighter than *, so
        // (int) $waitSeconds * 1e6 is 0 for every sub-second wait and run()
        // would busy-spin instead of blocking in select.
        $usec = (int) (max(0.0, $waitSeconds) * 1_000_000);
        $ready = @stream_select($read, $write, $except, $usec > 0 ? intdiv($usec, 1_000_000) : 0, $usec % 1_000_000);
        if ($ready === false) {
            return;
        }

        foreach ($read as $stream) {
            if ($stream === $this->server) {
                $this->accept();

                continue;
            }
            $id = (int) $stream;
            if (isset($this->clients[$id])) {
                $this->readClient($id);
            }
        }
        foreach ($write as $stream) {
            $id = (int) $stream;
            if (isset($this->clients[$id])) {
                $this->flush((int) $id);
            }
        }

        $this->pollSubscriptions();
        $this->expire();
    }

    /** Serve until stop() or a fatal listen error. */
    public function run(): void
    {
        while (!$this->stopping) {
            $this->tick(0.2);
        }
        foreach (array_keys($this->clients) as $id) {
            $this->close((int) $id, 1001, 'server shutting down');
        }
        foreach ($this->clients as $client) {
            if (is_resource($client['stream'])) {
                @fclose($client['stream']);
            }
        }
        $this->clients = [];
        @fclose($this->server);
    }

    private function accept(): void
    {
        $accepted = @stream_socket_accept($this->server, 0);
        if (!is_resource($accepted)) {
            return;
        }
        $remote = (string) (stream_socket_get_name($accepted, true) ?: '');
        $peer = $this->peerAddress($remote, null);
        if (count($this->clients) >= $this->maxClients || $this->heldFrom($peer) >= $this->maxPerAddress) {
            $this->refuse($accepted, 503, 'The stream endpoint is at capacity.');
            @fclose($accepted);

            return;
        }
        stream_set_blocking($accepted, false);
        if ($this->sendBufferBytes > 0) {
            // A small kernel send buffer makes a consumer that stops reading
            // hit the userspace output cap quickly instead of growing TCP
            // buffers without bound. The imported Socket may be dropped at
            // once: it shares the stream's descriptor and does not own it.
            $socket = function_exists('socket_import_stream')
                ? @socket_import_stream($accepted)
                : false;
            if ($socket !== false) {
                @socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, $this->sendBufferBytes);
            }
        }
        $id = (int) $accepted;
        $this->clients[$id] = [
            'stream' => $accepted,
            'address' => $peer,
            'input' => '',
            'output' => '',
            'open' => false,
            'remote' => $remote,
            'handshakeAt' => microtime(true),
            'token' => '',
            'userId' => '',
            'scopes' => [],
            'subprotocol' => '',
            'connectedAt' => 0.0,
            'lastTokenCheck' => 0.0,
            'lastPing' => 0.0,
            'subscriptions' => [],
            'fragmentOpcode' => 0,
            'fragmentBuffer' => '',
        ];
    }

    private function readClient(int $id): void
    {
        $client = &$this->clients[$id];
        $data = @fread($client['stream'], 65_536);
        if ($data === false || ($data === '' && feof($client['stream']))) {
            $this->close($id);

            return;
        }
        $client['input'] .= $data;
        if (!$client['open']) {
            $this->handshake($id);
            if (!isset($this->clients[$id]) || $this->clients[$id]['open'] !== true) {
                unset($client);

                return;
            }
            // Bytes pipelined behind the handshake headers are frames already.
        }
        $frames = $this->readFrames($client['input']);
        if ($frames === null) {
            $this->close($id, 1002, 'protocol error');

            return;
        }
        foreach ($frames as [$opcode, $payload, $fin]) {
            if ($opcode === self::OPCODE_CLOSE) {
                $this->close($id);

                return;
            }
            // Control frames may interleave inside a fragmented message.
            if ($opcode === self::OPCODE_PING) {
                $this->queueFrame($id, self::OPCODE_PONG, $payload);

                continue;
            }
            if ($opcode === self::OPCODE_PONG) {
                continue;
            }
            if ($opcode === self::OPCODE_TEXT || $opcode === self::OPCODE_BINARY) {
                if (($client['fragmentOpcode'] ?? 0) !== 0) {
                    $this->close($id, 1002, 'protocol error');

                    return;
                }
                if (!$fin) {
                    $client['fragmentOpcode'] = $opcode;
                    $client['fragmentBuffer'] = $payload;
                    if (strlen($payload) > self::FRAME_LIMIT) {
                        $this->close($id, 1002, 'protocol error');

                        return;
                    }
                    continue;
                }
                if ($opcode === self::OPCODE_TEXT) {
                    $this->onTextMessage($id, $payload);
                    if (!isset($this->clients[$id])) {
                        return;
                    }
                }
                continue;
            }
            if ($opcode === self::OPCODE_CONTINUATION) {
                if (($client['fragmentOpcode'] ?? 0) === 0) {
                    $this->close($id, 1002, 'protocol error');

                    return;
                }
                $client['fragmentBuffer'] .= $payload;
                if (strlen($client['fragmentBuffer']) > self::FRAME_LIMIT) {
                    $this->close($id, 1002, 'protocol error');

                    return;
                }
                if (!$fin) {
                    continue;
                }
                $messageOpcode = (int) $client['fragmentOpcode'];
                $message = $client['fragmentBuffer'];
                $client['fragmentOpcode'] = 0;
                $client['fragmentBuffer'] = '';
                if ($messageOpcode === self::OPCODE_TEXT) {
                    $this->onTextMessage($id, $message);
                    if (!isset($this->clients[$id])) {
                        return;
                    }
                }
            }
        }
        unset($client);
    }

    private function handshake(int $id): void
    {
        $client = &$this->clients[$id];
        $end = strpos($client['input'], "\r\n\r\n");
        if ($end === false) {
            if (strlen($client['input']) > self::REQUEST_LIMIT) {
                $this->refuse($client['stream'], 431, 'Request Header Fields Too Large');
                $this->close($id);
            }

            return;
        }
        $request = substr($client['input'], 0, $end);
        $client['input'] = substr($client['input'], $end + 4);
        $lines = explode("\r\n", $request);
        $requestLine = explode(' ', (string) array_shift($lines), 3);
        $target = $requestLine[1] ?? '';
        $url = parse_url($target);
        $path = is_array($url) ? (string) ($url['path'] ?? '') : '';
        $query = [];
        parse_str(is_array($url) ? (string) ($url['query'] ?? '') : '', $query);
        $headers = [];
        foreach ($lines as $line) {
            $separator = strpos($line, ':');
            if ($separator !== false) {
                $headers[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
            }
        }

        if (($requestLine[0] ?? '') !== 'GET' || !$this->isStreamPath($path)) {
            $this->refuse($client['stream'], 404, 'Not Found');
            $this->close($id);

            return;
        }
        // Once the headers are in, an X-Forwarded-For hop from a trusted
        // (loopback/private) peer becomes the effective client address for
        // per-address connection limits.
        $client['address'] = $this->peerAddress((string) $client['remote'], $headers['x-forwarded-for'] ?? null);

        $key = $headers['sec-websocket-key'] ?? '';
        $keyBytes = $key === '' ? false : base64_decode($key, true);
        if (strtolower($headers['upgrade'] ?? '') !== 'websocket'
            || !str_contains(strtolower($headers['connection'] ?? ''), 'upgrade')
            || !is_string($keyBytes) || strlen($keyBytes) !== 16) {
            $this->refuse($client['stream'], 426, 'Upgrade Required');
            $this->close($id);

            return;
        }
        if (!$this->originAllowed($headers['origin'] ?? null)) {
            $this->refuse($client['stream'], 403, 'Forbidden');
            $this->close($id);

            return;
        }

        [$token, $subprotocol] = $this->requestToken($headers, $query);
        try {
            $grant = $token === null ? null : $this->oauth->accountForAccess(
                hash('sha256', $token),
                Time::format($this->runtime->clock->now()),
            );
            $userId = is_array($grant) ? (string) $grant['account_id'] : '';
            $account = $userId === '' ? null : $this->runtime->accountsAuth->accounts->find($userId);
            $blocked = $grant !== null
                && $this->runtime->app->accountData?->deletionStatus($userId)->blockedStatus() !== null;
        } catch (Throwable $exception) {
            // An indeterminate auth lookup refuses only this handshake
            // (fail-closed, 503) instead of escaping tick() and killing
            // the daemon — and every subscriber — with it.
            error_log('Mastodon stream handshake auth check failed: ' . LogRedactor::text($exception->getMessage(), 300));
            $this->refuse($client['stream'], 503, 'Service Unavailable');
            $this->close($id);

            return;
        }
        if ($grant === null || $account === null || $account->isDisabled() || $blocked) {
            $this->refuse($client['stream'], 401, 'Unauthorized');
            $this->close($id);

            return;
        }
        $scopes = array_values(array_filter($grant['scopes'], 'is_string'));

        // An optional ?stream= query subscribes immediately, mirroring the
        // SSE endpoint's single-channel open.
        $initial = [];
        $streamParam = $query['stream'] ?? null;
        if (is_string($streamParam) && $streamParam !== '') {
            $spec = $this->subscriptionSpec($streamParam, $query, $scopes, $userId);
            if (is_string($spec)) {
                $this->refuse($client['stream'], $this->specStatus($spec), $spec);
                $this->close($id);

                return;
            }
            $initial = [$spec];
        }

        $accept = base64_encode(sha1($key . self::GUID, true));
        $protocol = $subprotocol === '' ? '' : 'Sec-WebSocket-Protocol: ' . $subprotocol . "\r\n";
        $response = "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Sec-WebSocket-Accept: ' . $accept . "\r\n"
            . $protocol . "\r\n";
        if (@fwrite($client['stream'], $response) === false) {
            $this->close($id);

            return;
        }
        $now = microtime(true);
        $client['open'] = true;
        $client['token'] = (string) $token;
        $client['userId'] = $userId;
        $client['scopes'] = $scopes;
        $client['subprotocol'] = $subprotocol;
        $client['connectedAt'] = $now;
        $client['lastTokenCheck'] = $now;
        $client['lastPing'] = $now;
        foreach ($initial as $subscription) {
            $this->addSubscription($id, $subscription);
        }
        unset($client);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @return array{0: ?string, 1: string}
     */
    private function requestToken(array $headers, array $query): array
    {
        $authorization = trim((string) ($headers['authorization'] ?? ''));
        if (preg_match('/^Bearer\s+([A-Za-z0-9_-]{40,128})$/i', $authorization, $matches) === 1) {
            return [$matches[1], ''];
        }
        $accessToken = $query['access_token'] ?? null;
        if (is_string($accessToken) && preg_match('/^[A-Za-z0-9_-]{40,128}$/', $accessToken) === 1) {
            return [$accessToken, ''];
        }
        foreach (explode(',', (string) ($headers['sec-websocket-protocol'] ?? '')) as $protocol) {
            $protocol = trim($protocol);
            if (preg_match('/^bearer\s+([A-Za-z0-9_-]{40,128})$/i', $protocol, $matches) === 1) {
                return [$matches[1], $protocol];
            }
        }

        return [null, ''];
    }

    private function isStreamPath(string $path): bool
    {
        return $path === rtrim($this->runtime->config->mastodonPrefix, '/') . '/streaming'
            || $path === '/api/v1/streaming';
    }

    private function originAllowed(?string $origin): bool
    {
        if ($origin === null || trim($origin) === '') {
            return true;
        }
        $parts = parse_url(trim($origin));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        $candidate = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $allowed = [$this->instanceOrigin()];
        foreach ($this->allowedOrigins as $extra) {
            $allowed[] = rtrim(strtolower(trim($extra)), '/');
        }
        $candidate = rtrim($candidate, '/');

        return in_array($candidate, $allowed, true);
    }

    private function instanceOrigin(): string
    {
        $parts = parse_url($this->runtime->config->instanceUrl);
        $scheme = is_array($parts) ? (string) ($parts['scheme'] ?? 'http') : 'http';
        $host = is_array($parts) ? (string) ($parts['host'] ?? 'localhost') : 'localhost';
        $port = is_array($parts) && isset($parts['port']) ? ':' . $parts['port'] : '';

        return strtolower($scheme) . '://' . strtolower($host) . $port;
    }

    /**
     * Validate a subscribe request into a pump spec, or return an error
     * message string.
     *
     * @param array<string, mixed> $queryOrMessage
     * @param list<string> $scopes
     * @return array{stream:string,listId:?string,hashtags:list<string>,cursor:?string}|string
     */
    private function subscriptionSpec(string $stream, array $queryOrMessage, array $scopes, string $userId): array|string
    {
        if (!MastodonStreamPump::supports($stream)) {
            return 'This Mastodon streaming channel is not supported.';
        }
        if (!MastodonStreamPump::scopesAllow($scopes, $stream)) {
            return 'The access token needs ' . MastodonStreamPump::requiredScope($stream) . '.';
        }
        $listId = null;
        if ($stream === 'list') {
            $listId = trim((string) ($queryOrMessage['list'] ?? ''));
            if ($listId === '') {
                return 'The list stream requires a list id.';
            }
            $owned = $this->runtime->database->fetchValue(
                'SELECT id FROM social_account_list WHERE id = :list_id AND user_id = :user_id',
                ['list_id' => $listId, 'user_id' => $userId],
            );
            if (!is_string($owned)) {
                return 'The list is not available.';
            }
        }
        $hashtags = [];
        if (str_starts_with($stream, 'hashtag')) {
            $hashtags = MastodonStreamPump::hashtagsFor((string) ($queryOrMessage['tag'] ?? ''));
            if ($hashtags === []) {
                return 'The hashtag stream requires a valid tag parameter.';
            }
        }
        $cursor = $this->cursorParam($queryOrMessage);
        if ($cursor === false) {
            return 'The stream cursor is invalid.';
        }
        if ($cursor !== null) {
            $probe = new MastodonStreamPump($this->runtime, $userId, '', $stream, $scopes, $listId, $hashtags, $cursor);
            if (!$probe->cursorIsValid()) {
                return 'cursor_expired';
            }
        }

        return ['stream' => $stream, 'listId' => $listId, 'hashtags' => $hashtags, 'cursor' => $cursor];
    }

    /** @param array<string, mixed> $params @return string|false|null */
    private function cursorParam(array $params): string|false|null
    {
        $cursor = trim((string) ($params['cursor'] ?? $params['last_event_id'] ?? $params['since_id'] ?? ''));
        if ($cursor === '') {
            return null;
        }

        return preg_match('/^[a-f0-9]{24}$/D', $cursor) === 1 ? $cursor : false;
    }

    private function specStatus(string $error): int
    {
        return match ($error) {
            'This Mastodon streaming channel is not supported.' => 422,
            'The access token needs read:notifications.', 'The access token needs read:lists.', 'The access token needs read:statuses.' => 403,
            'The list stream requires a list id.' => 400,
            'The list is not available.' => 404,
            'The hashtag stream requires a valid tag parameter.' => 422,
            'The stream cursor is invalid.' => 400,
            'cursor_expired' => 410,
            default => 400,
        };
    }

    /** @param array{stream:string,listId:?string,hashtags:list<string>,cursor:?string} $spec */
    private function addSubscription(int $id, array $spec): void
    {
        $client = &$this->clients[$id];
        $key = $this->subscriptionKey($spec);
        if (isset($client['subscriptions'][$key])) {
            return;
        }
        // Parameterized streams (lists, hashtags) are capped per connection,
        // mirroring the reference daemon's subscription limits.
        if ($spec['stream'] === 'list' || str_starts_with($spec['stream'], 'hashtag')) {
            $prefix = $spec['stream'] === 'list' ? 'list:' : 'hashtag:';
            $held = 0;
            foreach ($client['subscriptions'] as $existing) {
                if (str_starts_with((string) $existing['key'], $prefix)) {
                    ++$held;
                }
            }
            if ($held >= self::MAX_SUBSCRIPTIONS_PER_STREAM) {
                $this->sendError($id, $spec['stream'], 'Too many subscriptions on this connection.');

                return;
            }
        }
        try {
            $cursor = $spec['cursor'] ?? $this->headCursor();
            $pump = new MastodonStreamPump(
                $this->runtime,
                (string) $client['userId'],
                (string) $client['token'],
                $spec['stream'],
                $client['scopes'],
                listId: $spec['listId'],
                hashtags: $spec['hashtags'],
                cursor: $cursor,
            );
        } catch (Throwable) {
            $this->sendError($id, $spec['stream'], 'The stream could not be opened.');

            return;
        }
        $client['subscriptions'][$key] = [
            'key' => $key,
            'pump' => $pump,
            'stream' => $spec['stream'],
            'nextPoll' => 0.0,
        ];
        unset($client);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function subscriptionKey(array $spec): string
    {
        return match ($spec['stream']) {
            'list' => 'list:' . (string) $spec['listId'],
            'hashtag', 'hashtag:local' => $spec['stream'] . ':' . implode(',', $spec['hashtags']),
            default => $spec['stream'],
        };
    }

    /** Cursor at the current head of the replay log, so new subscriptions start live. */
    private function headCursor(): ?string
    {
        $id = $this->runtime->database->fetchValue(
            'SELECT event_id FROM mastodon_stream_event ORDER BY sequence DESC LIMIT 1',
        );

        return is_string($id) ? $id : null;
    }

    private function removeSubscription(int $id, string $key): void
    {
        unset($this->clients[$id]['subscriptions'][$key]);
    }

    private function onTextMessage(int $id, string $payload): void
    {
        if (strlen($payload) > self::FRAME_LIMIT) {
            $this->close($id, 1009, 'message too big');

            return;
        }
        $message = json_decode($payload, true);
        if (!is_array($message)) {
            $this->sendError($id, '', 'Invalid subscription message');

            return;
        }
        $type = $message['type'] ?? '';
        if ($type === 'ping') {
            $this->sendText($id, '{"type":"pong"}');

            return;
        }
        if (!in_array($type, ['subscribe', 'unsubscribe'], true)) {
            $this->sendError($id, '', 'Invalid subscription message');

            return;
        }
        $stream = $message['stream'] ?? '';
        if (!is_string($stream) || $stream === '') {
            $this->sendError($id, '', 'Unknown stream');

            return;
        }
        $client = &$this->clients[$id];
        if ($type === 'subscribe') {
            $spec = $this->subscriptionSpec($stream, $message, $client['scopes'], (string) $client['userId']);
            if (is_string($spec)) {
                $this->sendError($id, $stream, $spec);
            } else {
                $this->addSubscription($id, $spec);
            }
        } else {
            // Unsubscribe resolves the same key space as subscribe: a list or
            // hashtag message removes only that subscription, anything else
            // removes the whole stream.
            if ($stream === 'list') {
                $listId = trim((string) ($message['list'] ?? ''));
                if ($listId !== '') {
                    $this->removeSubscription($id, 'list:' . $listId);
                }
            } elseif (str_starts_with($stream, 'hashtag')) {
                $hashtags = MastodonStreamPump::hashtagsFor((string) ($message['tag'] ?? ''));
                if ($hashtags !== []) {
                    $this->removeSubscription($id, $stream . ':' . implode(',', $hashtags));
                }
            } else {
                $this->removeSubscription($id, $stream);
            }
        }
        unset($client);
    }

    private function pollSubscriptions(): void
    {
        $now = microtime(true);
        foreach (array_keys($this->clients) as $id) {
            $client = &$this->clients[$id];
            if (!$client['open']) {
                unset($client);

                continue;
            }
            if ($now - $client['lastPing'] >= self::PING_INTERVAL) {
                $client['lastPing'] = $now;
                $this->queueFrame($id, self::OPCODE_PING, '');
            }
            if ($now - $client['lastTokenCheck'] >= self::TOKEN_RECHECK) {
                $client['lastTokenCheck'] = $now;
                try {
                    $live = $this->grantIsLive((string) $client['token'], (string) $client['userId']);
                } catch (Throwable $exception) {
                    // Indeterminate, not revoked: keep the connection and
                    // retry at the next recheck instead of killing the loop.
                    error_log('Mastodon stream token recheck failed: ' . LogRedactor::text($exception->getMessage(), 300));
                    $live = true;
                }
                if (!$live) {
                    $this->close($id, 1008, 'token revoked');
                    unset($client);

                    continue;
                }
            }
            $dead = false;
            foreach ($client['subscriptions'] as $key => &$subscription) {
                /** @var MastodonStreamPump $pump */
                $pump = $subscription['pump'];
                if ($now < $subscription['nextPoll']) {
                    continue;
                }
                $messages = $pump->drain();
                if ($messages === null) {
                    if ($pump->failure() === 'cursor') {
                        $this->sendError($id, (string) $subscription['stream'], 'cursor_expired');
                        unset($client['subscriptions'][$key]);
                    } else {
                        $this->close($id, $pump->failure() === 'token' ? 1008 : 1011, 'stream closed');
                        $dead = true;
                    }

                    break;
                }
                $subscription['nextPoll'] = $messages === []
                    ? $now + $this->pollIntervalMicroseconds / 1_000_000
                    : $now;
                foreach ($messages as $message) {
                    if ($message->event === null) {
                        continue;
                    }
                    $this->sendEvent($id, (string) $subscription['stream'], $message);
                }
            }
            unset($subscription);
            unset($client);
            if ($dead) {
                continue;
            }
        }
    }

    private function sendEvent(int $id, string $stream, StreamMessage $message): void
    {
        $payload = is_string($message->data)
            ? $message->data
            : json_encode($message->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            return;
        }
        $envelope = json_encode([
            'stream' => [$stream],
            'event' => $message->event,
            'payload' => $payload,
            'id' => $message->eventId,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($envelope)) {
            $this->queueFrame($id, self::OPCODE_TEXT, $envelope);
        }
    }

    private function sendError(int $id, string $stream, string $message): void
    {
        $envelope = json_encode([
            'stream' => $stream === '' ? [] : [$stream],
            'event' => 'error',
            'payload' => $message,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($envelope)) {
            $this->queueFrame($id, self::OPCODE_TEXT, $envelope);
        }
    }

    private function sendText(int $id, string $payload): void
    {
        $this->queueFrame($id, self::OPCODE_TEXT, $payload);
    }

    private function grantIsLive(string $token, string $userId): bool
    {
        $grant = $this->oauth->accountForAccess(
            hash('sha256', $token),
            Time::format($this->runtime->clock->now()),
        );
        if ($grant === null || $grant['account_id'] !== $userId) {
            return false;
        }
        $account = $this->runtime->accountsAuth->accounts->find($userId);

        return $account !== null
            && !$account->isDisabled()
            && $this->runtime->app->accountData?->deletionStatus($userId)->blockedStatus() === null;
    }

    /**
     * @return list<array{0: int, 1: string, 2: bool}>|null Null on a protocol violation.
     */
    private function readFrames(string &$buffer): ?array
    {
        $frames = [];
        while (strlen($buffer) >= 2) {
            $first = ord($buffer[0]);
            $second = ord($buffer[1]);
            $fin = ($first & 0x80) !== 0;
            $opcode = $first & 0x0f;
            $masked = ($second & 0x80) !== 0;
            $length = $second & 0x7f;
            $offset = 2;
            if ($length === 126) {
                if (strlen($buffer) < 4) {
                    break;
                }
                $unpacked = unpack('n', substr($buffer, 2, 2));
                $length = (int) ($unpacked[1] ?? 0);
                $offset = 4;
            } elseif ($length === 127) {
                if (strlen($buffer) < 10) {
                    break;
                }
                $unpacked = unpack('J', substr($buffer, 2, 8));
                $length = (int) ($unpacked[1] ?? 0);
                $offset = 10;
            }
            if (!$masked) {
                return null;
            }
            if ($length > self::FRAME_LIMIT) {
                return null;
            }
            if (strlen($buffer) < $offset + 4 + $length) {
                break;
            }
            $mask = substr($buffer, $offset, 4);
            $payload = substr($buffer, $offset + 4, $length);
            $decoded = '';
            for ($index = 0; $index < $length; ++$index) {
                $decoded .= $payload[$index] ^ $mask[$index % 4];
            }
            $frames[] = [$opcode, $decoded, $fin];
            $buffer = substr($buffer, $offset + 4 + $length);
        }
        if (strlen($buffer) > self::FRAME_LIMIT * 2) {
            return null;
        }

        return $frames;
    }

    private function queueFrame(int $id, int $opcode, string $payload): void
    {
        $client = &$this->clients[$id];
        $client['output'] .= self::encodeFrame($opcode, $payload);
        unset($client);
    }

    private static function encodeFrame(int $opcode, string $payload): string
    {
        $length = strlen($payload);
        if ($length < 126) {
            $header = chr(0x80 | $opcode) . chr($length);
        } elseif ($length <= 65_535) {
            $header = chr(0x80 | $opcode) . chr(126) . pack('n', $length);
        } else {
            $header = chr(0x80 | $opcode) . chr(127) . pack('J', $length);
        }

        return $header . $payload;
    }

    private function flush(int $id): void
    {
        $client = &$this->clients[$id];
        while ($client['output'] !== '') {
            $written = @fwrite($client['stream'], $client['output']);
            if ($written === false || $written === 0) {
                break;
            }
            $client['output'] = substr($client['output'], $written);
        }
        if (strlen($client['output']) > $this->outputLimitBytes) {
            // A consumer that cannot keep up is dropped rather than allowed
            // to grow the shared output buffer without bound.
            $this->close($id, 1013, 'slow consumer');
        }
        unset($client);
    }

    private function expire(): void
    {
        $now = microtime(true);
        foreach ($this->clients as $id => $client) {
            if (!$client['open'] && $now - $client['handshakeAt'] > self::HANDSHAKE_TIMEOUT) {
                $this->close($id);
            } elseif ($client['open'] && $this->maxConnectionSeconds > 0
                && $now - $client['connectedAt'] > $this->maxConnectionSeconds) {
                $this->close($id, 1000, 'maximum connection lifetime reached');
            }
        }
    }

    private function close(int $id, int $code = 1000, string $reason = ''): void
    {
        $client = $this->clients[$id] ?? null;
        if ($client === null) {
            return;
        }
        if (($client['open'] ?? false) === true && is_resource($client['stream'])) {
            $payload = '';
            if ($code >= 1000 && $code <= 4999 && $reason !== '') {
                $payload = pack('n', $code) . substr($reason, 0, 120);
            } elseif ($code >= 1000 && $code <= 4999) {
                $payload = pack('n', $code);
            }
            if ($payload !== '') {
                @fwrite($client['stream'], self::encodeFrame(self::OPCODE_CLOSE, $payload));
            }
        }
        if (is_resource($client['stream'])) {
            @fclose($client['stream']);
        }
        unset($this->clients[$id]);
    }

    /** Count live connections attributable to one client address. */
    private function heldFrom(string $address): int
    {
        $count = 0;
        foreach ($this->clients as $client) {
            if (($client['address'] ?? '') === $address) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * The effective client address. mod_proxy appends the real client to
     * X-Forwarded-For; only a loopback/private direct peer (the local Apache
     * container) may assert it. Public peers' headers are ignored so a
     * client cannot dodge the per-address connection cap.
     */
    private function peerAddress(string $remote, ?string $forwardedFor): string
    {
        // stream_socket_get_name reports "address:port" (IPv6 bracketed);
        // the limit key is the bare address.
        $portPosition = strrpos($remote, ':');
        $host = trim($portPosition === false ? $remote : substr($remote, 0, $portPosition), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return $host;
        }
        if ($forwardedFor === null || trim($forwardedFor) === '') {
            return $host;
        }
        $hops = array_map('trim', explode(',', $forwardedFor));
        $client = end($hops);

        return filter_var($client, FILTER_VALIDATE_IP) !== false ? $client : $host;
    }

    /**
     * @param resource $stream
     */
    private function refuse($stream, int $status, string $message): void
    {
        $reason = match ($status) {
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            410 => 'Gone',
            422 => 'Unprocessable Entity',
            426 => 'Upgrade Required',
            431 => 'Request Header Fields Too Large',
            default => 'Service Unavailable',
        };
        $response = "HTTP/1.1 {$status} {$reason}\r\nConnection: close\r\nContent-Type: text/plain\r\nContent-Length: "
            . strlen($message) . "\r\n\r\n" . $message;
        @fwrite($stream, $response);
    }
}
