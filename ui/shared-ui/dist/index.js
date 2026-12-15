var je = Object.defineProperty;
var Ge = (o, e, t) => e in o ? je(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var D = (o, e, t) => Ge(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as He, ref as P, shallowRef as Q, watch as ue, onBeforeUnmount as ce, onMounted as de, toValue as he, defineComponent as K, computed as C, openBlock as l, createElementBlock as i, unref as s, createElementVNode as r, toDisplayString as b, Fragment as S, createCommentVNode as U, createTextVNode as V, renderList as H, normalizeStyle as We, withModifiers as ze, withDirectives as G, vModelText as ae, normalizeClass as Qe, vModelCheckbox as se, vModelSelect as _e, createVNode as Ee, createBlock as xe } from "vue";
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
function ja(o) {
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
const L = `/api/${Xe}`, F = {
  publicTimeline: `${L}/timelines/public`,
  hashtagTimelinePattern: `${L}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${L}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${L}/posts`,
  postPattern: `${L}/posts/{id}`,
  post: (o) => `${L}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${L}/posts/{id}/replies`,
  postReplies: (o) => `${L}/posts/${encodeURIComponent(o)}/replies`,
  accountPattern: `${L}/accounts/{id}`,
  account: (o) => `${L}/accounts/${encodeURIComponent(o)}`,
  accountFollowPattern: `${L}/accounts/{id}/follow`,
  accountFollow: (o) => `${L}/accounts/${encodeURIComponent(o)}/follow`,
  notifications: `${L}/notifications`,
  notificationDismissPattern: `${L}/notifications/{id}/dismiss`,
  notificationDismiss: (o) => `${L}/notifications/${encodeURIComponent(o)}/dismiss`,
  notificationsClear: `${L}/notifications/clear`,
  notificationsUnreadCount: `${L}/notifications/unread_count`,
  capabilities: `${L}/capabilities`,
  atprotoFeeds: `${L}/atproto/feeds`,
  atprotoFeedSuggested: `${L}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${L}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${L}/atproto/feed-generators`
};
class I extends Error {
  constructor(t, a, u, c = {}) {
    super(u);
    D(this, "status");
    D(this, "code");
    D(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = c;
  }
}
class ee extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function be(o) {
  return o instanceof I || o instanceof ee;
}
const Ze = 20, qe = 40, et = 20, tt = 40, le = 5e3, ie = 200;
function re(o) {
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
      throw new I(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(F.hashtagTimeline(a), t);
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
    return this.timelinePage(F.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new I(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: F.post(e)
    });
    if (!q(t) || !q(t.post))
      throw new I(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: F.account(e)
    });
    if (!q(t) || !q(t.account))
      throw new I(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: F.accountFollow(e)
    });
    return Re(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_account_id", "An account id is required.");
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
      throw new I(502, "invalid_response", "The notification response is incomplete.");
    const u = typeof a.has_more == "boolean", c = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, h = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: u ? a.has_more : a.notifications.length === ye(e.limit),
      nextBefore: c,
      nextBeforeId: h ?? c
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new I(400, "invalid_notification_id", "A notification id is required.");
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
      throw new I(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: F.notificationsUnreadCount
    });
    if (!q(e) || typeof e.count != "number")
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
      path: F.capabilities
    });
    if (!q(e) || !q(e.capabilities) || !q(e.viewer))
      throw new I(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !q(a))
      throw new I(502, "invalid_response", "The capabilities response has no feature map.");
    const u = {};
    for (const [h, f] of Object.entries(a)) {
      if (!q(f) || typeof f.enabled != "boolean")
        throw new I(502, "invalid_response", `The capability "${h}" is malformed.`);
      u[h] = {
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
        features: u
      },
      viewer: {
        authenticated: c.authenticated,
        scopes: c.scopes.filter((h) => typeof h == "string")
      }
    };
  }
  async createPost(e) {
    var p, y;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new I(400, "invalid_post", "A post needs text.");
    if (a > le)
      throw new I(
        400,
        "invalid_post",
        `A post may be at most ${le} characters long.`
      );
    const u = ((p = e.contentWarning) == null ? void 0 : p.trim()) ?? "";
    if (Array.from(u).length > ie)
      throw new I(
        400,
        "invalid_post",
        `A content warning may be at most ${ie} characters long.`
      );
    const c = e.visibility ?? "public", h = [...new Set(
      (e.recipientIds ?? []).map((m) => m.trim()).filter((m) => m !== "")
    )];
    if (h.length > 0 && c !== "direct")
      throw new I(
        400,
        "invalid_post",
        "Recipients are only used by direct posts.",
        { recipient_ids: "Recipients are only used by direct posts." }
      );
    const f = e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId.trim() !== "";
    if (c === "direct" && h.length === 0 && !f)
      throw new I(
        400,
        "invalid_post",
        "A direct post needs at least one local recipient.",
        { recipient_ids: "A direct post needs at least one local recipient." }
      );
    const v = {
      content: e.content,
      visibility: c
    };
    u !== "" && (v.content_warning = u), f && (v.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (v.reply_policy = e.replyPolicy);
    const T = ((y = e.quotedPostId) == null ? void 0 : y.trim()) ?? "";
    T !== "" && (v.quoted_post_id = T);
    let n = null;
    if (e.poll !== void 0 && e.poll !== null) {
      const m = e.poll.options.map((w) => w.trim());
      if (m.length < 2 || m.length > 4 || m.some((w) => w === "" || Array.from(w).length > 50))
        throw new I(
          400,
          "invalid_post",
          "A poll needs between 2 and 4 options of at most 50 characters.",
          { poll: "A poll needs between 2 and 4 options of at most 50 characters." }
        );
      const R = e.poll.expiresInSeconds;
      if (!Number.isInteger(R) || R < 300 || R > 604800)
        throw new I(
          400,
          "invalid_post",
          "A poll expiry must be between 300 and 604800 seconds.",
          { poll: "A poll expiry must be between 300 and 604800 seconds." }
        );
      n = {
        options: m,
        multiple: e.poll.multiple ?? !1,
        hide_totals: e.poll.hideTotals ?? !1,
        expires_in: R
      };
    }
    c === "direct" && h.length > 0 && (v.recipient_ids = h), n !== null && (v.poll = n);
    const d = [...new Set(
      (e.attachmentIds ?? []).map((m) => m.trim()).filter((m) => m !== "")
    )];
    d.length > 0 && (v.attachment_ids = d);
    const _ = await this.request({
      method: "POST",
      path: F.posts,
      body: v
    });
    if (!q(_) || !q(_.post))
      throw new I(502, "invalid_response", "The post response has no post object.");
    return _.post;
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
    const u = await this.request({
      method: "POST",
      path: F.atprotoFeeds,
      body: a
    });
    if (!q(u) || !q(u.feed))
      throw new I(502, "invalid_response", "The subscribe response has no feed object.");
    return u.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new I(400, "invalid_feed", "A feed must be an at:// URI.");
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
    const u = await this.request({
      method: "GET",
      path: F.atprotoFeedTimeline,
      query: a
    });
    if (!q(u) || !Array.isArray(u.feed))
      throw new I(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: u.feed,
      cursor: typeof u.cursor == "string" ? u.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new I(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const u = await this.request({
      method: "GET",
      path: F.atprotoFeedGenerator,
      query: a
    });
    if (!q(u) || !q(u.feed))
      throw new I(502, "invalid_response", "The generator response has no feed object.");
    return u.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var d, _;
    const u = {
      limit: String(re(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (u.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (u.before_id = t.beforeId);
    const c = await this.request({
      method: "GET",
      path: e,
      query: u
    }), h = c == null ? void 0 : c[a];
    if (!c || !Array.isArray(h))
      throw new I(502, "invalid_response", "The timeline response has no posts array.");
    const f = h, v = typeof c.next_before == "string" && c.next_before !== "" ? c.next_before : null, T = typeof c.next_before_id == "string" && c.next_before_id !== "" ? c.next_before_id : null, n = typeof c.has_more == "boolean";
    return {
      posts: f,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: n ? c.has_more : f.length === re(t.limit),
      nextBefore: v ?? (n ? null : ((d = f.at(-1)) == null ? void 0 : d.published_at) ?? null),
      nextBeforeId: T ?? (n ? null : ((_ = f.at(-1)) == null ? void 0 : _.id) ?? null)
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
      throw new ee();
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
  if (!q(o) || !q(o.relationship))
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
  const t = q(e) && q(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", u = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, c = q(t == null ? void 0 : t.fields) ? at(t.fields) : {};
  return new I(o.status, a, u, c);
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
function te() {
  return new Me(pe());
}
function z(o) {
  return be(o) ? o : new ee();
}
function st(o) {
  const e = te(), t = P(null), a = P(!0), u = P(!1), c = Q(null);
  let h = 0, f = !1;
  async function v() {
    var _;
    const n = o.value.trim(), d = ++h;
    if (c.value = null, n === "") {
      t.value = null, a.value = !1, c.value = new I(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((_ = t.value) == null ? void 0 : _.id) !== n && (t.value = null);
    try {
      const p = await e.getAccount(n);
      !f && d === h && (t.value = p);
    } catch (p) {
      !f && d === h && (c.value = z(p));
    } finally {
      !f && d === h && (a.value = !1);
    }
  }
  async function T() {
    var _, p;
    const n = t.value;
    if (n === null || n.relationship === null || u.value)
      return;
    const d = h;
    u.value = !0, c.value = null;
    try {
      const y = n.relationship.following ? await e.unfollowAccount(n.id) : await e.followAccount(n.id);
      !f && d === h && ((_ = t.value) == null ? void 0 : _.id) === n.id && (t.value = { ...t.value, relationship: y });
    } catch (y) {
      !f && d === h && ((p = t.value) == null ? void 0 : p.id) === n.id && (c.value = z(y));
    } finally {
      !f && d === h && (u.value = !1);
    }
  }
  return ue(o, () => void v(), { immediate: !0 }), ce(() => {
    f = !0;
  }), {
    account: t,
    loading: a,
    busy: u,
    error: c,
    toggleFollow: T,
    reload: v
  };
}
const ne = /* @__PURE__ */ new WeakMap();
function nt(o, e = !1) {
  let t = ne.get(o);
  return (t === void 0 || e) && (t = new Me(o).capabilities(), ne.set(o, t), t.catch(() => {
    ne.get(o) === t && ne.delete(o);
  })), t;
}
function lt() {
  const o = pe(), e = P(null), t = P(null), a = P(!1), u = Q(null);
  let c = !1;
  async function h(n) {
    a.value = !0, u.value = null;
    try {
      const d = await nt(o, n);
      e.value = d.capabilities, t.value = d.viewer;
    } catch (d) {
      u.value = z(d);
    } finally {
      a.value = !1;
    }
  }
  function f() {
    c || (c = !0, h(!1));
  }
  return f(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: u,
    isEnabled: (n) => {
      var _;
      const d = e.value;
      return d === null ? !0 : ((_ = d.features[n]) == null ? void 0 : _.enabled) === !0;
    },
    reason: (n) => {
      const d = e.value;
      if (d === null)
        return null;
      const _ = d.features[n];
      return _ === void 0 ? "not_configured" : _.reason;
    },
    reload: () => h(!0)
  };
}
function it() {
  const o = te(), e = P(!1), t = Q(null);
  async function a(u) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(u);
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
  const t = te(), a = ye(o), u = P([]), c = P(0), h = P(!0), f = P(!1), v = Q(null), T = P(!1);
  let n = !1, d = !1, _ = 0, p = null;
  function y() {
    _++, u.value = [], c.value = 0, T.value = !1, v.value = null, p = null, d = !1, h.value = !0;
  }
  async function m(g) {
    if (g)
      _++, d = !0;
    else if (h.value || !T.value)
      return;
    const E = _, x = g ? null : p;
    if (!g && (x === null || x.before === null && x.beforeId === null)) {
      T.value = !1;
      return;
    }
    h.value = !0, v.value = null;
    try {
      const A = await t.notifications(
        x === null ? { limit: a } : {
          limit: a,
          ...x.before !== null ? { before: x.before } : {},
          ...x.beforeId !== null ? { beforeId: x.beforeId } : {}
        }
      );
      if (n || E !== _)
        return;
      u.value = g ? A.notifications : ut(u.value, A.notifications), c.value = A.unreadCount, p = { before: A.nextBefore, beforeId: A.nextBeforeId }, T.value = A.hasMore && (A.nextBefore !== null || A.nextBeforeId !== null) && (A.nextBefore !== (x == null ? void 0 : x.before) || A.nextBeforeId !== (x == null ? void 0 : x.beforeId));
    } catch (A) {
      !n && E === _ && (v.value = z(A));
    } finally {
      !n && E === _ && (h.value = !1);
    }
  }
  async function R(g) {
    if (f.value)
      return;
    _++;
    const E = _;
    f.value = !0, v.value = null;
    try {
      if (await t.dismissNotification(g), n || _ !== E)
        return;
      const x = u.value.some((A) => A.id === g);
      u.value = u.value.filter((A) => A.id !== g), x && (c.value = Math.max(0, c.value - 1));
    } catch (x) {
      !n && _ === E && (v.value = z(x));
    } finally {
      f.value = !1;
    }
  }
  async function w() {
    if (!f.value) {
      _++, f.value = !0, v.value = null;
      try {
        if (await t.clearNotifications(), n)
          return;
        u.value = [], c.value = 0, T.value = !1, p = null;
      } catch (g) {
        n || (v.value = z(g));
      } finally {
        f.value = !1;
      }
    }
  }
  return e === void 0 ? de(() => {
    m(!0);
  }) : ue(e, (g) => {
    g ? m(!0) : d && y();
  }, { immediate: !0 }), ce(() => {
    n = !0, _++;
  }), {
    notifications: u,
    unreadCount: c,
    loading: h,
    mutating: f,
    error: v,
    hasMore: T,
    loadMore: () => m(!1),
    reload: () => m(!0),
    dismiss: R,
    clear: w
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
  const e = te(), t = P(null), a = P(!0), u = Q(null), c = P([]), h = P(!0), f = Q(null), v = P(!1);
  let T = !1, n = 0, d = 0, _ = null, p = null;
  async function y(R) {
    const w = ++d, g = he(o);
    h.value = !0, f.value = null, R || (c.value = [], v.value = !1, _ = null, p = null);
    try {
      const E = R ? {
        ..._ !== null ? { before: _ } : {},
        ...p !== null ? { beforeId: p } : {}
      } : {}, x = await e.getPostRepliesPage(g, E);
      if (T || w !== d)
        return;
      c.value = R ? [...c.value, ...x.posts] : x.posts, v.value = x.hasMore, _ = x.nextBefore, p = x.nextBeforeId;
    } catch (E) {
      !T && w === d && (f.value = Ce(E));
    } finally {
      !T && w === d && (h.value = !1);
    }
  }
  async function m() {
    const R = ++n, w = he(o);
    a.value = !0, u.value = null, t.value = null, y(!1);
    try {
      const g = await e.getPost(w);
      if (T || R !== n)
        return;
      t.value = g;
    } catch (g) {
      !T && R === n && (u.value = Ce(g));
    } finally {
      !T && R === n && (a.value = !1);
    }
  }
  return ue(() => he(o), () => {
    m();
  }, { immediate: !0 }), ce(() => {
    T = !0, n++, d++;
  }), {
    post: t,
    loading: a,
    error: u,
    replies: c,
    repliesLoading: h,
    repliesError: f,
    hasMoreReplies: v,
    reload: m,
    reloadReplies: () => y(!1),
    loadMoreReplies: () => y(!0)
  };
}
function Ce(o) {
  return be(o) ? o : new ee();
}
function dt(o, e) {
  const t = te(), a = typeof o == "object" && o !== null && "value" in o ? o : null, u = a === null ? re(o) : null, c = typeof e == "object" && e !== null && "value" in e ? e : null, h = c === null ? (e == null ? void 0 : e.trim()) ?? "" : "", f = P([]), v = P(!0), T = Q(null), n = P(!1);
  let d = !1, _ = !1, p = 0, y = null;
  function m() {
    return a === null ? u : re(a.value);
  }
  function R() {
    return c === null ? h : (c.value ?? "").trim().replace(/^#/, "");
  }
  async function w(E) {
    if (E)
      p++, _ = !0;
    else if (v.value || !n.value)
      return;
    const x = p, A = E ? null : y;
    if (!E && (A === null || A.before === null && A.beforeId === null)) {
      n.value = !1;
      return;
    }
    v.value = !0, T.value = null;
    const W = m(), X = R();
    try {
      const N = A === null ? { limit: W } : {
        limit: W,
        ...A.before !== null ? { before: A.before } : {},
        ...A.beforeId !== null ? { beforeId: A.beforeId } : {}
      }, M = X === "" ? await t.publicTimelinePage(N) : await t.hashtagTimelinePage(X, N);
      if (d || x !== p)
        return;
      f.value = E ? M.posts : pt(f.value, M.posts), y = {
        before: M.nextBefore,
        beforeId: M.nextBeforeId
      }, n.value = M.hasMore && (M.nextBefore !== null || M.nextBeforeId !== null) && (M.nextBefore !== (A == null ? void 0 : A.before) || M.nextBeforeId !== (A == null ? void 0 : A.beforeId));
    } catch (N) {
      !d && x === p && (T.value = ft(N));
    } finally {
      !d && x === p && (v.value = !1);
    }
  }
  de(() => {
    w(!0);
  });
  const g = [];
  return c !== null && g.push(c), a !== null && g.push(a), g.length > 0 && ue(g, () => {
    _ && (f.value = [], y = null, n.value = !1, T.value = null, w(!0));
  }), ce(() => {
    d = !0, p++;
  }), {
    posts: f,
    loading: v,
    error: T,
    hasMore: n,
    loadMore: () => w(!1),
    reload: () => w(!0)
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
  return be(o) ? o : new ee();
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
}, wt = { class: "aloha-actor__identity" }, $t = { class: "aloha-actor__name" }, kt = { class: "aloha-actor__handle" }, It = ["disabled", "aria-pressed"], Tt = { class: "aloha-actor__counts" }, At = {
  key: 0,
  class: "aloha-actor__state"
}, Pt = {
  key: 1,
  class: "aloha-actor__state"
}, xt = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, Rt = /* @__PURE__ */ K({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = C(() => e.accountId), { account: a, loading: u, busy: c, error: h, toggleFollow: f, reload: v } = st(t), T = C(() => {
      var m, R;
      const y = ((R = (m = a.value) == null ? void 0 : m.display_name) == null ? void 0 : R.trim()) ?? "";
      return y === "" ? "?" : Array.from(y).slice(0, 2).join("").toUpperCase();
    }), n = C(() => {
      var y, m;
      return ((m = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : m.blocking) === !0;
    }), d = C(() => {
      var y, m;
      return ((m = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : m.muting) === !0;
    }), _ = C(() => {
      var y;
      return ((y = a.value) == null ? void 0 : y.relationship) != null && !n.value;
    }), p = C(() => {
      var y, m;
      return ((m = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : m.following) === !0;
    });
    return (y, m) => (l(), i("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(u)
    }, [
      s(u) && s(a) === null ? (l(), i("p", _t, " Loading profile… ")) : s(h) && s(a) === null ? (l(), i("div", vt, [
        r("p", null, b(s(h).message), 1),
        r("button", {
          type: "button",
          disabled: s(u),
          onClick: m[0] || (m[0] = //@ts-ignore
          (...R) => s(v) && s(v)(...R))
        }, "Try again", 8, yt)
      ])) : s(a) === null ? (l(), i("p", mt, " Account not found. ")) : (l(), i(S, { key: 3 }, [
        r("header", bt, [
          r("span", gt, b(T.value), 1),
          r("div", wt, [
            r("h2", $t, b(s(a).display_name), 1),
            r("p", kt, "@" + b(s(a).handle), 1)
          ]),
          _.value ? (l(), i("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(c),
            "aria-pressed": p.value,
            onClick: m[1] || (m[1] = //@ts-ignore
            (...R) => s(f) && s(f)(...R))
          }, b(p.value ? "Unfollow" : "Follow"), 9, It)) : U("", !0)
        ]),
        r("p", Tt, [
          r("span", null, [
            r("strong", null, b(s(a).followers_count), 1),
            m[2] || (m[2] = V(" followers", -1))
          ]),
          r("span", null, [
            r("strong", null, b(s(a).following_count), 1),
            m[3] || (m[3] = V(" following", -1))
          ]),
          n.value ? (l(), i("span", At, "Blocked")) : d.value ? (l(), i("span", Pt, "Muted")) : U("", !0)
        ]),
        s(h) ? (l(), i("p", xt, b(s(h).message), 1)) : U("", !0)
      ], 64))
    ], 8, ht));
  }
}), Y = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, u] of e)
    t[a] = u;
  return t;
}, Ga = /* @__PURE__ */ Y(Rt, [["__scopeId", "data-v-b933c7e9"]]), Ct = ["aria-busy"], Et = { class: "aloha-notifications__header" }, Ut = {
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
}, Ot = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, Vt = { class: "aloha-notifications__text" }, Dt = ["onClick"], jt = ["datetime"], Gt = { class: "aloha-notifications__actions" }, Ht = ["onClick"], Wt = ["disabled", "aria-label", "onClick"], zt = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Qt = ["disabled"], Xt = { class: "aloha-notifications__footer" }, Jt = ["disabled"], Kt = ["disabled"], Yt = /* @__PURE__ */ K({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = pe(), u = P(null), c = C(() => u.value === !0), {
      notifications: h,
      unreadCount: f,
      loading: v,
      mutating: T,
      error: n,
      hasMore: d,
      loadMore: _,
      reload: p,
      dismiss: y,
      clear: m
    } = rt(20, c), R = C(() => a.loginUrl(X())), w = C(() => u.value === !1 || n.value instanceof I && n.value.status === 401), g = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    de(async () => {
      try {
        u.value = await a.currentUser() !== null;
      } catch {
        u.value = !1;
      }
    });
    function E(N) {
      return g[N.type];
    }
    async function x(N) {
      N.post_id !== null && (await y(N.id), t("open-post", N.post_id));
    }
    async function A(N) {
      await y(N.id), t("open-actor", N.actor_id);
    }
    function W(N) {
      const M = new Date(N);
      return Number.isNaN(M.getTime()) ? N : new Intl.DateTimeFormat(void 0, {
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
    return (N, M) => (l(), i("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(v)
    }, [
      r("header", Et, [
        M[4] || (M[4] = r("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        u.value ? (l(), i("span", Ut, b(s(f)) + " unread ", 1)) : U("", !0)
      ]),
      u.value === null ? (l(), i("p", qt, " Checking your session… ")) : w.value ? (l(), i("p", Mt, [
        r("a", { href: R.value }, "Sign in to see notifications", 8, Nt)
      ])) : s(v) && s(h).length === 0 ? (l(), i("p", Bt, " Loading notifications… ")) : s(n) && s(h).length === 0 ? (l(), i("div", Lt, [
        r("p", null, b(s(n).message), 1),
        r("button", {
          type: "button",
          disabled: s(v),
          onClick: M[0] || (M[0] = //@ts-ignore
          (...B) => s(p) && s(p)(...B))
        }, "Try again", 8, Ft)
      ])) : s(h).length === 0 ? (l(), i("p", St, " No notifications yet. ")) : (l(), i(S, { key: 5 }, [
        r("ul", Ot, [
          (l(!0), i(S, null, H(s(h), (B) => (l(), i("li", {
            key: B.id,
            class: "aloha-notifications__item"
          }, [
            r("p", Vt, [
              r("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (Z) => A(B)
              }, " @" + b(B.actor_id), 9, Dt),
              V(" " + b(E(B)), 1)
            ]),
            r("time", {
              class: "aloha-notifications__time",
              datetime: B.created_at
            }, b(W(B.created_at)), 9, jt),
            r("div", Gt, [
              B.post_id ? (l(), i("button", {
                key: 0,
                type: "button",
                onClick: (Z) => x(B)
              }, " View post ", 8, Ht)) : U("", !0),
              r("button", {
                type: "button",
                disabled: s(T),
                "aria-label": `Dismiss notification from ${B.actor_id}`,
                onClick: (Z) => s(y)(B.id)
              }, " Dismiss ", 8, Wt)
            ])
          ]))), 128))
        ]),
        s(n) ? (l(), i("p", zt, [
          V(b(s(n).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(v),
            onClick: M[1] || (M[1] = //@ts-ignore
            (...B) => s(_) && s(_)(...B))
          }, "Try again", 8, Qt)
        ])) : U("", !0),
        r("div", Xt, [
          s(d) && !s(n) ? (l(), i("button", {
            key: 0,
            type: "button",
            disabled: s(v),
            onClick: M[2] || (M[2] = //@ts-ignore
            (...B) => s(_) && s(_)(...B))
          }, b(s(v) ? "Loading…" : "Load more"), 9, Jt)) : U("", !0),
          r("button", {
            type: "button",
            disabled: s(T),
            onClick: M[3] || (M[3] = //@ts-ignore
            (...B) => s(m) && s(m)(...B))
          }, " Clear all ", 8, Kt)
        ])
      ], 64))
    ], 8, Ct));
  }
}), Ha = /* @__PURE__ */ Y(Yt, [["__scopeId", "data-v-5c1ebb69"]]), Zt = ["aria-label"], eo = { class: "aloha-post-card__header" }, to = { class: "aloha-post-card__author" }, oo = ["datetime"], ao = {
  key: 0,
  class: "aloha-post-card__warning"
}, so = { class: "aloha-post-card__content" }, no = {
  key: 1,
  class: "aloha-post-card__content"
}, lo = {
  key: 2,
  class: "aloha-post-card__quote"
}, io = ["href"], ro = { key: 1 }, uo = { key: 2 }, co = {
  key: 3,
  class: "aloha-post-card__poll"
}, po = { key: 0 }, fo = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, ho = {
  key: 4,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, _o = ["src", "poster", "aria-label"], vo = ["src", "aria-label"], yo = ["src", "alt"], mo = /* @__PURE__ */ K({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = C(() => T(e.post.published_at)), a = C(() => {
      const n = e.post.poll;
      if (!n)
        return !1;
      const d = new Date(n.expires_at).getTime();
      return !Number.isNaN(d) && d <= Date.now();
    }), u = C(() => {
      const n = e.post.poll;
      return n != null && (!n.hide_totals || a.value);
    }), c = C(() => {
      var n;
      return ((n = e.post.quoted_object_id) == null ? void 0 : n.trim()) ?? "";
    }), h = C(() => /^https?:\/\//i.test(c.value)), f = C(() => {
      switch (e.post.quote_state) {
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
    function v(n) {
      const d = e.post.poll;
      return !d || d.votes_count <= 0 ? 0 : Math.round(n / d.votes_count * 100);
    }
    function T(n) {
      const d = new Date(n);
      return Number.isNaN(d.getTime()) ? n : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(d);
    }
    return (n, d) => {
      var _;
      return l(), i("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        r("header", eo, [
          r("span", to, "@" + b(o.post.author_id), 1),
          r("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, b(t.value), 9, oo)
        ]),
        o.post.content_warning ? (l(), i("details", ao, [
          r("summary", null, "Content warning: " + b(o.post.content_warning), 1),
          r("p", so, b(o.post.content), 1)
        ])) : (l(), i("p", no, b(o.post.content), 1)),
        c.value ? (l(), i("p", lo, [
          d[0] || (d[0] = r("span", null, "Quoting", -1)),
          h.value ? (l(), i("a", {
            key: 0,
            href: c.value,
            target: "_blank",
            rel: "noopener noreferrer"
          }, b(c.value), 9, io)) : (l(), i("span", ro, b(c.value), 1)),
          f.value ? (l(), i("span", uo, "(" + b(f.value) + ")", 1)) : U("", !0)
        ])) : U("", !0),
        o.post.poll ? (l(), i("fieldset", co, [
          r("legend", null, [
            V(b(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            a.value ? (l(), i("span", po, " (ended)")) : U("", !0)
          ]),
          r("ul", null, [
            (l(!0), i(S, null, H(o.post.poll.options, (p, y) => (l(), i("li", { key: y }, [
              V(b(p.title) + " ", 1),
              u.value ? (l(), i(S, { key: 0 }, [
                r("span", null, "(" + b(p.votes_count) + " votes, " + b(v(p.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (l(), i("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: We({ width: `${v(p.votes_count)}%` })
                }, null, 4)) : U("", !0)
              ], 64)) : U("", !0)
            ]))), 128))
          ]),
          u.value ? (l(), i("p", fo, b(o.post.poll.votes_count) + " votes · " + b(o.post.poll.voters_count) + " voters ", 1)) : U("", !0)
        ])) : U("", !0),
        (_ = o.post.attachments) != null && _.length ? (l(), i("ul", ho, [
          (l(!0), i(S, null, H(o.post.attachments, (p) => (l(), i("li", {
            key: p.id
          }, [
            p.media_type === "video" ? (l(), i("video", {
              key: 0,
              src: p.url,
              poster: p.thumbnail_url ?? void 0,
              "aria-label": p.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, _o)) : p.media_type === "audio" ? (l(), i("audio", {
              key: 1,
              src: p.url,
              "aria-label": p.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, vo)) : (l(), i("img", {
              key: 2,
              src: p.thumbnail_url ?? p.url,
              alt: p.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, yo))
          ]))), 128))
        ])) : U("", !0)
      ], 8, Zt);
    };
  }
}), me = /* @__PURE__ */ Y(mo, [["__scopeId", "data-v-48ec233f"]]), bo = ["aria-busy"], go = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, wo = {
  key: 1,
  class: "aloha-composer__status"
}, $o = ["href"], ko = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, Io = {
  key: 0,
  class: "aloha-composer__reply-context"
}, To = {
  key: 1,
  class: "aloha-composer__quote-context"
}, Ao = ["for"], Po = ["id", "aria-invalid", "aria-describedby"], xo = ["id"], Ro = {
  key: 2,
  class: "aloha-composer__attachments",
  "aria-label": "Attached media"
}, Co = ["src", "alt"], Eo = {
  key: 1,
  class: "aloha-composer__attachment-kind"
}, Uo = ["aria-label", "onClick"], qo = { class: "aloha-composer__toggle" }, Mo = {
  key: 3,
  class: "aloha-composer__field"
}, No = ["for"], Bo = ["id", "aria-invalid"], Lo = { class: "aloha-composer__count" }, Fo = { class: "aloha-composer__toggle" }, So = {
  key: 4,
  class: "aloha-composer__poll"
}, Oo = ["for"], Vo = ["id", "onUpdate:modelValue", "aria-invalid"], Do = ["aria-label", "onClick"], jo = { class: "aloha-composer__toggle" }, Go = { class: "aloha-composer__toggle" }, Ho = { class: "aloha-composer__field" }, Wo = ["for"], zo = ["id"], Qo = ["value"], Xo = {
  key: 1,
  class: "aloha-composer__count"
}, Jo = { class: "aloha-composer__field" }, Ko = ["for"], Yo = ["id"], Zo = {
  key: 5,
  class: "aloha-composer__field"
}, ea = ["for"], ta = ["id", "aria-invalid", "aria-describedby"], oa = ["id"], aa = { class: "aloha-composer__field" }, sa = ["for"], na = ["id"], la = ["value"], ia = {
  key: 6,
  class: "aloha-composer__error",
  role: "alert"
}, ra = {
  key: 7,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, ua = ["disabled"];
let ca = 0;
const da = /* @__PURE__ */ K({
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
    const t = o, a = e, u = pe(), c = lt(), { submitting: h, error: f, submit: v, resetError: T } = it(), n = `aloha-composer-${++ca}`, d = P(null), _ = P(""), p = P(""), y = P(!1), m = P(t.defaultVisibility), R = P(t.defaultRecipientIds.join(", ")), w = P([...t.defaultAttachments]), g = P(!1), E = P(["", ""]), x = P(!1), A = P(!1), W = P(3600), X = [
      { value: 300, label: "5 minutes" },
      { value: 3600, label: "1 hour" },
      { value: 86400, label: "1 day" },
      { value: 604800, label: "7 days" }
    ], N = P("everyone"), M = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], B = P(!1), Z = C(() => Array.from(_.value).length), ge = C(() => Array.from(p.value).length), fe = C(() => Z.value > le), we = C(() => ge.value > ie), $e = C(() => [...new Set(
      R.value.split(/[\s,;]+/).map((O) => O.trim()).filter((O) => O !== "")
    )]), ke = C(() => m.value === "direct" && $e.value.length === 0 && t.inReplyToId === null), oe = C(() => E.value.map((O) => O.trim())), Ie = C(() => g.value && (oe.value.length < 2 || oe.value.length > 4 || oe.value.some((O) => O === "" || Array.from(O).length > 50)));
    function Ne() {
      E.value.length < 4 && (E.value = [...E.value, ""]);
    }
    function Be(O) {
      w.value = w.value.filter((k) => k.id !== O);
    }
    function Le(O) {
      E.value.length > 2 && (E.value = E.value.filter((k, $) => $ !== O));
    }
    const Te = C(() => !c.isEnabled("posts")), Fe = C(() => {
      switch (c.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), Ae = C(() => d.value === !0 && !Te.value && _.value.trim() !== "" && !fe.value && !we.value && !ke.value && !Ie.value && !h.value), Se = C(() => f.value instanceof I ? f.value.fields : {}), Oe = C(() => u.loginUrl(De()));
    de(async () => {
      try {
        d.value = await u.currentUser() !== null;
      } catch {
        d.value = !1;
      }
    });
    async function Ve() {
      if (B.value = !1, T(), !Ae.value)
        return;
      const O = await v({
        content: _.value,
        visibility: m.value,
        contentWarning: y.value ? p.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: N.value === "everyone" ? null : N.value,
        quotedPostId: t.quotedPostId,
        recipientIds: m.value === "direct" ? $e.value : void 0,
        poll: g.value ? {
          options: oe.value,
          multiple: x.value,
          hideTotals: A.value,
          expiresInSeconds: W.value
        } : void 0,
        attachmentIds: w.value.map((k) => k.id)
      });
      O !== null && (_.value = "", p.value = "", R.value = "", w.value = [], g.value = !1, E.value = ["", ""], x.value = !1, A.value = !1, W.value = 3600, y.value = !1, B.value = !0, a("created", O));
    }
    function De() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (O, k) => (l(), i("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(h)
    }, [
      d.value === null ? (l(), i("p", go, " Checking your session… ")) : d.value === !1 ? (l(), i("p", wo, [
        r("a", { href: Oe.value }, "Sign in to post", 8, $o)
      ])) : Te.value ? (l(), i("p", ko, " Posting is not available on this instance. " + b(Fe.value), 1)) : (l(), i("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: ze(Ve, ["prevent"])
      }, [
        o.inReplyToId !== null ? (l(), i("div", Io, [
          k[12] || (k[12] = r("span", null, "Replying to a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: k[0] || (k[0] = ($) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : U("", !0),
        o.quotedPostId !== null ? (l(), i("div", To, [
          k[13] || (k[13] = r("span", null, "Quoting a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__quote-cancel",
            onClick: k[1] || (k[1] = ($) => a("cancelQuote"))
          }, " Cancel quote ")
        ])) : U("", !0),
        r("label", {
          for: `${n}-content`,
          class: "aloha-composer__label"
        }, b(o.inReplyToId !== null ? "Write a reply" : o.quotedPostId !== null ? "Write a quote post" : "What's new?"), 9, Ao),
        G(r("textarea", {
          id: `${n}-content`,
          "onUpdate:modelValue": k[2] || (k[2] = ($) => _.value = $),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": fe.value,
          "aria-describedby": `${n}-count`
        }, null, 8, Po), [
          [ae, _.value]
        ]),
        r("p", {
          id: `${n}-count`,
          class: Qe(["aloha-composer__count", { "aloha-composer__count--over": fe.value }])
        }, b(Z.value) + " / " + b(s(le)), 11, xo),
        w.value.length > 0 ? (l(), i("ul", Ro, [
          (l(!0), i(S, null, H(w.value, ($) => (l(), i("li", {
            key: $.id,
            class: "aloha-composer__attachment"
          }, [
            $.media_type === "image" ? (l(), i("img", {
              key: 0,
              src: $.thumbnail_url ?? $.url,
              alt: $.alt_text ?? ""
            }, null, 8, Co)) : (l(), i("span", Eo, b($.media_type), 1)),
            r("button", {
              type: "button",
              "aria-label": `Remove attachment ${$.alt_text ?? $.id}`,
              onClick: (j) => Be($.id)
            }, " Remove ", 8, Uo)
          ]))), 128))
        ])) : U("", !0),
        r("label", qo, [
          G(r("input", {
            "onUpdate:modelValue": k[3] || (k[3] = ($) => y.value = $),
            type: "checkbox"
          }, null, 512), [
            [se, y.value]
          ]),
          k[14] || (k[14] = V(" Content warning ", -1))
        ]),
        y.value ? (l(), i("div", Mo, [
          r("label", {
            for: `${n}-warning`
          }, "Content warning", 8, No),
          G(r("input", {
            id: `${n}-warning`,
            "onUpdate:modelValue": k[4] || (k[4] = ($) => p.value = $),
            type: "text",
            "aria-invalid": we.value
          }, null, 8, Bo), [
            [ae, p.value]
          ]),
          r("p", Lo, b(ge.value) + " / " + b(s(ie)), 1)
        ])) : U("", !0),
        r("label", Fo, [
          G(r("input", {
            "onUpdate:modelValue": k[5] || (k[5] = ($) => g.value = $),
            type: "checkbox"
          }, null, 512), [
            [se, g.value]
          ]),
          k[15] || (k[15] = V(" Add poll ", -1))
        ]),
        g.value ? (l(), i("fieldset", So, [
          k[18] || (k[18] = r("legend", null, "Poll", -1)),
          (l(!0), i(S, null, H(E.value, ($, j) => (l(), i("div", {
            key: j,
            class: "aloha-composer__poll-option"
          }, [
            r("label", {
              for: `${n}-poll-option-${j}`
            }, "Option " + b(j + 1), 9, Oo),
            G(r("input", {
              id: `${n}-poll-option-${j}`,
              "onUpdate:modelValue": (Pe) => E.value[j] = Pe,
              type: "text",
              "aria-invalid": $.trim() !== "" && Array.from($.trim()).length > 50
            }, null, 8, Vo), [
              [ae, E.value[j]]
            ]),
            E.value.length > 2 ? (l(), i("button", {
              key: 0,
              type: "button",
              "aria-label": `Remove poll option ${j + 1}`,
              onClick: (Pe) => Le(j)
            }, " Remove ", 8, Do)) : U("", !0)
          ]))), 128)),
          E.value.length < 4 ? (l(), i("button", {
            key: 0,
            type: "button",
            class: "aloha-composer__poll-add",
            onClick: Ne
          }, " Add option ")) : U("", !0),
          r("label", jo, [
            G(r("input", {
              "onUpdate:modelValue": k[6] || (k[6] = ($) => x.value = $),
              type: "checkbox"
            }, null, 512), [
              [se, x.value]
            ]),
            k[16] || (k[16] = V(" Multiple choice ", -1))
          ]),
          r("label", Go, [
            G(r("input", {
              "onUpdate:modelValue": k[7] || (k[7] = ($) => A.value = $),
              type: "checkbox"
            }, null, 512), [
              [se, A.value]
            ]),
            k[17] || (k[17] = V(" Hide totals until the poll ends ", -1))
          ]),
          r("div", Ho, [
            r("label", {
              for: `${n}-poll-expiry`
            }, "Poll ends after", 8, Wo),
            G(r("select", {
              id: `${n}-poll-expiry`,
              "onUpdate:modelValue": k[8] || (k[8] = ($) => W.value = $)
            }, [
              (l(), i(S, null, H(X, ($) => r("option", {
                key: $.value,
                value: $.value
              }, b($.label), 9, Qo)), 64))
            ], 8, zo), [
              [_e, W.value]
            ])
          ]),
          Ie.value ? (l(), i("p", Xo, " A poll needs 2 to 4 options of at most 50 characters. ")) : U("", !0)
        ])) : U("", !0),
        r("div", Jo, [
          r("label", {
            for: `${n}-visibility`
          }, "Visibility", 8, Ko),
          G(r("select", {
            id: `${n}-visibility`,
            "onUpdate:modelValue": k[9] || (k[9] = ($) => m.value = $)
          }, [...k[19] || (k[19] = [
            r("option", { value: "public" }, "Public", -1),
            r("option", { value: "unlisted" }, "Unlisted", -1),
            r("option", { value: "followers" }, "Followers only", -1),
            r("option", { value: "direct" }, "Direct", -1)
          ])], 8, Yo), [
            [_e, m.value]
          ])
        ]),
        m.value === "direct" ? (l(), i("div", Zo, [
          r("label", {
            for: `${n}-recipients`
          }, "Recipients", 8, ea),
          G(r("input", {
            id: `${n}-recipients`,
            "onUpdate:modelValue": k[10] || (k[10] = ($) => R.value = $),
            type: "text",
            placeholder: "bob, carol",
            "aria-invalid": ke.value,
            "aria-describedby": `${n}-recipients-hint`
          }, null, 8, ta), [
            [ae, R.value]
          ]),
          r("p", {
            id: `${n}-recipients-hint`,
            class: "aloha-composer__count"
          }, [
            o.inReplyToId !== null ? (l(), i(S, { key: 0 }, [
              V(" Leave blank to reply to the conversation participants, or add local account IDs separated by commas. ")
            ], 64)) : (l(), i(S, { key: 1 }, [
              V(" Local account IDs, separated by commas. ")
            ], 64))
          ], 8, oa)
        ])) : U("", !0),
        r("div", aa, [
          r("label", {
            for: `${n}-reply-policy`
          }, "Who can reply", 8, sa),
          G(r("select", {
            id: `${n}-reply-policy`,
            "onUpdate:modelValue": k[11] || (k[11] = ($) => N.value = $)
          }, [
            (l(), i(S, null, H(M, ($) => r("option", {
              key: $.value,
              value: $.value
            }, b($.label), 9, la)), 64))
          ], 8, na), [
            [_e, N.value]
          ])
        ]),
        s(f) ? (l(), i("p", ia, [
          V(b(s(f).message) + " ", 1),
          (l(!0), i(S, null, H(Se.value, ($, j) => (l(), i("span", {
            key: j,
            class: "aloha-composer__field-error"
          }, b(j) + ": " + b($), 1))), 128))
        ])) : U("", !0),
        B.value ? (l(), i("p", ra, " Posted. ")) : U("", !0),
        r("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !Ae.value
        }, b(s(h) ? "Posting…" : "Post"), 9, ua)
      ], 32))
    ], 8, bo));
  }
}), pa = /* @__PURE__ */ Y(da, [["__scopeId", "data-v-d3900d73"]]), fa = ["aria-busy"], ha = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, _a = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, va = ["disabled"], ya = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, ma = {
  key: 0,
  class: "aloha-post-detail__actions"
}, ba = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, ga = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, wa = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, $a = ["disabled"], ka = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Ia = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ta = ["disabled"], Aa = ["disabled"], Pa = {
  key: 2,
  class: "aloha-post-detail__error",
  role: "alert"
}, xa = ["disabled"], Ra = /* @__PURE__ */ K({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = ct(C(() => e.postId)), { post: a, loading: u, error: c, reload: h, replies: f, repliesLoading: v, repliesError: T, hasMoreReplies: n, reloadReplies: d, loadMoreReplies: _ } = t, p = P(!1), y = P(!1);
    async function m() {
      const R = p.value;
      p.value = !1, y.value = !1, R && await d();
    }
    return (R, w) => (l(), i("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(u)
    }, [
      s(u) && s(a) === null ? (l(), i("p", ha, " Loading post… ")) : s(c) && s(a) === null ? (l(), i("div", _a, [
        r("p", null, b(s(c).message), 1),
        r("button", {
          type: "button",
          disabled: s(u),
          onClick: w[0] || (w[0] = //@ts-ignore
          (...g) => s(h) && s(h)(...g))
        }, "Try again", 8, va)
      ])) : s(a) === null ? (l(), i("p", ya, " Post not found. ")) : (l(), i(S, { key: 3 }, [
        Ee(me, { post: s(a) }, null, 8, ["post"]),
        !p.value && !y.value ? (l(), i("div", ma, [
          r("button", {
            type: "button",
            class: "aloha-post-detail__reply-toggle",
            onClick: w[1] || (w[1] = (g) => p.value = !0)
          }, " Reply "),
          r("button", {
            type: "button",
            class: "aloha-post-detail__quote-toggle",
            onClick: w[2] || (w[2] = (g) => y.value = !0)
          }, " Quote ")
        ])) : (l(), xe(pa, {
          key: 1,
          "in-reply-to-id": p.value ? s(a).id : null,
          "quoted-post-id": y.value ? s(a).id : null,
          onCreated: m,
          onCancelReply: w[3] || (w[3] = (g) => p.value = !1),
          onCancelQuote: w[4] || (w[4] = (g) => y.value = !1)
        }, null, 8, ["in-reply-to-id", "quoted-post-id"])),
        r("section", ba, [
          w[9] || (w[9] = r("h3", null, "Replies", -1)),
          s(v) && s(f).length === 0 ? (l(), i("p", ga, " Loading replies… ")) : s(T) && s(f).length === 0 ? (l(), i("div", wa, [
            r("p", null, b(s(T).message), 1),
            r("button", {
              type: "button",
              disabled: s(v),
              onClick: w[5] || (w[5] = //@ts-ignore
              (...g) => s(d) && s(d)(...g))
            }, "Try again", 8, $a)
          ])) : s(f).length === 0 ? (l(), i("p", ka, " No replies yet. ")) : (l(), i(S, { key: 3 }, [
            (l(!0), i(S, null, H(s(f), (g) => (l(), xe(me, {
              key: g.id,
              post: g
            }, null, 8, ["post"]))), 128)),
            s(T) ? (l(), i("p", Ia, [
              V(b(s(T).message) + " ", 1),
              r("button", {
                type: "button",
                disabled: s(v),
                onClick: w[6] || (w[6] = //@ts-ignore
                (...g) => s(d) && s(d)(...g))
              }, "Try again", 8, Ta)
            ])) : U("", !0),
            s(n) ? (l(), i("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(v),
              onClick: w[7] || (w[7] = //@ts-ignore
              (...g) => s(_) && s(_)(...g))
            }, b(s(v) ? "Loading…" : "Load more replies"), 9, Aa)) : U("", !0)
          ], 64))
        ]),
        s(c) ? (l(), i("p", Pa, [
          V(b(s(c).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(u),
            onClick: w[8] || (w[8] = //@ts-ignore
            (...g) => s(h) && s(h)(...g))
          }, "Try again", 8, xa)
        ])) : U("", !0)
      ], 64))
    ], 8, fa));
  }
}), Wa = /* @__PURE__ */ Y(Ra, [["__scopeId", "data-v-5857a0fb"]]), Ca = ["aria-label", "aria-busy"], Ea = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Ua = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, qa = ["disabled"], Ma = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Na = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Ba = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, La = ["disabled"], Fa = ["disabled"], Sa = /* @__PURE__ */ K({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = C(() => {
      var _;
      return ((_ = e.tag) == null ? void 0 : _.trim().replace(/^#/, "")) ?? "";
    }), a = C(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), u = C(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), c = C(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: h, loading: f, error: v, hasMore: T, loadMore: n, reload: d } = dt(e.limit, e.tag);
    return (_, p) => (l(), i("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(f)
    }, [
      s(f) && s(h).length === 0 ? (l(), i("p", Ea, b(u.value), 1)) : s(v) && s(h).length === 0 ? (l(), i("div", Ua, [
        r("p", null, b(s(v).message), 1),
        r("button", {
          type: "button",
          disabled: s(f),
          onClick: p[0] || (p[0] = //@ts-ignore
          (...y) => s(d) && s(d)(...y))
        }, "Try again", 8, qa)
      ])) : s(h).length === 0 ? (l(), i("p", Ma, b(c.value), 1)) : (l(), i(S, { key: 3 }, [
        r("ul", Na, [
          (l(!0), i(S, null, H(s(h), (y) => (l(), i("li", {
            key: y.id
          }, [
            Ee(me, { post: y }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(v) ? (l(), i("p", Ba, [
          V(b(s(v).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(f),
            onClick: p[1] || (p[1] = //@ts-ignore
            (...y) => s(n) && s(n)(...y))
          }, "Try again", 8, La)
        ])) : U("", !0),
        s(T) && !s(v) ? (l(), i("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(f),
          onClick: p[2] || (p[2] = //@ts-ignore
          (...y) => s(n) && s(n)(...y))
        }, b(s(f) ? "Loading…" : "Load more"), 9, Fa)) : U("", !0)
      ], 64))
    ], 8, Ca));
  }
}), za = /* @__PURE__ */ Y(Sa, [["__scopeId", "data-v-af39db1b"]]);
class Qa {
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
    const a = this.responses[Oa(e)] ?? this.responses[`${e.method} ${e.path}`];
    if (a === void 0)
      throw new Error(`FakeHostBridge has no response for ${e.method} ${e.path}.`);
    const u = typeof a == "function" ? await a(e) : a;
    return {
      status: u.status ?? 200,
      headers: u.headers ?? {},
      body: u.body ?? ""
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
function Oa(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  Ga as ActorHeader,
  Xe as CORE_API_VERSION,
  Me as CoreApi,
  et as DEFAULT_NOTIFICATION_LIMIT,
  Ze as DEFAULT_TIMELINE_LIMIT,
  Qa as FakeHostBridge,
  J as HOST_BRIDGE_CONTRACT_VERSION,
  ie as MAX_CONTENT_WARNING_LENGTH,
  tt as MAX_NOTIFICATION_LIMIT,
  le as MAX_POST_LENGTH,
  qe as MAX_TIMELINE_LIMIT,
  Ha as NotificationList,
  me as PostCard,
  pa as PostComposer,
  Wa as PostDetail,
  za as PublicTimeline,
  ve as UI_VERSION,
  I as UiApiError,
  ee as UiTransportError,
  Ye as assertHostBridgeCompatible,
  F as coreRoutes,
  ja as createAlohaUi,
  Oa as fakeRequestKey,
  Ue as hostBridgeKey,
  be as isUiFailure,
  ye as normalizeNotificationLimit,
  re as normalizeTimelineLimit,
  st as useActorProfile,
  lt as useCapabilities,
  it as useComposer,
  te as useCoreApi,
  pe as useHostBridge,
  rt as useNotifications,
  ct as usePostDetail,
  dt as usePublicTimeline
};
