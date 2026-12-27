# Standalone frontend UI/UX audit

Status: phase one refreshes the signed-in `/app`, PHP authentication/setup and
account pages, and the standalone `/admin` console as one server product. It
establishes a shared visual language; route-by-route interaction and
accessibility audits are still follow-up work.

## Architecture reviewed

- `ui/src/main.ts` imports the vendored shared UI, structural tokens, legacy
  layout/brand layers, administration styles, then `aloha.css` and the guest
  layer. `@alohasocial/ui` and its `HostBridge` remain the host-neutral
  component/API boundary; neither is forked or rewritten here.
- `tokens.css` now owns structural scales (spacing, type, motion, focus and
  stacking). `aloha.css` remains the final palette and visual layer. The older
  `style.css`, `brand.css`, `modern.css`, `design.css`, `system.css` and
  `admin.css` still contain component layout and behavior; deleting them in a
  palette pass would risk breaking dialogs, mobile navigation and host
  integrations. Duplicate direct-message bubble rules were moved into the
  final layer and removed from `modern.css` rather than kept as competing
  overrides.
- `/app` is a Vue single-page application. PHP owns login/session and public
  pages; the authenticated client uses the existing same-origin APIs and
  route contracts. No federation or authorization behavior was changed.
- PHP host pages use `public/host.css`; `/admin` layers its console-specific
  rules on the same tokens. The standard PHP page CSP now permits styles only
  from the instance origin, and the standalone console continues to use its
  existing same-origin script policy.

## Baseline findings

The before-state was captured by the pre-existing Playwright baselines for the
login page, profile feed, composer, settings and admin overview. Those images
showed a narrow, floating three-column shell; repeated rounded surfaces in
settings and administration; and a horizontally scrolling administration tab
strip. The signed-in right rail also included public instance and Kokua promo
blocks. The direct-message bubble styling was duplicated across layers.

The audit added route-level captures for the wider app and the twelve admin
sections in both light and dark themes. These new routes did not have
pre-redesign screenshots, so their images are after-state references rather
than before/after pairs. They live beside the visual tests in
`e2e/tests/visual.spec.ts-snapshots/`.

## Implemented in this pass

- The desktop shell now has a wider, centered 720 px reading column and a flat
  main surface. The admin route uses a two-column, full-width shell and omits
  the right rail; the mobile bottom navigation and the existing 900 px layout
  breakpoint remain in place.
- Signed-in users no longer see the public instance-statistics and Kokua promo
  cards. Explore sections, settings sections and the admin checklist/stat
  surfaces use open rows and dividers instead of stacks of rounded cards.
- Admin navigation uses a wrapping grid with an underline active state instead
  of a clipped horizontal tab strip. Message bubbles have a consistent width,
  alignment and surface treatment in the final stylesheet layer.
- Added four-pixel spacing steps through 48 px, motion/focus tokens and semantic
  z-index tokens; the sidebar, mobile header and bottom navigation consume the
  corresponding layer tokens. Public Sans remains the UI face, with Fredoka for
  the brand and IBM Plex Mono for technical values. Reduced-motion handling
  remains enabled.
- The signed-in shell now loads saved preferences before marking the session
  ready. This prevents the first timeline request from ignoring the user's
  grouped-conversation preference. The regression test verifies both the
  persisted setting and the first request query.
- Unread-feed labels use the stronger brand color to meet text contrast
  requirements. Existing authentication, CSRF, route, media and federation
  behavior is preserved.
- Extracted the PHP shell's inline styles into a shared responsive host
  stylesheet, with the same palette and bundled typefaces as `/app`. Login and
  signup now share an editorial introduction, while password/setup pages keep a
  compact form layout.
- Reworked the signed-in account overview and standalone `/admin` console to
  use the shared design tokens, clearer hierarchy and responsive navigation.
  Authentication actions, CSRF fields and server-owned admin APIs remain intact.
- Added visual baselines for signup, account overview and standalone admin, plus
  a 390 px overflow check for the admin console.

## Verification and screenshots

- `cd ui && npm run typecheck` passed.
- `cd ui && npm test` passed: 89 tests, including CSS palette/contrast and
  stylesheet-budget checks.
- `cd e2e && npm test` passed: 63 passed, 5 skipped, 0 failed. The skipped
  checks include environment-dependent TLS proxy tests. Playwright covers the
  app route catalog, all twelve admin sections, reduced motion and responsive
  widths 360, 390, 768, 1024, 1440 and 1920 px; the admin shell is checked at
  390, 768, 1024, 1440 and 1920 px.
- Light/dark screenshots are stored as Playwright baselines in
  `e2e/tests/visual.spec.ts-snapshots/`. Existing baseline images were updated;
  newly added route images are not pre-redesign comparisons.
- Screenshot-only normalization hides timestamps, counters and test-database
  media rows while preserving their layout space; real media interactions
  remain covered by the dedicated media E2E tests.
- `cd ui && npm run build` rebuilt the tracked `public/ui` assets. The output
  measured 346.56 kB CSS and 813.79 kB JavaScript; the previous build was
  345.84 kB CSS and 813.64 kB JavaScript. This pass did not improve bundle size
  or measure runtime Web Vitals. Vite still warns about font URLs resolved at
  runtime and the main chunk exceeding its 500 kB advisory threshold.

## Remaining work

This phase provides a consistent redesign across the app and host-owned pages,
but it does not yet give every profile, search, conversation, notification,
collection, list, composer, media viewer, moderation workflow or password/MFA
state a dedicated interaction and information-hierarchy review. There has been
no manual screen-reader/keyboard audit of every workflow, no 200% zoom review,
no slow-network/performance measurement, and no separate before-image set for
each newly captured route. These remain follow-up work rather than being
claimed as complete.