# Aloha Social ecosystem development status

Updated: 2026-12-28

## Architecture and repository state

- `server` is the standalone PHP host; it owns accounts, authentication, PDO
  persistence, migrations, operations, the Mastodon OAuth server and the SSE /
  WebSocket transports.
- `core` contains shared social behavior, API contracts and host-neutral
  platform ports. The server dependency is pinned to Core commit
  `c01c4b84` (`fix(db): take the SQLite write lock up front in transactions`).
- The Core checkout is clean on `feat/mastodon-origin-streams` at `6791f22d`;
  Core PR [#391](https://github.com/SchBenedikt/core/pull/391) is open. Core
  `main` remains at `c01c4b84` until that PR merges.
- Server PR [#512](https://github.com/SchBenedikt/server/pull/512) is open from
  `feat/comprehensive-ui-redesign`; it has not been merged or deployed.
- Server PR [#513](https://github.com/SchBenedikt/server/pull/513) adds
  origin-partitioned Mastodon streaming and depends on Core PR #391. PR #512's
  own lockfile still uses Core `c01c4b84`.
- `.dockerignore` excludes local `.claude/` and `.junie/` metadata from image
  build contexts; their contents remain untouched.
- The untracked `.claude/` worktree material is local environment state and must
  remain untouched and excluded from commits.

## Completed checkpoint

- Reworked the signed-out desktop landing page and aligned the authenticated
  app, login/signup, host pages and standalone admin with the editorial Aloha
  design direction.
- Established shared light/dark corner-radius steps of 4, 8, 12, 16 and 20
  pixels plus a pill token across the active app, guest, host and admin visual
  layers.
- Mastodon OAuth consent uses the shared host layout, escapes client/redirect/
  scope data and applies the same-origin CSP without `unsafe-inline`.
- Added visual baselines and made the persistent E2E fixtures less dependent on
  mutations to shared Alice/Bob accounts.

## Verification evidence

- Server PR #512's `composer test`: 882 tests, 10,219 assertions, 6 skipped.
- Server PR #513's `composer check`: 884 tests, 10,239 assertions, 6 skipped;
  federation and user-journey smoke tests passed. Its GitHub test, SQLite and
  PostgreSQL jobs all pass.
- UI typecheck, 90 tests and production build passed. Build still reports six
  font URLs unresolved until runtime and an 814 kB main-chunk advisory.
- Fresh SQLite E2E run: 66 passed, 5 skipped; the skipped set includes TLS-proxy
  journeys. Responsive and accessibility checks passed.
- The published #512 GitHub run had one PostgreSQL E2E failure in rapid tab
  switching: the test clicked away before confirming that its delayed response
  was held. The local test now waits for the held request before switching;
  the post-push test, SQLite and PostgreSQL jobs are still pending. Local PHP
  lacks `pdo_pgsql`, so this specific driver path was not reproduced locally.
- Core PR #391 `composer check`: lint, boundaries, attribution, links, parity,
  PHPStan and 4,181 PHPUnit tests (65,084 assertions) passed.
- The production image passed `/readyz`, rejected an unauthenticated WebSocket
  upgrade, delivered an authenticated live event through Apache, and passed the
  user-journey smoke.
- No real third-party Mastodon client/peer or TLS-proxy journey was run locally;
  the Node WebSocket smoke is not evidence of full client interoperability.

## Open priorities and next work

- Server #200 is an open P0 release-tracking issue, not a single confirmed P0
  defect. Several checkboxes are stale: Core #175, #135, #144, #134, #30 and
  #159 are closed in the current GitHub state. Re-check the remaining gates
  before claiming release readiness.
- Server #178 remains open for streaming interoperability evidence. Server PR
  #513 adds `public:remote` and `hashtag:local` with verified-origin/audience
  filters, backed by Core PR #391. The missing proof is real third-party
  client/peer behavior; avoid duplicating the existing SSE/WebSocket transport,
  durable broker, scope checks, backpressure or reconnect implementation.
- Server #198 remains open for production-image end-to-end coverage, including
  actual remote-peer state. It is not satisfied by route coverage or local
  two-instance smoke tests alone.
- The requested whole-product redesign and Core/Fediverse integration are
  ongoing; PR #512 is one reviewed increment, not a completion claim for #200,
  #178 or #198.