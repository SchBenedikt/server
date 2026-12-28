# Features

The standalone host and the core together provide the social features below. Installation, configuration and operations are in the linked guides.

## Shared UI

The page at `/app` is a small host app that mounts `@alohasocial/ui` through
the standalone `HostBridge` (`src` under `ui/`). The bridge attaches the session
cookie and `X-CSRF-Token`, and the shared screens consume only `/api/v1`.

The desktop shell keeps its navigation in a fixed sidebar: six primary entries,
a composer button and a **More** popover for the library, moderation and
instance pages, so the sidebar never needs to scroll. Below 900 px the shell
becomes a single column with a five-tab bottom bar and the same **More** entries
in a bottom sheet. Touch targets and media layouts adapt to small screens.

```shell
# Only needed after changing the host app. The shared @alohasocial/ui package
# is committed prebuilt under ui/shared-ui/, so no Core Git checkout is needed.
(cd ui && npm ci && npm run build)   # writes public/ui/app.js + app.css
```

The bundled `public/ui/` files are committed, so a deployment only needs the
PHP host and never runs Node. The hosting decision is recorded in
[Frontend hosting](frontend.md).

## Host UI extensions

The shared screens need several things the core's anonymous v1 timeline does not
expose directly. The host adds them as same-origin routes; they are not part of
the core route contract:

| Route | Purpose |
| --- | --- |
| `GET /api/v1/host/interactions?ids=…` | Batched favourite/boost/reply counts and viewer state for local posts and cached remote posts. For a federated post the origin's public counters are added from the engagement cache, so a card shows the real totals instead of this instance's few rows. |
| `POST` / `DELETE /api/v1/posts/{id}/boost` | Add or remove a local boost, or queue an ActivityPub Announce/Undo for a cached remote post. A cached AT Protocol post is reposted in the member's own PDS repository. |
| `POST` / `DELETE /api/v1/posts/{id}/like` | Add or remove a local favourite, or queue an ActivityPub Like/Undo for a cached remote post. A cached AT Protocol post is liked in the member's own PDS repository; without a connected Bluesky or native PDS identity the route answers `409 atproto_account_not_connected`. |
| `GET /api/v1/host/posts?ids=…` | Full post records for batch hydration, including attachments and reply parents. |
| `GET /api/v1/host/lookup?handle=…&cursor=…` | Resolve and page a public Fediverse or Bluesky profile for the profile view. |
| `GET /api/v1/host/remote-post?id=…` | Read one remote post with its parent, replies and engagement counts. The counters are cached for later cards; `bin/worker.php` refreshes them for followed posts (newest first, bounded per tick) so a card never has to fetch the origin itself. Freshness is age-adaptive: the 15-minute base TTL grows up to 8x for posts older than six months, with a deterministic per-object jitter so refreshes do not herd. Cards the reader is looking at are queued ahead of that scan, so visible counters stay fresh without remote I/O on the request path. |
| `GET /api/v1/host/updates?since=…` | Cheap change cursor for an open page: ids of posts the viewer may see that appeared or were deleted since the given timestamp, limited to the last 30 minutes. It also carries origin counter refreshes for followed posts, so an open card updates likes, boosts and replies without a reload. |
| `GET /api/v1/host/remote-connections?handle=…&type=followers\|following&cursor=…` | Page a remote profile's public followers or following list. |
| `GET /api/v1/host/remote-engagement?id=…&type=likes\|reposts&cursor=…` | Page the public likes or boosts of one remote post. |
| `GET /api/v1/host/search?q=…&type=all\|accounts\|posts&network=all\|activitypub\|bluesky&cursor=…` | Cross-network search across the Fediverse and Bluesky. |
| `GET /api/v1/host/federated?limit=…&before=…&before_id=…&tag=…` | Page the federated timeline: every public post this instance received from another server, newest first, including boosts and the origin's cached counters. `tag` narrows it to one hashtag for a federated hashtag page. |
| `GET /api/v1/host/for-you?limit=…&cursor=…` | Page the signed-in account's ranked public feed, served by the shared core recommendation engine (`for-you-v2`): explicit interests and language preferences first, then freshness, stored engagement and the reader's consented signals and feedback, with author/topic diversity caps. Only verified public top-level posts are candidates; the reader's own posts, muted and blocked authors, content-warning posts and authors who disabled "Profile discoverable" are excluded for every reader. The response carries the core reason mapped back to the feed's wording plus the top interests the host learner still derives from impressions and reactions. The opaque cursor continues the same ranking snapshot for five minutes; refresh the feed after it expires. Accounts that opt out under Settings → "Personalized recommendations" get an empty feed, impressions are dropped, and opting out deletes the stored snapshot, feedback and signal rows. |
| `POST /api/v1/host/for-you/impressions` | Batched "I saw this" report with the milliseconds a post stayed on screen (max 60 per request). The host interest model learns per-author interest from it and the core ranker receives a mirrored impression signal; both writes require behavioral consent, which the host implies unless the reader opted out and the migration backfilled for existing accounts. |
| `GET /api/v1/host/trending?limit=…&cursor=…` | Page the instance-wide ranked public feed using the same snapshot cursor behavior. Authors who disabled "Profile discoverable" never appear here. |
| `GET /api/v1/host/kokua?kind=all\|request\|offer&category=…&state=open\|done` | Read the Kokua mutual-aid board with open/request/offer filters. |
| `POST /api/v1/host/kokua` | Ask for help or offer it. |
| `GET` / `PATCH` / `DELETE /api/v1/host/kokua/{id}` | Read, complete/reopen or remove one Kokua (author only for mutations). |
| `POST` / `DELETE /api/v1/host/kokua/{id}/help` | Offer a hand with an optional note, or withdraw the offer. |
| `GET /api/v1/host/quoted?ids=…` | Resolve the quoted note behind a quote post, local or remote. |
| `GET /api/v1/host/profiles?ids=…` | Batched display names for up to 200 local account ids; the feed primes author names with one request per page instead of a per-card lookup. Without `ids` it returns the capped directory map. |
| `GET /api/v1/host/status` | Coarse liveness probe: whether the background worker checked in within the last 90 seconds. The home feed uses it to distinguish a genuinely quiet timeline from paused federation/import sync. |
| `PATCH /api/v1/host/profile` | Update the display name of the signed-in account. |
| `GET /api/v1/host/sessions` | List the account's live sessions (id hash, device, network hint, current flag). |
| `DELETE /api/v1/host/sessions/{id}` · `POST /api/v1/host/sessions/revoke-others` | Revoke one session or every session except the current one. |
| `GET /api/v1/host/mfa` · `POST /api/v1/host/mfa/totp/begin` · `POST /api/v1/host/mfa/totp/confirm` · `POST /api/v1/host/mfa/totp/disable` | TOTP two-factor status, enrollment, confirmation (returns one-time recovery codes) and code-guarded disable. |
| `POST` / `GET` / `DELETE /api/v1/host/email-change` | Request a verified email change (password required), read the current/pending address, or cancel a pending change. |
| `GET /api/v1/host/bluesky` · `POST /api/v1/host/bluesky/connect` · `POST /api/v1/host/bluesky/oauth` · `DELETE /api/v1/host/bluesky` | Linked Bluesky account status, app-password connect, OAuth connect and disconnect. The status reports the DID, handle, PDS, link time and auth method — never tokens. |
| `GET /api/v1/host/bluesky/diagnostics` | Read-only identity check: re-resolves the stored handle and DID document and reports drift (handle→DID mismatch, moved PDS, unresolvable handle) without touching the credential. |
| `GET` / `POST` / `DELETE /api/v1/host/bluesky/follows` | Read, create or remove the member's Bluesky follow of a subject DID. |
| `POST /api/v1/host/bluesky/publish` · `GET /api/v1/host/bluesky/publication-status` | Publish a local post to the linked Bluesky identity, and read its saved publication/delivery state. |
| `POST` / `DELETE /api/v1/posts/{id}/like` | Idempotent like/unlike for the signed-in account. |

