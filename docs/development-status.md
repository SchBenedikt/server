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
- The latest implementation checkpoint before this status-only commit is
  `16d74d1`.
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
  its local federation and user-journey smokes passed. The original hosted
  #512 head enabled the federation-smoke skip and was not full delivery proof.
- UI typecheck, 90 tests and production build passed. Build still reports six
  font URLs unresolved until runtime and an 814 kB main-chunk advisory.
- Fresh SQLite E2E run: 66 passed, 5 skipped; the skipped set includes TLS-proxy
  journeys. Responsive and accessibility checks passed.
- The earlier #512 PostgreSQL E2E failure was a test-ordering race: the test
  switched tabs before the delayed request was held. Commit `16d74d1` waits for
  the held request; the new config, PHPUnit, SQLite and PostgreSQL CI jobs all
  pass. Local PHP lacks `pdo_pgsql`, so PostgreSQL validation comes from CI.
- Core PR #391 `composer check`: lint, boundaries, attribution, links, parity,
  PHPStan and 4,181 PHPUnit tests (65,084 assertions) passed.
- Core #134's hosted interop run [#50620028096](https://github.com/SchBenedikt/server/actions/runs/50620028096)
  passed against pinned Mastodon 4.3.23 with peer-state assertions for supported
  ActivityPub flows.
- The production image passed `/readyz`, rejected an unauthenticated WebSocket
  upgrade, delivered an authenticated live event through Apache, and passed the
  user-journey smoke.
- The unskipped two-instance federation smoke completed over public IPv6 with
  signed Follow/Accept/Create, Reply/Delete, Like, Edit and Boost round trips.
- Server PR #512 removes `ALOHASOCIAL_SMOKE_ALLOW_SKIP`. An explicit local
  no-skip smoke passed over public IPv6; the hosted-runner rerun after this push
  is pending.
- No real third-party Mastodon streaming client or TLS-proxy journey was run
  locally. The Core #134 peer-server run does not establish streaming-client
  parity or satisfy the broader production-image #198 journey.

## Open priorities and next work

- Server #200 remains an open P0 release-tracking issue, not a single confirmed
  P0 defect. Its closed linked items were reconciled in the issue body: Core
  #175/#135/#144/#177/#187/#206 and Server #179/#180/#184/#187. Core #30/#159
  are also closed; Core #134 has real Mastodon peer evidence in run #50620028096.
- #200's stronger release gates #198 (full production-image journeys), restore
  drill, and version/image/peer evidence remain open; the narrower Core #134
  peer run does not satisfy those separate gates.
- Server #178 remains open for streaming interoperability evidence. Server PR
  #513 adds `public:remote` and `hashtag:local` with verified-origin/audience
  filters, backed by Core PR #391. The missing proof is a real third-party
  Mastodon WebSocket client and channel lifecycle; avoid duplicating the
  existing SSE/WebSocket transport, durable broker, scope checks, backpressure
  or reconnect implementation.
- Server #198 remains open for production-image end-to-end coverage, including
  actual remote-peer state. It is not satisfied by route coverage or local
  two-instance smoke tests alone.
- The requested whole-product redesign and Core/Fediverse integration are
  ongoing; PR #512 is one reviewed increment, not a completion claim for #200,
  #178 or #198.