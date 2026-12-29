# Release gate

Issue #198 asks for an end-to-end release gate over the essential user
journeys — evidence that the product works, not just that routes exist.
This page is the capability matrix: what the gate covers today, where it
runs, and — just as important — what it does **not** yet prove.

## What runs where

| Layer | Command / job | When it runs |
| --- | --- | --- |
| Unit + integration | `composer test` (`vendor/bin/phpunit`) | every PR and push to `main` (CI `test` job) |
| Federation smoke | `composer smoke:federation` | inside `composer check` in CI; requires a globally routable runner address for signed HTTP delivery, and fails rather than reporting a skipped pass |
| User-journey smoke | `composer smoke:user-journey` | CI `test` job on SQLite **and** on PostgreSQL (`ALOHASOCIAL_SMOKE_DB_DSN`) |
| Browser journeys | `cd e2e && npm test` | CI `e2e` job, matrix `sqlite` × `postgres` |
| Mobile journeys | `mobile` Playwright project (`mobile.spec.ts` + `mobile-journeys.spec.ts` at 390×844) | inside the browser journeys run above, both DB legs and the production-image leg |
| TLS-terminated proxy | `e2e/scripts/tls-serve.mjs` + `tls` Playwright project | CI `e2e` job, SQLite leg: disposable instance behind a self-signed TLS proxy, `ignoreHTTPSErrors` |
| Failure canary | `E2E_GATE_CANARY=1 npx playwright test gate-canary` | CI `e2e` job, must exit non-zero |
| Production image | `docker compose build` + `user-journey-smoke.php` inside the container **and** the full Playwright suite against `http://127.0.0.1:3000` (the shipped Apache/PHP image, seeded with the same alice/bob/admin fixtures; `docker-compose.e2e.yml` only adds the shared log-mail mount) | `compose-smoke` workflow on `main` pushes and `workflow_dispatch`, not on PRs |
| Real Mastodon interop | `bin/mastodon-interop.php` against pinned Mastodon v4.3.23 (PostgreSQL + Redis + Caddy TLS, hosts mapped to `100.128.0.10`) | `interop` workflow on relevant backend/federation PRs, `main` pushes, weekly schedule and `workflow_dispatch` |

The disposable instance sets `ALOHASOCIAL_DISABLE_RATE_LIMITS=1`: every spec
shares the same alice/bob/admin accounts, so the declared per-account budgets
would make spec order matter. Rate-limit enforcement itself stays covered by
the PHP suite (`RateLimitTest`, route budget tests); no e2e spec asserts a
`429`.

## Journey coverage matrix