The post menu on your own posts opens the composer in edit mode. Saving sends
the core's `PATCH /api/v1/posts/{id}` with the `revision` the reader loaded;
a concurrent edit answers `409` instead of overwriting it, and the updated
record is broadcast to every open timeline and detail view. Edits can keep or
replace attachments, but cannot widen a post's audience.

All writes require the session cookie and `X-CSRF-Token`. Reads only reveal
posts the viewer may already see; private posts still go through the core's
visibility rules. The implementation lives in `src/Interactions/` and
`FrontController`.

Accounts can enroll a TOTP authenticator (Settings → Two-factor sign-in).
The base32 secret is sealed with the instance key; confirmation issues eight
single-use recovery codes stored only as hashes. While enabled, `/login`
answers the password step with a five-minute pending challenge instead of a
session; `/login/mfa` accepts the current code (one step of clock drift
either side) or a recovery code, capped at five attempts per challenge.
Disabling requires a live code, and re-enrollment is refused while a factor
is enabled so a stolen session cannot strip the protection. Submissions are
rate-limited per address, each challenge dies after five wrong codes, and a
fresh password step supersedes outstanding challenges. The admin overview
reports a health warning while any active admin account lacks two-factor
sign-in.

Settings → Email address moves the account's recovery address through a
verified change: the request requires the account password, reserves the new
address in `account.pending_email`, and mails a single-use 24-hour
confirmation link to it plus an alert to the old address — both through the
durable outbox. The address only switches when the link is consumed; until
then password recovery keeps targeting the verified address, outstanding
reset links are deleted on switch, and a member can cancel the pending
change from Settings. Password resets and account suspension cancel pending
changes so a stale candidate can never complete later. A confirmed change
keeps existing sessions valid — the password-gated request is the
reauthentication step, and the actor ID/handle never changes.

Home offers **For you**, **Trending**, **Following**, **Local** and
**Federated**. Local is the public timeline of this instance; Federated is
every post the instance has received from other servers whose audience is
verified public, read from the remote-post cache so paging makes no peer
request and shows the origin's counters. Followers-only, unlisted and
unknown-audience rows never enter a listing; they stay readable through
direct links for viewers whose follow of the content author permits it,
the same rule `RemotePostAccess` applies everywhere else. Author display names and avatars come from the host's
`social_remote_actor_profile` cache: the worker reads each author's actor
document once with the guarded fetcher, keeps a successful profile for a week
and backs off for six hours after a failure. Until a profile is cached the card
shows the handle derived from the actor URL, so the feed never waits on a peer.
A hashtag page lists the local posts first and then the same tag from the
federated cache, so `#photography` is not limited to what was written here. Opening either view is public; liking and boosting still need an
account. The "Show boosts in the feed" preference under Settings removes
boost entries from the home timeline for every client; the host rewrites the
request with the core `hide_boosts` flag before dispatch.

Ranked feed snapshots are stored for at most 30 minutes and scoped to the
account for **For You** or shared for **Trending**. They contain only post
identifiers and display reasons, and account erasure removes that account's snapshots.

