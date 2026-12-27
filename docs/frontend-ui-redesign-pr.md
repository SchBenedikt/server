# PR description: Aloha Social frontend redesign — phase one

## Summary

This PR is the first broad phase of the Aloha Social redesign. It unifies the
signed-in `/app`, PHP authentication/account pages and standalone `/admin`
console under one editorial visual language while preserving Vue, HostBridge,
API, authentication and federation contracts. It establishes a system-wide
foundation; dedicated interaction and accessibility audits for every secondary
workflow remain future work.

## Changes

- Widen and flatten the desktop shell, give admin routes a full-width work area
  and remove public instance/Kokua promo cards from signed-in sessions.
- Replace repeated Explore/settings/admin card stacks with open sections and
  dividers; make the twelve-section admin nav wrap with a clear active state.
- Consolidate direct-message bubble rules into the final Aloha visual layer;
  add structural spacing, focus, motion and z-index tokens.
- Load saved preferences before exposing the signed-in view, fixing the first
  home-feed request when grouped conversations are enabled. Darken unread-feed
  text to the strong brand color for better contrast.
- Add light/dark route snapshots, all admin sections, inbox/media layouts and
  responsive checks; dynamic media rows are normalized only in screenshot
  capture. Rebuild the committed `public/ui` bundle.
- Extract PHP shell styles into `public/host.css`, share the app palette and
  typefaces with signup, login, account overview and setup pages, and restyle the
  standalone admin console. Tighten the PHP page CSP to same-origin styles.
- Add signup, account-overview and standalone-admin screenshots, plus mobile
  overflow coverage, without changing authentication or admin API behavior.

## Verification

- `cd ui && npm run typecheck`
- `cd ui && npm test` — 89 tests passed.
- `cd ui && npm run build`
- `cd e2e && npm test` — 63 passed, 5 skipped, 0 failed.
- Visual coverage includes 360, 390, 768, 1024, 1440 and 1920 px, reduced
  motion, light/dark appearance and the admin route catalog.

## Review notes and remaining work

- The route screenshots are committed under
  `e2e/tests/visual.spec.ts-snapshots/`. Only the pre-existing login/feed/
  composer/settings/admin baselines provide true before/after pairs; newly
  covered routes have after-state images only.
- The broader task is not complete: secondary views and workflows still need
  their own component-level review, full keyboard/screen-reader and zoom testing.
  No runtime Web Vitals or slow-network benchmark was run. The build remains
  near 814 kB for its main JavaScript chunk and Vite continues to report runtime
  font URL and chunk-size warnings; see `docs/frontend-ui-audit.md`.