| Journey | Evidence |
| --- | --- |
| Setup wizard | `e2e/tests/setup.spec.ts` (fresh instance, one-time token) |
| Login / sign-out | `e2e/tests/smoke.spec.ts`, `release-gate.spec.ts`, `sessions.spec.ts`, `bin/user-journey-smoke.php` |
| Profile edit | `release-gate.spec.ts`, `bin/user-journey-smoke.php`, `ProfileUpdate` PHP tests |
| Local post (composer UI) | `release-gate.spec.ts`, `bin/user-journey-smoke.php` |
| Media upload + attachment | `release-gate.spec.ts`, `e2e/tests/media.spec.ts`, `MediaTest` |
| Follow | `social-journey.spec.ts`, `release-gate.spec.ts`, federation smoke (cross-host) |
| Discovery / search | `release-gate.spec.ts` (`/api/v1/search`), `user-journey-smoke.php`, `e2e/tests/shorts.spec.ts` media discovery |
| Like / Reply / Boost (local) | `social-journey.spec.ts`, `release-gate.spec.ts`, `user-journey-smoke.php` |
| Like / Reply / Boost (remote, second local host) | `bin/federation-smoke.php` — signed delivery both directions, worker ticks, visible state on the peer asserted |
| Real Mastodon federation flows | `bin/mastodon-interop.php` — Follow/Accept both ways, Create, reply, Like/Undo, Announce/Undo, Update and Delete delivery, plus inbound Mastodon reply/favourite/boost notifications, all asserted through Mastodon's API |
| Delete (local + remote propagation) | `release-gate.spec.ts`, `user-journey-smoke.php`, federation smoke (remote delete tombstones the peer copy) |
| Notifications | `social-journey.spec.ts`, `release-gate.spec.ts` (polled until the rows exist), `user-journey-smoke.php` |
| Settings / preferences | `release-gate.spec.ts`, `domain-hides.spec.ts`, `composer-preferences.spec.ts`, `user-journey-smoke.php` |
| Worker queue health | `release-gate.spec.ts` polls `/readyz` until `pending === 0` and `dead === 0`; `WorkerTest` runs the real worker, proves the process lock skips overlaps, stops it with `SIGTERM` and drains a queued job in a fresh process |
| Streaming WebSocket client | `compose-smoke` runs `e2e/scripts/stream-smoke.mjs` (Node's standard WebSocket client) against the shipped image and receives a live `update` event through the Apache upgrade |
| Accessibility / overflow | `a11y.spec.ts`, `smoke.spec.ts` (320 px overflow check), `mobile` Playwright project (`mobile.spec.ts`) |

## Environment matrix

| Dimension | Status |
| --- | --- |
| SQLite | covered — e2e matrix leg, phpunit, both smokes |
| PostgreSQL | covered — e2e matrix leg (`postgres:17` service), `Postgres*Test`s, user-journey smoke on PG |
| Desktop viewport | covered — `chromium` project runs the full suite |
| Mobile viewport | covered for key journeys — `mobile` project runs `mobile.spec.ts` (login, shell, overflow) and `mobile-journeys.spec.ts` (bottom-nav routing, FAB compose, follow/like fan-out to notifications, settings sheet, sign-out) at 390×844 on both DB legs and the production image. The full suite remains desktop-only; the phone-width axe sweep is still pending the topbar accessible-name fix |
| Encoded URI paths | partial — ids are `encodeURIComponent`-ed on reads/writes in the journey specs and `rawurlencode`-d remote-post reads in the federation smoke; there is no dedicated percent-encoding edge-case spec |
| Proxy / TLS termination | covered — `tests/TrustedProxyHttpTest.php` boots real `php -S` instances and proves `X-Forwarded-For` is honored only from `ALOHASOCIAL_TRUSTED_PROXIES` peers; the compose leg runs the whole browser suite through the shipped Apache vhost including `AllowEncodedSlashes NoDecode`; and the `tls` Playwright project runs sign-in/post/like/logout through a real TLS-terminating proxy (`e2e/scripts/tls-serve.mjs`, self-signed cert, `X-Forwarded-Proto: https`) on the SQLite CI leg |
| Real Mastodon peer | covered on backend/federation PRs, `main`, schedule and dispatch by the `interop` workflow against pinned Mastodon v4.3.23 (public flows: Follow/Accept, Create, reply, Like, Announce, Update, Delete, inbound reply/favourite/boost); private/restricted cases stay in core and two-host tests |

## Failure evidence and hygiene

- Playwright keeps `trace: 'retain-on-failure'`; on failure CI uploads
  `playwright-report-*` and `playwright-test-results-*` (7-day retention).
- `scripts/release-context.mjs` writes `test-results/release-context.json`
  with the server git SHA/ref, the pinned `alohasocial/core` commit from
  `composer.lock`, PHP/Node/Playwright versions and the database driver —
  uploaded as `e2e-release-context-*` on every run, pass or fail.
- Artifacts are sanitized by construction: the instance is disposable, the
  only credentials are the published fixture passwords, and traces retain
  only on failure. The context file records driver names, never DSNs,
  hosts or secrets.
- Retries are bounded: `retries: 1` on CI, `workers: 1`, per-test and
  per-suite timeouts; every cross-service wait uses `expect.poll` or an
  explicit health/state loop — no fixed `sleep` calls in the specs.

## The canary

`e2e/tests/gate-canary.spec.ts` is skipped unless `E2E_GATE_CANARY=1`. The
CI step runs it alone and *requires* a non-zero Playwright exit: the spec
injects a 500 on `POST /api/v1/posts` and then asserts the creation
succeeds, so a gate that stopped propagating API errors would go green and
fail the build. It runs before the journey suite because each Playwright
invocation cleans `test-results`.

## Known gaps (honest list)

- **Real Mastodon peer**: the `interop` workflow runs `bin/mastodon-interop.php`
  against a pinned Mastodon v4.3.23 container on PRs that touch backend or
  federation code, `main` pushes, a weekly schedule and dispatch. It covers
  public federation flows with one Mastodon
  account; private/follower-only/blocked matrix cases live in the core and
  two-local-host tests, and other implementations (Pixelfed, Misskey) and
  third-party client binaries (Elk, Phanpy, Pinafore) are not booted. This
  is evidence for Mastodon interop, not a claim of full compatibility with
  every fediverse peer or client.
- **TLS termination** is covered by a local self-signed proxy leg on the
  SQLite CI job (`tls` project). What remains uncovered is a *production*
  TLS path — real certificates, HSTS, a specific reverse proxy (Caddy,
  nginx, a load balancer) — which stays deployment-specific; the app only
  sees `X-Forwarded-Proto`/peer headers, and those seams are covered by
  `TrustedProxyHttpTest` and the proxy leg.
- **Mobile coverage** is `mobile.spec.ts` + `mobile-journeys.spec.ts`, not
  the full journey list; the phone-width axe sweep is pending the topbar
  accessible-name fix.
- **Encoded URI edge cases** are exercised incidentally, not exhaustively —
  though the compose leg now covers the Apache `AllowEncodedSlashes NoDecode`
  path the `php -S` harness cannot reproduce.
- The production-image journeys (PHP smoke + full Playwright suite) run on
  `main`/dispatch only; PRs gate on the `php -S` harness, which is the same
  front controller but not the shipped image.