## Account moves

Settings can announce an ActivityPub move to a destination account after that
account lists the current profile as an alias. The owner can inspect the
outbound move status at `GET /api/v1/accounts/me/move` and start it with
`POST /api/v1/accounts/me/move`. The UI requires a second confirmation because
the destination cannot be changed and new posts are blocked once the move is
announced. Follower migration continues through the background worker.

## Notification controls

Settings let each account choose whether events from mutuals, followed accounts,
followers, new accounts and other senders are allowed, held for review or
dropped. Held senders appear at the top of Notifications, where accepting
releases their events and dismissing suppresses them. A notification with a
post can also mute or resume alerts for its whole thread; the posts remain
visible.

## Kokua board

Kokua is the Hawaiian word for help, and the board is deliberately not another
feed. It is a public noticeboard where a signed-in member can ask for practical
help or offer it: a lift, a tool, a skill, company, goods or an extra pair of
hands. Every card has a category, an optional place and an optional date. Other
members can offer a hand with a short note; the author can mark the exchange as
done and reopen it later. Nothing is federated, nothing is scored and there is no
marketplace transaction.

`#/kokua` is linked from the sidebar's discovery menu, the mobile sheet and the
home rail. The board defaults to open requests and offers and can be filtered by
kind, category and completed state. Completed cards stay readable as a record of
help that actually happened.

The tables (`kokua`, `kokua_help`) and indexes are created by host migration
`202611170001`. The service is `src/Community/KokuaBoard.php`; the API is part
of `CommunityApiController`. Authors alone can complete, reopen or delete a
card, and the author cannot offer help on their own request. Offers are
idempotent: a second click updates the note instead of inflating the count.

## Instance pages

Administrators can publish public pages — community rules, terms, a privacy
notice — from **Administration → Pages**. Each page has a slug address
(`rules`, `terms`, `privacy`, …), a title and plain-text body; blank lines
start a new paragraph and markup is never interpreted, so an editor cannot
inject HTML into a public surface. Pages stay invisible until published:
`GET /api/v1/host/pages` lists only published entries and
`GET /api/v1/host/pages/{slug}` returns 404 for drafts and unknown slugs —
an unconfigured instance honestly has no rules text rather than a
fabricated one.

Readers open them at `#/pages/{slug}` and find the published list under
"Instance pages" on `#/about`. Every save and delete is written to the
admin audit log (`page.save` / `page.delete` on the `instance_page`
target). When a page with the slug `rules` is published, its paragraphs are
also projected into the Mastodon `instance/rules` endpoint so compatible
clients show the same text.

The `instance_page` table is created by host migration `202611280030`; the
service is `src/Community/InstancePages.php`.

## Reading, organising and scheduling

The core's Mastodon-compatible API at `/api/mastodon/v1` is enabled by default
in `HostConfig` (`mastodon_api`), and the standalone UI uses it for the features
Mastodon clients expect instead of duplicating federation logic in the host:

Mastodon OAuth clients can also subscribe to the streaming endpoint at
`/api/mastodon/v1/streaming`. WebSocket clients get the subscribe/unsubscribe
protocol served by the dedicated `stream` process; plain GETs stay SSE in the
PHP host. The `public:local`, `public:remote` and `hashtag:local` channels split
public events by origin without weakening the remote-audience check. Supported
channels, scopes, reconnect cursor and lifecycle are
documented in [Mastodon streaming](mastodon-streaming.md). Third-party
Mastodon clients that need remote direct messages remain outside the
compatibility claim.

Browser-based Mastodon clients (Elk, Phanpy, Pinafore and the like) call the
compatibility surface, `POST /api/v1/apps`, `/api/v2/instance` and
`/oauth/token` + `/oauth/revoke` cross-origin. Those routes answer with
`Access-Control-Allow-Origin: *` — never a reflected origin and never
`Allow-Credentials` — and `OPTIONS` preflights on them return 204 without
authentication. The session-authenticated first-party API stays same-origin
only.

`GET /api/v2/instance` aliases the v1 instance document for clients that
probe the v2 path. The compatibility prefix also serves the public instance
sub-resources Mastodon clients read alongside it:
`{prefix}/instance/peers` (domains this instance exchanges content with),
`{prefix}/instance/rules` projects the published `rules` instance page
(each paragraph becomes one rule; empty until configured),
`{prefix}/instance/custom_emojis` (empty — the product has no custom emoji),
and `{prefix}/instance/announcements` (+ `/{id}`) projecting the admin
announcement board into the Mastodon announcement shape. The standard
`{prefix}/announcements` path answers the same list; `/api/v1/announcements`
is rewritten to it. `{prefix}/favourites` lists the caller's favourited
statuses (`read` or `read:favourites`) with cursor pagination; `/api/v1/favourites`
is the standard alias. `/api/v2/search` is rewritten to `{prefix}/search` so
clients using the v2 search path reach the same search handler.

