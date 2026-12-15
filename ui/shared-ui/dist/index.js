var je = Object.defineProperty;
var Ge = (o, e, t) => e in o ? je(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var G = (o, e, t) => Ge(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as He, ref as x, shallowRef as X, watch as te, onBeforeUnmount as ce, onMounted as de, toValue as he, defineComponent as K, computed as U, openBlock as l, createElementBlock as n, unref as s, createElementVNode as r, toDisplayString as g, Fragment as O, createCommentVNode as q, createTextVNode as D, renderList as z, normalizeStyle as We, withModifiers as ze, withDirectives as W, vModelText as se, normalizeClass as Qe, vModelCheckbox as le, vModelSelect as ve, createVNode as Ee, createBlock as Ce } from "vue";
const _e = "0.8.0", Xe = "v1", J = 1, Je = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Ke = ["media", "atproto"];
function Ye(o) {
  if (typeof o.apiBase != "string" || o.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${_e} implements contract ${J}.`
    );
  for (const a of Je)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${_e} implements contract ${J}.`
      );
  const e = o.contractVersion === void 0 ? J : o.contractVersion;
  if (!Number.isInteger(e) || e !== J)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${_e} (contract ${J}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Ke)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const Ue = Symbol("alohasocial.host-bridge");
function Ka(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Ye(o.bridge), {
    install(e) {
      e.provide(Ue, o.bridge);
    }
  };
}
function pe() {
  const o = He(Ue);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const N = `/api/${Xe}`, L = {
  publicTimeline: `${N}/timelines/public`,
  hashtagTimelinePattern: `${N}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${N}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${N}/posts`,
  postPattern: `${N}/posts/{id}`,
  post: (o) => `${N}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${N}/posts/{id}/replies`,
  postReplies: (o) => `${N}/posts/${encodeURIComponent(o)}/replies`,
  postPollVotesPattern: `${N}/posts/{id}/poll/votes`,
  postPollVotes: (o) => `${N}/posts/${encodeURIComponent(o)}/poll/votes`,
  postFavouritePattern: `${N}/posts/{id}/favourite`,
  postFavourite: (o) => `${N}/posts/${encodeURIComponent(o)}/favourite`,
  postBookmarkPattern: `${N}/posts/{id}/bookmark`,
  postBookmark: (o) => `${N}/posts/${encodeURIComponent(o)}/bookmark`,
  accountPattern: `${N}/accounts/{id}`,
  account: (o) => `${N}/accounts/${encodeURIComponent(o)}`,
  accountFollowPattern: `${N}/accounts/{id}/follow`,
  accountFollow: (o) => `${N}/accounts/${encodeURIComponent(o)}/follow`,
  notifications: `${N}/notifications`,
  notificationDismissPattern: `${N}/notifications/{id}/dismiss`,
  notificationDismiss: (o) => `${N}/notifications/${encodeURIComponent(o)}/dismiss`,
  notificationsClear: `${N}/notifications/clear`,
  notificationsUnreadCount: `${N}/notifications/unread_count`,
  capabilities: `${N}/capabilities`,
  atprotoFeeds: `${N}/atproto/feeds`,
  atprotoFeedSuggested: `${N}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${N}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${N}/atproto/feed-generators`
};
class I extends Error {
  constructor(t, a, i, c = {}) {
    super(i);
    G(this, "status");
    G(this, "code");
    G(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = c;
  }
}
class oe extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function be(o) {
  return o instanceof I || o instanceof oe;
}
const Ze = 20, qe = 40, et = 20, tt = 40, ie = 5e3, re = 200;
function ue(o) {
  return o === void 0 || !Number.isFinite(o) ? Ze : Math.min(qe, Math.max(1, Math.trunc(o)));
}
function me(o) {
  return o === void 0 || !Number.isFinite(o) ? et : Math.min(tt, Math.max(1, Math.trunc(o)));
}
class Be {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimelinePage(e = {}) {
    return this.timelinePage(L.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new I(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(L.hashtagTimeline(a), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new I(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPostRepliesPage(e, t = {}) {
    if (e === "")
      throw new I(400, "invalid_post_id", "A post id is required.");
    return this.timelinePage(L.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new I(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: L.post(e)
    });
    if (!B(t) || !B(t.post))
      throw new I(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: L.account(e)
    });
    if (!B(t) || !B(t.account))
      throw new I(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: L.accountFollow(e)
    });
    return Re(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: L.accountFollow(e)
    });
    return Re(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(me(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before), e.beforeId !== void 0 && e.beforeId !== "" && (t.before_id = e.beforeId);
    const a = await this.request({
      method: "GET",
      path: L.notifications,
      query: t
    });
    if (!B(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new I(502, "invalid_response", "The notification response is incomplete.");
    const i = typeof a.has_more == "boolean", c = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, d = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: i ? a.has_more : a.notifications.length === me(e.limit),
      nextBefore: c,
      nextBeforeId: d ?? c
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_notification_id", "A notification id is required.");
    await this.request({
      method: "POST",
      path: L.notificationDismiss(e)
    });
  }
  async clearNotifications() {
    const e = await this.request({
      method: "POST",
      path: L.notificationsClear
    });
    if (!B(e) || typeof e.cleared != "number")
      throw new I(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: L.notificationsUnreadCount
    });
    if (!B(e) || typeof e.count != "number")
      throw new I(502, "invalid_response", "The unread-count response has no count.");
    return e.count;
  }
  /**
   * The instance feature manifest plus the viewer section. The endpoint is
   * public; an older core without it answers 404 and the caller treats the
   * manifest as unknown rather than as "everything off".
   */
  async capabilities() {
    const e = await this.request({
      method: "GET",
      path: L.capabilities
    });
    if (!B(e) || !B(e.capabilities) || !B(e.viewer))
      throw new I(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !B(a))
      throw new I(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [d, f] of Object.entries(a)) {
      if (!B(f) || typeof f.enabled != "boolean")
        throw new I(502, "invalid_response", `The capability "${d}" is malformed.`);
      i[d] = {
        enabled: f.enabled,
        reason: typeof f.reason == "string" ? f.reason : null
      };
    }
    const c = e.viewer;
    if (typeof c.authenticated != "boolean" || !Array.isArray(c.scopes))
      throw new I(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: c.authenticated,
        scopes: c.scopes.filter((d) => typeof d == "string")
      }
    };
  }
  async createPost(e) {
    var w, y;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new I(400, "invalid_post", "A post needs text.");
    if (a > ie)
      throw new I(
        400,
        "invalid_post",
        `A post may be at most ${ie} characters long.`
      );
    const i = ((w = e.contentWarning) == null ? void 0 : w.trim()) ?? "";
    if (Array.from(i).length > re)
      throw new I(
        400,
        "invalid_post",
        `A content warning may be at most ${re} characters long.`
      );
    const c = e.visibility ?? "public", d = [...new Set(
      (e.recipientIds ?? []).map((_) => _.trim()).filter((_) => _ !== "")
    )];
    if (d.length > 0 && c !== "direct")
      throw new I(
        400,
        "invalid_post",
        "Recipients are only used by direct posts.",
        { recipient_ids: "Recipients are only used by direct posts." }
      );
    const f = e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId.trim() !== "";
    if (c === "direct" && d.length === 0 && !f)
      throw new I(
        400,
        "invalid_post",
        "A direct post needs at least one local recipient.",
        { recipient_ids: "A direct post needs at least one local recipient." }
      );
    const b = {
      content: e.content,
      visibility: c
    };
    i !== "" && (b.content_warning = i), f && (b.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (b.reply_policy = e.replyPolicy);
    const T = ((y = e.quotedPostId) == null ? void 0 : y.trim()) ?? "";
    T !== "" && (b.quoted_post_id = T);
    let u = null;
    if (e.poll !== void 0 && e.poll !== null) {
      const _ = e.poll.options.map(($) => $.trim());
      if (_.length < 2 || _.length > 4 || _.some(($) => $ === "" || Array.from($).length > 50))
        throw new I(
          400,
          "invalid_post",
          "A poll needs between 2 and 4 options of at most 50 characters.",
          { poll: "A poll needs between 2 and 4 options of at most 50 characters." }
        );
      const p = e.poll.expiresInSeconds;
      if (!Number.isInteger(p) || p < 300 || p > 604800)
        throw new I(
          400,
          "invalid_post",
          "A poll expiry must be between 300 and 604800 seconds.",
          { poll: "A poll expiry must be between 300 and 604800 seconds." }
        );
      u = {
        options: _,
        multiple: e.poll.multiple ?? !1,
        hide_totals: e.poll.hideTotals ?? !1,
        expires_in: p
      };
    }
    c === "direct" && d.length > 0 && (b.recipient_ids = d), u !== null && (b.poll = u);
    const h = [...new Set(
      (e.attachmentIds ?? []).map((_) => _.trim()).filter((_) => _ !== "")
    )];
    h.length > 0 && (b.attachment_ids = h);
    const v = await this.request({
      method: "POST",
      path: L.posts,
      body: b
    });
    if (!B(v) || !B(v.post))
      throw new I(502, "invalid_response", "The post response has no post object.");
    return v.post;
  }
  /**
   * Vote in a local poll. The core validates the positions (range,
   * duplicates, single vs multiple choice) and answers the updated
   * poll projection with `voted`/`own_votes` merged in; an identical
   * retry is idempotent there, so callers may simply retry.
   */
  async votePoll(e, t) {
    if (e.trim() === "")
      throw new I(400, "invalid_post", "A poll vote needs a post id.");
    if (t.length === 0 || t.some((i) => !Number.isInteger(i) || i < 0))
      throw new I(
        400,
        "invalid_post",
        "choices must be a non-empty list of poll option positions.",
        { choices: "choices must be a non-empty list of poll option positions." }
      );
    const a = await this.request({
      method: "POST",
      path: L.postPollVotes(e),
      body: { choices: t }
    });
    if (!B(a) || !B(a.poll))
      throw new I(502, "invalid_response", "The poll vote response has no poll object.");
    return a.poll;
  }
  /** Favourite a post (idempotent); answers the post with `favourited` set. */
  async favouritePost(e) {
    return this.engagementPost("POST", L.postFavourite(e));
  }
  /** Remove the viewer's favourite from a post (no-op when absent). */
  async unfavouritePost(e) {
    return this.engagementPost("DELETE", L.postFavourite(e));
  }
  /** Bookmark a post privately (idempotent); answers with `bookmarked` set. */
  async bookmarkPost(e) {
    return this.engagementPost("POST", L.postBookmark(e));
  }
  /** Remove the viewer's bookmark from a post (no-op when absent). */
  async unbookmarkPost(e) {
    return this.engagementPost("DELETE", L.postBookmark(e));
  }
  async engagementPost(e, t) {
    const a = await this.request({ method: e, path: t });
    if (!B(a) || !B(a.post))
      throw new I(502, "invalid_response", "The engagement response has no post object.");
    return a.post;
  }
  /**
   * Saved feed subscriptions for the linked AT identity. Passing
   * `accountDid` scopes the list to that identity; omitting it returns
   * every linked identity's feeds so a host can group them.
   */
  async atprotoFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: L.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!B(t) || !Array.isArray(t.feeds))
      throw new I(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new I(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "POST",
      path: L.atprotoFeeds,
      body: a
    });
    if (!B(i) || !B(i.feed))
      throw new I(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new I(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t), await this.request({
      method: "DELETE",
      path: L.atprotoFeeds,
      query: a
    });
  }
  async atprotoSuggestedFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: L.atprotoFeedSuggested,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!B(t) || !Array.isArray(t.feeds))
      throw new I(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new I(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(qe, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: L.atprotoFeedTimeline,
      query: a
    });
    if (!B(i) || !Array.isArray(i.feed))
      throw new I(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: i.feed,
      cursor: typeof i.cursor == "string" ? i.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new I(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const i = await this.request({
      method: "GET",
      path: L.atprotoFeedGenerator,
      query: a
    });
    if (!B(i) || !B(i.feed))
      throw new I(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var h, v;
    const i = {
      limit: String(ue(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (i.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (i.before_id = t.beforeId);
    const c = await this.request({
      method: "GET",
      path: e,
      query: i
    }), d = c == null ? void 0 : c[a];
    if (!c || !Array.isArray(d))
      throw new I(502, "invalid_response", "The timeline response has no posts array.");
    const f = d, b = typeof c.next_before == "string" && c.next_before !== "" ? c.next_before : null, T = typeof c.next_before_id == "string" && c.next_before_id !== "" ? c.next_before_id : null, u = typeof c.has_more == "boolean";
    return {
      posts: f,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: u ? c.has_more : f.length === ue(t.limit),
      nextBefore: b ?? (u ? null : ((h = f.at(-1)) == null ? void 0 : h.published_at) ?? null),
      nextBeforeId: T ?? (u ? null : ((v = f.at(-1)) == null ? void 0 : v.id) ?? null)
    };
  }
  async timeline(e, t) {
    return (await this.timelinePage(e, t)).posts;
  }
  async request(e) {
    let t;
    try {
      t = await this.bridge.request(e);
    } catch {
      throw new oe();
    }
    if (t.status < 200 || t.status >= 300)
      throw ot(t);
    if (t.body === "")
      return;
    let a;
    try {
      a = JSON.parse(t.body);
    } catch {
      throw new I(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function Re(o) {
  if (!B(o) || !B(o.relationship))
    throw new I(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new I(502, "invalid_response", "The relationship response is incomplete.");
  return {
    following: e.following,
    followed_by: e.followed_by,
    blocking: e.blocking,
    muting: e.muting
  };
}
function ot(o) {
  let e;
  try {
    e = JSON.parse(o.body);
  } catch {
    return new I(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = B(e) && B(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, c = B(t == null ? void 0 : t.fields) ? at(t.fields) : {};
  return new I(o.status, a, i, c);
}
function at(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function B(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Y() {
  return new Be(pe());
}
function Q(o) {
  return be(o) ? o : new oe();
}
function st(o) {
  const e = Y(), t = x(null), a = x(!0), i = x(!1), c = X(null);
  let d = 0, f = !1;
  async function b() {
    var v;
    const u = o.value.trim(), h = ++d;
    if (c.value = null, u === "") {
      t.value = null, a.value = !1, c.value = new I(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((v = t.value) == null ? void 0 : v.id) !== u && (t.value = null);
    try {
      const w = await e.getAccount(u);
      !f && h === d && (t.value = w);
    } catch (w) {
      !f && h === d && (c.value = Q(w));
    } finally {
      !f && h === d && (a.value = !1);
    }
  }
  async function T() {
    var v, w;
    const u = t.value;
    if (u === null || u.relationship === null || i.value)
      return;
    const h = d;
    i.value = !0, c.value = null;
    try {
      const y = u.relationship.following ? await e.unfollowAccount(u.id) : await e.followAccount(u.id);
      !f && h === d && ((v = t.value) == null ? void 0 : v.id) === u.id && (t.value = { ...t.value, relationship: y });
    } catch (y) {
      !f && h === d && ((w = t.value) == null ? void 0 : w.id) === u.id && (c.value = Q(y));
    } finally {
      !f && h === d && (i.value = !1);
    }
  }
  return te(o, () => void b(), { immediate: !0 }), ce(() => {
    f = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: c,
    toggleFollow: T,
    reload: b
  };
}
const ne = /* @__PURE__ */ new WeakMap();
function lt(o, e = !1) {
  let t = ne.get(o);
  return (t === void 0 || e) && (t = new Be(o).capabilities(), ne.set(o, t), t.catch(() => {
    ne.get(o) === t && ne.delete(o);
  })), t;
}
function nt() {
  const o = pe(), e = x(null), t = x(null), a = x(!1), i = X(null);
  let c = !1;
  async function d(u) {
    a.value = !0, i.value = null;
    try {
      const h = await lt(o, u);
      e.value = h.capabilities, t.value = h.viewer;
    } catch (h) {
      i.value = Q(h);
    } finally {
      a.value = !1;
    }
  }
  function f() {
    c || (c = !0, d(!1));
  }
  return f(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: i,
    isEnabled: (u) => {
      var v;
      const h = e.value;
      return h === null ? !0 : ((v = h.features[u]) == null ? void 0 : v.enabled) === !0;
    },
    reason: (u) => {
      const h = e.value;
      if (h === null)
        return null;
      const v = h.features[u];
      return v === void 0 ? "not_configured" : v.reason;
    },
    reload: () => d(!0)
  };
}
function it() {
  const o = Y(), e = x(!1), t = X(null);
  async function a(i) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(i);
    } catch (c) {
      return t.value = Q(c), null;
    } finally {
      e.value = !1;
    }
  }
  return {
    submitting: e,
    error: t,
    submit: a,
    resetError: () => {
      t.value = null;
    }
  };
}
function rt(o, e) {
  const t = Y(), a = me(o), i = x([]), c = x(0), d = x(!0), f = x(!1), b = X(null), T = x(!1);
  let u = !1, h = !1, v = 0, w = null;
  function y() {
    v++, i.value = [], c.value = 0, T.value = !1, b.value = null, w = null, h = !1, d.value = !0;
  }
  async function _(R) {
    if (R)
      v++, h = !0;
    else if (d.value || !T.value)
      return;
    const m = v, P = R ? null : w;
    if (!R && (P === null || P.before === null && P.beforeId === null)) {
      T.value = !1;
      return;
    }
    d.value = !0, b.value = null;
    try {
      const k = await t.notifications(
        P === null ? { limit: a } : {
          limit: a,
          ...P.before !== null ? { before: P.before } : {},
          ...P.beforeId !== null ? { beforeId: P.beforeId } : {}
        }
      );
      if (u || m !== v)
        return;
      i.value = R ? k.notifications : ut(i.value, k.notifications), c.value = k.unreadCount, w = { before: k.nextBefore, beforeId: k.nextBeforeId }, T.value = k.hasMore && (k.nextBefore !== null || k.nextBeforeId !== null) && (k.nextBefore !== (P == null ? void 0 : P.before) || k.nextBeforeId !== (P == null ? void 0 : P.beforeId));
    } catch (k) {
      !u && m === v && (b.value = Q(k));
    } finally {
      !u && m === v && (d.value = !1);
    }
  }
  async function p(R) {
    if (f.value)
      return;
    v++;
    const m = v;
    f.value = !0, b.value = null;
    try {
      if (await t.dismissNotification(R), u || v !== m)
        return;
      const P = i.value.some((k) => k.id === R);
      i.value = i.value.filter((k) => k.id !== R), P && (c.value = Math.max(0, c.value - 1));
    } catch (P) {
      !u && v === m && (b.value = Q(P));
    } finally {
      f.value = !1;
    }
  }
  async function $() {
    if (!f.value) {
      v++, f.value = !0, b.value = null;
      try {
        if (await t.clearNotifications(), u)
          return;
        i.value = [], c.value = 0, T.value = !1, w = null;
      } catch (R) {
        u || (b.value = Q(R));
      } finally {
        f.value = !1;
      }
    }
  }
  return e === void 0 ? de(() => {
    _(!0);
  }) : te(e, (R) => {
    R ? _(!0) : h && y();
  }, { immediate: !0 }), ce(() => {
    u = !0, v++;
  }), {
    notifications: i,
    unreadCount: c,
    loading: d,
    mutating: f,
    error: b,
    hasMore: T,
    loadMore: () => _(!1),
    reload: () => _(!0),
    dismiss: p,
    clear: $
  };
}
function ut(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function ct(o) {
  const e = Y(), t = x(null), a = x(!0), i = X(null), c = x([]), d = x(!0), f = X(null), b = x(!1);
  let T = !1, u = 0, h = 0, v = null, w = null;
  async function y(p) {
    const $ = ++h, R = he(o);
    d.value = !0, f.value = null, p || (c.value = [], b.value = !1, v = null, w = null);
    try {
      const m = p ? {
        ...v !== null ? { before: v } : {},
        ...w !== null ? { beforeId: w } : {}
      } : {}, P = await e.getPostRepliesPage(R, m);
      if (T || $ !== h)
        return;
      c.value = p ? [...c.value, ...P.posts] : P.posts, b.value = P.hasMore, v = P.nextBefore, w = P.nextBeforeId;
    } catch (m) {
      !T && $ === h && (f.value = xe(m));
    } finally {
      !T && $ === h && (d.value = !1);
    }
  }
  async function _() {
    const p = ++u, $ = he(o);
    a.value = !0, i.value = null, t.value = null, y(!1);
    try {
      const R = await e.getPost($);
      if (T || p !== u)
        return;
      t.value = R;
    } catch (R) {
      !T && p === u && (i.value = xe(R));
    } finally {
      !T && p === u && (a.value = !1);
    }
  }
  return te(() => he(o), () => {
    _();
  }, { immediate: !0 }), ce(() => {
    T = !0, u++, h++;
  }), {
    post: t,
    loading: a,
    error: i,
    replies: c,
    repliesLoading: d,
    repliesError: f,
    hasMoreReplies: b,
    reload: _,
    reloadReplies: () => y(!1),
    loadMoreReplies: () => y(!0)
  };
}
function xe(o) {
  return be(o) ? o : new oe();
}
function dt(o, e) {
  const t = Y(), a = typeof o == "object" && o !== null && "value" in o ? o : null, i = a === null ? ue(o) : null, c = typeof e == "object" && e !== null && "value" in e ? e : null, d = c === null ? (e == null ? void 0 : e.trim()) ?? "" : "", f = x([]), b = x(!0), T = X(null), u = x(!1);
  let h = !1, v = !1, w = 0, y = null;
  function _() {
    return a === null ? i : ue(a.value);
  }
  function p() {
    return c === null ? d : (c.value ?? "").trim().replace(/^#/, "");
  }
  async function $(m) {
    if (m)
      w++, v = !0;
    else if (b.value || !u.value)
      return;
    const P = w, k = m ? null : y;
    if (!m && (k === null || k.before === null && k.beforeId === null)) {
      u.value = !1;
      return;
    }
    b.value = !0, T.value = null;
    const E = _(), M = p();
    try {
      const S = k === null ? { limit: E } : {
        limit: E,
        ...k.before !== null ? { before: k.before } : {},
        ...k.beforeId !== null ? { beforeId: k.beforeId } : {}
      }, F = M === "" ? await t.publicTimelinePage(S) : await t.hashtagTimelinePage(M, S);
      if (h || P !== w)
        return;
      f.value = m ? F.posts : pt(f.value, F.posts), y = {
        before: F.nextBefore,
        beforeId: F.nextBeforeId
      }, u.value = F.hasMore && (F.nextBefore !== null || F.nextBeforeId !== null) && (F.nextBefore !== (k == null ? void 0 : k.before) || F.nextBeforeId !== (k == null ? void 0 : k.beforeId));
    } catch (S) {
      !h && P === w && (T.value = ft(S));
    } finally {
      !h && P === w && (b.value = !1);
    }
  }
  de(() => {
    $(!0);
  });
  const R = [];
  return c !== null && R.push(c), a !== null && R.push(a), R.length > 0 && te(R, () => {
    v && (f.value = [], y = null, u.value = !1, T.value = null, $(!0));
  }), ce(() => {
    h = !0, w++;
  }), {
    posts: f,
    loading: b,
    error: T,
    hasMore: u,
    loadMore: () => $(!1),
    reload: () => $(!0)
  };
}
function pt(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function ft(o) {
  return be(o) ? o : new oe();
}
const ht = ["aria-busy"], vt = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, _t = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, mt = ["disabled"], yt = {
  key: 2,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, bt = { class: "aloha-actor__header" }, gt = {
  class: "aloha-actor__avatar",
  "aria-hidden": "true"
}, wt = { class: "aloha-actor__identity" }, $t = { class: "aloha-actor__name" }, kt = { class: "aloha-actor__handle" }, It = ["disabled", "aria-pressed"], Tt = { class: "aloha-actor__counts" }, Pt = {
  key: 0,
  class: "aloha-actor__state"
}, At = {
  key: 1,
  class: "aloha-actor__state"
}, Ct = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, Rt = /* @__PURE__ */ K({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = U(() => e.accountId), { account: a, loading: i, busy: c, error: d, toggleFollow: f, reload: b } = st(t), T = U(() => {
      var _, p;
      const y = ((p = (_ = a.value) == null ? void 0 : _.display_name) == null ? void 0 : p.trim()) ?? "";
      return y === "" ? "?" : Array.from(y).slice(0, 2).join("").toUpperCase();
    }), u = U(() => {
      var y, _;
      return ((_ = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : _.blocking) === !0;
    }), h = U(() => {
      var y, _;
      return ((_ = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : _.muting) === !0;
    }), v = U(() => {
      var y;
      return ((y = a.value) == null ? void 0 : y.relationship) != null && !u.value;
    }), w = U(() => {
      var y, _;
      return ((_ = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : _.following) === !0;
    });
    return (y, _) => (l(), n("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), n("p", vt, " Loading profile… ")) : s(d) && s(a) === null ? (l(), n("div", _t, [
        r("p", null, g(s(d).message), 1),
        r("button", {
          type: "button",
          disabled: s(i),
          onClick: _[0] || (_[0] = //@ts-ignore
          (...p) => s(b) && s(b)(...p))
        }, "Try again", 8, mt)
      ])) : s(a) === null ? (l(), n("p", yt, " Account not found. ")) : (l(), n(O, { key: 3 }, [
        r("header", bt, [
          r("span", gt, g(T.value), 1),
          r("div", wt, [
            r("h2", $t, g(s(a).display_name), 1),
            r("p", kt, "@" + g(s(a).handle), 1)
          ]),
          v.value ? (l(), n("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(c),
            "aria-pressed": w.value,
            onClick: _[1] || (_[1] = //@ts-ignore
            (...p) => s(f) && s(f)(...p))
          }, g(w.value ? "Unfollow" : "Follow"), 9, It)) : q("", !0)
        ]),
        r("p", Tt, [
          r("span", null, [
            r("strong", null, g(s(a).followers_count), 1),
            _[2] || (_[2] = D(" followers", -1))
          ]),
          r("span", null, [
            r("strong", null, g(s(a).following_count), 1),
            _[3] || (_[3] = D(" following", -1))
          ]),
          u.value ? (l(), n("span", Pt, "Blocked")) : h.value ? (l(), n("span", At, "Muted")) : q("", !0)
        ]),
        s(d) ? (l(), n("p", Ct, g(s(d).message), 1)) : q("", !0)
      ], 64))
    ], 8, ht));
  }
}), Z = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, Ya = /* @__PURE__ */ Z(Rt, [["__scopeId", "data-v-b933c7e9"]]), xt = ["aria-busy"], Et = { class: "aloha-notifications__header" }, Ut = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, qt = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Bt = {
  key: 1,
  class: "aloha-notifications__status"
}, Mt = ["href"], Nt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Ft = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, Lt = ["disabled"], St = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Vt = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, Ot = { class: "aloha-notifications__text" }, Dt = ["onClick"], jt = ["datetime"], Gt = { class: "aloha-notifications__actions" }, Ht = ["onClick"], Wt = ["disabled", "aria-label", "onClick"], zt = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Qt = ["disabled"], Xt = { class: "aloha-notifications__footer" }, Jt = ["disabled"], Kt = ["disabled"], Yt = /* @__PURE__ */ K({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = pe(), i = x(null), c = U(() => i.value === !0), {
      notifications: d,
      unreadCount: f,
      loading: b,
      mutating: T,
      error: u,
      hasMore: h,
      loadMore: v,
      reload: w,
      dismiss: y,
      clear: _
    } = rt(20, c), p = U(() => a.loginUrl(M())), $ = U(() => i.value === !1 || u.value instanceof I && u.value.status === 401), R = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    de(async () => {
      try {
        i.value = await a.currentUser() !== null;
      } catch {
        i.value = !1;
      }
    });
    function m(S) {
      return R[S.type];
    }
    async function P(S) {
      S.post_id !== null && (await y(S.id), t("open-post", S.post_id));
    }
    async function k(S) {
      await y(S.id), t("open-actor", S.actor_id);
    }
    function E(S) {
      const F = new Date(S);
      return Number.isNaN(F.getTime()) ? S : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(F);
    }
    function M() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (S, F) => (l(), n("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(b)
    }, [
      r("header", Et, [
        F[4] || (F[4] = r("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (l(), n("span", Ut, g(s(f)) + " unread ", 1)) : q("", !0)
      ]),
      i.value === null ? (l(), n("p", qt, " Checking your session… ")) : $.value ? (l(), n("p", Bt, [
        r("a", { href: p.value }, "Sign in to see notifications", 8, Mt)
      ])) : s(b) && s(d).length === 0 ? (l(), n("p", Nt, " Loading notifications… ")) : s(u) && s(d).length === 0 ? (l(), n("div", Ft, [
        r("p", null, g(s(u).message), 1),
        r("button", {
          type: "button",
          disabled: s(b),
          onClick: F[0] || (F[0] = //@ts-ignore
          (...V) => s(w) && s(w)(...V))
        }, "Try again", 8, Lt)
      ])) : s(d).length === 0 ? (l(), n("p", St, " No notifications yet. ")) : (l(), n(O, { key: 5 }, [
        r("ul", Vt, [
          (l(!0), n(O, null, z(s(d), (V) => (l(), n("li", {
            key: V.id,
            class: "aloha-notifications__item"
          }, [
            r("p", Ot, [
              r("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (ee) => k(V)
              }, " @" + g(V.actor_id), 9, Dt),
              D(" " + g(m(V)), 1)
            ]),
            r("time", {
              class: "aloha-notifications__time",
              datetime: V.created_at
            }, g(E(V.created_at)), 9, jt),
            r("div", Gt, [
              V.post_id ? (l(), n("button", {
                key: 0,
                type: "button",
                onClick: (ee) => P(V)
              }, " View post ", 8, Ht)) : q("", !0),
              r("button", {
                type: "button",
                disabled: s(T),
                "aria-label": `Dismiss notification from ${V.actor_id}`,
                onClick: (ee) => s(y)(V.id)
              }, " Dismiss ", 8, Wt)
            ])
          ]))), 128))
        ]),
        s(u) ? (l(), n("p", zt, [
          D(g(s(u).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(b),
            onClick: F[1] || (F[1] = //@ts-ignore
            (...V) => s(v) && s(v)(...V))
          }, "Try again", 8, Qt)
        ])) : q("", !0),
        r("div", Xt, [
          s(h) && !s(u) ? (l(), n("button", {
            key: 0,
            type: "button",
            disabled: s(b),
            onClick: F[2] || (F[2] = //@ts-ignore
            (...V) => s(v) && s(v)(...V))
          }, g(s(b) ? "Loading…" : "Load more"), 9, Jt)) : q("", !0),
          r("button", {
            type: "button",
            disabled: s(T),
            onClick: F[3] || (F[3] = //@ts-ignore
            (...V) => s(_) && s(_)(...V))
          }, " Clear all ", 8, Kt)
        ])
      ], 64))
    ], 8, xt));
  }
}), Za = /* @__PURE__ */ Z(Yt, [["__scopeId", "data-v-5c1ebb69"]]), Zt = ["aria-label"], eo = { class: "aloha-post-card__header" }, to = { class: "aloha-post-card__author" }, oo = ["datetime"], ao = {
  key: 0,
  class: "aloha-post-card__warning"
}, so = { class: "aloha-post-card__content" }, lo = {
  key: 1,
  class: "aloha-post-card__content"
}, no = {
  key: 2,
  class: "aloha-post-card__quote"
}, io = ["href"], ro = { key: 1 }, uo = { key: 2 }, co = {
  key: 3,
  class: "aloha-post-card__poll"
}, po = { key: 0 }, fo = {
  key: 0,
  class: "aloha-post-card__poll-option"
}, ho = ["type", "name", "value", "checked", "onChange"], vo = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, _o = {
  key: 1,
  class: "aloha-post-card__poll-voted"
}, mo = ["disabled"], yo = {
  key: 4,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, bo = ["src", "poster", "aria-label"], go = ["src", "aria-label"], wo = ["src", "alt"], $o = {
  key: 5,
  class: "aloha-post-card__actions"
}, ko = ["aria-pressed"], Io = ["aria-pressed"], To = /* @__PURE__ */ K({
  __name: "PostCard",
  props: {
    post: {},
    allowVoting: { type: Boolean, default: !1 },
    allowActions: { type: Boolean, default: !1 }
  },
  emits: ["vote", "favourite", "bookmark"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = x([]);
    te(() => t.post.id, () => {
      i.value = [];
    });
    const c = U(() => t.allowVoting && t.post.poll !== void 0 && t.post.poll !== null && t.post.poll.voted !== !0), d = U(() => {
      const p = t.post.poll;
      if (!p || p.voted !== !0 || !p.own_votes || p.own_votes.length === 0)
        return null;
      const $ = p.own_votes.map((R) => {
        var m;
        return (m = p.options[R]) == null ? void 0 : m.title;
      }).filter((R) => R !== void 0);
      return $.length > 0 ? $.join(", ") : null;
    });
    function f(p, $) {
      var R;
      (R = t.post.poll) != null && R.multiple ? i.value = $ ? [.../* @__PURE__ */ new Set([...i.value, p])].sort((m, P) => m - P) : i.value.filter((m) => m !== p) : i.value = $ ? [p] : [];
    }
    const b = U(() => _(t.post.published_at)), T = U(() => {
      const p = t.post.poll;
      if (!p)
        return !1;
      const $ = new Date(p.expires_at).getTime();
      return !Number.isNaN($) && $ <= Date.now();
    }), u = U(() => {
      const p = t.post.poll;
      return p != null && (!p.hide_totals || T.value);
    }), h = U(() => {
      var p;
      return ((p = t.post.quoted_object_id) == null ? void 0 : p.trim()) ?? "";
    }), v = U(() => /^https?:\/\//i.test(h.value)), w = U(() => {
      switch (t.post.quote_state) {
        case "pending":
          return "authorization pending";
        case "rejected":
          return "quote rejected";
        case "revoked":
          return "quote revoked";
        default:
          return null;
      }
    });
    function y(p) {
      const $ = t.post.poll;
      return !$ || $.votes_count <= 0 ? 0 : Math.round(p / $.votes_count * 100);
    }
    function _(p) {
      const $ = new Date(p);
      return Number.isNaN($.getTime()) ? p : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format($);
    }
    return (p, $) => {
      var R;
      return l(), n("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        r("header", eo, [
          r("span", to, "@" + g(o.post.author_id), 1),
          r("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, g(b.value), 9, oo)
        ]),
        o.post.content_warning ? (l(), n("details", ao, [
          r("summary", null, "Content warning: " + g(o.post.content_warning), 1),
          r("p", so, g(o.post.content), 1)
        ])) : (l(), n("p", lo, g(o.post.content), 1)),
        h.value ? (l(), n("p", no, [
          $[3] || ($[3] = r("span", null, "Quoting", -1)),
          v.value ? (l(), n("a", {
            key: 0,
            href: h.value,
            target: "_blank",
            rel: "noopener noreferrer"
          }, g(h.value), 9, io)) : (l(), n("span", ro, g(h.value), 1)),
          w.value ? (l(), n("span", uo, "(" + g(w.value) + ")", 1)) : q("", !0)
        ])) : q("", !0),
        o.post.poll ? (l(), n("fieldset", co, [
          r("legend", null, [
            D(g(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            T.value ? (l(), n("span", po, " (ended)")) : q("", !0)
          ]),
          r("ul", null, [
            (l(!0), n(O, null, z(o.post.poll.options, (m, P) => (l(), n("li", { key: P }, [
              c.value && !T.value ? (l(), n("label", fo, [
                r("input", {
                  type: o.post.poll.multiple ? "checkbox" : "radio",
                  name: `aloha-poll-${o.post.id}`,
                  value: P,
                  checked: i.value.includes(P),
                  onChange: (k) => f(P, k.target.checked)
                }, null, 40, ho),
                D(" " + g(m.title), 1)
              ])) : (l(), n(O, { key: 1 }, [
                D(g(m.title), 1)
              ], 64)),
              u.value ? (l(), n(O, { key: 2 }, [
                r("span", null, "(" + g(m.votes_count) + " votes, " + g(y(m.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (l(), n("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: We({ width: `${y(m.votes_count)}%` })
                }, null, 4)) : q("", !0)
              ], 64)) : q("", !0)
            ]))), 128))
          ]),
          u.value ? (l(), n("p", vo, g(o.post.poll.votes_count) + " votes · " + g(o.post.poll.voters_count) + " voters ", 1)) : q("", !0),
          d.value ? (l(), n("p", _o, " You voted for: " + g(d.value), 1)) : q("", !0),
          c.value && !T.value ? (l(), n("button", {
            key: 2,
            type: "button",
            class: "aloha-post-card__poll-vote",
            disabled: i.value.length === 0,
            onClick: $[0] || ($[0] = (m) => a("vote", o.post.id, [...i.value].sort((P, k) => P - k)))
          }, " Vote ", 8, mo)) : q("", !0)
        ])) : q("", !0),
        (R = o.post.attachments) != null && R.length ? (l(), n("ul", yo, [
          (l(!0), n(O, null, z(o.post.attachments, (m) => (l(), n("li", {
            key: m.id
          }, [
            m.media_type === "video" ? (l(), n("video", {
              key: 0,
              src: m.url,
              poster: m.thumbnail_url ?? void 0,
              "aria-label": m.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, bo)) : m.media_type === "audio" ? (l(), n("audio", {
              key: 1,
              src: m.url,
              "aria-label": m.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, go)) : (l(), n("img", {
              key: 2,
              src: m.thumbnail_url ?? m.url,
              alt: m.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, wo))
          ]))), 128))
        ])) : q("", !0),
        o.allowActions ? (l(), n("div", $o, [
          r("button", {
            type: "button",
            "aria-pressed": o.post.favourited === !0,
            onClick: $[1] || ($[1] = (m) => a("favourite", o.post.id))
          }, g(o.post.favourited ? "Favourited" : "Favourite"), 9, ko),
          r("button", {
            type: "button",
            "aria-pressed": o.post.bookmarked === !0,
            onClick: $[2] || ($[2] = (m) => a("bookmark", o.post.id))
          }, g(o.post.bookmarked ? "Bookmarked" : "Bookmark"), 9, Io)
        ])) : q("", !0)
      ], 8, Zt);
    };
  }
}), ye = /* @__PURE__ */ Z(To, [["__scopeId", "data-v-8cc2599d"]]), Po = ["aria-busy"], Ao = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, Co = {
  key: 1,
  class: "aloha-composer__status"
}, Ro = ["href"], xo = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, Eo = {
  key: 0,
  class: "aloha-composer__reply-context"
}, Uo = {
  key: 1,
  class: "aloha-composer__quote-context"
}, qo = ["for"], Bo = ["id", "aria-invalid", "aria-describedby"], Mo = ["id"], No = {
  key: 2,
  class: "aloha-composer__attachments",
  "aria-label": "Attached media"
}, Fo = ["src", "alt"], Lo = {
  key: 1,
  class: "aloha-composer__attachment-kind"
}, So = ["aria-label", "onClick"], Vo = { class: "aloha-composer__toggle" }, Oo = {
  key: 3,
  class: "aloha-composer__field"
}, Do = ["for"], jo = ["id", "aria-invalid"], Go = { class: "aloha-composer__count" }, Ho = { class: "aloha-composer__toggle" }, Wo = {
  key: 4,
  class: "aloha-composer__poll"
}, zo = ["for"], Qo = ["id", "onUpdate:modelValue", "aria-invalid"], Xo = ["aria-label", "onClick"], Jo = { class: "aloha-composer__toggle" }, Ko = { class: "aloha-composer__toggle" }, Yo = { class: "aloha-composer__field" }, Zo = ["for"], ea = ["id"], ta = ["value"], oa = {
  key: 1,
  class: "aloha-composer__count"
}, aa = { class: "aloha-composer__field" }, sa = ["for"], la = ["id"], na = {
  key: 5,
  class: "aloha-composer__field"
}, ia = ["for"], ra = ["id", "aria-invalid", "aria-describedby"], ua = ["id"], ca = { class: "aloha-composer__field" }, da = ["for"], pa = ["id"], fa = ["value"], ha = {
  key: 6,
  class: "aloha-composer__error",
  role: "alert"
}, va = {
  key: 7,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, _a = ["disabled"];
let ma = 0;
const ya = /* @__PURE__ */ K({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    quotedPostId: { default: null },
    defaultVisibility: { default: "public" },
    defaultRecipientIds: { default: () => [] },
    defaultAttachments: { default: () => [] }
  },
  emits: ["created", "cancelReply", "cancelQuote"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = pe(), c = nt(), { submitting: d, error: f, submit: b, resetError: T } = it(), u = `aloha-composer-${++ma}`, h = x(null), v = x(""), w = x(""), y = x(!1), _ = x(t.defaultVisibility), p = x(t.defaultRecipientIds.join(", ")), $ = x([...t.defaultAttachments]), R = x(!1), m = x(["", ""]), P = x(!1), k = x(!1), E = x(3600), M = [
      { value: 300, label: "5 minutes" },
      { value: 3600, label: "1 hour" },
      { value: 86400, label: "1 day" },
      { value: 604800, label: "7 days" }
    ], S = x("everyone"), F = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], V = x(!1), ee = U(() => Array.from(v.value).length), ge = U(() => Array.from(w.value).length), fe = U(() => ee.value > ie), we = U(() => ge.value > re), $e = U(() => [...new Set(
      p.value.split(/[\s,;]+/).map((j) => j.trim()).filter((j) => j !== "")
    )]), ke = U(() => _.value === "direct" && $e.value.length === 0 && t.inReplyToId === null), ae = U(() => m.value.map((j) => j.trim())), Ie = U(() => R.value && (ae.value.length < 2 || ae.value.length > 4 || ae.value.some((j) => j === "" || Array.from(j).length > 50)));
    function Me() {
      m.value.length < 4 && (m.value = [...m.value, ""]);
    }
    function Ne(j) {
      $.value = $.value.filter((C) => C.id !== j);
    }
    function Fe(j) {
      m.value.length > 2 && (m.value = m.value.filter((C, A) => A !== j));
    }
    const Te = U(() => !c.isEnabled("posts")), Le = U(() => {
      switch (c.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), Pe = U(() => h.value === !0 && !Te.value && v.value.trim() !== "" && !fe.value && !we.value && !ke.value && !Ie.value && !d.value), Se = U(() => f.value instanceof I ? f.value.fields : {}), Ve = U(() => i.loginUrl(De()));
    de(async () => {
      try {
        h.value = await i.currentUser() !== null;
      } catch {
        h.value = !1;
      }
    });
    async function Oe() {
      if (V.value = !1, T(), !Pe.value)
        return;
      const j = await b({
        content: v.value,
        visibility: _.value,
        contentWarning: y.value ? w.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: S.value === "everyone" ? null : S.value,
        quotedPostId: t.quotedPostId,
        recipientIds: _.value === "direct" ? $e.value : void 0,
        poll: R.value ? {
          options: ae.value,
          multiple: P.value,
          hideTotals: k.value,
          expiresInSeconds: E.value
        } : void 0,
        attachmentIds: $.value.map((C) => C.id)
      });
      j !== null && (v.value = "", w.value = "", p.value = "", $.value = [], R.value = !1, m.value = ["", ""], P.value = !1, k.value = !1, E.value = 3600, y.value = !1, V.value = !0, a("created", j));
    }
    function De() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (j, C) => (l(), n("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(d)
    }, [
      h.value === null ? (l(), n("p", Ao, " Checking your session… ")) : h.value === !1 ? (l(), n("p", Co, [
        r("a", { href: Ve.value }, "Sign in to post", 8, Ro)
      ])) : Te.value ? (l(), n("p", xo, " Posting is not available on this instance. " + g(Le.value), 1)) : (l(), n("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: ze(Oe, ["prevent"])
      }, [
        o.inReplyToId !== null ? (l(), n("div", Eo, [
          C[12] || (C[12] = r("span", null, "Replying to a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: C[0] || (C[0] = (A) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : q("", !0),
        o.quotedPostId !== null ? (l(), n("div", Uo, [
          C[13] || (C[13] = r("span", null, "Quoting a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__quote-cancel",
            onClick: C[1] || (C[1] = (A) => a("cancelQuote"))
          }, " Cancel quote ")
        ])) : q("", !0),
        r("label", {
          for: `${u}-content`,
          class: "aloha-composer__label"
        }, g(o.inReplyToId !== null ? "Write a reply" : o.quotedPostId !== null ? "Write a quote post" : "What's new?"), 9, qo),
        W(r("textarea", {
          id: `${u}-content`,
          "onUpdate:modelValue": C[2] || (C[2] = (A) => v.value = A),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": fe.value,
          "aria-describedby": `${u}-count`
        }, null, 8, Bo), [
          [se, v.value]
        ]),
        r("p", {
          id: `${u}-count`,
          class: Qe(["aloha-composer__count", { "aloha-composer__count--over": fe.value }])
        }, g(ee.value) + " / " + g(s(ie)), 11, Mo),
        $.value.length > 0 ? (l(), n("ul", No, [
          (l(!0), n(O, null, z($.value, (A) => (l(), n("li", {
            key: A.id,
            class: "aloha-composer__attachment"
          }, [
            A.media_type === "image" ? (l(), n("img", {
              key: 0,
              src: A.thumbnail_url ?? A.url,
              alt: A.alt_text ?? ""
            }, null, 8, Fo)) : (l(), n("span", Lo, g(A.media_type), 1)),
            r("button", {
              type: "button",
              "aria-label": `Remove attachment ${A.alt_text ?? A.id}`,
              onClick: (H) => Ne(A.id)
            }, " Remove ", 8, So)
          ]))), 128))
        ])) : q("", !0),
        r("label", Vo, [
          W(r("input", {
            "onUpdate:modelValue": C[3] || (C[3] = (A) => y.value = A),
            type: "checkbox"
          }, null, 512), [
            [le, y.value]
          ]),
          C[14] || (C[14] = D(" Content warning ", -1))
        ]),
        y.value ? (l(), n("div", Oo, [
          r("label", {
            for: `${u}-warning`
          }, "Content warning", 8, Do),
          W(r("input", {
            id: `${u}-warning`,
            "onUpdate:modelValue": C[4] || (C[4] = (A) => w.value = A),
            type: "text",
            "aria-invalid": we.value
          }, null, 8, jo), [
            [se, w.value]
          ]),
          r("p", Go, g(ge.value) + " / " + g(s(re)), 1)
        ])) : q("", !0),
        r("label", Ho, [
          W(r("input", {
            "onUpdate:modelValue": C[5] || (C[5] = (A) => R.value = A),
            type: "checkbox"
          }, null, 512), [
            [le, R.value]
          ]),
          C[15] || (C[15] = D(" Add poll ", -1))
        ]),
        R.value ? (l(), n("fieldset", Wo, [
          C[18] || (C[18] = r("legend", null, "Poll", -1)),
          (l(!0), n(O, null, z(m.value, (A, H) => (l(), n("div", {
            key: H,
            class: "aloha-composer__poll-option"
          }, [
            r("label", {
              for: `${u}-poll-option-${H}`
            }, "Option " + g(H + 1), 9, zo),
            W(r("input", {
              id: `${u}-poll-option-${H}`,
              "onUpdate:modelValue": (Ae) => m.value[H] = Ae,
              type: "text",
              "aria-invalid": A.trim() !== "" && Array.from(A.trim()).length > 50
            }, null, 8, Qo), [
              [se, m.value[H]]
            ]),
            m.value.length > 2 ? (l(), n("button", {
              key: 0,
              type: "button",
              "aria-label": `Remove poll option ${H + 1}`,
              onClick: (Ae) => Fe(H)
            }, " Remove ", 8, Xo)) : q("", !0)
          ]))), 128)),
          m.value.length < 4 ? (l(), n("button", {
            key: 0,
            type: "button",
            class: "aloha-composer__poll-add",
            onClick: Me
          }, " Add option ")) : q("", !0),
          r("label", Jo, [
            W(r("input", {
              "onUpdate:modelValue": C[6] || (C[6] = (A) => P.value = A),
              type: "checkbox"
            }, null, 512), [
              [le, P.value]
            ]),
            C[16] || (C[16] = D(" Multiple choice ", -1))
          ]),
          r("label", Ko, [
            W(r("input", {
              "onUpdate:modelValue": C[7] || (C[7] = (A) => k.value = A),
              type: "checkbox"
            }, null, 512), [
              [le, k.value]
            ]),
            C[17] || (C[17] = D(" Hide totals until the poll ends ", -1))
          ]),
          r("div", Yo, [
            r("label", {
              for: `${u}-poll-expiry`
            }, "Poll ends after", 8, Zo),
            W(r("select", {
              id: `${u}-poll-expiry`,
              "onUpdate:modelValue": C[8] || (C[8] = (A) => E.value = A)
            }, [
              (l(), n(O, null, z(M, (A) => r("option", {
                key: A.value,
                value: A.value
              }, g(A.label), 9, ta)), 64))
            ], 8, ea), [
              [ve, E.value]
            ])
          ]),
          Ie.value ? (l(), n("p", oa, " A poll needs 2 to 4 options of at most 50 characters. ")) : q("", !0)
        ])) : q("", !0),
        r("div", aa, [
          r("label", {
            for: `${u}-visibility`
          }, "Visibility", 8, sa),
          W(r("select", {
            id: `${u}-visibility`,
            "onUpdate:modelValue": C[9] || (C[9] = (A) => _.value = A)
          }, [...C[19] || (C[19] = [
            r("option", { value: "public" }, "Public", -1),
            r("option", { value: "unlisted" }, "Unlisted", -1),
            r("option", { value: "followers" }, "Followers only", -1),
            r("option", { value: "direct" }, "Direct", -1)
          ])], 8, la), [
            [ve, _.value]
          ])
        ]),
        _.value === "direct" ? (l(), n("div", na, [
          r("label", {
            for: `${u}-recipients`
          }, "Recipients", 8, ia),
          W(r("input", {
            id: `${u}-recipients`,
            "onUpdate:modelValue": C[10] || (C[10] = (A) => p.value = A),
            type: "text",
            placeholder: "bob, carol",
            "aria-invalid": ke.value,
            "aria-describedby": `${u}-recipients-hint`
          }, null, 8, ra), [
            [se, p.value]
          ]),
          r("p", {
            id: `${u}-recipients-hint`,
            class: "aloha-composer__count"
          }, [
            o.inReplyToId !== null ? (l(), n(O, { key: 0 }, [
              D(" Leave blank to reply to the conversation participants, or add local account IDs separated by commas. ")
            ], 64)) : (l(), n(O, { key: 1 }, [
              D(" Local account IDs, separated by commas. ")
            ], 64))
          ], 8, ua)
        ])) : q("", !0),
        r("div", ca, [
          r("label", {
            for: `${u}-reply-policy`
          }, "Who can reply", 8, da),
          W(r("select", {
            id: `${u}-reply-policy`,
            "onUpdate:modelValue": C[11] || (C[11] = (A) => S.value = A)
          }, [
            (l(), n(O, null, z(F, (A) => r("option", {
              key: A.value,
              value: A.value
            }, g(A.label), 9, fa)), 64))
          ], 8, pa), [
            [ve, S.value]
          ])
        ]),
        s(f) ? (l(), n("p", ha, [
          D(g(s(f).message) + " ", 1),
          (l(!0), n(O, null, z(Se.value, (A, H) => (l(), n("span", {
            key: H,
            class: "aloha-composer__field-error"
          }, g(H) + ": " + g(A), 1))), 128))
        ])) : q("", !0),
        V.value ? (l(), n("p", va, " Posted. ")) : q("", !0),
        r("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !Pe.value
        }, g(s(d) ? "Posting…" : "Post"), 9, _a)
      ], 32))
    ], 8, Po));
  }
}), ba = /* @__PURE__ */ Z(ya, [["__scopeId", "data-v-d3900d73"]]), ga = ["aria-busy"], wa = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, $a = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, ka = ["disabled"], Ia = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Ta = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Pa = {
  key: 1,
  class: "aloha-post-detail__actions"
}, Aa = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, Ca = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Ra = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, xa = ["disabled"], Ea = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Ua = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, qa = ["disabled"], Ba = ["disabled"], Ma = {
  key: 3,
  class: "aloha-post-detail__error",
  role: "alert"
}, Na = ["disabled"], Fa = /* @__PURE__ */ K({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = ct(U(() => e.postId)), { post: a, loading: i, error: c, reload: d, replies: f, repliesLoading: b, repliesError: T, hasMoreReplies: u, reloadReplies: h, loadMoreReplies: v } = t, w = x(!1), y = x(!1), _ = Y(), p = x(null);
    async function $(k) {
      var E;
      p.value = null;
      try {
        a.value = ((E = a.value) == null ? void 0 : E.favourited) === !0 ? await _.unfavouritePost(k) : await _.favouritePost(k);
      } catch (M) {
        p.value = Q(M).message;
      }
    }
    async function R(k) {
      var E;
      p.value = null;
      try {
        a.value = ((E = a.value) == null ? void 0 : E.bookmarked) === !0 ? await _.unbookmarkPost(k) : await _.bookmarkPost(k);
      } catch (M) {
        p.value = Q(M).message;
      }
    }
    async function m(k, E) {
      p.value = null;
      try {
        await _.votePoll(k, E), await d();
      } catch (M) {
        p.value = Q(M).message;
      }
    }
    async function P() {
      const k = w.value;
      w.value = !1, y.value = !1, k && await h();
    }
    return (k, E) => (l(), n("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), n("p", wa, " Loading post… ")) : s(c) && s(a) === null ? (l(), n("div", $a, [
        r("p", null, g(s(c).message), 1),
        r("button", {
          type: "button",
          disabled: s(i),
          onClick: E[0] || (E[0] = //@ts-ignore
          (...M) => s(d) && s(d)(...M))
        }, "Try again", 8, ka)
      ])) : s(a) === null ? (l(), n("p", Ia, " Post not found. ")) : (l(), n(O, { key: 3 }, [
        Ee(ye, {
          post: s(a),
          "allow-voting": "",
          "allow-actions": "",
          onVote: m,
          onFavourite: $,
          onBookmark: R
        }, null, 8, ["post"]),
        p.value ? (l(), n("p", Ta, g(p.value), 1)) : q("", !0),
        !w.value && !y.value ? (l(), n("div", Pa, [
          r("button", {
            type: "button",
            class: "aloha-post-detail__reply-toggle",
            onClick: E[1] || (E[1] = (M) => w.value = !0)
          }, " Reply "),
          r("button", {
            type: "button",
            class: "aloha-post-detail__quote-toggle",
            onClick: E[2] || (E[2] = (M) => y.value = !0)
          }, " Quote ")
        ])) : (l(), Ce(ba, {
          key: 2,
          "in-reply-to-id": w.value ? s(a).id : null,
          "quoted-post-id": y.value ? s(a).id : null,
          onCreated: P,
          onCancelReply: E[3] || (E[3] = (M) => w.value = !1),
          onCancelQuote: E[4] || (E[4] = (M) => y.value = !1)
        }, null, 8, ["in-reply-to-id", "quoted-post-id"])),
        r("section", Aa, [
          E[9] || (E[9] = r("h3", null, "Replies", -1)),
          s(b) && s(f).length === 0 ? (l(), n("p", Ca, " Loading replies… ")) : s(T) && s(f).length === 0 ? (l(), n("div", Ra, [
            r("p", null, g(s(T).message), 1),
            r("button", {
              type: "button",
              disabled: s(b),
              onClick: E[5] || (E[5] = //@ts-ignore
              (...M) => s(h) && s(h)(...M))
            }, "Try again", 8, xa)
          ])) : s(f).length === 0 ? (l(), n("p", Ea, " No replies yet. ")) : (l(), n(O, { key: 3 }, [
            (l(!0), n(O, null, z(s(f), (M) => (l(), Ce(ye, {
              key: M.id,
              post: M
            }, null, 8, ["post"]))), 128)),
            s(T) ? (l(), n("p", Ua, [
              D(g(s(T).message) + " ", 1),
              r("button", {
                type: "button",
                disabled: s(b),
                onClick: E[6] || (E[6] = //@ts-ignore
                (...M) => s(h) && s(h)(...M))
              }, "Try again", 8, qa)
            ])) : q("", !0),
            s(u) ? (l(), n("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(b),
              onClick: E[7] || (E[7] = //@ts-ignore
              (...M) => s(v) && s(v)(...M))
            }, g(s(b) ? "Loading…" : "Load more replies"), 9, Ba)) : q("", !0)
          ], 64))
        ]),
        s(c) ? (l(), n("p", Ma, [
          D(g(s(c).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(i),
            onClick: E[8] || (E[8] = //@ts-ignore
            (...M) => s(d) && s(d)(...M))
          }, "Try again", 8, Na)
        ])) : q("", !0)
      ], 64))
    ], 8, ga));
  }
}), es = /* @__PURE__ */ Z(Fa, [["__scopeId", "data-v-e4e106dc"]]), La = ["aria-label", "aria-busy"], Sa = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Va = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Oa = ["disabled"], Da = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, ja = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Ga = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Ha = ["disabled"], Wa = ["disabled"], za = /* @__PURE__ */ K({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = U(() => {
      var v;
      return ((v = e.tag) == null ? void 0 : v.trim().replace(/^#/, "")) ?? "";
    }), a = U(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = U(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), c = U(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: d, loading: f, error: b, hasMore: T, loadMore: u, reload: h } = dt(e.limit, e.tag);
    return (v, w) => (l(), n("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(f)
    }, [
      s(f) && s(d).length === 0 ? (l(), n("p", Sa, g(i.value), 1)) : s(b) && s(d).length === 0 ? (l(), n("div", Va, [
        r("p", null, g(s(b).message), 1),
        r("button", {
          type: "button",
          disabled: s(f),
          onClick: w[0] || (w[0] = //@ts-ignore
          (...y) => s(h) && s(h)(...y))
        }, "Try again", 8, Oa)
      ])) : s(d).length === 0 ? (l(), n("p", Da, g(c.value), 1)) : (l(), n(O, { key: 3 }, [
        r("ul", ja, [
          (l(!0), n(O, null, z(s(d), (y) => (l(), n("li", {
            key: y.id
          }, [
            Ee(ye, { post: y }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(b) ? (l(), n("p", Ga, [
          D(g(s(b).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(f),
            onClick: w[1] || (w[1] = //@ts-ignore
            (...y) => s(u) && s(u)(...y))
          }, "Try again", 8, Ha)
        ])) : q("", !0),
        s(T) && !s(b) ? (l(), n("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(f),
          onClick: w[2] || (w[2] = //@ts-ignore
          (...y) => s(u) && s(u)(...y))
        }, g(s(f) ? "Loading…" : "Load more"), 9, Wa)) : q("", !0)
      ], 64))
    ], 8, La));
  }
}), ts = /* @__PURE__ */ Z(za, [["__scopeId", "data-v-af39db1b"]]);
class os {
  constructor(e = {}) {
    G(this, "apiBase");
    G(this, "contractVersion");
    G(this, "calls", []);
    G(this, "loginUrls", []);
    G(this, "navigations", []);
    G(this, "logoutCalls", 0);
    G(this, "user");
    G(this, "capabilitiesValue");
    G(this, "responses");
    this.apiBase = e.apiBase ?? "/api/v1", this.contractVersion = e.contractVersion ?? J, this.user = e.user ?? null, this.capabilitiesValue = e.capabilities ?? { media: !1, atproto: !1 }, this.responses = { ...e.responses ?? {} };
  }
  async currentUser() {
    return this.user;
  }
  async request(e) {
    const t = {
      method: e.method,
      path: e.path
    };
    e.query !== void 0 && (t.query = { ...e.query }), e.body !== void 0 && (t.body = e.body), this.calls.push(t);
    const a = this.responses[Qa(e)] ?? this.responses[`${e.method} ${e.path}`];
    if (a === void 0)
      throw new Error(`FakeHostBridge has no response for ${e.method} ${e.path}.`);
    const i = typeof a == "function" ? await a(e) : a;
    return {
      status: i.status ?? 200,
      headers: i.headers ?? {},
      body: i.body ?? ""
    };
  }
  loginUrl(e) {
    return this.loginUrls.push(e), `/login?return_to=${encodeURIComponent(e)}`;
  }
  async logout() {
    ++this.logoutCalls;
  }
  navigate(e) {
    this.navigations.push(e);
  }
  capabilities() {
    return { ...this.capabilitiesValue };
  }
  setResponse(e, t) {
    this.responses[e] = t;
  }
}
function Qa(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  Ya as ActorHeader,
  Xe as CORE_API_VERSION,
  Be as CoreApi,
  et as DEFAULT_NOTIFICATION_LIMIT,
  Ze as DEFAULT_TIMELINE_LIMIT,
  os as FakeHostBridge,
  J as HOST_BRIDGE_CONTRACT_VERSION,
  re as MAX_CONTENT_WARNING_LENGTH,
  tt as MAX_NOTIFICATION_LIMIT,
  ie as MAX_POST_LENGTH,
  qe as MAX_TIMELINE_LIMIT,
  Za as NotificationList,
  ye as PostCard,
  ba as PostComposer,
  es as PostDetail,
  ts as PublicTimeline,
  _e as UI_VERSION,
  I as UiApiError,
  oe as UiTransportError,
  Ye as assertHostBridgeCompatible,
  L as coreRoutes,
  Ka as createAlohaUi,
  Qa as fakeRequestKey,
  Ue as hostBridgeKey,
  be as isUiFailure,
  me as normalizeNotificationLimit,
  ue as normalizeTimelineLimit,
  st as useActorProfile,
  nt as useCapabilities,
  it as useComposer,
  Y as useCoreApi,
  pe as useHostBridge,
  rt as useNotifications,
  ct as usePostDetail,
  dt as usePublicTimeline
};
