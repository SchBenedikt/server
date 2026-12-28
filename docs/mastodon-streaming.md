# Mastodon streaming

The standalone host provides two authenticated transports on the same path,
`/api/mastodon/v1/streaming` (or the configured `ALOHASOCIAL_MASTODON_PREFIX`):

- **WebSocket** — served by the dedicated `mastodon-stream` process
  (`bin/mastodon-stream.php`). Apache proxies requests carrying
  `Upgrade: websocket` on any `*/streaming` path to it; plain GET requests
  keep flowing to the PHP host as SSE. Third-party Mastodon clients use this.
- **Server-Sent Events** — served by `MastodonStreamingController` inside the
  PHP request cycle. It remains available for clients and proxies that cannot
  hold a WebSocket.

Both require a Mastodon OAuth bearer token; a first-party browser session is
not a stream credential. The token may arrive as `Authorization: Bearer`, an
`access_token` query parameter, or a `bearer <token>` WebSocket subprotocol —
the last form is echoed back as `Sec-WebSocket-Protocol`.

```http
GET /api/mastodon/v1/streaming?stream=home
Authorization: Bearer <access-token>
```

## Deployment

The Docker stack starts the daemon as the `stream` service and Apache proxies
upgrades automatically. Outside Docker, run it as its own process next to the
worker:

```shell
php bin/mastodon-stream.php
```

It listens on `ALOHASOCIAL_MASTODON_STREAM_HOST:ALOHASOCIAL_MASTODON_STREAM_PORT`
(default `127.0.0.1:2585`) and reads the same `.env` as the rest of the host.
Point the web server's `Upgrade: websocket` requests for `*/streaming` paths
at it — with Apache, `mod_proxy` + `mod_proxy_wstunnel` and a rewrite rule such
as the one in `docker/apache.conf`; with Nginx, `proxy_pass` to a `ws://`
upstream on the same paths. Requests without an upgrade must keep reaching the
PHP front controller for SSE.

## Supported channels

| Channel | Scope | Events delivered |
| --- | --- | --- |
| `home` | `read` or `read:statuses` | Visible public/followers posts addressed to the account by accepted local or remote follows; blocks and active mutes are applied. |
| `public` | `read` or `read:statuses` | Public status create, update and delete events, including cached remote posts whose verified audience is public. |
| `public:local` | `read` or `read:statuses` | Public status events from local accounts only. |
| `public:remote` | `read` or `read:statuses` | Public status events from remote accounts whose public audience is verified in the federation cache. |
| `user` | `read` or `read:statuses` | The account's own status events; notification events are included only when the token also has `read` or `read:notifications`. |
| `user:notification` | `read` or `read:notifications` | Notifications visible to the account. |
| `direct` | `read` or `read:statuses` | Local direct-status events addressed to the account. Remote direct messages are not supported. |
| `list` | `read` or `read:lists` | Visible public and followers-only status events from members of the caller's private list. |
| `hashtag` | `read` or `read:statuses` | Public status events for posts carrying the `tag` query parameter's normalized hashtag, including cached remote public posts indexed under that tag. |
| `conversation` | `read` or `read:statuses` | Direct-status events addressed to the account, plus mention notifications when the token also has `read` or `read:notifications`. Other notification types stay on `user`. |
| `hashtag:local` | `read` or `read:statuses` | Public local status events carrying the normalized tag supplied in `tag`. |

## WebSocket protocol

The upgrade URL accepts the same query parameters as SSE
(`stream`, `list`, `tag`, `cursor`/`last_event_id`/`since_id`). When `stream`
is given it is subscribed at handshake; otherwise the client subscribes with
JSON text frames:

```json
{"type":"subscribe","stream":"list","list":"<list-id>"}
{"type":"subscribe","stream":"hashtag","tag":"alohasocial"}
{"type":"unsubscribe","stream":"home"}
{"type":"ping"}
```

Server frames carry `update`, `delete`, `notification` and `error` events in
the envelope `{"stream":[<channel>],"event":<name>,"payload":<json-string>,"id":<cursor>}`.
`payload` is a JSON-encoded string, matching the Mastodon client contract; for
`delete` it is the raw status id. `id` is the durable broker cursor — resuming
subscriptions pass it back as `cursor`, `last_event_id` or `since_id`. `{"type":"ping"}`
is answered with `{"type":"pong"}`, and the server sends a WebSocket ping
every 20 seconds.

A subscription without an explicit cursor starts at the head of the event log
(live-only, like the Mastodon reference). An unknown or expired cursor produces
an `error` event with `cursor_expired`; the client should resubscribe without
a cursor and resync over REST.

Events that do not remain visible to the subscriber, have an unsupported
projection, or fail serialization advance the cursor without exposing their
payload — the same current-audience rule the SSE transport applies.

## Reconnect and lifecycle

The event broker stores events and per-account recipient rows in the server
database, so SSE workers and the WebSocket daemon can share one stream log.
Events are retained for seven days. Token revocation, account disablement and
account deletion are re-checked while a connection lives; the daemon closes
with policy code 1008 when the grant dies. Connections are capped at 8 per
client address (the address is taken from `X-Forwarded-For` only when the
direct peer is a trusted proxy), 256 per daemon, and a slow consumer whose
output buffer exceeds 4 MiB is dropped. A WebSocket `Origin` header must match
the instance origin or one of `ALOHASOCIAL_MASTODON_STREAM_ALLOWED_ORIGINS`.

SSE connections close after at most 25 seconds; clients reconnect with the
last `id` they received as `Last-Event-ID`:

```http
Last-Event-ID: 0123456789abcdef01234567
```

An unknown or expired cursor returns `410 cursor_expired`; reconnect without
a cursor and resync from the REST timeline. Cursors must be 24 lowercase
hexadecimal characters. Unsupported channels return `422`, malformed cursors
return `400`, missing list ownership `404`, missing scope `403`, and missing
or expired OAuth authorization `401`.

Remote direct messages are not supported on `direct` or `conversation`; see
the Core [streaming ADR](https://github.com/SchBenedikt/core/blob/main/docs/adr/0012-mastodon-streaming.md).