| Screen | Route | What it uses |
| --- | --- | --- |
| Lesezeichen | `#/bookmarks` | `GET /bookmarks`, `POST /statuses/{id}/bookmark` and `/unbookmark`. Bookmark state is also rendered on every post. |
| Suchen | `#/search` | `GET /search` for signed-in local accounts, statuses and hashtags; an exact remote address resolves independently, including when signed out. Lookup failures and rate limits are shown without hiding local results. |
| Listen | `#/lists`, `#/l/<id>` | List CRUD and membership through `/lists`, and the list timeline through `/timelines/list/{id}`. Only local accounts can be members. |
| Stummgeschaltet | `#/muted` | `GET /mutes`, mute/unmute per account. Profiles can mute and unmute directly. |
| Blockiert | `#/blocked` | `GET /api/v1/blocks` and block/unblock per actor URL. Profiles can block and unblock directly. |
| Filter | `#/filters` | Full filter rules through `/api/v1/filters` with action, contexts, keywords and optional expiry. |
| Scheduled posts | `#/scheduled` | `/api/v1/scheduled-posts`; a pending schedule can be re-timed, have its content, warning or poll edited, or be cancelled. |
| Notifications | `#/notifications` | `GET /api/mastodon/v1/notifications` with actor and status previews, plus the core dismiss/clear actions. |

### Starter packs

`#/starter-packs` collects local accounts, fediverse actors and Bluesky
identities into a named, shareable pack. Add a member by local handle,
`@name@server`, actor URL or Bluesky handle/DID; the host resolves and stores
the canonical identity, display name, avatar and — for ActivityPub — the
inbox. **Follow all** then follows each member through the same services as a
single follow: a locked local account receives an ordinary follow request, and
a Bluesky member needs a connected identity. Every signed-in member can read a
pack; only the owner can add or remove members, rename it or delete it.

The pack is a directory, not a second follow graph, so it never widens a
post's audience or bypasses a block. It is stored in `social_starter_pack` and
`social_starter_pack_member`; `GET /api/v1/host/starter-packs` returns own and
discoverable packs, and the `/members` routes manage membership.

The composer can attach a poll (2–4 options, multiple choice, hide totals,
expiry) or schedule a post. Polls are created through
`POST /api/mastodon/v1/statuses` because the neutral create route has no poll
field; poll voting uses `GET /polls/{id}` and `POST /polls/{id}/votes`. A poll
cannot be combined with scheduling, because a schedule stores no poll. First-party
sessions receive the `['*']` scope, so these routes work without a separately
issued bearer token; bearer clients keep their own scopes.

The composer also offers a language picker populated from the instance's
configured `instance.languages` list (Auto is the default). The chosen tag is
sent as `language` on post create/edit, scheduled posts, polls and drafts, and
round-trips through `GET /api/v1/host/drafts` and the local-draft backup.

## Remote profiles and Bluesky

`#/u/<handle>` opens a profile that is not hosted here. The handle may be an
`@user@server` address, a profile URL, a Bluesky handle (`name.bsky.social`) or
a `bsky.app/profile/…` URL. The lookup is outbound and read-only:

- **ActivityPub**: WebFinger resolves the handle, the actor document supplies
  the profile and the actor's public outbox supplies the posts. Local posts
  are dereferenceable both as their `Note` URL and as the `Create` activity
  the outbox advertises; `/.well-known/nodeinfo` completes the public
  discovery surface. An instance that enables authorized fetch answers
  `401`/`403` to an unsigned actor request; for reading, the host then falls
  back to that instance's public Mastodon-compatible API (`can_follow` stays
  `false`).
- **Bluesky**: the unauthenticated public AppView supplies the profile and the
  author feed. Remote profiles remain read-only. A signed-in member can link a
  Bluesky account from Settings through OAuth and opt into publishing
  eligible public top-level posts from the composer. The action is offered
  only while the linked account and instance publishing setting are available.
  A local post is saved first; Bluesky failures are reported separately and
  can be retried from the post menu. That menu reads the saved publication
  state for the linked identity and links a published post back to Bluesky.
  Expired OAuth credentials refresh through
  the account's authorization server; if refresh is refused, reconnect the
  account in Settings. This uses the account's discovered PDS and
  does not require the instance to run its optional native PDS. Local likes
  and reposts remain local until the member opts in from Settings; Settings
  also lets members choose whether those interactions use their hosted or
  linked external identity.

A remote post opens in the same detail view as a local post. The canonical
ActivityPub object id or AT Protocol URI is encoded into `#/p/…`; the host
fetches the post live and shows its parent and replies. Mastodon instances are
read through the public status and context API, other ActivityPub servers
through the object and its `replies` collection, and Bluesky through
`app.bsky.feed.getPostThread`. The view shows like, reply and boost counts
alongside a link to the original. Opening a remote profile's follower or
following count loads that list page by page: the Mastodon API when available,
otherwise the actor's ActivityPub collection, or `app.bsky.graph.getFollowers`
and `getFollows` for Bluesky. Remote profile and post counts are shown exactly
as the origin reports them. Remote profiles, follows and replies remain
read-only; any cached public post supports local likes and boosts. A cached
ActivityPub post uses the local account's ActivityPub identity and queues
signed Like/Undo(Like) and Announce/Undo(Announce) deliveries; a cached AT
Protocol post is liked or reposted as a record in the member's connected
Bluesky or native PDS repository. Replies to an ActivityPub post use
`Create`/`Note` deliveries. A reply stores the remote object as its parent and
is threaded locally; remote engagement totals remain as reported by the
origin.

Every remote document is checked by `FederationTargetGuard` (SSRF, redirects,
DNS) and fetched with a byte limit; remote HTML is converted to plain text
before it reaches Vue, which does not use `v-html` for remote content. Remote
lookup and connections are limited to 30 requests per minute per session or
address, and remote post detail to 60.
The implementation is `src/Federation/` plus the host route in
`FrontController`.

The bundle is committed, so a fresh clone serves `/app` without Node. The
production web server serves `public/`; the PHP built-in server serves the
bundle through the router fallback in `public/index.php`.

## Administration and moderation

