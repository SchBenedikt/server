var ke = Object.defineProperty;
var Pe = (o, e, t) => e in o ? ke(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var S = (o, e, t) => Pe(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as Ae, ref as k, shallowRef as H, watch as oe, onBeforeUnmount as ae, onMounted as se, toValue as le, defineComponent as z, computed as C, openBlock as f, createElementBlock as p, unref as s, createElementVNode as u, toDisplayString as y, Fragment as V, createCommentVNode as B, createTextVNode as D, renderList as j, withModifiers as xe, withDirectives as J, vModelText as pe, normalizeClass as Ce, vModelCheckbox as Ee, vModelSelect as he, createVNode as me, createBlock as Re } from "vue";
const re = "0.8.0", Me = "v1", W = 1, Ue = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Ne = ["media", "atproto"];
function Be(o) {
  if (typeof o.apiBase != "string" || o.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${re} implements contract ${W}.`
    );
  for (const a of Ue)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${re} implements contract ${W}.`
      );
  const e = o.contractVersion === void 0 ? W : o.contractVersion;
  if (!Number.isInteger(e) || e !== W)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${re} (contract ${W}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Ne)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const ye = Symbol("alohasocial.host-bridge");
function Wo(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Be(o.bridge), {
    install(e) {
      e.provide(ye, o.bridge);
    }
  };
}
function ne() {
  const o = Ae(ye);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const x = `/api/${Me}`, M = {
  publicTimeline: `${x}/timelines/public`,
  hashtagTimelinePattern: `${x}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${x}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${x}/posts`,
  postPattern: `${x}/posts/{id}`,
  post: (o) => `${x}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${x}/posts/{id}/replies`,
  postReplies: (o) => `${x}/posts/${encodeURIComponent(o)}/replies`,
  accountPattern: `${x}/accounts/{id}`,
  account: (o) => `${x}/accounts/${encodeURIComponent(o)}`,
  accountFollowPattern: `${x}/accounts/{id}/follow`,
  accountFollow: (o) => `${x}/accounts/${encodeURIComponent(o)}/follow`,
  notifications: `${x}/notifications`,
  notificationDismissPattern: `${x}/notifications/{id}/dismiss`,
  notificationDismiss: (o) => `${x}/notifications/${encodeURIComponent(o)}/dismiss`,
  notificationsClear: `${x}/notifications/clear`,
  notificationsUnreadCount: `${x}/notifications/unread_count`,
  capabilities: `${x}/capabilities`,
  atprotoFeeds: `${x}/atproto/feeds`,
  atprotoFeedSuggested: `${x}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${x}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${x}/atproto/feed-generators`
};
class b extends Error {
  constructor(t, a, n, i = {}) {
    super(n);
    S(this, "status");
    S(this, "code");
    S(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = i;
  }
}
class K extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function de(o) {
  return o instanceof b || o instanceof K;
}
const Fe = 20, be = 40, Le = 20, qe = 40, Z = 5e3, ee = 200;
function te(o) {
  return o === void 0 || !Number.isFinite(o) ? Fe : Math.min(be, Math.max(1, Math.trunc(o)));
}
function ue(o) {
  return o === void 0 || !Number.isFinite(o) ? Le : Math.min(qe, Math.max(1, Math.trunc(o)));
}
class ge {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimelinePage(e = {}) {
    return this.timelinePage(M.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new b(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(M.hashtagTimeline(a), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new b(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPostRepliesPage(e, t = {}) {
    if (e === "")
      throw new b(400, "invalid_post_id", "A post id is required.");
    return this.timelinePage(M.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new b(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: M.post(e)
    });
    if (!P(t) || !P(t.post))
      throw new b(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: M.account(e)
    });
    if (!P(t) || !P(t.account))
      throw new b(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: M.accountFollow(e)
    });
    return _e(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: M.accountFollow(e)
    });
    return _e(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(ue(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before), e.beforeId !== void 0 && e.beforeId !== "" && (t.before_id = e.beforeId);
    const a = await this.request({
      method: "GET",
      path: M.notifications,
      query: t
    });
    if (!P(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new b(502, "invalid_response", "The notification response is incomplete.");
    const n = typeof a.has_more == "boolean", i = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, c = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: n ? a.has_more : a.notifications.length === ue(e.limit),
      nextBefore: i,
      nextBeforeId: c ?? i
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_notification_id", "A notification id is required.");
    await this.request({
      method: "POST",
      path: M.notificationDismiss(e)
    });
  }
  async clearNotifications() {
    const e = await this.request({
      method: "POST",
      path: M.notificationsClear
    });
    if (!P(e) || typeof e.cleared != "number")
      throw new b(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: M.notificationsUnreadCount
    });
    if (!P(e) || typeof e.count != "number")
      throw new b(502, "invalid_response", "The unread-count response has no count.");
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
      path: M.capabilities
    });
    if (!P(e) || !P(e.capabilities) || !P(e.viewer))
      throw new b(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !P(a))
      throw new b(502, "invalid_response", "The capabilities response has no feature map.");
    const n = {};
    for (const [c, l] of Object.entries(a)) {
      if (!P(l) || typeof l.enabled != "boolean")
        throw new b(502, "invalid_response", `The capability "${c}" is malformed.`);
      n[c] = {
        enabled: l.enabled,
        reason: typeof l.reason == "string" ? l.reason : null
      };
    }
    const i = e.viewer;
    if (typeof i.authenticated != "boolean" || !Array.isArray(i.scopes))
      throw new b(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: n
      },
      viewer: {
        authenticated: i.authenticated,
        scopes: i.scopes.filter((c) => typeof c == "string")
      }
    };
  }
  async createPost(e) {
    var l;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new b(400, "invalid_post", "A post needs text.");
    if (a > Z)
      throw new b(
        400,
        "invalid_post",
        `A post may be at most ${Z} characters long.`
      );
    const n = ((l = e.contentWarning) == null ? void 0 : l.trim()) ?? "";
    if (Array.from(n).length > ee)
      throw new b(
        400,
        "invalid_post",
        `A content warning may be at most ${ee} characters long.`
      );
    const i = {
      content: e.content,
      visibility: e.visibility ?? "public"
    };
    n !== "" && (i.content_warning = n), e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId !== "" && (i.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (i.reply_policy = e.replyPolicy);
    const c = await this.request({
      method: "POST",
      path: M.posts,
      body: i
    });
    if (!P(c) || !P(c.post))
      throw new b(502, "invalid_response", "The post response has no post object.");
    return c.post;
  }
  /**
   * Saved feed subscriptions for the linked AT identity. Passing
   * `accountDid` scopes the list to that identity; omitting it returns
   * every linked identity's feeds so a host can group them.
   */
  async atprotoFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: M.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!P(t) || !Array.isArray(t.feeds))
      throw new b(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new b(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const n = await this.request({
      method: "POST",
      path: M.atprotoFeeds,
      body: a
    });
    if (!P(n) || !P(n.feed))
      throw new b(502, "invalid_response", "The subscribe response has no feed object.");
    return n.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new b(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t), await this.request({
      method: "DELETE",
      path: M.atprotoFeeds,
      query: a
    });
  }
  async atprotoSuggestedFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: M.atprotoFeedSuggested,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!P(t) || !Array.isArray(t.feeds))
      throw new b(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new b(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(be, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const n = await this.request({
      method: "GET",
      path: M.atprotoFeedTimeline,
      query: a
    });
    if (!P(n) || !Array.isArray(n.feed))
      throw new b(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: n.feed,
      cursor: typeof n.cursor == "string" ? n.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new b(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const n = await this.request({
      method: "GET",
      path: M.atprotoFeedGenerator,
      query: a
    });
    if (!P(n) || !P(n.feed))
      throw new b(502, "invalid_response", "The generator response has no feed object.");
    return n.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var h, d;
    const n = {
      limit: String(te(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (n.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (n.before_id = t.beforeId);
    const i = await this.request({
      method: "GET",
      path: e,
      query: n
    }), c = i == null ? void 0 : i[a];
    if (!i || !Array.isArray(c))
      throw new b(502, "invalid_response", "The timeline response has no posts array.");
    const l = c, m = typeof i.next_before == "string" && i.next_before !== "" ? i.next_before : null, g = typeof i.next_before_id == "string" && i.next_before_id !== "" ? i.next_before_id : null, r = typeof i.has_more == "boolean";
    return {
      posts: l,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: r ? i.has_more : l.length === te(t.limit),
      nextBefore: m ?? (r ? null : ((h = l.at(-1)) == null ? void 0 : h.published_at) ?? null),
      nextBeforeId: g ?? (r ? null : ((d = l.at(-1)) == null ? void 0 : d.id) ?? null)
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
      throw new K();
    }
    if (t.status < 200 || t.status >= 300)
      throw Se(t);
    if (t.body === "")
      return;
    let a;
    try {
      a = JSON.parse(t.body);
    } catch {
      throw new b(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function _e(o) {
  if (!P(o) || !P(o.relationship))
    throw new b(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new b(502, "invalid_response", "The relationship response is incomplete.");
  return {
    following: e.following,
    followed_by: e.followed_by,
    blocking: e.blocking,
    muting: e.muting
  };
}
function Se(o) {
  let e;
  try {
    e = JSON.parse(o.body);
  } catch {
    return new b(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = P(e) && P(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", n = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, i = P(t == null ? void 0 : t.fields) ? Ve(t.fields) : {};
  return new b(o.status, a, n, i);
}
function Ve(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function P(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Q() {
  return new ge(ne());
}
function G(o) {
  return de(o) ? o : new K();
}
function Oe(o) {
  const e = Q(), t = k(null), a = k(!0), n = k(!1), i = H(null);
  let c = 0, l = !1;
  async function m() {
    var d;
    const r = o.value.trim(), h = ++c;
    if (i.value = null, r === "") {
      t.value = null, a.value = !1, i.value = new b(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((d = t.value) == null ? void 0 : d.id) !== r && (t.value = null);
    try {
      const _ = await e.getAccount(r);
      !l && h === c && (t.value = _);
    } catch (_) {
      !l && h === c && (i.value = G(_));
    } finally {
      !l && h === c && (a.value = !1);
    }
  }
  async function g() {
    var d, _;
    const r = t.value;
    if (r === null || r.relationship === null || n.value)
      return;
    const h = c;
    n.value = !0, i.value = null;
    try {
      const v = r.relationship.following ? await e.unfollowAccount(r.id) : await e.followAccount(r.id);
      !l && h === c && ((d = t.value) == null ? void 0 : d.id) === r.id && (t.value = { ...t.value, relationship: v });
    } catch (v) {
      !l && h === c && ((_ = t.value) == null ? void 0 : _.id) === r.id && (i.value = G(v));
    } finally {
      !l && h === c && (n.value = !1);
    }
  }
  return oe(o, () => void m(), { immediate: !0 }), ae(() => {
    l = !0;
  }), {
    account: t,
    loading: a,
    busy: n,
    error: i,
    toggleFollow: g,
    reload: m
  };
}
const Y = /* @__PURE__ */ new WeakMap();
function De(o, e = !1) {
  let t = Y.get(o);
  return (t === void 0 || e) && (t = new ge(o).capabilities(), Y.set(o, t), t.catch(() => {
    Y.get(o) === t && Y.delete(o);
  })), t;
}
function Ge() {
  const o = ne(), e = k(null), t = k(null), a = k(!1), n = H(null);
  let i = !1;
  async function c(r) {
    a.value = !0, n.value = null;
    try {
      const h = await De(o, r);
      e.value = h.capabilities, t.value = h.viewer;
    } catch (h) {
      n.value = G(h);
    } finally {
      a.value = !1;
    }
  }
  function l() {
    i || (i = !0, c(!1));
  }
  return l(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: n,
    isEnabled: (r) => {
      var d;
      const h = e.value;
      return h === null ? !0 : ((d = h.features[r]) == null ? void 0 : d.enabled) === !0;
    },
    reason: (r) => {
      const h = e.value;
      if (h === null)
        return null;
      const d = h.features[r];
      return d === void 0 ? "not_configured" : d.reason;
    },
    reload: () => c(!0)
  };
}
function He() {
  const o = Q(), e = k(!1), t = H(null);
  async function a(n) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(n);
    } catch (i) {
      return t.value = G(i), null;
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
function je(o, e) {
  const t = Q(), a = ue(o), n = k([]), i = k(0), c = k(!0), l = k(!1), m = H(null), g = k(!1);
  let r = !1, h = !1, d = 0, _ = null;
  function v() {
    d++, n.value = [], i.value = 0, g.value = !1, m.value = null, _ = null, h = !1, c.value = !0;
  }
  async function T(I) {
    if (I)
      d++, h = !0;
    else if (c.value || !g.value)
      return;
    const E = d, $ = I ? null : _;
    if (!I && ($ === null || $.before === null && $.beforeId === null)) {
      g.value = !1;
      return;
    }
    c.value = !0, m.value = null;
    try {
      const w = await t.notifications(
        $ === null ? { limit: a } : {
          limit: a,
          ...$.before !== null ? { before: $.before } : {},
          ...$.beforeId !== null ? { beforeId: $.beforeId } : {}
        }
      );
      if (r || E !== d)
        return;
      n.value = I ? w.notifications : We(n.value, w.notifications), i.value = w.unreadCount, _ = { before: w.nextBefore, beforeId: w.nextBeforeId }, g.value = w.hasMore && (w.nextBefore !== null || w.nextBeforeId !== null) && (w.nextBefore !== ($ == null ? void 0 : $.before) || w.nextBeforeId !== ($ == null ? void 0 : $.beforeId));
    } catch (w) {
      !r && E === d && (m.value = G(w));
    } finally {
      !r && E === d && (c.value = !1);
    }
  }
  async function U(I) {
    if (l.value)
      return;
    d++;
    const E = d;
    l.value = !0, m.value = null;
    try {
      if (await t.dismissNotification(I), r || d !== E)
        return;
      const $ = n.value.some((w) => w.id === I);
      n.value = n.value.filter((w) => w.id !== I), $ && (i.value = Math.max(0, i.value - 1));
    } catch ($) {
      !r && d === E && (m.value = G($));
    } finally {
      l.value = !1;
    }
  }
  async function N() {
    if (!l.value) {
      d++, l.value = !0, m.value = null;
      try {
        if (await t.clearNotifications(), r)
          return;
        n.value = [], i.value = 0, g.value = !1, _ = null;
      } catch (I) {
        r || (m.value = G(I));
      } finally {
        l.value = !1;
      }
    }
  }
  return e === void 0 ? se(() => {
    T(!0);
  }) : oe(e, (I) => {
    I ? T(!0) : h && v();
  }, { immediate: !0 }), ae(() => {
    r = !0, d++;
  }), {
    notifications: n,
    unreadCount: i,
    loading: c,
    mutating: l,
    error: m,
    hasMore: g,
    loadMore: () => T(!1),
    reload: () => T(!0),
    dismiss: U,
    clear: N
  };
}
function We(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function ze(o) {
  const e = Q(), t = k(null), a = k(!0), n = H(null), i = k([]), c = k(!0), l = H(null), m = k(!1);
  let g = !1, r = 0, h = 0, d = null, _ = null;
  async function v(U) {
    const N = ++h, I = le(o);
    c.value = !0, l.value = null, U || (i.value = [], m.value = !1, d = null, _ = null);
    try {
      const E = U ? {
        ...d !== null ? { before: d } : {},
        ..._ !== null ? { beforeId: _ } : {}
      } : {}, $ = await e.getPostRepliesPage(I, E);
      if (g || N !== h)
        return;
      i.value = U ? [...i.value, ...$.posts] : $.posts, m.value = $.hasMore, d = $.nextBefore, _ = $.nextBeforeId;
    } catch (E) {
      !g && N === h && (l.value = ve(E));
    } finally {
      !g && N === h && (c.value = !1);
    }
  }
  async function T() {
    const U = ++r, N = le(o);
    a.value = !0, n.value = null, t.value = null, v(!1);
    try {
      const I = await e.getPost(N);
      if (g || U !== r)
        return;
      t.value = I;
    } catch (I) {
      !g && U === r && (n.value = ve(I));
    } finally {
      !g && U === r && (a.value = !1);
    }
  }
  return oe(() => le(o), () => {
    T();
  }, { immediate: !0 }), ae(() => {
    g = !0, r++, h++;
  }), {
    post: t,
    loading: a,
    error: n,
    replies: i,
    repliesLoading: c,
    repliesError: l,
    hasMoreReplies: m,
    reload: T,
    reloadReplies: () => v(!1),
    loadMoreReplies: () => v(!0)
  };
}
function ve(o) {
  return de(o) ? o : new K();
}
function Xe(o, e) {
  const t = Q(), a = typeof o == "object" && o !== null && "value" in o ? o : null, n = a === null ? te(o) : null, i = typeof e == "object" && e !== null && "value" in e ? e : null, c = i === null ? (e == null ? void 0 : e.trim()) ?? "" : "", l = k([]), m = k(!0), g = H(null), r = k(!1);
  let h = !1, d = !1, _ = 0, v = null;
  function T() {
    return a === null ? n : te(a.value);
  }
  function U() {
    return i === null ? c : (i.value ?? "").trim().replace(/^#/, "");
  }
  async function N(E) {
    if (E)
      _++, d = !0;
    else if (m.value || !r.value)
      return;
    const $ = _, w = E ? null : v;
    if (!E && (w === null || w.before === null && w.beforeId === null)) {
      r.value = !1;
      return;
    }
    m.value = !0, g.value = null;
    const O = T(), R = U();
    try {
      const A = w === null ? { limit: O } : {
        limit: O,
        ...w.before !== null ? { before: w.before } : {},
        ...w.beforeId !== null ? { beforeId: w.beforeId } : {}
      }, F = R === "" ? await t.publicTimelinePage(A) : await t.hashtagTimelinePage(R, A);
      if (h || $ !== _)
        return;
      l.value = E ? F.posts : Je(l.value, F.posts), v = {
        before: F.nextBefore,
        beforeId: F.nextBeforeId
      }, r.value = F.hasMore && (F.nextBefore !== null || F.nextBeforeId !== null) && (F.nextBefore !== (w == null ? void 0 : w.before) || F.nextBeforeId !== (w == null ? void 0 : w.beforeId));
    } catch (A) {
      !h && $ === _ && (g.value = Ke(A));
    } finally {
      !h && $ === _ && (m.value = !1);
    }
  }
  se(() => {
    N(!0);
  });
  const I = [];
  return i !== null && I.push(i), a !== null && I.push(a), I.length > 0 && oe(I, () => {
    d && (l.value = [], v = null, r.value = !1, g.value = null, N(!0));
  }), ae(() => {
    h = !0, _++;
  }), {
    posts: l,
    loading: m,
    error: g,
    hasMore: r,
    loadMore: () => N(!1),
    reload: () => N(!0)
  };
}
function Je(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function Ke(o) {
  return de(o) ? o : new K();
}
const Qe = ["aria-busy"], Ye = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, Ze = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, et = ["disabled"], tt = {
  key: 2,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, ot = { class: "aloha-actor__header" }, at = {
  class: "aloha-actor__avatar",
  "aria-hidden": "true"
}, st = { class: "aloha-actor__identity" }, nt = { class: "aloha-actor__name" }, it = { class: "aloha-actor__handle" }, lt = ["disabled", "aria-pressed"], rt = { class: "aloha-actor__counts" }, ut = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, ct = /* @__PURE__ */ z({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = C(() => e.accountId), { account: a, loading: n, busy: i, error: c, toggleFollow: l, reload: m } = Oe(t), g = C(() => {
      var _, v;
      const d = ((v = (_ = a.value) == null ? void 0 : _.display_name) == null ? void 0 : v.trim()) ?? "";
      return d === "" ? "?" : Array.from(d).slice(0, 2).join("").toUpperCase();
    }), r = C(() => {
      var d;
      return ((d = a.value) == null ? void 0 : d.relationship) != null;
    }), h = C(() => {
      var d, _;
      return ((_ = (d = a.value) == null ? void 0 : d.relationship) == null ? void 0 : _.following) === !0;
    });
    return (d, _) => (f(), p("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(n)
    }, [
      s(n) && s(a) === null ? (f(), p("p", Ye, " Loading profile… ")) : s(c) && s(a) === null ? (f(), p("div", Ze, [
        u("p", null, y(s(c).message), 1),
        u("button", {
          type: "button",
          disabled: s(n),
          onClick: _[0] || (_[0] = //@ts-ignore
          (...v) => s(m) && s(m)(...v))
        }, "Try again", 8, et)
      ])) : s(a) === null ? (f(), p("p", tt, " Account not found. ")) : (f(), p(V, { key: 3 }, [
        u("header", ot, [
          u("span", at, y(g.value), 1),
          u("div", st, [
            u("h2", nt, y(s(a).display_name), 1),
            u("p", it, "@" + y(s(a).handle), 1)
          ]),
          r.value ? (f(), p("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(i),
            "aria-pressed": h.value,
            onClick: _[1] || (_[1] = //@ts-ignore
            (...v) => s(l) && s(l)(...v))
          }, y(h.value ? "Unfollow" : "Follow"), 9, lt)) : B("", !0)
        ]),
        u("p", rt, [
          u("span", null, [
            u("strong", null, y(s(a).followers_count), 1),
            _[2] || (_[2] = D(" followers", -1))
          ]),
          u("span", null, [
            u("strong", null, y(s(a).following_count), 1),
            _[3] || (_[3] = D(" following", -1))
          ])
        ]),
        s(c) ? (f(), p("p", ut, y(s(c).message), 1)) : B("", !0)
      ], 64))
    ], 8, Qe));
  }
}), X = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, n] of e)
    t[a] = n;
  return t;
}, zo = /* @__PURE__ */ X(ct, [["__scopeId", "data-v-5de3573f"]]), dt = ["aria-busy"], ft = { class: "aloha-notifications__header" }, pt = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, ht = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, _t = {
  key: 1,
  class: "aloha-notifications__status"
}, vt = ["href"], mt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, yt = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, bt = ["disabled"], gt = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, wt = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, $t = { class: "aloha-notifications__text" }, Tt = ["onClick"], It = ["datetime"], kt = { class: "aloha-notifications__actions" }, Pt = ["onClick"], At = ["disabled", "aria-label", "onClick"], xt = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Ct = ["disabled"], Et = { class: "aloha-notifications__footer" }, Rt = ["disabled"], Mt = ["disabled"], Ut = /* @__PURE__ */ z({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = ne(), n = k(null), i = C(() => n.value === !0), {
      notifications: c,
      unreadCount: l,
      loading: m,
      mutating: g,
      error: r,
      hasMore: h,
      loadMore: d,
      reload: _,
      dismiss: v,
      clear: T
    } = je(20, i), U = C(() => a.loginUrl(w())), N = C(() => n.value === !1 || r.value instanceof b && r.value.status === 401), I = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    se(async () => {
      try {
        n.value = await a.currentUser() !== null;
      } catch {
        n.value = !1;
      }
    });
    function E(O) {
      return I[O.type];
    }
    function $(O) {
      const R = new Date(O);
      return Number.isNaN(R.getTime()) ? O : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(R);
    }
    function w() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (O, R) => (f(), p("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(m)
    }, [
      u("header", ft, [
        R[4] || (R[4] = u("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        n.value ? (f(), p("span", pt, y(s(l)) + " unread ", 1)) : B("", !0)
      ]),
      n.value === null ? (f(), p("p", ht, " Checking your session… ")) : N.value ? (f(), p("p", _t, [
        u("a", { href: U.value }, "Sign in to see notifications", 8, vt)
      ])) : s(m) && s(c).length === 0 ? (f(), p("p", mt, " Loading notifications… ")) : s(r) && s(c).length === 0 ? (f(), p("div", yt, [
        u("p", null, y(s(r).message), 1),
        u("button", {
          type: "button",
          disabled: s(m),
          onClick: R[0] || (R[0] = //@ts-ignore
          (...A) => s(_) && s(_)(...A))
        }, "Try again", 8, bt)
      ])) : s(c).length === 0 ? (f(), p("p", gt, " No notifications yet. ")) : (f(), p(V, { key: 5 }, [
        u("ul", wt, [
          (f(!0), p(V, null, j(s(c), (A) => (f(), p("li", {
            key: A.id,
            class: "aloha-notifications__item"
          }, [
            u("p", $t, [
              u("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (F) => t("open-actor", A.actor_id)
              }, " @" + y(A.actor_id), 9, Tt),
              D(" " + y(E(A)), 1)
            ]),
            u("time", {
              class: "aloha-notifications__time",
              datetime: A.created_at
            }, y($(A.created_at)), 9, It),
            u("div", kt, [
              A.post_id ? (f(), p("button", {
                key: 0,
                type: "button",
                onClick: (F) => t("open-post", A.post_id)
              }, " View post ", 8, Pt)) : B("", !0),
              u("button", {
                type: "button",
                disabled: s(g),
                "aria-label": `Dismiss notification from ${A.actor_id}`,
                onClick: (F) => s(v)(A.id)
              }, " Dismiss ", 8, At)
            ])
          ]))), 128))
        ]),
        s(r) ? (f(), p("p", xt, [
          D(y(s(r).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: s(m),
            onClick: R[1] || (R[1] = //@ts-ignore
            (...A) => s(d) && s(d)(...A))
          }, "Try again", 8, Ct)
        ])) : B("", !0),
        u("div", Et, [
          s(h) && !s(r) ? (f(), p("button", {
            key: 0,
            type: "button",
            disabled: s(m),
            onClick: R[2] || (R[2] = //@ts-ignore
            (...A) => s(d) && s(d)(...A))
          }, y(s(m) ? "Loading…" : "Load more"), 9, Rt)) : B("", !0),
          u("button", {
            type: "button",
            disabled: s(g),
            onClick: R[3] || (R[3] = //@ts-ignore
            (...A) => s(T) && s(T)(...A))
          }, " Clear all ", 8, Mt)
        ])
      ], 64))
    ], 8, dt));
  }
}), Xo = /* @__PURE__ */ X(Ut, [["__scopeId", "data-v-c786fca6"]]), Nt = ["aria-label"], Bt = { class: "aloha-post-card__header" }, Ft = { class: "aloha-post-card__author" }, Lt = ["datetime"], qt = {
  key: 0,
  class: "aloha-post-card__warning"
}, St = { class: "aloha-post-card__content" }, Vt = {
  key: 1,
  class: "aloha-post-card__content"
}, Ot = {
  key: 2,
  class: "aloha-post-card__poll"
}, Dt = {
  key: 3,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, Gt = ["src", "alt"], Ht = /* @__PURE__ */ z({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = C(() => a(e.post.published_at));
    function a(n) {
      const i = new Date(n);
      return Number.isNaN(i.getTime()) ? n : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(i);
    }
    return (n, i) => {
      var c;
      return f(), p("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        u("header", Bt, [
          u("span", Ft, "@" + y(o.post.author_id), 1),
          u("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, y(t.value), 9, Lt)
        ]),
        o.post.content_warning ? (f(), p("details", qt, [
          u("summary", null, "Content warning: " + y(o.post.content_warning), 1),
          u("p", St, y(o.post.content), 1)
        ])) : (f(), p("p", Vt, y(o.post.content), 1)),
        o.post.poll ? (f(), p("fieldset", Ot, [
          u("legend", null, y(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
          u("ul", null, [
            (f(!0), p(V, null, j(o.post.poll.options, (l, m) => (f(), p("li", { key: m }, [
              D(y(l.title) + " ", 1),
              u("span", null, "(" + y(l.votes_count) + " votes)", 1)
            ]))), 128))
          ])
        ])) : B("", !0),
        (c = o.post.attachments) != null && c.length ? (f(), p("ul", Dt, [
          (f(!0), p(V, null, j(o.post.attachments, (l) => (f(), p("li", {
            key: l.id
          }, [
            u("img", {
              src: l.thumbnail_url ?? l.url,
              alt: l.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, Gt)
          ]))), 128))
        ])) : B("", !0)
      ], 8, Nt);
    };
  }
}), ce = /* @__PURE__ */ X(Ht, [["__scopeId", "data-v-01db5440"]]), jt = ["aria-busy"], Wt = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, zt = {
  key: 1,
  class: "aloha-composer__status"
}, Xt = ["href"], Jt = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, Kt = ["for"], Qt = ["id", "aria-invalid", "aria-describedby"], Yt = ["id"], Zt = { class: "aloha-composer__toggle" }, eo = {
  key: 0,
  class: "aloha-composer__field"
}, to = ["for"], oo = ["id", "aria-invalid"], ao = { class: "aloha-composer__count" }, so = { class: "aloha-composer__field" }, no = ["for"], io = ["id"], lo = { class: "aloha-composer__field" }, ro = ["for"], uo = ["id"], co = ["value"], fo = {
  key: 1,
  class: "aloha-composer__error",
  role: "alert"
}, po = {
  key: 2,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, ho = ["disabled"];
let _o = 0;
const vo = /* @__PURE__ */ z({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    defaultVisibility: { default: "public" }
  },
  emits: ["created"],
  setup(o, { emit: e }) {
    const t = o, a = e, n = ne(), i = Ge(), { submitting: c, error: l, submit: m, resetError: g } = He(), r = `aloha-composer-${++_o}`, h = k(null), d = k(""), _ = k(""), v = k(!1), T = k(
      t.defaultVisibility === "direct" ? "public" : t.defaultVisibility
    ), U = k("everyone"), N = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], I = k(!1), E = C(() => Array.from(d.value).length), $ = C(() => Array.from(_.value).length), w = C(() => E.value > Z), O = C(() => $.value > ee), R = C(() => !i.isEnabled("posts")), A = C(() => {
      switch (i.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), F = C(() => h.value === !0 && !R.value && d.value.trim() !== "" && !w.value && !O.value && !c.value), we = C(() => l.value instanceof b ? l.value.fields : {}), $e = C(() => n.loginUrl(Ie()));
    se(async () => {
      try {
        h.value = await n.currentUser() !== null;
      } catch {
        h.value = !1;
      }
    });
    async function Te() {
      if (I.value = !1, g(), !F.value)
        return;
      const ie = await m({
        content: d.value,
        visibility: T.value,
        contentWarning: v.value ? _.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: U.value === "everyone" ? null : U.value
      });
      ie !== null && (d.value = "", _.value = "", v.value = !1, I.value = !0, a("created", ie));
    }
    function Ie() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (ie, q) => (f(), p("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(c)
    }, [
      h.value === null ? (f(), p("p", Wt, " Checking your session… ")) : h.value === !1 ? (f(), p("p", zt, [
        u("a", { href: $e.value }, "Sign in to post", 8, Xt)
      ])) : R.value ? (f(), p("p", Jt, " Posting is not available on this instance. " + y(A.value), 1)) : (f(), p("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: xe(Te, ["prevent"])
      }, [
        u("label", {
          for: `${r}-content`,
          class: "aloha-composer__label"
        }, "What's new?", 8, Kt),
        J(u("textarea", {
          id: `${r}-content`,
          "onUpdate:modelValue": q[0] || (q[0] = (L) => d.value = L),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": w.value,
          "aria-describedby": `${r}-count`
        }, null, 8, Qt), [
          [pe, d.value]
        ]),
        u("p", {
          id: `${r}-count`,
          class: Ce(["aloha-composer__count", { "aloha-composer__count--over": w.value }])
        }, y(E.value) + " / " + y(s(Z)), 11, Yt),
        u("label", Zt, [
          J(u("input", {
            "onUpdate:modelValue": q[1] || (q[1] = (L) => v.value = L),
            type: "checkbox"
          }, null, 512), [
            [Ee, v.value]
          ]),
          q[5] || (q[5] = D(" Content warning ", -1))
        ]),
        v.value ? (f(), p("div", eo, [
          u("label", {
            for: `${r}-warning`
          }, "Content warning", 8, to),
          J(u("input", {
            id: `${r}-warning`,
            "onUpdate:modelValue": q[2] || (q[2] = (L) => _.value = L),
            type: "text",
            "aria-invalid": O.value
          }, null, 8, oo), [
            [pe, _.value]
          ]),
          u("p", ao, y($.value) + " / " + y(s(ee)), 1)
        ])) : B("", !0),
        u("div", so, [
          u("label", {
            for: `${r}-visibility`
          }, "Visibility", 8, no),
          J(u("select", {
            id: `${r}-visibility`,
            "onUpdate:modelValue": q[3] || (q[3] = (L) => T.value = L)
          }, [...q[6] || (q[6] = [
            u("option", { value: "public" }, "Public", -1),
            u("option", { value: "unlisted" }, "Unlisted", -1),
            u("option", { value: "followers" }, "Followers only", -1)
          ])], 8, io), [
            [he, T.value]
          ])
        ]),
        u("div", lo, [
          u("label", {
            for: `${r}-reply-policy`
          }, "Who can reply", 8, ro),
          J(u("select", {
            id: `${r}-reply-policy`,
            "onUpdate:modelValue": q[4] || (q[4] = (L) => U.value = L)
          }, [
            (f(), p(V, null, j(N, (L) => u("option", {
              key: L.value,
              value: L.value
            }, y(L.label), 9, co)), 64))
          ], 8, uo), [
            [he, U.value]
          ])
        ]),
        s(l) ? (f(), p("p", fo, [
          D(y(s(l).message) + " ", 1),
          (f(!0), p(V, null, j(we.value, (L, fe) => (f(), p("span", {
            key: fe,
            class: "aloha-composer__field-error"
          }, y(fe) + ": " + y(L), 1))), 128))
        ])) : B("", !0),
        I.value ? (f(), p("p", po, " Posted. ")) : B("", !0),
        u("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !F.value
        }, y(s(c) ? "Posting…" : "Post"), 9, ho)
      ], 32))
    ], 8, jt));
  }
}), Jo = /* @__PURE__ */ X(vo, [["__scopeId", "data-v-866188ef"]]), mo = ["aria-busy"], yo = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, bo = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, go = ["disabled"], wo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, $o = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, To = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Io = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, ko = ["disabled"], Po = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Ao = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, xo = ["disabled"], Co = ["disabled"], Eo = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ro = ["disabled"], Mo = /* @__PURE__ */ z({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = ze(C(() => e.postId)), { post: a, loading: n, error: i, reload: c, replies: l, repliesLoading: m, repliesError: g, hasMoreReplies: r, reloadReplies: h, loadMoreReplies: d } = t;
    return (_, v) => (f(), p("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(n)
    }, [
      s(n) && s(a) === null ? (f(), p("p", yo, " Loading post… ")) : s(i) && s(a) === null ? (f(), p("div", bo, [
        u("p", null, y(s(i).message), 1),
        u("button", {
          type: "button",
          disabled: s(n),
          onClick: v[0] || (v[0] = //@ts-ignore
          (...T) => s(c) && s(c)(...T))
        }, "Try again", 8, go)
      ])) : s(a) === null ? (f(), p("p", wo, " Post not found. ")) : (f(), p(V, { key: 3 }, [
        me(ce, { post: s(a) }, null, 8, ["post"]),
        u("section", $o, [
          v[5] || (v[5] = u("h3", null, "Replies", -1)),
          s(m) && s(l).length === 0 ? (f(), p("p", To, " Loading replies… ")) : s(g) && s(l).length === 0 ? (f(), p("div", Io, [
            u("p", null, y(s(g).message), 1),
            u("button", {
              type: "button",
              disabled: s(m),
              onClick: v[1] || (v[1] = //@ts-ignore
              (...T) => s(h) && s(h)(...T))
            }, "Try again", 8, ko)
          ])) : s(l).length === 0 ? (f(), p("p", Po, " No replies yet. ")) : (f(), p(V, { key: 3 }, [
            (f(!0), p(V, null, j(s(l), (T) => (f(), Re(ce, {
              key: T.id,
              post: T
            }, null, 8, ["post"]))), 128)),
            s(g) ? (f(), p("p", Ao, [
              D(y(s(g).message) + " ", 1),
              u("button", {
                type: "button",
                disabled: s(m),
                onClick: v[2] || (v[2] = //@ts-ignore
                (...T) => s(h) && s(h)(...T))
              }, "Try again", 8, xo)
            ])) : B("", !0),
            s(r) ? (f(), p("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(m),
              onClick: v[3] || (v[3] = //@ts-ignore
              (...T) => s(d) && s(d)(...T))
            }, y(s(m) ? "Loading…" : "Load more replies"), 9, Co)) : B("", !0)
          ], 64))
        ]),
        s(i) ? (f(), p("p", Eo, [
          D(y(s(i).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: s(n),
            onClick: v[4] || (v[4] = //@ts-ignore
            (...T) => s(c) && s(c)(...T))
          }, "Try again", 8, Ro)
        ])) : B("", !0)
      ], 64))
    ], 8, mo));
  }
}), Ko = /* @__PURE__ */ X(Mo, [["__scopeId", "data-v-c73bedee"]]), Uo = ["aria-label", "aria-busy"], No = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Bo = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Fo = ["disabled"], Lo = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, qo = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, So = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Vo = ["disabled"], Oo = ["disabled"], Do = /* @__PURE__ */ z({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = C(() => {
      var d;
      return ((d = e.tag) == null ? void 0 : d.trim().replace(/^#/, "")) ?? "";
    }), a = C(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), n = C(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), i = C(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: c, loading: l, error: m, hasMore: g, loadMore: r, reload: h } = Xe(e.limit, e.tag);
    return (d, _) => (f(), p("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(l)
    }, [
      s(l) && s(c).length === 0 ? (f(), p("p", No, y(n.value), 1)) : s(m) && s(c).length === 0 ? (f(), p("div", Bo, [
        u("p", null, y(s(m).message), 1),
        u("button", {
          type: "button",
          disabled: s(l),
          onClick: _[0] || (_[0] = //@ts-ignore
          (...v) => s(h) && s(h)(...v))
        }, "Try again", 8, Fo)
      ])) : s(c).length === 0 ? (f(), p("p", Lo, y(i.value), 1)) : (f(), p(V, { key: 3 }, [
        u("ul", qo, [
          (f(!0), p(V, null, j(s(c), (v) => (f(), p("li", {
            key: v.id
          }, [
            me(ce, { post: v }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(m) ? (f(), p("p", So, [
          D(y(s(m).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: s(l),
            onClick: _[1] || (_[1] = //@ts-ignore
            (...v) => s(r) && s(r)(...v))
          }, "Try again", 8, Vo)
        ])) : B("", !0),
        s(g) && !s(m) ? (f(), p("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(l),
          onClick: _[2] || (_[2] = //@ts-ignore
          (...v) => s(r) && s(r)(...v))
        }, y(s(l) ? "Loading…" : "Load more"), 9, Oo)) : B("", !0)
      ], 64))
    ], 8, Uo));
  }
}), Qo = /* @__PURE__ */ X(Do, [["__scopeId", "data-v-af39db1b"]]);
class Yo {
  constructor(e = {}) {
    S(this, "apiBase");
    S(this, "contractVersion");
    S(this, "calls", []);
    S(this, "loginUrls", []);
    S(this, "navigations", []);
    S(this, "logoutCalls", 0);
    S(this, "user");
    S(this, "capabilitiesValue");
    S(this, "responses");
    this.apiBase = e.apiBase ?? "/api/v1", this.contractVersion = e.contractVersion ?? W, this.user = e.user ?? null, this.capabilitiesValue = e.capabilities ?? { media: !1, atproto: !1 }, this.responses = { ...e.responses ?? {} };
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
    const a = this.responses[Go(e)] ?? this.responses[`${e.method} ${e.path}`];
    if (a === void 0)
      throw new Error(`FakeHostBridge has no response for ${e.method} ${e.path}.`);
    const n = typeof a == "function" ? await a(e) : a;
    return {
      status: n.status ?? 200,
      headers: n.headers ?? {},
      body: n.body ?? ""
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
function Go(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  zo as ActorHeader,
  Me as CORE_API_VERSION,
  ge as CoreApi,
  Le as DEFAULT_NOTIFICATION_LIMIT,
  Fe as DEFAULT_TIMELINE_LIMIT,
  Yo as FakeHostBridge,
  W as HOST_BRIDGE_CONTRACT_VERSION,
  ee as MAX_CONTENT_WARNING_LENGTH,
  qe as MAX_NOTIFICATION_LIMIT,
  Z as MAX_POST_LENGTH,
  be as MAX_TIMELINE_LIMIT,
  Xo as NotificationList,
  ce as PostCard,
  Jo as PostComposer,
  Ko as PostDetail,
  Qo as PublicTimeline,
  re as UI_VERSION,
  b as UiApiError,
  K as UiTransportError,
  Be as assertHostBridgeCompatible,
  M as coreRoutes,
  Wo as createAlohaUi,
  Go as fakeRequestKey,
  ye as hostBridgeKey,
  de as isUiFailure,
  ue as normalizeNotificationLimit,
  te as normalizeTimelineLimit,
  Oe as useActorProfile,
  Ge as useCapabilities,
  He as useComposer,
  Q as useCoreApi,
  ne as useHostBridge,
  je as useNotifications,
  ze as usePostDetail,
  Xe as usePublicTimeline
};
