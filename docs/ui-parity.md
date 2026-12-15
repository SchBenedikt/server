# Standalone UI parity matrix (#7)

Feature comparison between the shared `@alohasocial/ui` package (vendored
`vendor/alohasocial/core/ui`) and the standalone `ui/` app, used to decide
what may move into the shared package and what must stay host-owned.

The standalone app already mounts the shared package: `ui/src/main.ts`
installs `createAlohaUi`, `ui/src/bridge.ts` implements `HostBridge`, and
`PostCard.vue`/`ComposerModal.vue` call `useHostBridge()` for the pieces
the shared contract covers.

## Adoption status (2026-12-14)

Adopted from `@alohasocial/ui`: the `HostBridge` contract and types
(`ui/src/bridge.ts`, `ui/src/lib/api.ts`, `ui/src/lib/admin.ts`), the
`createAlohaUi` plugin and `useHostBridge()` (`ui/src/main.ts`,
`ui/src/App.vue`, `ui/src/components/PostCard.vue`,
`ui/src/components/ComposerModal.vue`), the shared error shapes, and
`style.css`.

Deliberately **not** adopted: every shared component (`PostCard`,
`PostComposer`, `PublicTimeline`, `PostDetail`, `ActorHeader`,
`NotificationList`), every shared composable (`usePublicTimeline`,
`usePostDetail`, `useActorProfile`, `useNotifications`, `useComposer`,
`useCapabilities`) and the shared `CoreApi` client. Those form the
portable read-only/write slice for the Nextcloud host and the core demo
screens; each standalone surface below is a strict superset that needs
projections the shared types deliberately do not carry (Mastodon-surface
account/status embeds, sender requests, conversation controls, live
updates, feed markers). Adopting a composable here would mean switching
a view to the minimal core projections and losing product features, so
the shared screens stay Nextcloud/demo-only by decision, not by neglect.

## Post card

| Capability | Shared `PostCard.vue` | Standalone `PostCard.vue` |
| --- | --- | --- |
| Author, timestamp, content | yes | yes (+ handle link, relative time, edited marker) |
| Content warning | `<details>` fold | fold + label, quote-embed CW |
| Attachments | plain `<img>` list | `MediaGrid`: lightbox, alt badge, video/audio, aspect-ratio placeholder |
| Poll | read-only option counts | interactive voting, multiple/hide-totals/expiry |
| Actions (like/boost/reply/bookmark/report/share/link) | none | full set with optimistic state, rollback, toasts |
| Quotes / boosts / remote posts | none | quote embed, boost attribution, remote engagement |
| AT Protocol mirror status | none | mirror pending/failed + retry |
| Count display | none | authoritative counts with unknown-total honesty |

Verdict: **keep standalone**. The shared card is intentionally read-only;
standalone interactions, media and federation states are host-surface
features the shared contract does not model yet. Candidates to upstream:
`MediaGrid` semantics and the content-warning fold pattern.

## Composer

| Capability | Shared `PostComposer.vue` | Standalone `ComposerModal.vue` |
| --- | --- | --- |
| Text, visibility, CW | yes | yes (+ followers visibility, reply context, remote parents) |
| Submit | emits `created` | drafts (account-scoped, failure-safe), scheduling, polls (options/multiple/hide-totals/expiry), attachments with alt text and reorder, mention/tag autocomplete, preview |
| Reply/quote rules | none | reply target resolution, remote reply routing, quote grants |

Verdict: **keep standalone**. Draft persistence, scheduling and poll/attachment
editing are far beyond the shared composer; upstreaming would need new
HostBridge capabilities first.

## Timelines

| Capability | Shared `PublicTimeline.vue` | Standalone `TimelineFeed.vue` |
| --- | --- | --- |
| Public page + load-more | yes | seven feed kinds (home/for-you/trending/public/federated/tag/followed) |
| Pagination | simple limit | cursor pages, empty-continuation, dedup by canonical id |
| Live updates | none | 15s cursor poll, pending-new banner, edits/deletes/engagement, visibility catch-up |
| Scroll | none | anchor preservation on refresh, IntersectionObserver prefetch |
| States | loading/error/retry | skeleton, inline + panel errors with request ids, interests chip |

Verdict: **keep standalone**. The shared timeline covers the anonymous
public slice only; standalone feeds are viewer-scoped and live.
`usePublicTimeline` targets the shared `Post`/`PostCard` types, which the
standalone feed does not render.

## Notifications

| Capability | Shared `NotificationList.vue` | Standalone `NotificationsView.vue` |
| --- | --- | --- |
| List, pagination, actor/post links | yes | yes (+ type icons/tones, grouping, sender requests accept/dismiss, per-conversation mute, dismiss/clear-all, unread badge) |

Verdict: **keep standalone**; shared list is a subset. Sender-policy and
conversation controls are host/community features. The shared
`Notification` type carries no account/status projection, so the
standalone reads the Mastodon surface for actor names, avatars and post
previews; `useNotifications` would regress those.

## API client

| | Shared `core-api.ts` + composables | Standalone `ui/src/lib/api.ts` (~4,400 lines) |
| --- | --- | --- |
| Scope | core contract read paths (public timeline, post detail, notifications, composer create) | full host surface: auth, preferences, drafts, scheduled posts, collections, starter packs, stories, memories, archives, filters, lists, mutes/blocks, follow requests, admin, AT Protocol identity, reports, import/export, live updates |

Verdict: **keep standalone** for the host surface; the shared client is the
portable subset. No duplication to remove — the standalone client implements
routes the shared package deliberately does not carry.

## Other duplicated-surface check

- `ActorHeader` (shared) vs standalone profile header: standalone profile is
  a full member surface (stats as real buttons, follow/edit actions,
  collections, pins); shared header is the minimal read-only variant used by
  the core demo screens. Keep both.
- `PostDetail`/`usePostDetail` (shared) vs `PostView.vue`: standalone detail
  adds reply composer, ancestors/descendants threading, live updates and
  interaction state. Keep.

## Conclusion

Every duplicated screen is a strict superset on the standalone side; the
shared components cover the portable read-only slice for the Nextcloud host.
There is currently **no standalone component that is a pure duplicate** —
removal candidates do not exist. Future consolidation should move *new*
portable behaviour (media grid semantics, CW fold, count honesty) into core
first, per ADR 0005, rather than porting the standalone implementations
downward.