Accounts with the `admin` or `moderator` role see an **Administration** entry
in the sidebar and in the profile menu. `/admin` redirects to
`/app#/admin`; the page requires a staff session. Admins reach every
`/api/v1/host/admin/*` route; moderators are limited to the moderation
console — reports (list, assign, resolve, reopen), moderation actions and
reversals, bulk moderation preview/apply, and the read-only domain-block and
domain-allow lists. Settings, accounts, pages,
invitations, audit, federation and bulk blocklist imports answer `403` for
moderators, and a normal account gets `403` everywhere while a signed-out
visitor gets `401`. Every admin mutation (POST/PUT/PATCH/DELETE) is additionally
rate-limited per administrator — 240 requests per hour — answering `429` with
`Retry-After` once exceeded. The interface is host-owned because the core
deliberately has no administration API.

| Section | What it does |
| --- | --- |
| Overview | Account, post, federation, queue, report and storage counters; health checks; worker heartbeat; recent accounts, posts and audit entries. While setup steps remain, a *Getting started* card lists them — worker, migrations, mail, admin two-factor, HTTPS, a published instance page and the federation preflight — each derived live and linked to the section that completes it. |
| Accounts | Create accounts, change display names and roles, reset passwords, revoke sessions, disable and re-enable accounts. |
| Meldungen | Open, resolved and dismissed reports with target preview, reporter, category, assignee and internal note; assign a report to an administrator, reopen a closed case, delete the reported post or disable the reported local account. |
| Moderation | Apply `silence_actor`, `suspend_actor` or `block_domain` actions with a private note and optional publishable comment; reverse any active action; inspect the full action history; list blocked domains; and import a blocklist (one domain per line, `# comment` suffix) through the mandatory dry-run verdict flow. A bulk-action card previews up to 100 actor or domain targets per call — verdicts (`new`, `duplicate`, `invalid`) before anything is written — and only applies on an explicit second request. An allow-list card manages the domain allow list: once at least one domain is listed, the instance accepts federation traffic only from listed domains plus itself; administrators add and remove entries, moderators see the list read-only. A media-block card manages the remote-media block list: media bytes hosted on listed domains are refused at fetch time while federation to them continues; administrators write, moderators read. |
| Federation | Peer domains, cached remote posts and actors, follower/following totals, active blocks and the most recent remote posts. |
| Warteschlange | Pending, running and dead jobs with payload inspection, single retry/delete, retry-all, purge of old dead jobs and an immediate worker run. |
| Instance | Effective identity, versions, feature flags, limits, paths, configuration checks and operator warnings. |
| Invitations | Issue registration codes with a use cap, optional expiry and note; the plaintext code is shown once and only its hash is stored. A redeemed code satisfies closed registration and the approval queue; codes can be revoked at any time. |
| Protokoll | Every administrative mutation with actor, action, target, details and time. |

Every signed-in reader can report a post from its action bar or a profile from
its header. A report stores the reporter, target, category, an optional comment
and the target snapshot. The accepted categories default to `spam`, `abuse`,
`harassment`, `misinformation` and `other`; an operator replaces the whole list
with `ALOHASOCIAL_REPORT_CATEGORIES` (see *Configuration*), and the report
dialog asks `GET /api/v1/host/reports/categories` which slugs are enabled. Remote posts and profiles may be reported by canonical URL, `at://`
or `did:` even before they are cached; the moderation view marks them as
`remote` and links to the origin. Duplicate open reports from the same reporter
for the same target answer `409`. Reporters see their own reports through
`GET /api/v1/host/reports/mine` — safe fields only, never the internal
resolution note or resolver — and may appeal a resolved or dismissed report via
`POST /api/v1/host/reports/{id}/appeal`, which reopens the case, clears the
resolution fields and counts the appeal; appeals are rate-limited and audited.
An open report can be assigned to an
active administrator (or taken over and unassigned); resolved and dismissed
reports can be reopened, which clears the resolution fields while the audit
log keeps the history. Resolving or dismissing a report, assigning it,
deleting a post and disabling an account are written to the audit log.

`block_domain` moderation actions normalize their target to a bare lowercase
host and accept an optional `public_comment` (≤ 500 characters) next to the
internal `note`. `GET /api/v1/host/admin/domain-blocks` lists the active
blocks in the Mastodon `instance/domain_blocks` shape; a moderator's public
comment is the only text that may leave the admin surface. Bulk imports go
through `POST /api/v1/host/admin/domain-blocks/import`, which always answers
with a per-domain verdict first — `apply` defaults to `false`, so nothing is
written until the caller repeats the request with `apply: true`. Entries may
be bare domains or `{domain, comment}` objects; alternatively `content` plus
`format` (`lines`, `csv` with an optional `domain,comment` header, or `json`)
carries a whole file — the admin console's Upload file control uses this.
Mastodon-style lists work too: CSV exports with named `#domain`/`#severity`/
`#public_comment` columns and JSON rows carrying `severity`/`public_comment`
are understood. `suspend` rows apply as domain blocks, `noop` rows are
reported as skipped, and `silence` rows come back `unsupported` because the
core has no domain-level silence — they are never silently upgraded to a
block. Invalid, duplicate and already-blocked domains are reported rather than
skipped silently. Setting
`ALOHASOCIAL_PUBLISH_DOMAIN_BLOCKS=true` (or the matching admin toggle)
exposes the list at `GET /api/v1/instance/domain_blocks` for Mastodon
clients; the endpoint answers `404` while publishing is off.

