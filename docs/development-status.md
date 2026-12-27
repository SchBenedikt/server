# Aloha Social ecosystem development status

Updated: 2026-12-27

## Architecture and repository state

- `server` is the standalone PHP host; it owns accounts, authentication, PDO
  persistence, migrations, operations, the Mastodon OAuth server and the SSE /
  WebSocket transports.
- `core` contains shared social behavior, API contracts and host-neutral
  platform ports. The server dependency is pinned to Core commit
  `c01c4b84` (`fix(db): take the SQLite write lock up front in transactions`).
- The Core checkout is clean on `main` and matches `origin/main`. No Core code
  changed in the current server PR.
- Server PR [#512](https://github.com/SchBenedikt/server/pull/512) is open from
  `feat/comprehensive-ui-redesign`; it has not been merged or deployed.
- The untracked `.claude/` worktree material is local environment state and must
  remain untouched and excluded from commits.

## Completed checkpoint

- Reworked the signed-out desktop landing page and aligned the authenticated
  app, login/signup, host pages and standalone admin with the editorial Aloha
  design direction.
- Established shared light/dark corner-radius steps of 4, 8, 12 and 16 pixels
  across the active app, guest, host and admin visual layers.
- Replaced the inline Mastodon OAuth consent HTML with an escaped host view,
  shared layout, visible redirect/scope details and the normal same-origin CSP.
- Added visual baselines and made the persistent E2E fixtures less dependent on
  mutations to shared Alice/Bob accounts.

## Verification evidence

- Server `composer test`: 882 tests, 10,219 assertions, 6 skipped.
- UI typecheck, 90 tests and production build passed. Build still reports six
  font URLs unresolved until runtime and an 814 kB main-chunk advisory.
- Full E2E run: 66 passed, 5 skipped; the skipped set includes TLS-proxy
  journeys. Responsive and accessibility checks passed.
- Focused streaming suites: 38 tests, 175 assertions passed.
- Pinned Core `composer check`: lint, boundaries, attribution, links, parity,
  PHPStan and 4,178 PHPUnit tests (65,073 assertions) passed.
- No production-image run or real external Mastodon peer/client verification
  was performed; do not infer those results from local transport tests.

## Open priorities and next work

- Server #200 is an open P0 release-tracking issue, not a single confirmed P0
  defect. Several checkboxes are stale: Core #175, #135, #144, #134, #30 and
  #159 are closed in the current GitHub state. Re-check the remaining gates
  before claiming release readiness.
- Server #178 remains open for streaming interoperability evidence. The
  standalone host already has documented SSE and WebSocket transports, a
  durable Core event-broker contract, scope/audience checks, bounded
  connections/backpressure, reconnect cursors and loopback tests. The missing
  proof is real third-party client/peer behavior and remaining channel parity;
  avoid duplicating the existing transport implementation.
- Server #198 remains open for production-image end-to-end coverage, including
  actual remote-peer state. It is not satisfied by route coverage or local
  two-instance smoke tests alone.
- The requested whole-product redesign and Core/Fediverse integration are
  ongoing; PR #512 is one reviewed increment, not a completion claim for #200,
  #178 or #198.