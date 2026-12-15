var je = Object.defineProperty;
var Ge = (o, e, t) => e in o ? je(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var D = (o, e, t) => Ge(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as He, ref as x, shallowRef as Q, watch as te, onBeforeUnmount as ce, onMounted as de, toValue as he, defineComponent as K, computed as E, openBlock as l, createElementBlock as n, unref as s, createElementVNode as r, toDisplayString as $, Fragment as S, createCommentVNode as U, createTextVNode as V, renderList as H, normalizeStyle as We, withModifiers as ze, withDirectives as G, vModelText as se, normalizeClass as Qe, vModelCheckbox as le, vModelSelect as _e, createVNode as Ee, createBlock as Ce } from "vue";
const ve = "0.8.0", Xe = "v1", J = 1, Je = [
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
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${ve} implements contract ${J}.`
    );
  for (const a of Je)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${ve} implements contract ${J}.`
      );
  const e = o.contractVersion === void 0 ? J : o.contractVersion;
  if (!Number.isInteger(e) || e !== J)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${ve} (contract ${J}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Ke)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const Ue = Symbol("alohasocial.host-bridge");
function Qa(o) {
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
const N = `/api/${Xe}`, F = {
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
class T extends Error {
  constructor(t, a, i, c = {}) {
    super(i);
    D(this, "status");
    D(this, "code");
    D(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = c;
  }
}
class oe extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function be(o) {
  return o instanceof T || o instanceof oe;
}
const Ze = 20, qe = 40, et = 20, tt = 40, ie = 5e3, re = 200;
function ue(o) {
  return o === void 0 || !Number.isFinite(o) ? Ze : Math.min(qe, Math.max(1, Math.trunc(o)));
}
function ye(o) {
  return o === void 0 || !Number.isFinite(o) ? et : Math.min(tt, Math.max(1, Math.trunc(o)));
}
class Me {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimelinePage(e = {}) {
    return this.timelinePage(F.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new T(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(F.hashtagTimeline(a), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new T(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPostRepliesPage(e, t = {}) {
    if (e === "")
      throw new T(400, "invalid_post_id", "A post id is required.");
    return this.timelinePage(F.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new T(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: F.post(e)
    });
    if (!q(t) || !q(t.post))
      throw new T(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new T(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: F.account(e)
    });
    if (!q(t) || !q(t.account))
      throw new T(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new T(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: F.accountFollow(e)
    });
    return Re(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new T(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: F.accountFollow(e)
    });
    return Re(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(ye(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before), e.beforeId !== void 0 && e.beforeId !== "" && (t.before_id = e.beforeId);
    const a = await this.request({
      method: "GET",
      path: F.notifications,
      query: t
    });
    if (!q(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new T(502, "invalid_response", "The notification response is incomplete.");
    const i = typeof a.has_more == "boolean", c = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, p = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: i ? a.has_more : a.notifications.length === ye(e.limit),
      nextBefore: c,
      nextBeforeId: p ?? c
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new T(400, "invalid_notification_id", "A notification id is required.");
    await this.request({
      method: "POST",
      path: F.notificationDismiss(e)
    });
  }
  async clearNotifications() {
    const e = await this.request({
      method: "POST",
      path: F.notificationsClear
    });
    if (!q(e) || typeof e.cleared != "number")
      throw new T(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: F.notificationsUnreadCount
    });
    if (!q(e) || typeof e.count != "number")
      throw new T(502, "invalid_response", "The unread-count response has no count.");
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
      path: F.capabilities
    });
    if (!q(e) || !q(e.capabilities) || !q(e.viewer))
      throw new T(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !q(a))
      throw new T(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [p, f] of Object.entries(a)) {
      if (!q(f) || typeof f.enabled != "boolean")
        throw new T(502, "invalid_response", `The capability "${p}" is malformed.`);
      i[p] = {
        enabled: f.enabled,
        reason: typeof f.reason == "string" ? f.reason : null
      };
    }
    const c = e.viewer;
    if (typeof c.authenticated != "boolean" || !Array.isArray(c.scopes))
      throw new T(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: c.authenticated,
        scopes: c.scopes.filter((p) => typeof p == "string")
      }
    };
  }
  async createPost(e) {
    var k, b;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new T(400, "invalid_post", "A post needs text.");
    if (a > ie)
      throw new T(
        400,
        "invalid_post",
        `A post may be at most ${ie} characters long.`
      );
    const i = ((k = e.contentWarning) == null ? void 0 : k.trim()) ?? "";
    if (Array.from(i).length > re)
      throw new T(
        400,
        "invalid_post",
        `A content warning may be at most ${re} characters long.`
      );
    const c = e.visibility ?? "public", p = [...new Set(
      (e.recipientIds ?? []).map((w) => w.trim()).filter((w) => w !== "")
    )];
    if (p.length > 0 && c !== "direct")
      throw new T(
        400,
        "invalid_post",
        "Recipients are only used by direct posts.",
        { recipient_ids: "Recipients are only used by direct posts." }
      );
    const f = e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId.trim() !== "";
    if (c === "direct" && p.length === 0 && !f)
      throw new T(
        400,
        "invalid_post",
        "A direct post needs at least one local recipient.",
        { recipient_ids: "A direct post needs at least one local recipient." }
      );
    const g = {
      content: e.content,
      visibility: c
    };
    i !== "" && (g.content_warning = i), f && (g.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (g.reply_policy = e.replyPolicy);
    const P = ((b = e.quotedPostId) == null ? void 0 : b.trim()) ?? "";
    P !== "" && (g.quoted_post_id = P);
    let u = null;
    if (e.poll !== void 0 && e.poll !== null) {
      const w = e.poll.options.map((I) => I.trim());
      if (w.length < 2 || w.length > 4 || w.some((I) => I === "" || Array.from(I).length > 50))
        throw new T(
          400,
          "invalid_post",
          "A poll needs between 2 and 4 options of at most 50 characters.",
          { poll: "A poll needs between 2 and 4 options of at most 50 characters." }
        );
      const v = e.poll.expiresInSeconds;
      if (!Number.isInteger(v) || v < 300 || v > 604800)
        throw new T(
          400,
          "invalid_post",
          "A poll expiry must be between 300 and 604800 seconds.",
          { poll: "A poll expiry must be between 300 and 604800 seconds." }
        );
      u = {
        options: w,
        multiple: e.poll.multiple ?? !1,
        hide_totals: e.poll.hideTotals ?? !1,
        expires_in: v
      };
    }
    c === "direct" && p.length > 0 && (g.recipient_ids = p), u !== null && (g.poll = u);
    const h = [...new Set(
      (e.attachmentIds ?? []).map((w) => w.trim()).filter((w) => w !== "")
    )];
    h.length > 0 && (g.attachment_ids = h);
    const _ = await this.request({
      method: "POST",
      path: F.posts,
      body: g
    });
    if (!q(_) || !q(_.post))
      throw new T(502, "invalid_response", "The post response has no post object.");
    return _.post;
  }
  /**
   * Vote in a local poll. The core validates the positions (range,
   * duplicates, single vs multiple choice) and answers the updated
   * poll projection with `voted`/`own_votes` merged in; an identical
   * retry is idempotent there, so callers may simply retry.
   */
  async votePoll(e, t) {
    if (e.trim() === "")
      throw new T(400, "invalid_post", "A poll vote needs a post id.");
    if (t.length === 0 || t.some((i) => !Number.isInteger(i) || i < 0))
      throw new T(
        400,
        "invalid_post",
        "choices must be a non-empty list of poll option positions.",
        { choices: "choices must be a non-empty list of poll option positions." }
      );
    const a = await this.request({
      method: "POST",
      path: F.postPollVotes(e),
      body: { choices: t }
    });
    if (!q(a) || !q(a.poll))
      throw new T(502, "invalid_response", "The poll vote response has no poll object.");
    return a.poll;
  }
  /**
   * Saved feed subscriptions for the linked AT identity. Passing
   * `accountDid` scopes the list to that identity; omitting it returns
   * every linked identity's feeds so a host can group them.
   */
  async atprotoFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: F.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!q(t) || !Array.isArray(t.feeds))
      throw new T(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new T(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "POST",
      path: F.atprotoFeeds,
      body: a
    });
    if (!q(i) || !q(i.feed))
      throw new T(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new T(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t), await this.request({
      method: "DELETE",
      path: F.atprotoFeeds,
      query: a
    });
  }
  async atprotoSuggestedFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: F.atprotoFeedSuggested,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!q(t) || !Array.isArray(t.feeds))
      throw new T(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new T(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(qe, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: F.atprotoFeedTimeline,
      query: a
    });
    if (!q(i) || !Array.isArray(i.feed))
      throw new T(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: i.feed,
      cursor: typeof i.cursor == "string" ? i.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new T(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const i = await this.request({
      method: "GET",
      path: F.atprotoFeedGenerator,
      query: a
    });
    if (!q(i) || !q(i.feed))
      throw new T(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var h, _;
    const i = {
      limit: String(ue(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (i.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (i.before_id = t.beforeId);
    const c = await this.request({
      method: "GET",
      path: e,
      query: i
    }), p = c == null ? void 0 : c[a];
    if (!c || !Array.isArray(p))
      throw new T(502, "invalid_response", "The timeline response has no posts array.");
    const f = p, g = typeof c.next_before == "string" && c.next_before !== "" ? c.next_before : null, P = typeof c.next_before_id == "string" && c.next_before_id !== "" ? c.next_before_id : null, u = typeof c.has_more == "boolean";
    return {
      posts: f,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: u ? c.has_more : f.length === ue(t.limit),
      nextBefore: g ?? (u ? null : ((h = f.at(-1)) == null ? void 0 : h.published_at) ?? null),
      nextBeforeId: P ?? (u ? null : ((_ = f.at(-1)) == null ? void 0 : _.id) ?? null)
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
      throw new T(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function Re(o) {
  if (!q(o) || !q(o.relationship))
    throw new T(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new T(502, "invalid_response", "The relationship response is incomplete.");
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
    return new T(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = q(e) && q(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, c = q(t == null ? void 0 : t.fields) ? at(t.fields) : {};
  return new T(o.status, a, i, c);
}
function at(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function q(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Y() {
  return new Me(pe());
}
function z(o) {
  return be(o) ? o : new oe();
}
function st(o) {
  const e = Y(), t = x(null), a = x(!0), i = x(!1), c = Q(null);
  let p = 0, f = !1;
  async function g() {
    var _;
    const u = o.value.trim(), h = ++p;
    if (c.value = null, u === "") {
      t.value = null, a.value = !1, c.value = new T(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((_ = t.value) == null ? void 0 : _.id) !== u && (t.value = null);
    try {
      const k = await e.getAccount(u);
      !f && h === p && (t.value = k);
    } catch (k) {
      !f && h === p && (c.value = z(k));
    } finally {
      !f && h === p && (a.value = !1);
    }
  }
  async function P() {
    var _, k;
    const u = t.value;
    if (u === null || u.relationship === null || i.value)
      return;
    const h = p;
    i.value = !0, c.value = null;
    try {
      const b = u.relationship.following ? await e.unfollowAccount(u.id) : await e.followAccount(u.id);
      !f && h === p && ((_ = t.value) == null ? void 0 : _.id) === u.id && (t.value = { ...t.value, relationship: b });
    } catch (b) {
      !f && h === p && ((k = t.value) == null ? void 0 : k.id) === u.id && (c.value = z(b));
    } finally {
      !f && h === p && (i.value = !1);
    }
  }
  return te(o, () => void g(), { immediate: !0 }), ce(() => {
    f = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: c,
    toggleFollow: P,
    reload: g
  };
}
const ne = /* @__PURE__ */ new WeakMap();
function lt(o, e = !1) {
  let t = ne.get(o);
  return (t === void 0 || e) && (t = new Me(o).capabilities(), ne.set(o, t), t.catch(() => {
    ne.get(o) === t && ne.delete(o);
  })), t;
}
function nt() {
  const o = pe(), e = x(null), t = x(null), a = x(!1), i = Q(null);
  let c = !1;
  async function p(u) {
    a.value = !0, i.value = null;
    try {
      const h = await lt(o, u);
      e.value = h.capabilities, t.value = h.viewer;
    } catch (h) {
      i.value = z(h);
    } finally {
      a.value = !1;
    }
  }
  function f() {
    c || (c = !0, p(!1));
  }
  return f(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: i,
    isEnabled: (u) => {
      var _;
      const h = e.value;
      return h === null ? !0 : ((_ = h.features[u]) == null ? void 0 : _.enabled) === !0;
    },
    reason: (u) => {
      const h = e.value;
      if (h === null)
        return null;
      const _ = h.features[u];
      return _ === void 0 ? "not_configured" : _.reason;
    },
    reload: () => p(!0)
  };
}
function it() {
  const o = Y(), e = x(!1), t = Q(null);
  async function a(i) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(i);
    } catch (c) {
      return t.value = z(c), null;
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
  const t = Y(), a = ye(o), i = x([]), c = x(0), p = x(!0), f = x(!1), g = Q(null), P = x(!1);
  let u = !1, h = !1, _ = 0, k = null;
  function b() {
    _++, i.value = [], c.value = 0, P.value = !1, g.value = null, k = null, h = !1, p.value = !0;
  }
  async function w(R) {
    if (R)
      _++, h = !0;
    else if (p.value || !P.value)
      return;
    const y = _, d = R ? null : k;
    if (!R && (d === null || d.before === null && d.beforeId === null)) {
      P.value = !1;
      return;
    }
    p.value = !0, g.value = null;
    try {
      const m = await t.notifications(
        d === null ? { limit: a } : {
          limit: a,
          ...d.before !== null ? { before: d.before } : {},
          ...d.beforeId !== null ? { beforeId: d.beforeId } : {}
        }
      );
      if (u || y !== _)
        return;
      i.value = R ? m.notifications : ut(i.value, m.notifications), c.value = m.unreadCount, k = { before: m.nextBefore, beforeId: m.nextBeforeId }, P.value = m.hasMore && (m.nextBefore !== null || m.nextBeforeId !== null) && (m.nextBefore !== (d == null ? void 0 : d.before) || m.nextBeforeId !== (d == null ? void 0 : d.beforeId));
    } catch (m) {
      !u && y === _ && (g.value = z(m));
    } finally {
      !u && y === _ && (p.value = !1);
    }
  }
  async function v(R) {
    if (f.value)
      return;
    _++;
    const y = _;
    f.value = !0, g.value = null;
    try {
      if (await t.dismissNotification(R), u || _ !== y)
        return;
      const d = i.value.some((m) => m.id === R);
      i.value = i.value.filter((m) => m.id !== R), d && (c.value = Math.max(0, c.value - 1));
    } catch (d) {
      !u && _ === y && (g.value = z(d));
    } finally {
      f.value = !1;
    }
  }
  async function I() {
    if (!f.value) {
      _++, f.value = !0, g.value = null;
      try {
        if (await t.clearNotifications(), u)
          return;
        i.value = [], c.value = 0, P.value = !1, k = null;
      } catch (R) {
        u || (g.value = z(R));
      } finally {
        f.value = !1;
      }
    }
  }
  return e === void 0 ? de(() => {
    w(!0);
  }) : te(e, (R) => {
    R ? w(!0) : h && b();
  }, { immediate: !0 }), ce(() => {
    u = !0, _++;
  }), {
    notifications: i,
    unreadCount: c,
    loading: p,
    mutating: f,
    error: g,
    hasMore: P,
    loadMore: () => w(!1),
    reload: () => w(!0),
    dismiss: v,
    clear: I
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
  const e = Y(), t = x(null), a = x(!0), i = Q(null), c = x([]), p = x(!0), f = Q(null), g = x(!1);
  let P = !1, u = 0, h = 0, _ = null, k = null;
  async function b(v) {
    const I = ++h, R = he(o);
    p.value = !0, f.value = null, v || (c.value = [], g.value = !1, _ = null, k = null);
    try {
      const y = v ? {
        ..._ !== null ? { before: _ } : {},
        ...k !== null ? { beforeId: k } : {}
      } : {}, d = await e.getPostRepliesPage(R, y);
      if (P || I !== h)
        return;
      c.value = v ? [...c.value, ...d.posts] : d.posts, g.value = d.hasMore, _ = d.nextBefore, k = d.nextBeforeId;
    } catch (y) {
      !P && I === h && (f.value = xe(y));
    } finally {
      !P && I === h && (p.value = !1);
    }
  }
  async function w() {
    const v = ++u, I = he(o);
    a.value = !0, i.value = null, t.value = null, b(!1);
    try {
      const R = await e.getPost(I);
      if (P || v !== u)
        return;
      t.value = R;
    } catch (R) {
      !P && v === u && (i.value = xe(R));
    } finally {
      !P && v === u && (a.value = !1);
    }
  }
  return te(() => he(o), () => {
    w();
  }, { immediate: !0 }), ce(() => {
    P = !0, u++, h++;
  }), {
    post: t,
    loading: a,
    error: i,
    replies: c,
    repliesLoading: p,
    repliesError: f,
    hasMoreReplies: g,
    reload: w,
    reloadReplies: () => b(!1),
    loadMoreReplies: () => b(!0)
  };
}
function xe(o) {
  return be(o) ? o : new oe();
}
function dt(o, e) {
  const t = Y(), a = typeof o == "object" && o !== null && "value" in o ? o : null, i = a === null ? ue(o) : null, c = typeof e == "object" && e !== null && "value" in e ? e : null, p = c === null ? (e == null ? void 0 : e.trim()) ?? "" : "", f = x([]), g = x(!0), P = Q(null), u = x(!1);
  let h = !1, _ = !1, k = 0, b = null;
  function w() {
    return a === null ? i : ue(a.value);
  }
  function v() {
    return c === null ? p : (c.value ?? "").trim().replace(/^#/, "");
  }
  async function I(y) {
    if (y)
      k++, _ = !0;
    else if (g.value || !u.value)
      return;
    const d = k, m = y ? null : b;
    if (!y && (m === null || m.before === null && m.beforeId === null)) {
      u.value = !1;
      return;
    }
    g.value = !0, P.value = null;
    const W = w(), X = v();
    try {
      const B = m === null ? { limit: W } : {
        limit: W,
        ...m.before !== null ? { before: m.before } : {},
        ...m.beforeId !== null ? { beforeId: m.beforeId } : {}
      }, M = X === "" ? await t.publicTimelinePage(B) : await t.hashtagTimelinePage(X, B);
      if (h || d !== k)
        return;
      f.value = y ? M.posts : pt(f.value, M.posts), b = {
        before: M.nextBefore,
        beforeId: M.nextBeforeId
      }, u.value = M.hasMore && (M.nextBefore !== null || M.nextBeforeId !== null) && (M.nextBefore !== (m == null ? void 0 : m.before) || M.nextBeforeId !== (m == null ? void 0 : m.beforeId));
    } catch (B) {
      !h && d === k && (P.value = ft(B));
    } finally {
      !h && d === k && (g.value = !1);
    }
  }
  de(() => {
    I(!0);
  });
  const R = [];
  return c !== null && R.push(c), a !== null && R.push(a), R.length > 0 && te(R, () => {
    _ && (f.value = [], b = null, u.value = !1, P.value = null, I(!0));
  }), ce(() => {
    h = !0, k++;
  }), {
    posts: f,
    loading: g,
    error: P,
    hasMore: u,
    loadMore: () => I(!1),
    reload: () => I(!0)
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
const ht = ["aria-busy"], _t = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, vt = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, yt = ["disabled"], mt = {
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
    const e = o, t = E(() => e.accountId), { account: a, loading: i, busy: c, error: p, toggleFollow: f, reload: g } = st(t), P = E(() => {
      var w, v;
      const b = ((v = (w = a.value) == null ? void 0 : w.display_name) == null ? void 0 : v.trim()) ?? "";
      return b === "" ? "?" : Array.from(b).slice(0, 2).join("").toUpperCase();
    }), u = E(() => {
      var b, w;
      return ((w = (b = a.value) == null ? void 0 : b.relationship) == null ? void 0 : w.blocking) === !0;
    }), h = E(() => {
      var b, w;
      return ((w = (b = a.value) == null ? void 0 : b.relationship) == null ? void 0 : w.muting) === !0;
    }), _ = E(() => {
      var b;
      return ((b = a.value) == null ? void 0 : b.relationship) != null && !u.value;
    }), k = E(() => {
      var b, w;
      return ((w = (b = a.value) == null ? void 0 : b.relationship) == null ? void 0 : w.following) === !0;
    });
    return (b, w) => (l(), n("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), n("p", _t, " Loading profile… ")) : s(p) && s(a) === null ? (l(), n("div", vt, [
        r("p", null, $(s(p).message), 1),
        r("button", {
          type: "button",
          disabled: s(i),
          onClick: w[0] || (w[0] = //@ts-ignore
          (...v) => s(g) && s(g)(...v))
        }, "Try again", 8, yt)
      ])) : s(a) === null ? (l(), n("p", mt, " Account not found. ")) : (l(), n(S, { key: 3 }, [
        r("header", bt, [
          r("span", gt, $(P.value), 1),
          r("div", wt, [
            r("h2", $t, $(s(a).display_name), 1),
            r("p", kt, "@" + $(s(a).handle), 1)
          ]),
          _.value ? (l(), n("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(c),
            "aria-pressed": k.value,
            onClick: w[1] || (w[1] = //@ts-ignore
            (...v) => s(f) && s(f)(...v))
          }, $(k.value ? "Unfollow" : "Follow"), 9, It)) : U("", !0)
        ]),
        r("p", Tt, [
          r("span", null, [
            r("strong", null, $(s(a).followers_count), 1),
            w[2] || (w[2] = V(" followers", -1))
          ]),
          r("span", null, [
            r("strong", null, $(s(a).following_count), 1),
            w[3] || (w[3] = V(" following", -1))
          ]),
          u.value ? (l(), n("span", Pt, "Blocked")) : h.value ? (l(), n("span", At, "Muted")) : U("", !0)
        ]),
        s(p) ? (l(), n("p", Ct, $(s(p).message), 1)) : U("", !0)
      ], 64))
    ], 8, ht));
  }
}), Z = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, Xa = /* @__PURE__ */ Z(Rt, [["__scopeId", "data-v-b933c7e9"]]), xt = ["aria-busy"], Et = { class: "aloha-notifications__header" }, Ut = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, qt = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Mt = {
  key: 1,
  class: "aloha-notifications__status"
}, Nt = ["href"], Bt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Lt = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, Ft = ["disabled"], St = {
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
    const t = e, a = pe(), i = x(null), c = E(() => i.value === !0), {
      notifications: p,
      unreadCount: f,
      loading: g,
      mutating: P,
      error: u,
      hasMore: h,
      loadMore: _,
      reload: k,
      dismiss: b,
      clear: w
    } = rt(20, c), v = E(() => a.loginUrl(X())), I = E(() => i.value === !1 || u.value instanceof T && u.value.status === 401), R = {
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
    function y(B) {
      return R[B.type];
    }
    async function d(B) {
      B.post_id !== null && (await b(B.id), t("open-post", B.post_id));
    }
    async function m(B) {
      await b(B.id), t("open-actor", B.actor_id);
    }
    function W(B) {
      const M = new Date(B);
      return Number.isNaN(M.getTime()) ? B : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(M);
    }
    function X() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (B, M) => (l(), n("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(g)
    }, [
      r("header", Et, [
        M[4] || (M[4] = r("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (l(), n("span", Ut, $(s(f)) + " unread ", 1)) : U("", !0)
      ]),
      i.value === null ? (l(), n("p", qt, " Checking your session… ")) : I.value ? (l(), n("p", Mt, [
        r("a", { href: v.value }, "Sign in to see notifications", 8, Nt)
      ])) : s(g) && s(p).length === 0 ? (l(), n("p", Bt, " Loading notifications… ")) : s(u) && s(p).length === 0 ? (l(), n("div", Lt, [
        r("p", null, $(s(u).message), 1),
        r("button", {
          type: "button",
          disabled: s(g),
          onClick: M[0] || (M[0] = //@ts-ignore
          (...L) => s(k) && s(k)(...L))
        }, "Try again", 8, Ft)
      ])) : s(p).length === 0 ? (l(), n("p", St, " No notifications yet. ")) : (l(), n(S, { key: 5 }, [
        r("ul", Vt, [
          (l(!0), n(S, null, H(s(p), (L) => (l(), n("li", {
            key: L.id,
            class: "aloha-notifications__item"
          }, [
            r("p", Ot, [
              r("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (ee) => m(L)
              }, " @" + $(L.actor_id), 9, Dt),
              V(" " + $(y(L)), 1)
            ]),
            r("time", {
              class: "aloha-notifications__time",
              datetime: L.created_at
            }, $(W(L.created_at)), 9, jt),
            r("div", Gt, [
              L.post_id ? (l(), n("button", {
                key: 0,
                type: "button",
                onClick: (ee) => d(L)
              }, " View post ", 8, Ht)) : U("", !0),
              r("button", {
                type: "button",
                disabled: s(P),
                "aria-label": `Dismiss notification from ${L.actor_id}`,
                onClick: (ee) => s(b)(L.id)
              }, " Dismiss ", 8, Wt)
            ])
          ]))), 128))
        ]),
        s(u) ? (l(), n("p", zt, [
          V($(s(u).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(g),
            onClick: M[1] || (M[1] = //@ts-ignore
            (...L) => s(_) && s(_)(...L))
          }, "Try again", 8, Qt)
        ])) : U("", !0),
        r("div", Xt, [
          s(h) && !s(u) ? (l(), n("button", {
            key: 0,
            type: "button",
            disabled: s(g),
            onClick: M[2] || (M[2] = //@ts-ignore
            (...L) => s(_) && s(_)(...L))
          }, $(s(g) ? "Loading…" : "Load more"), 9, Jt)) : U("", !0),
          r("button", {
            type: "button",
            disabled: s(P),
            onClick: M[3] || (M[3] = //@ts-ignore
            (...L) => s(w) && s(w)(...L))
          }, " Clear all ", 8, Kt)
        ])
      ], 64))
    ], 8, xt));
  }
}), Ja = /* @__PURE__ */ Z(Yt, [["__scopeId", "data-v-5c1ebb69"]]), Zt = ["aria-label"], eo = { class: "aloha-post-card__header" }, to = { class: "aloha-post-card__author" }, oo = ["datetime"], ao = {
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
}, ho = ["type", "name", "value", "checked", "onChange"], _o = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, vo = {
  key: 1,
  class: "aloha-post-card__poll-voted"
}, yo = ["disabled"], mo = {
  key: 4,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, bo = ["src", "poster", "aria-label"], go = ["src", "aria-label"], wo = ["src", "alt"], $o = /* @__PURE__ */ K({
  __name: "PostCard",
  props: {
    post: {},
    allowVoting: { type: Boolean, default: !1 }
  },
  emits: ["vote"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = x([]);
    te(() => t.post.id, () => {
      i.value = [];
    });
    const c = E(() => t.allowVoting && t.post.poll !== void 0 && t.post.poll !== null && t.post.poll.voted !== !0), p = E(() => {
      const v = t.post.poll;
      if (!v || v.voted !== !0 || !v.own_votes || v.own_votes.length === 0)
        return null;
      const I = v.own_votes.map((R) => {
        var y;
        return (y = v.options[R]) == null ? void 0 : y.title;
      }).filter((R) => R !== void 0);
      return I.length > 0 ? I.join(", ") : null;
    });
    function f(v, I) {
      var R;
      (R = t.post.poll) != null && R.multiple ? i.value = I ? [.../* @__PURE__ */ new Set([...i.value, v])].sort((y, d) => y - d) : i.value.filter((y) => y !== v) : i.value = I ? [v] : [];
    }
    const g = E(() => w(t.post.published_at)), P = E(() => {
      const v = t.post.poll;
      if (!v)
        return !1;
      const I = new Date(v.expires_at).getTime();
      return !Number.isNaN(I) && I <= Date.now();
    }), u = E(() => {
      const v = t.post.poll;
      return v != null && (!v.hide_totals || P.value);
    }), h = E(() => {
      var v;
      return ((v = t.post.quoted_object_id) == null ? void 0 : v.trim()) ?? "";
    }), _ = E(() => /^https?:\/\//i.test(h.value)), k = E(() => {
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
    function b(v) {
      const I = t.post.poll;
      return !I || I.votes_count <= 0 ? 0 : Math.round(v / I.votes_count * 100);
    }
    function w(v) {
      const I = new Date(v);
      return Number.isNaN(I.getTime()) ? v : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(I);
    }
    return (v, I) => {
      var R;
      return l(), n("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        r("header", eo, [
          r("span", to, "@" + $(o.post.author_id), 1),
          r("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, $(g.value), 9, oo)
        ]),
        o.post.content_warning ? (l(), n("details", ao, [
          r("summary", null, "Content warning: " + $(o.post.content_warning), 1),
          r("p", so, $(o.post.content), 1)
        ])) : (l(), n("p", lo, $(o.post.content), 1)),
        h.value ? (l(), n("p", no, [
          I[1] || (I[1] = r("span", null, "Quoting", -1)),
          _.value ? (l(), n("a", {
            key: 0,
            href: h.value,
            target: "_blank",
            rel: "noopener noreferrer"
          }, $(h.value), 9, io)) : (l(), n("span", ro, $(h.value), 1)),
          k.value ? (l(), n("span", uo, "(" + $(k.value) + ")", 1)) : U("", !0)
        ])) : U("", !0),
        o.post.poll ? (l(), n("fieldset", co, [
          r("legend", null, [
            V($(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            P.value ? (l(), n("span", po, " (ended)")) : U("", !0)
          ]),
          r("ul", null, [
            (l(!0), n(S, null, H(o.post.poll.options, (y, d) => (l(), n("li", { key: d }, [
              c.value && !P.value ? (l(), n("label", fo, [
                r("input", {
                  type: o.post.poll.multiple ? "checkbox" : "radio",
                  name: `aloha-poll-${o.post.id}`,
                  value: d,
                  checked: i.value.includes(d),
                  onChange: (m) => f(d, m.target.checked)
                }, null, 40, ho),
                V(" " + $(y.title), 1)
              ])) : (l(), n(S, { key: 1 }, [
                V($(y.title), 1)
              ], 64)),
              u.value ? (l(), n(S, { key: 2 }, [
                r("span", null, "(" + $(y.votes_count) + " votes, " + $(b(y.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (l(), n("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: We({ width: `${b(y.votes_count)}%` })
                }, null, 4)) : U("", !0)
              ], 64)) : U("", !0)
            ]))), 128))
          ]),
          u.value ? (l(), n("p", _o, $(o.post.poll.votes_count) + " votes · " + $(o.post.poll.voters_count) + " voters ", 1)) : U("", !0),
          p.value ? (l(), n("p", vo, " You voted for: " + $(p.value), 1)) : U("", !0),
          c.value && !P.value ? (l(), n("button", {
            key: 2,
            type: "button",
            class: "aloha-post-card__poll-vote",
            disabled: i.value.length === 0,
            onClick: I[0] || (I[0] = (y) => a("vote", o.post.id, [...i.value].sort((d, m) => d - m)))
          }, " Vote ", 8, yo)) : U("", !0)
        ])) : U("", !0),
        (R = o.post.attachments) != null && R.length ? (l(), n("ul", mo, [
          (l(!0), n(S, null, H(o.post.attachments, (y) => (l(), n("li", {
            key: y.id
          }, [
            y.media_type === "video" ? (l(), n("video", {
              key: 0,
              src: y.url,
              poster: y.thumbnail_url ?? void 0,
              "aria-label": y.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, bo)) : y.media_type === "audio" ? (l(), n("audio", {
              key: 1,
              src: y.url,
              "aria-label": y.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, go)) : (l(), n("img", {
              key: 2,
              src: y.thumbnail_url ?? y.url,
              alt: y.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, wo))
          ]))), 128))
        ])) : U("", !0)
      ], 8, Zt);
    };
  }
}), me = /* @__PURE__ */ Z($o, [["__scopeId", "data-v-7161546f"]]), ko = ["aria-busy"], Io = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, To = {
  key: 1,
  class: "aloha-composer__status"
}, Po = ["href"], Ao = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, Co = {
  key: 0,
  class: "aloha-composer__reply-context"
}, Ro = {
  key: 1,
  class: "aloha-composer__quote-context"
}, xo = ["for"], Eo = ["id", "aria-invalid", "aria-describedby"], Uo = ["id"], qo = {
  key: 2,
  class: "aloha-composer__attachments",
  "aria-label": "Attached media"
}, Mo = ["src", "alt"], No = {
  key: 1,
  class: "aloha-composer__attachment-kind"
}, Bo = ["aria-label", "onClick"], Lo = { class: "aloha-composer__toggle" }, Fo = {
  key: 3,
  class: "aloha-composer__field"
}, So = ["for"], Vo = ["id", "aria-invalid"], Oo = { class: "aloha-composer__count" }, Do = { class: "aloha-composer__toggle" }, jo = {
  key: 4,
  class: "aloha-composer__poll"
}, Go = ["for"], Ho = ["id", "onUpdate:modelValue", "aria-invalid"], Wo = ["aria-label", "onClick"], zo = { class: "aloha-composer__toggle" }, Qo = { class: "aloha-composer__toggle" }, Xo = { class: "aloha-composer__field" }, Jo = ["for"], Ko = ["id"], Yo = ["value"], Zo = {
  key: 1,
  class: "aloha-composer__count"
}, ea = { class: "aloha-composer__field" }, ta = ["for"], oa = ["id"], aa = {
  key: 5,
  class: "aloha-composer__field"
}, sa = ["for"], la = ["id", "aria-invalid", "aria-describedby"], na = ["id"], ia = { class: "aloha-composer__field" }, ra = ["for"], ua = ["id"], ca = ["value"], da = {
  key: 6,
  class: "aloha-composer__error",
  role: "alert"
}, pa = {
  key: 7,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, fa = ["disabled"];
let ha = 0;
const _a = /* @__PURE__ */ K({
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
    const t = o, a = e, i = pe(), c = nt(), { submitting: p, error: f, submit: g, resetError: P } = it(), u = `aloha-composer-${++ha}`, h = x(null), _ = x(""), k = x(""), b = x(!1), w = x(t.defaultVisibility), v = x(t.defaultRecipientIds.join(", ")), I = x([...t.defaultAttachments]), R = x(!1), y = x(["", ""]), d = x(!1), m = x(!1), W = x(3600), X = [
      { value: 300, label: "5 minutes" },
      { value: 3600, label: "1 hour" },
      { value: 86400, label: "1 day" },
      { value: 604800, label: "7 days" }
    ], B = x("everyone"), M = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], L = x(!1), ee = E(() => Array.from(_.value).length), ge = E(() => Array.from(k.value).length), fe = E(() => ee.value > ie), we = E(() => ge.value > re), $e = E(() => [...new Set(
      v.value.split(/[\s,;]+/).map((O) => O.trim()).filter((O) => O !== "")
    )]), ke = E(() => w.value === "direct" && $e.value.length === 0 && t.inReplyToId === null), ae = E(() => y.value.map((O) => O.trim())), Ie = E(() => R.value && (ae.value.length < 2 || ae.value.length > 4 || ae.value.some((O) => O === "" || Array.from(O).length > 50)));
    function Ne() {
      y.value.length < 4 && (y.value = [...y.value, ""]);
    }
    function Be(O) {
      I.value = I.value.filter((C) => C.id !== O);
    }
    function Le(O) {
      y.value.length > 2 && (y.value = y.value.filter((C, A) => A !== O));
    }
    const Te = E(() => !c.isEnabled("posts")), Fe = E(() => {
      switch (c.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), Pe = E(() => h.value === !0 && !Te.value && _.value.trim() !== "" && !fe.value && !we.value && !ke.value && !Ie.value && !p.value), Se = E(() => f.value instanceof T ? f.value.fields : {}), Ve = E(() => i.loginUrl(De()));
    de(async () => {
      try {
        h.value = await i.currentUser() !== null;
      } catch {
        h.value = !1;
      }
    });
    async function Oe() {
      if (L.value = !1, P(), !Pe.value)
        return;
      const O = await g({
        content: _.value,
        visibility: w.value,
        contentWarning: b.value ? k.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: B.value === "everyone" ? null : B.value,
        quotedPostId: t.quotedPostId,
        recipientIds: w.value === "direct" ? $e.value : void 0,
        poll: R.value ? {
          options: ae.value,
          multiple: d.value,
          hideTotals: m.value,
          expiresInSeconds: W.value
        } : void 0,
        attachmentIds: I.value.map((C) => C.id)
      });
      O !== null && (_.value = "", k.value = "", v.value = "", I.value = [], R.value = !1, y.value = ["", ""], d.value = !1, m.value = !1, W.value = 3600, b.value = !1, L.value = !0, a("created", O));
    }
    function De() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (O, C) => (l(), n("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(p)
    }, [
      h.value === null ? (l(), n("p", Io, " Checking your session… ")) : h.value === !1 ? (l(), n("p", To, [
        r("a", { href: Ve.value }, "Sign in to post", 8, Po)
      ])) : Te.value ? (l(), n("p", Ao, " Posting is not available on this instance. " + $(Fe.value), 1)) : (l(), n("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: ze(Oe, ["prevent"])
      }, [
        o.inReplyToId !== null ? (l(), n("div", Co, [
          C[12] || (C[12] = r("span", null, "Replying to a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: C[0] || (C[0] = (A) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : U("", !0),
        o.quotedPostId !== null ? (l(), n("div", Ro, [
          C[13] || (C[13] = r("span", null, "Quoting a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__quote-cancel",
            onClick: C[1] || (C[1] = (A) => a("cancelQuote"))
          }, " Cancel quote ")
        ])) : U("", !0),
        r("label", {
          for: `${u}-content`,
          class: "aloha-composer__label"
        }, $(o.inReplyToId !== null ? "Write a reply" : o.quotedPostId !== null ? "Write a quote post" : "What's new?"), 9, xo),
        G(r("textarea", {
          id: `${u}-content`,
          "onUpdate:modelValue": C[2] || (C[2] = (A) => _.value = A),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": fe.value,
          "aria-describedby": `${u}-count`
        }, null, 8, Eo), [
          [se, _.value]
        ]),
        r("p", {
          id: `${u}-count`,
          class: Qe(["aloha-composer__count", { "aloha-composer__count--over": fe.value }])
        }, $(ee.value) + " / " + $(s(ie)), 11, Uo),
        I.value.length > 0 ? (l(), n("ul", qo, [
          (l(!0), n(S, null, H(I.value, (A) => (l(), n("li", {
            key: A.id,
            class: "aloha-composer__attachment"
          }, [
            A.media_type === "image" ? (l(), n("img", {
              key: 0,
              src: A.thumbnail_url ?? A.url,
              alt: A.alt_text ?? ""
            }, null, 8, Mo)) : (l(), n("span", No, $(A.media_type), 1)),
            r("button", {
              type: "button",
              "aria-label": `Remove attachment ${A.alt_text ?? A.id}`,
              onClick: (j) => Be(A.id)
            }, " Remove ", 8, Bo)
          ]))), 128))
        ])) : U("", !0),
        r("label", Lo, [
          G(r("input", {
            "onUpdate:modelValue": C[3] || (C[3] = (A) => b.value = A),
            type: "checkbox"
          }, null, 512), [
            [le, b.value]
          ]),
          C[14] || (C[14] = V(" Content warning ", -1))
        ]),
        b.value ? (l(), n("div", Fo, [
          r("label", {
            for: `${u}-warning`
          }, "Content warning", 8, So),
          G(r("input", {
            id: `${u}-warning`,
            "onUpdate:modelValue": C[4] || (C[4] = (A) => k.value = A),
            type: "text",
            "aria-invalid": we.value
          }, null, 8, Vo), [
            [se, k.value]
          ]),
          r("p", Oo, $(ge.value) + " / " + $(s(re)), 1)
        ])) : U("", !0),
        r("label", Do, [
          G(r("input", {
            "onUpdate:modelValue": C[5] || (C[5] = (A) => R.value = A),
            type: "checkbox"
          }, null, 512), [
            [le, R.value]
          ]),
          C[15] || (C[15] = V(" Add poll ", -1))
        ]),
        R.value ? (l(), n("fieldset", jo, [
          C[18] || (C[18] = r("legend", null, "Poll", -1)),
          (l(!0), n(S, null, H(y.value, (A, j) => (l(), n("div", {
            key: j,
            class: "aloha-composer__poll-option"
          }, [
            r("label", {
              for: `${u}-poll-option-${j}`
            }, "Option " + $(j + 1), 9, Go),
            G(r("input", {
              id: `${u}-poll-option-${j}`,
              "onUpdate:modelValue": (Ae) => y.value[j] = Ae,
              type: "text",
              "aria-invalid": A.trim() !== "" && Array.from(A.trim()).length > 50
            }, null, 8, Ho), [
              [se, y.value[j]]
            ]),
            y.value.length > 2 ? (l(), n("button", {
              key: 0,
              type: "button",
              "aria-label": `Remove poll option ${j + 1}`,
              onClick: (Ae) => Le(j)
            }, " Remove ", 8, Wo)) : U("", !0)
          ]))), 128)),
          y.value.length < 4 ? (l(), n("button", {
            key: 0,
            type: "button",
            class: "aloha-composer__poll-add",
            onClick: Ne
          }, " Add option ")) : U("", !0),
          r("label", zo, [
            G(r("input", {
              "onUpdate:modelValue": C[6] || (C[6] = (A) => d.value = A),
              type: "checkbox"
            }, null, 512), [
              [le, d.value]
            ]),
            C[16] || (C[16] = V(" Multiple choice ", -1))
          ]),
          r("label", Qo, [
            G(r("input", {
              "onUpdate:modelValue": C[7] || (C[7] = (A) => m.value = A),
              type: "checkbox"
            }, null, 512), [
              [le, m.value]
            ]),
            C[17] || (C[17] = V(" Hide totals until the poll ends ", -1))
          ]),
          r("div", Xo, [
            r("label", {
              for: `${u}-poll-expiry`
            }, "Poll ends after", 8, Jo),
            G(r("select", {
              id: `${u}-poll-expiry`,
              "onUpdate:modelValue": C[8] || (C[8] = (A) => W.value = A)
            }, [
              (l(), n(S, null, H(X, (A) => r("option", {
                key: A.value,
                value: A.value
              }, $(A.label), 9, Yo)), 64))
            ], 8, Ko), [
              [_e, W.value]
            ])
          ]),
          Ie.value ? (l(), n("p", Zo, " A poll needs 2 to 4 options of at most 50 characters. ")) : U("", !0)
        ])) : U("", !0),
        r("div", ea, [
          r("label", {
            for: `${u}-visibility`
          }, "Visibility", 8, ta),
          G(r("select", {
            id: `${u}-visibility`,
            "onUpdate:modelValue": C[9] || (C[9] = (A) => w.value = A)
          }, [...C[19] || (C[19] = [
            r("option", { value: "public" }, "Public", -1),
            r("option", { value: "unlisted" }, "Unlisted", -1),
            r("option", { value: "followers" }, "Followers only", -1),
            r("option", { value: "direct" }, "Direct", -1)
          ])], 8, oa), [
            [_e, w.value]
          ])
        ]),
        w.value === "direct" ? (l(), n("div", aa, [
          r("label", {
            for: `${u}-recipients`
          }, "Recipients", 8, sa),
          G(r("input", {
            id: `${u}-recipients`,
            "onUpdate:modelValue": C[10] || (C[10] = (A) => v.value = A),
            type: "text",
            placeholder: "bob, carol",
            "aria-invalid": ke.value,
            "aria-describedby": `${u}-recipients-hint`
          }, null, 8, la), [
            [se, v.value]
          ]),
          r("p", {
            id: `${u}-recipients-hint`,
            class: "aloha-composer__count"
          }, [
            o.inReplyToId !== null ? (l(), n(S, { key: 0 }, [
              V(" Leave blank to reply to the conversation participants, or add local account IDs separated by commas. ")
            ], 64)) : (l(), n(S, { key: 1 }, [
              V(" Local account IDs, separated by commas. ")
            ], 64))
          ], 8, na)
        ])) : U("", !0),
        r("div", ia, [
          r("label", {
            for: `${u}-reply-policy`
          }, "Who can reply", 8, ra),
          G(r("select", {
            id: `${u}-reply-policy`,
            "onUpdate:modelValue": C[11] || (C[11] = (A) => B.value = A)
          }, [
            (l(), n(S, null, H(M, (A) => r("option", {
              key: A.value,
              value: A.value
            }, $(A.label), 9, ca)), 64))
          ], 8, ua), [
            [_e, B.value]
          ])
        ]),
        s(f) ? (l(), n("p", da, [
          V($(s(f).message) + " ", 1),
          (l(!0), n(S, null, H(Se.value, (A, j) => (l(), n("span", {
            key: j,
            class: "aloha-composer__field-error"
          }, $(j) + ": " + $(A), 1))), 128))
        ])) : U("", !0),
        L.value ? (l(), n("p", pa, " Posted. ")) : U("", !0),
        r("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !Pe.value
        }, $(s(p) ? "Posting…" : "Post"), 9, fa)
      ], 32))
    ], 8, ko));
  }
}), va = /* @__PURE__ */ Z(_a, [["__scopeId", "data-v-d3900d73"]]), ya = ["aria-busy"], ma = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, ba = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, ga = ["disabled"], wa = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, $a = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, ka = {
  key: 1,
  class: "aloha-post-detail__actions"
}, Ia = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, Ta = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Pa = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Aa = ["disabled"], Ca = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Ra = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, xa = ["disabled"], Ea = ["disabled"], Ua = {
  key: 3,
  class: "aloha-post-detail__error",
  role: "alert"
}, qa = ["disabled"], Ma = /* @__PURE__ */ K({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = ct(E(() => e.postId)), { post: a, loading: i, error: c, reload: p, replies: f, repliesLoading: g, repliesError: P, hasMoreReplies: u, reloadReplies: h, loadMoreReplies: _ } = t, k = x(!1), b = x(!1), w = Y(), v = x(null);
    async function I(y, d) {
      v.value = null;
      try {
        await w.votePoll(y, d), await p();
      } catch (m) {
        v.value = z(m).message;
      }
    }
    async function R() {
      const y = k.value;
      k.value = !1, b.value = !1, y && await h();
    }
    return (y, d) => (l(), n("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), n("p", ma, " Loading post… ")) : s(c) && s(a) === null ? (l(), n("div", ba, [
        r("p", null, $(s(c).message), 1),
        r("button", {
          type: "button",
          disabled: s(i),
          onClick: d[0] || (d[0] = //@ts-ignore
          (...m) => s(p) && s(p)(...m))
        }, "Try again", 8, ga)
      ])) : s(a) === null ? (l(), n("p", wa, " Post not found. ")) : (l(), n(S, { key: 3 }, [
        Ee(me, {
          post: s(a),
          "allow-voting": "",
          onVote: I
        }, null, 8, ["post"]),
        v.value ? (l(), n("p", $a, $(v.value), 1)) : U("", !0),
        !k.value && !b.value ? (l(), n("div", ka, [
          r("button", {
            type: "button",
            class: "aloha-post-detail__reply-toggle",
            onClick: d[1] || (d[1] = (m) => k.value = !0)
          }, " Reply "),
          r("button", {
            type: "button",
            class: "aloha-post-detail__quote-toggle",
            onClick: d[2] || (d[2] = (m) => b.value = !0)
          }, " Quote ")
        ])) : (l(), Ce(va, {
          key: 2,
          "in-reply-to-id": k.value ? s(a).id : null,
          "quoted-post-id": b.value ? s(a).id : null,
          onCreated: R,
          onCancelReply: d[3] || (d[3] = (m) => k.value = !1),
          onCancelQuote: d[4] || (d[4] = (m) => b.value = !1)
        }, null, 8, ["in-reply-to-id", "quoted-post-id"])),
        r("section", Ia, [
          d[9] || (d[9] = r("h3", null, "Replies", -1)),
          s(g) && s(f).length === 0 ? (l(), n("p", Ta, " Loading replies… ")) : s(P) && s(f).length === 0 ? (l(), n("div", Pa, [
            r("p", null, $(s(P).message), 1),
            r("button", {
              type: "button",
              disabled: s(g),
              onClick: d[5] || (d[5] = //@ts-ignore
              (...m) => s(h) && s(h)(...m))
            }, "Try again", 8, Aa)
          ])) : s(f).length === 0 ? (l(), n("p", Ca, " No replies yet. ")) : (l(), n(S, { key: 3 }, [
            (l(!0), n(S, null, H(s(f), (m) => (l(), Ce(me, {
              key: m.id,
              post: m
            }, null, 8, ["post"]))), 128)),
            s(P) ? (l(), n("p", Ra, [
              V($(s(P).message) + " ", 1),
              r("button", {
                type: "button",
                disabled: s(g),
                onClick: d[6] || (d[6] = //@ts-ignore
                (...m) => s(h) && s(h)(...m))
              }, "Try again", 8, xa)
            ])) : U("", !0),
            s(u) ? (l(), n("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(g),
              onClick: d[7] || (d[7] = //@ts-ignore
              (...m) => s(_) && s(_)(...m))
            }, $(s(g) ? "Loading…" : "Load more replies"), 9, Ea)) : U("", !0)
          ], 64))
        ]),
        s(c) ? (l(), n("p", Ua, [
          V($(s(c).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(i),
            onClick: d[8] || (d[8] = //@ts-ignore
            (...m) => s(p) && s(p)(...m))
          }, "Try again", 8, qa)
        ])) : U("", !0)
      ], 64))
    ], 8, ya));
  }
}), Ka = /* @__PURE__ */ Z(Ma, [["__scopeId", "data-v-802aca8e"]]), Na = ["aria-label", "aria-busy"], Ba = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, La = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Fa = ["disabled"], Sa = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Va = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Oa = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Da = ["disabled"], ja = ["disabled"], Ga = /* @__PURE__ */ K({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = E(() => {
      var _;
      return ((_ = e.tag) == null ? void 0 : _.trim().replace(/^#/, "")) ?? "";
    }), a = E(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = E(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), c = E(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: p, loading: f, error: g, hasMore: P, loadMore: u, reload: h } = dt(e.limit, e.tag);
    return (_, k) => (l(), n("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(f)
    }, [
      s(f) && s(p).length === 0 ? (l(), n("p", Ba, $(i.value), 1)) : s(g) && s(p).length === 0 ? (l(), n("div", La, [
        r("p", null, $(s(g).message), 1),
        r("button", {
          type: "button",
          disabled: s(f),
          onClick: k[0] || (k[0] = //@ts-ignore
          (...b) => s(h) && s(h)(...b))
        }, "Try again", 8, Fa)
      ])) : s(p).length === 0 ? (l(), n("p", Sa, $(c.value), 1)) : (l(), n(S, { key: 3 }, [
        r("ul", Va, [
          (l(!0), n(S, null, H(s(p), (b) => (l(), n("li", {
            key: b.id
          }, [
            Ee(me, { post: b }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(g) ? (l(), n("p", Oa, [
          V($(s(g).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(f),
            onClick: k[1] || (k[1] = //@ts-ignore
            (...b) => s(u) && s(u)(...b))
          }, "Try again", 8, Da)
        ])) : U("", !0),
        s(P) && !s(g) ? (l(), n("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(f),
          onClick: k[2] || (k[2] = //@ts-ignore
          (...b) => s(u) && s(u)(...b))
        }, $(s(f) ? "Loading…" : "Load more"), 9, ja)) : U("", !0)
      ], 64))
    ], 8, Na));
  }
}), Ya = /* @__PURE__ */ Z(Ga, [["__scopeId", "data-v-af39db1b"]]);
class Za {
  constructor(e = {}) {
    D(this, "apiBase");
    D(this, "contractVersion");
    D(this, "calls", []);
    D(this, "loginUrls", []);
    D(this, "navigations", []);
    D(this, "logoutCalls", 0);
    D(this, "user");
    D(this, "capabilitiesValue");
    D(this, "responses");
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
    const a = this.responses[Ha(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function Ha(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  Xa as ActorHeader,
  Xe as CORE_API_VERSION,
  Me as CoreApi,
  et as DEFAULT_NOTIFICATION_LIMIT,
  Ze as DEFAULT_TIMELINE_LIMIT,
  Za as FakeHostBridge,
  J as HOST_BRIDGE_CONTRACT_VERSION,
  re as MAX_CONTENT_WARNING_LENGTH,
  tt as MAX_NOTIFICATION_LIMIT,
  ie as MAX_POST_LENGTH,
  qe as MAX_TIMELINE_LIMIT,
  Ja as NotificationList,
  me as PostCard,
  va as PostComposer,
  Ka as PostDetail,
  Ya as PublicTimeline,
  ve as UI_VERSION,
  T as UiApiError,
  oe as UiTransportError,
  Ye as assertHostBridgeCompatible,
  F as coreRoutes,
  Qa as createAlohaUi,
  Ha as fakeRequestKey,
  Ue as hostBridgeKey,
  be as isUiFailure,
  ye as normalizeNotificationLimit,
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