The domain **allow list** (migration `202611290009`, table
`moderation_domain_allow`) inverts the block model: while the list is empty
everything federates as before, but once at least one domain is listed the
instance only accepts content and deliveries from those domains plus itself.
Entries are normalized bare lowercase hosts managed through
`GET`/`POST`/`DELETE /api/v1/host/admin/domain-allows` — reads are open to
moderators, writes stay administrator-only and audited. The list feeds a
host-side `ModerationActionRepository` decorator, so every core policy
consumer (ingest, delivery, timelines, search, notification and the federation
target guard) sees non-listed domains as blocked without a core change.

The **media block list** (migration `202611300003`, table
`moderation_media_block`) refuses remote-media byte downloads from listed
hosts. Core fetches media through the shared bounded HTTP client, so the
host decorates it: only requests carrying the media `Accept` signature are
refused, meaning actor, thread, link-preview document and delivery traffic
to the same domain is unaffected (link-card images count as media and are
blocked too), and each redirect hop is checked again. The block
applies to new downloads only — media already imported into local storage
stays readable, and AT Protocol blob fetches follow their own path. Entries
are managed through `GET`/`POST`/`DELETE /api/v1/host/admin/media-blocks`
(moderator read, administrator write, audited as `media_block.add` /
`media_block.remove`).

Registration invitations live in `account_invitation` (migration
`202611280035`). An administrator creates a code under Administration →
Invitations with a use cap (1–500), an optional expiry (1–3650 days) and an
optional note; the plaintext `inv_…` code is returned once and only its
SHA-256 hash plus a short `code_prefix` are stored. The signup form carries an
optional *Invitation code* field: redeeming a live code inside the
registration transaction consumes one use atomically with the account insert,
so a failed registration never burns a use. An invited signup satisfies a
closed registration and skips the approval queue — the issuing administrator
already vouched for it — while email verification still applies when enabled.
Unknown, expired, exhausted or revoked codes are refused with a field error,
and every create/revoke is written to the audit log.

`GET /api/v1/host/admin/preflight` runs a read-only readiness check. Local
checks cover the instance URL, database, pending migrations, worker heartbeat,
mail transport and blob storage; `?external=1` (the default) additionally
verifies DNS resolution, fetches the configured public origin, NodeInfo, a
real account's WebFinger JRD and — when the native PDS is enabled — the
`com.atproto.server.describeServer` endpoint, so a loopback-only deployment
reports `warn` instead of claiming federation readiness. Each check returns `ok`, `warn`, `fail` or `skip` with a
remediation hint; `?external=0` skips the network probes entirely.

```text
GET    /api/v1/host/admin/overview
GET    /api/v1/host/admin/preflight?external=0|1
GET    /api/v1/host/admin/users?query=&page=&per_page=
POST   /api/v1/host/admin/users
PATCH  /api/v1/host/admin/users/{id}
POST   /api/v1/host/admin/users/{id}/disable|enable|password|sessions
GET    /api/v1/host/admin/reports?state=open|resolved|dismissed|all
POST   /api/v1/host/admin/reports/{id}/resolve
DELETE /api/v1/host/admin/posts/{id}
GET    /api/v1/host/admin/jobs?state=
POST   /api/v1/host/admin/jobs/{id}/retry
DELETE /api/v1/host/admin/jobs/{id}
POST   /api/v1/host/admin/jobs/retry-dead|purge
POST   /api/v1/host/admin/queue/run
GET    /api/v1/host/admin/federation|communications|instance|audit
GET    /api/v1/host/admin/domain-blocks
POST   /api/v1/host/admin/domain-blocks/import
POST   /api/v1/host/admin/mail/test
POST   /api/v1/host/reports
```

The self-protection rules are intentional: an admin cannot disable their own
account or remove the last active admin. Those requests answer `409`, as does
any attempt to change state that a concurrent moderator already changed.
Disabling an account, resetting its password, or revoking its sessions also
revokes native AT Protocol and Mastodon OAuth credentials; re-enabling an
account does not restore previously revoked tokens. The moderation tables
(`moderation_report`, `admin_audit`) and the worker
heartbeat (`runtime_state`) are created by host migration `202611150001`.
Transactional mail (password reset, email verification, email changes)
travels through the durable `mail_outbox`: messages are sealed, queued with
the state that requires them, retried with bounded backoff and cancelled
when their token expires or is superseded. `POST /admin/mail/test` sends a
diagnostic message to the calling admin's own address and reports the
transport's sanitized failure class; the communications view and `/metrics`
expose pending/failed outbox counts. Warnings and failures from the worker
and federation layer are mirrored into
`runtime_error` by the runtime logger; the admin **Errors** tab shows them next
to dead delivery jobs. The table is created by migration `202611170002`.

Post actions — reply, boost, quote, like, bookmark, share, report and open —
render as icons with accessible labels. Counts appear only when they are greater
than zero, so a quiet post stays quiet without losing the action. The quote icon
is a closed glyph that stays legible at 15–18 px.

Attachments support images (JPEG, PNG, WebP, GIF), video (MP4, WebM) and audio
(MP3, M4A, Ogg, WAV), up to ten per post. Images render as a grid and open in
the lightbox; video plays inline with native controls and its poster frame;
audio uses a native player. The composer previews each kind before upload, and
quoted posts render their first attachment with the same rules. The limits are
5 MiB for images, 20 MiB for video and 10 MiB for audio, but PHP's
`upload_max_filesize` and `post_max_size` still cap what reaches the app.

Followers and following on a **local** profile open the same list dialog as a
remote profile. The list is read from
`/api/mastodon/v1/accounts/{handle}/followers|following`; remote profiles keep
their existing public ActivityPub/Bluesky lookup.

## Push notifications

The host stores Web Push subscriptions per account (`push_subscription`)
plus a single instance VAPID identity (`push_vapid`, migration
`202611280031`). The private VAPID key is sealed at rest like the instance
signing key and is generated once — rotating it breaks every existing
subscription, so it stays a deliberate operation. First installs use
insert-if-absent and repairs compare-and-swap against the observed row,
so concurrent workers can never overwrite a valid identity; a malformed
public half is repaired by re-deriving it from the sealed private key
when that opens, preserving the identity and its subscriptions.

`GET /api/v1/host/push/vapid-key` returns the base64url P-256 public key a
browser needs for `pushManager.subscribe()`; `GET/POST/DELETE
/api/v1/host/push/subscriptions` manage the signed-in account's endpoints.
Endpoints must be plain public HTTPS URLs — private/loopback IP literals,
embedded credentials and non-HTTPS schemes are refused at subscribe time so
the delivery worker can never be turned into an SSRF proxy. Re-subscribing
the same endpoint moves it to the current account, so a shared browser
does not keep delivering to the previous sign-in. Account erasure deletes
the account's subscriptions; the VAPID identity is instance data and
survives.

Delivery runs end to end. The core's `NotificationEventSink` port feeds a
host adapter (`NotificationPushSink`) that enqueues one row per visible
notification into `push_delivery` (migration `202611280032`) — the payload
is deliberately generic ("You have a new notification.", deep-linking to
the bell) so a push never leaks post text, actor names or the
notification type to a lock screen or push service. The sink consults the
account's `notify_*` preferences first: a muted notification type
(favourite/follow/mention/reblog → `notify_favourites`/`notify_follows`/
`notify_mentions`/`notify_boosts`) produces no push, though the in-app
notification is still recorded.

`PushSender` performs the actual RFC 8291/8292 send: aes128gcm payload
encryption against the subscription's `p256dh`/`auth` keys, an ES256 VAPID
JWT (`aud` = endpoint origin, `sub` = `mailto:` contact or instance URL),
and a POST carrying `Authorization: vapid t=…, k=…`. The endpoint is
re-validated through `FederationTargetGuard` at send time — DNS can change
after subscribe — and the HTTP client pins the resolved public addresses.
A 404/410 means the browser dropped the subscription, so the endpoint row
is removed instead of retried.

The worker drains `push_delivery` each tick (batch of 10): a send with any
failed endpoint backs off exponentially (60s doubling, capped at 1h) and is
dropped after five attempts so a broken endpoint cannot pin the queue.
Accounts with no subscriptions simply drain to nothing.

The browser half lives in `public/sw.js` (root scope, push events only —
it caches nothing) plus a Settings → "Browser notifications" toggle that
requests permission, registers the worker and subscribes with the VAPID
key; the subscription JSON goes straight to the subscribe endpoint.
`ui/src/lib/push.ts` also re-registers a browser-held subscription the
server has forgotten, so state stays honest after dead-endpoint cleanup.

Still open: per-type notification preferences — today every visible
notification produces a push for subscribed devices — and verification
against a real push service (browsers refuse loopback endpoints, so this
needs a deployed instance or a browser with a mock push service).

## Account export and deletion

Account export and deletion are available in Settings. Export combines
host-owned account data with the Core archive, including available media
blobs. The host export includes profile email, pending follow requests,
featured tags, stories and views, announcements, reading lists, drafts, pinned
and archived posts, Kokua posts and replies, recommendation feedback and the
implicit For You impression log (seen time, dwell time and count). Password
hashes, session tokens, OAuth secrets, and private signing keys are never
exported.

Deletion asks for a second confirmation, revokes local and AT Protocol
credentials, removes host-owned account content and linked credentials, and
preserves a disabled identity as a tombstone with scrubbed account details. Its
stable internal account id remains so deletion and moderation records can be
audited; email, display name, handle, and password verifier are cleared or
replaced with random, non-routable values. Moderation reports and administrative
audit records remain for accountability and retain that internal id. Technical
error-log rows are purged according to `ALOHASOCIAL_RUNTIME_ERROR_RETENTION_DAYS`;
they do not replace the administrator audit trail. The last active administrator
cannot be deleted. Once deletion begins, writes through
host-only APIs and native PDS sessions are blocked too; a repeated deletion
request can resume cleanup after an interrupted attempt. Operator-managed web
server and proxy logs follow their own retention policy. Remote copies and
remote AT Protocol data are outside this instance's control and may remain on
peer servers. The deletion response enumerates the retained categories
explicitly (`host_data_retained`): the disabled account tombstone, the
deletion record, audit and moderation records, and remote copies.

`POST /api/v1/host/import/preview` is the dry-run half of the move-in
workflow: it accepts an `aloha-account-export` document and reports, without
writing anything, which sections a future import could take verbatim
(`local`: preferences, followed hashtags, keyword filters, featured tags,
mutes, blocks and follows — actor ids are canonical ActivityPub URLs, so
graph rows need no identity mapping) and which are `deferred` because
their rows reference source-instance accounts, posts or attachments that
need canonical identity mapping.
Unrecognized sections are reported as `unknown`, and `core_archive` /
`linked_bluesky_account` are listed under `not_transferred` — core-owned
data and external identity never move.

`POST /api/v1/host/import/apply` writes the `local` sections — preferences
(whitelisted keys only; mirror and onboarding state never transfer),
followed hashtags, keyword filters (through the core `FilterService`,
deduplicated by name), featured tags (merged, never replaced), mutes
(expired entries skipped, live ones keep only their remaining duration),
blocks (through the core `BlockService`, so the federated Block is queued)
and follows (re-requested through `FollowingService` with the exported
inbox URL — the peer still has to accept, nothing is claimed) — while
deferred and unknown sections are reported and skipped. An optional
`sections` list restricts the apply; re-running is idempotent. The result
carries an explicit identity mapping: the source account's local id and
canonical ActivityPub URL next to the target account's, since graph rows
already use canonical actor URLs while source-local post and list ids
stay deferred until canonical mapping exists for those sections.

No binary media ever crosses the import boundary: the export embeds
attachment metadata only inside the deferred post, draft and schedule
sections, and applying an export writes no `social_attachment` rows and
fetches no remote media. When post import lands, media must flow through
the same quota path as an upload or a federated fetch (`MediaService`
byte/dimension limits, `Post::MAX_ATTACHMENTS`, `RemoteMediaService`
caps) — attachment rows are never copied quota-free. The record caps
the interactive write paths enforce apply unchanged because every
section writes through the same services: followed hashtags stop at
`FollowedHashtagService::MAX_FOLLOWED`, keyword filters at
`FilterRule::MAX_RULES_PER_USER`, featured tags at
`FeaturedTags::MAX_TAGS` (existing tags keep their slots; overflow is
reported as skipped), and mute duration at `MuteService`'s maximum —
over-cap rows are skipped and counted in `skipped_rows`.

The synchronous apply shares the job path's document cap: an export
larger than 32 MB answers `413 import_too_large` and must be queued
through `POST /api/v1/host/import/jobs` instead.

Every export also carries a `manifest` block naming the format, version
and exporter release, and the profile records the account's canonical
`actor_id`, so an importer can verify it is reading a portable
`aloha-account-export` document and map the source identity explicitly.

`POST /api/v1/host/import/jobs` is the durable half of the same workflow:
it validates the document exactly like the preview (an unrecognized
format or version is a 422 before anything is stored), seals the export
with the instance secret box — it contains the profile email and the
whole archive — and queues a checkpointed job (202 with the job
summary). One active job per account at a time; a second upload answers
409 `import_running`, and an account that is disabled answers 403
`account_disabled`. The worker drains queued jobs each tick and applies
one section at a time, rewriting the checkpoint after every section, so
a crash loses at most the section in flight — and every section apply is
idempotent, which is what makes replaying it safe.

`GET /api/v1/host/import/jobs` lists the account's jobs newest first and
`GET /api/v1/host/import/jobs/{id}` returns one job with its per-section
results so far and, once completed, the full report. A queued job is
cancelled immediately by `POST …/cancel`; a running one is flagged
`cancel_requested` and stops at the next section boundary, keeping the
sections it already finished. `POST …/resume` requeues a failed or
cancelled job from its checkpoint instead of starting over. Jobs stuck
in `running` for fifteen minutes — a worker that died mid-import — are
requeued automatically, and per-section failures are reported on that
section while the remaining sections still run, so a partial import is
visible rather than all-or-nothing.

Settings → Your data exposes the workflow in the UI: **Import data**
accepts an export JSON file, shows the preview (per-section row counts,
`local`/`deferred`/`unknown` disposition and skip reasons, plus the
`not_transferred` list), and **Apply import** writes the local sections
with a per-section applied/skipped/failed report.

## Reading lists and text stories

Both surfaces now persist in the core tables; there is no second host table
to drift. **Reading lists** use `social_media_collection` and
`social_media_collection_item`, powering `#/collections` and `#/c/:id`.
Public lists use the real account as `owner_id` and `audience = public`.
Private lists use the reserved `host-private:` owner namespace with
`audience = followers`; the core services cannot enumerate or dereference
that namespace, and the adapter maps it back to the real owner on every read.
This adapter is necessary because the core media-collection service is
strictly media-only (own image/video posts), while a reading list may contain
any post the owner can read, including text and posts by other authors. The
adapter keeps the core `PostService` as the visibility authority and rechecks
every item on read. Migration `202611280008` copies every collection, item,
title, description, visibility, timestamp and position into the core tables
and drops `collection`/`collection_item`.

**Text stories** use `social_story` and `social_story_view`: the text is the
core caption, the colour background is a generated background URL, and the
view marker is the core story view. The core story entity and repository are
used for writes; the adapter supplies the text/background behaviour that the
core media-story service does not model. Text stories remain 24-hour local
stories visible to the author and local followers; they are not federated.

**Media stories** use the same `social_story` table through the core's
federated story service: an uploaded attachment plus an optional caption,
shared with followers through ActivityPub `Add`/`Delete`. Because both
surfaces share the table, the host wraps the core's `PdoStoryRepository`
in `FederatedStoryRepository`, which filters `host-story:` object ids out
of `activeForOwners()` so text stories can never leak into the federated
feed (and media stories never leak into the host text feed, which only
reads its own prefix). The UI merges both kinds into one story bar, keeps
per-author seen state for media stories in `sessionStorage`, and falls
back gracefully when the host reports the stories capability as disabled
(`stories_enabled` / `ALOHASOCIAL_STORIES`, default `true`). The viewer
also exposes the core's private story reactions (quick emoji row with
aggregated counts, toggle via
`DELETE /api/v1/stories/{id}/reactions/{emoji}`) and private replies
(expandable thread with author names resolved through the host profile
cache); both degrade to a hidden row when the endpoints are unavailable. Migration
`202611280008` copies every story and view marker into the core tables and
drops `story`/`story_seen`.
