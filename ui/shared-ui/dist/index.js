var Pe = Object.defineProperty;
var Ae = (o, e, t) => e in o ? Pe(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var S = (o, e, t) => Ae(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as xe, ref as P, shallowRef as H, watch as oe, onBeforeUnmount as ae, onMounted as se, toValue as le, defineComponent as z, computed as C, openBlock as u, createElementBlock as c, unref as s, createElementVNode as d, toDisplayString as y, Fragment as V, createCommentVNode as E, createTextVNode as D, renderList as W, normalizeStyle as Ce, withModifiers as Re, withDirectives as J, vModelText as pe, normalizeClass as Ee, vModelCheckbox as Ne, vModelSelect as he, createVNode as me, createBlock as _e } from "vue";
const re = "0.8.0", Me = "v1", j = 1, Ue = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Be = ["media", "atproto"];
function Fe(o) {
  if (typeof o.apiBase != "string" || o.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${re} implements contract ${j}.`
    );
  for (const a of Ue)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${re} implements contract ${j}.`
      );
  const e = o.contractVersion === void 0 ? j : o.contractVersion;
  if (!Number.isInteger(e) || e !== j)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${re} (contract ${j}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Be)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const be = Symbol("alohasocial.host-bridge");
function Zo(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Fe(o.bridge), {
    install(e) {
      e.provide(be, o.bridge);
    }
  };
}
function ne() {
  const o = xe(be);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const R = `/api/${Me}`, U = {
  publicTimeline: `${R}/timelines/public`,
  hashtagTimelinePattern: `${R}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${R}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${R}/posts`,
  postPattern: `${R}/posts/{id}`,
  post: (o) => `${R}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${R}/posts/{id}/replies`,
  postReplies: (o) => `${R}/posts/${encodeURIComponent(o)}/replies`,
  accountPattern: `${R}/accounts/{id}`,
  account: (o) => `${R}/accounts/${encodeURIComponent(o)}`,
  accountFollowPattern: `${R}/accounts/{id}/follow`,
  accountFollow: (o) => `${R}/accounts/${encodeURIComponent(o)}/follow`,
  notifications: `${R}/notifications`,
  notificationDismissPattern: `${R}/notifications/{id}/dismiss`,
  notificationDismiss: (o) => `${R}/notifications/${encodeURIComponent(o)}/dismiss`,
  notificationsClear: `${R}/notifications/clear`,
  notificationsUnreadCount: `${R}/notifications/unread_count`,
  capabilities: `${R}/capabilities`,
  atprotoFeeds: `${R}/atproto/feeds`,
  atprotoFeedSuggested: `${R}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${R}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${R}/atproto/feed-generators`
};
class b extends Error {
  constructor(t, a, i, l = {}) {
    super(i);
    S(this, "status");
    S(this, "code");
    S(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = l;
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
const Le = 20, ge = 40, qe = 20, Se = 40, Z = 5e3, ee = 200;
function te(o) {
  return o === void 0 || !Number.isFinite(o) ? Le : Math.min(ge, Math.max(1, Math.trunc(o)));
}
function ue(o) {
  return o === void 0 || !Number.isFinite(o) ? qe : Math.min(Se, Math.max(1, Math.trunc(o)));
}
class we {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimelinePage(e = {}) {
    return this.timelinePage(U.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new b(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(U.hashtagTimeline(a), t);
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
    return this.timelinePage(U.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new b(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: U.post(e)
    });
    if (!A(t) || !A(t.post))
      throw new b(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: U.account(e)
    });
    if (!A(t) || !A(t.account))
      throw new b(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: U.accountFollow(e)
    });
    return ve(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: U.accountFollow(e)
    });
    return ve(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(ue(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before), e.beforeId !== void 0 && e.beforeId !== "" && (t.before_id = e.beforeId);
    const a = await this.request({
      method: "GET",
      path: U.notifications,
      query: t
    });
    if (!A(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new b(502, "invalid_response", "The notification response is incomplete.");
    const i = typeof a.has_more == "boolean", l = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, p = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: i ? a.has_more : a.notifications.length === ue(e.limit),
      nextBefore: l,
      nextBeforeId: p ?? l
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new b(400, "invalid_notification_id", "A notification id is required.");
    await this.request({
      method: "POST",
      path: U.notificationDismiss(e)
    });
  }
  async clearNotifications() {
    const e = await this.request({
      method: "POST",
      path: U.notificationsClear
    });
    if (!A(e) || typeof e.cleared != "number")
      throw new b(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: U.notificationsUnreadCount
    });
    if (!A(e) || typeof e.count != "number")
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
      path: U.capabilities
    });
    if (!A(e) || !A(e.capabilities) || !A(e.viewer))
      throw new b(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !A(a))
      throw new b(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [p, r] of Object.entries(a)) {
      if (!A(r) || typeof r.enabled != "boolean")
        throw new b(502, "invalid_response", `The capability "${p}" is malformed.`);
      i[p] = {
        enabled: r.enabled,
        reason: typeof r.reason == "string" ? r.reason : null
      };
    }
    const l = e.viewer;
    if (typeof l.authenticated != "boolean" || !Array.isArray(l.scopes))
      throw new b(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: l.authenticated,
        scopes: l.scopes.filter((p) => typeof p == "string")
      }
    };
  }
  async createPost(e) {
    var r;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new b(400, "invalid_post", "A post needs text.");
    if (a > Z)
      throw new b(
        400,
        "invalid_post",
        `A post may be at most ${Z} characters long.`
      );
    const i = ((r = e.contentWarning) == null ? void 0 : r.trim()) ?? "";
    if (Array.from(i).length > ee)
      throw new b(
        400,
        "invalid_post",
        `A content warning may be at most ${ee} characters long.`
      );
    const l = {
      content: e.content,
      visibility: e.visibility ?? "public"
    };
    i !== "" && (l.content_warning = i), e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId !== "" && (l.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (l.reply_policy = e.replyPolicy);
    const p = await this.request({
      method: "POST",
      path: U.posts,
      body: l
    });
    if (!A(p) || !A(p.post))
      throw new b(502, "invalid_response", "The post response has no post object.");
    return p.post;
  }
  /**
   * Saved feed subscriptions for the linked AT identity. Passing
   * `accountDid` scopes the list to that identity; omitting it returns
   * every linked identity's feeds so a host can group them.
   */
  async atprotoFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: U.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!A(t) || !Array.isArray(t.feeds))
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
    const i = await this.request({
      method: "POST",
      path: U.atprotoFeeds,
      body: a
    });
    if (!A(i) || !A(i.feed))
      throw new b(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new b(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t), await this.request({
      method: "DELETE",
      path: U.atprotoFeeds,
      query: a
    });
  }
  async atprotoSuggestedFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: U.atprotoFeedSuggested,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!A(t) || !Array.isArray(t.feeds))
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
    t.limit !== void 0 && (a.limit = String(Math.min(ge, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: U.atprotoFeedTimeline,
      query: a
    });
    if (!A(i) || !Array.isArray(i.feed))
      throw new b(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: i.feed,
      cursor: typeof i.cursor == "string" ? i.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new b(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const i = await this.request({
      method: "GET",
      path: U.atprotoFeedGenerator,
      query: a
    });
    if (!A(i) || !A(i.feed))
      throw new b(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var v, f;
    const i = {
      limit: String(te(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (i.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (i.before_id = t.beforeId);
    const l = await this.request({
      method: "GET",
      path: e,
      query: i
    }), p = l == null ? void 0 : l[a];
    if (!l || !Array.isArray(p))
      throw new b(502, "invalid_response", "The timeline response has no posts array.");
    const r = p, _ = typeof l.next_before == "string" && l.next_before !== "" ? l.next_before : null, m = typeof l.next_before_id == "string" && l.next_before_id !== "" ? l.next_before_id : null, n = typeof l.has_more == "boolean";
    return {
      posts: r,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: n ? l.has_more : r.length === te(t.limit),
      nextBefore: _ ?? (n ? null : ((v = r.at(-1)) == null ? void 0 : v.published_at) ?? null),
      nextBeforeId: m ?? (n ? null : ((f = r.at(-1)) == null ? void 0 : f.id) ?? null)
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
      throw Ve(t);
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
function ve(o) {
  if (!A(o) || !A(o.relationship))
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
function Ve(o) {
  let e;
  try {
    e = JSON.parse(o.body);
  } catch {
    return new b(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = A(e) && A(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, l = A(t == null ? void 0 : t.fields) ? Oe(t.fields) : {};
  return new b(o.status, a, i, l);
}
function Oe(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function A(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Q() {
  return new we(ne());
}
function G(o) {
  return de(o) ? o : new K();
}
function De(o) {
  const e = Q(), t = P(null), a = P(!0), i = P(!1), l = H(null);
  let p = 0, r = !1;
  async function _() {
    var f;
    const n = o.value.trim(), v = ++p;
    if (l.value = null, n === "") {
      t.value = null, a.value = !1, l.value = new b(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((f = t.value) == null ? void 0 : f.id) !== n && (t.value = null);
    try {
      const h = await e.getAccount(n);
      !r && v === p && (t.value = h);
    } catch (h) {
      !r && v === p && (l.value = G(h));
    } finally {
      !r && v === p && (a.value = !1);
    }
  }
  async function m() {
    var f, h;
    const n = t.value;
    if (n === null || n.relationship === null || i.value)
      return;
    const v = p;
    i.value = !0, l.value = null;
    try {
      const g = n.relationship.following ? await e.unfollowAccount(n.id) : await e.followAccount(n.id);
      !r && v === p && ((f = t.value) == null ? void 0 : f.id) === n.id && (t.value = { ...t.value, relationship: g });
    } catch (g) {
      !r && v === p && ((h = t.value) == null ? void 0 : h.id) === n.id && (l.value = G(g));
    } finally {
      !r && v === p && (i.value = !1);
    }
  }
  return oe(o, () => void _(), { immediate: !0 }), ae(() => {
    r = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: l,
    toggleFollow: m,
    reload: _
  };
}
const Y = /* @__PURE__ */ new WeakMap();
function Ge(o, e = !1) {
  let t = Y.get(o);
  return (t === void 0 || e) && (t = new we(o).capabilities(), Y.set(o, t), t.catch(() => {
    Y.get(o) === t && Y.delete(o);
  })), t;
}
function He() {
  const o = ne(), e = P(null), t = P(null), a = P(!1), i = H(null);
  let l = !1;
  async function p(n) {
    a.value = !0, i.value = null;
    try {
      const v = await Ge(o, n);
      e.value = v.capabilities, t.value = v.viewer;
    } catch (v) {
      i.value = G(v);
    } finally {
      a.value = !1;
    }
  }
  function r() {
    l || (l = !0, p(!1));
  }
  return r(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: i,
    isEnabled: (n) => {
      var f;
      const v = e.value;
      return v === null ? !0 : ((f = v.features[n]) == null ? void 0 : f.enabled) === !0;
    },
    reason: (n) => {
      const v = e.value;
      if (v === null)
        return null;
      const f = v.features[n];
      return f === void 0 ? "not_configured" : f.reason;
    },
    reload: () => p(!0)
  };
}
function We() {
  const o = Q(), e = P(!1), t = H(null);
  async function a(i) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(i);
    } catch (l) {
      return t.value = G(l), null;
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
  const t = Q(), a = ue(o), i = P([]), l = P(0), p = P(!0), r = P(!1), _ = H(null), m = P(!1);
  let n = !1, v = !1, f = 0, h = null;
  function g() {
    f++, i.value = [], l.value = 0, m.value = !1, _.value = null, h = null, v = !1, p.value = !0;
  }
  async function F(I) {
    if (I)
      f++, v = !0;
    else if (p.value || !m.value)
      return;
    const N = f, T = I ? null : h;
    if (!I && (T === null || T.before === null && T.beforeId === null)) {
      m.value = !1;
      return;
    }
    p.value = !0, _.value = null;
    try {
      const w = await t.notifications(
        T === null ? { limit: a } : {
          limit: a,
          ...T.before !== null ? { before: T.before } : {},
          ...T.beforeId !== null ? { beforeId: T.beforeId } : {}
        }
      );
      if (n || N !== f)
        return;
      i.value = I ? w.notifications : ze(i.value, w.notifications), l.value = w.unreadCount, h = { before: w.nextBefore, beforeId: w.nextBeforeId }, m.value = w.hasMore && (w.nextBefore !== null || w.nextBeforeId !== null) && (w.nextBefore !== (T == null ? void 0 : T.before) || w.nextBeforeId !== (T == null ? void 0 : T.beforeId));
    } catch (w) {
      !n && N === f && (_.value = G(w));
    } finally {
      !n && N === f && (p.value = !1);
    }
  }
  async function $(I) {
    if (r.value)
      return;
    f++;
    const N = f;
    r.value = !0, _.value = null;
    try {
      if (await t.dismissNotification(I), n || f !== N)
        return;
      const T = i.value.some((w) => w.id === I);
      i.value = i.value.filter((w) => w.id !== I), T && (l.value = Math.max(0, l.value - 1));
    } catch (T) {
      !n && f === N && (_.value = G(T));
    } finally {
      r.value = !1;
    }
  }
  async function k() {
    if (!r.value) {
      f++, r.value = !0, _.value = null;
      try {
        if (await t.clearNotifications(), n)
          return;
        i.value = [], l.value = 0, m.value = !1, h = null;
      } catch (I) {
        n || (_.value = G(I));
      } finally {
        r.value = !1;
      }
    }
  }
  return e === void 0 ? se(() => {
    F(!0);
  }) : oe(e, (I) => {
    I ? F(!0) : v && g();
  }, { immediate: !0 }), ae(() => {
    n = !0, f++;
  }), {
    notifications: i,
    unreadCount: l,
    loading: p,
    mutating: r,
    error: _,
    hasMore: m,
    loadMore: () => F(!1),
    reload: () => F(!0),
    dismiss: $,
    clear: k
  };
}
function ze(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function Xe(o) {
  const e = Q(), t = P(null), a = P(!0), i = H(null), l = P([]), p = P(!0), r = H(null), _ = P(!1);
  let m = !1, n = 0, v = 0, f = null, h = null;
  async function g($) {
    const k = ++v, I = le(o);
    p.value = !0, r.value = null, $ || (l.value = [], _.value = !1, f = null, h = null);
    try {
      const N = $ ? {
        ...f !== null ? { before: f } : {},
        ...h !== null ? { beforeId: h } : {}
      } : {}, T = await e.getPostRepliesPage(I, N);
      if (m || k !== v)
        return;
      l.value = $ ? [...l.value, ...T.posts] : T.posts, _.value = T.hasMore, f = T.nextBefore, h = T.nextBeforeId;
    } catch (N) {
      !m && k === v && (r.value = ye(N));
    } finally {
      !m && k === v && (p.value = !1);
    }
  }
  async function F() {
    const $ = ++n, k = le(o);
    a.value = !0, i.value = null, t.value = null, g(!1);
    try {
      const I = await e.getPost(k);
      if (m || $ !== n)
        return;
      t.value = I;
    } catch (I) {
      !m && $ === n && (i.value = ye(I));
    } finally {
      !m && $ === n && (a.value = !1);
    }
  }
  return oe(() => le(o), () => {
    F();
  }, { immediate: !0 }), ae(() => {
    m = !0, n++, v++;
  }), {
    post: t,
    loading: a,
    error: i,
    replies: l,
    repliesLoading: p,
    repliesError: r,
    hasMoreReplies: _,
    reload: F,
    reloadReplies: () => g(!1),
    loadMoreReplies: () => g(!0)
  };
}
function ye(o) {
  return de(o) ? o : new K();
}
function Je(o, e) {
  const t = Q(), a = typeof o == "object" && o !== null && "value" in o ? o : null, i = a === null ? te(o) : null, l = typeof e == "object" && e !== null && "value" in e ? e : null, p = l === null ? (e == null ? void 0 : e.trim()) ?? "" : "", r = P([]), _ = P(!0), m = H(null), n = P(!1);
  let v = !1, f = !1, h = 0, g = null;
  function F() {
    return a === null ? i : te(a.value);
  }
  function $() {
    return l === null ? p : (l.value ?? "").trim().replace(/^#/, "");
  }
  async function k(N) {
    if (N)
      h++, f = !0;
    else if (_.value || !n.value)
      return;
    const T = h, w = N ? null : g;
    if (!N && (w === null || w.before === null && w.beforeId === null)) {
      n.value = !1;
      return;
    }
    _.value = !0, m.value = null;
    const O = F(), M = $();
    try {
      const x = w === null ? { limit: O } : {
        limit: O,
        ...w.before !== null ? { before: w.before } : {},
        ...w.beforeId !== null ? { beforeId: w.beforeId } : {}
      }, q = M === "" ? await t.publicTimelinePage(x) : await t.hashtagTimelinePage(M, x);
      if (v || T !== h)
        return;
      r.value = N ? q.posts : Ke(r.value, q.posts), g = {
        before: q.nextBefore,
        beforeId: q.nextBeforeId
      }, n.value = q.hasMore && (q.nextBefore !== null || q.nextBeforeId !== null) && (q.nextBefore !== (w == null ? void 0 : w.before) || q.nextBeforeId !== (w == null ? void 0 : w.beforeId));
    } catch (x) {
      !v && T === h && (m.value = Qe(x));
    } finally {
      !v && T === h && (_.value = !1);
    }
  }
  se(() => {
    k(!0);
  });
  const I = [];
  return l !== null && I.push(l), a !== null && I.push(a), I.length > 0 && oe(I, () => {
    f && (r.value = [], g = null, n.value = !1, m.value = null, k(!0));
  }), ae(() => {
    v = !0, h++;
  }), {
    posts: r,
    loading: _,
    error: m,
    hasMore: n,
    loadMore: () => k(!1),
    reload: () => k(!0)
  };
}
function Ke(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function Qe(o) {
  return de(o) ? o : new K();
}
const Ye = ["aria-busy"], Ze = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, et = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, tt = ["disabled"], ot = {
  key: 2,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, at = { class: "aloha-actor__header" }, st = {
  class: "aloha-actor__avatar",
  "aria-hidden": "true"
}, nt = { class: "aloha-actor__identity" }, it = { class: "aloha-actor__name" }, lt = { class: "aloha-actor__handle" }, rt = ["disabled", "aria-pressed"], ut = { class: "aloha-actor__counts" }, ct = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, dt = /* @__PURE__ */ z({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = C(() => e.accountId), { account: a, loading: i, busy: l, error: p, toggleFollow: r, reload: _ } = De(t), m = C(() => {
      var h, g;
      const f = ((g = (h = a.value) == null ? void 0 : h.display_name) == null ? void 0 : g.trim()) ?? "";
      return f === "" ? "?" : Array.from(f).slice(0, 2).join("").toUpperCase();
    }), n = C(() => {
      var f;
      return ((f = a.value) == null ? void 0 : f.relationship) != null;
    }), v = C(() => {
      var f, h;
      return ((h = (f = a.value) == null ? void 0 : f.relationship) == null ? void 0 : h.following) === !0;
    });
    return (f, h) => (u(), c("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (u(), c("p", Ze, " Loading profile… ")) : s(p) && s(a) === null ? (u(), c("div", et, [
        d("p", null, y(s(p).message), 1),
        d("button", {
          type: "button",
          disabled: s(i),
          onClick: h[0] || (h[0] = //@ts-ignore
          (...g) => s(_) && s(_)(...g))
        }, "Try again", 8, tt)
      ])) : s(a) === null ? (u(), c("p", ot, " Account not found. ")) : (u(), c(V, { key: 3 }, [
        d("header", at, [
          d("span", st, y(m.value), 1),
          d("div", nt, [
            d("h2", it, y(s(a).display_name), 1),
            d("p", lt, "@" + y(s(a).handle), 1)
          ]),
          n.value ? (u(), c("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(l),
            "aria-pressed": v.value,
            onClick: h[1] || (h[1] = //@ts-ignore
            (...g) => s(r) && s(r)(...g))
          }, y(v.value ? "Unfollow" : "Follow"), 9, rt)) : E("", !0)
        ]),
        d("p", ut, [
          d("span", null, [
            d("strong", null, y(s(a).followers_count), 1),
            h[2] || (h[2] = D(" followers", -1))
          ]),
          d("span", null, [
            d("strong", null, y(s(a).following_count), 1),
            h[3] || (h[3] = D(" following", -1))
          ])
        ]),
        s(p) ? (u(), c("p", ct, y(s(p).message), 1)) : E("", !0)
      ], 64))
    ], 8, Ye));
  }
}), X = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, ea = /* @__PURE__ */ X(dt, [["__scopeId", "data-v-5de3573f"]]), ft = ["aria-busy"], pt = { class: "aloha-notifications__header" }, ht = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, _t = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, vt = {
  key: 1,
  class: "aloha-notifications__status"
}, yt = ["href"], mt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, bt = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, gt = ["disabled"], wt = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, $t = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, Tt = { class: "aloha-notifications__text" }, kt = ["onClick"], It = ["datetime"], Pt = { class: "aloha-notifications__actions" }, At = ["onClick"], xt = ["disabled", "aria-label", "onClick"], Ct = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Rt = ["disabled"], Et = { class: "aloha-notifications__footer" }, Nt = ["disabled"], Mt = ["disabled"], Ut = /* @__PURE__ */ z({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = ne(), i = P(null), l = C(() => i.value === !0), {
      notifications: p,
      unreadCount: r,
      loading: _,
      mutating: m,
      error: n,
      hasMore: v,
      loadMore: f,
      reload: h,
      dismiss: g,
      clear: F
    } = je(20, l), $ = C(() => a.loginUrl(w())), k = C(() => i.value === !1 || n.value instanceof b && n.value.status === 401), I = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    se(async () => {
      try {
        i.value = await a.currentUser() !== null;
      } catch {
        i.value = !1;
      }
    });
    function N(O) {
      return I[O.type];
    }
    function T(O) {
      const M = new Date(O);
      return Number.isNaN(M.getTime()) ? O : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(M);
    }
    function w() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (O, M) => (u(), c("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(_)
    }, [
      d("header", pt, [
        M[4] || (M[4] = d("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (u(), c("span", ht, y(s(r)) + " unread ", 1)) : E("", !0)
      ]),
      i.value === null ? (u(), c("p", _t, " Checking your session… ")) : k.value ? (u(), c("p", vt, [
        d("a", { href: $.value }, "Sign in to see notifications", 8, yt)
      ])) : s(_) && s(p).length === 0 ? (u(), c("p", mt, " Loading notifications… ")) : s(n) && s(p).length === 0 ? (u(), c("div", bt, [
        d("p", null, y(s(n).message), 1),
        d("button", {
          type: "button",
          disabled: s(_),
          onClick: M[0] || (M[0] = //@ts-ignore
          (...x) => s(h) && s(h)(...x))
        }, "Try again", 8, gt)
      ])) : s(p).length === 0 ? (u(), c("p", wt, " No notifications yet. ")) : (u(), c(V, { key: 5 }, [
        d("ul", $t, [
          (u(!0), c(V, null, W(s(p), (x) => (u(), c("li", {
            key: x.id,
            class: "aloha-notifications__item"
          }, [
            d("p", Tt, [
              d("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (q) => t("open-actor", x.actor_id)
              }, " @" + y(x.actor_id), 9, kt),
              D(" " + y(N(x)), 1)
            ]),
            d("time", {
              class: "aloha-notifications__time",
              datetime: x.created_at
            }, y(T(x.created_at)), 9, It),
            d("div", Pt, [
              x.post_id ? (u(), c("button", {
                key: 0,
                type: "button",
                onClick: (q) => t("open-post", x.post_id)
              }, " View post ", 8, At)) : E("", !0),
              d("button", {
                type: "button",
                disabled: s(m),
                "aria-label": `Dismiss notification from ${x.actor_id}`,
                onClick: (q) => s(g)(x.id)
              }, " Dismiss ", 8, xt)
            ])
          ]))), 128))
        ]),
        s(n) ? (u(), c("p", Ct, [
          D(y(s(n).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(_),
            onClick: M[1] || (M[1] = //@ts-ignore
            (...x) => s(f) && s(f)(...x))
          }, "Try again", 8, Rt)
        ])) : E("", !0),
        d("div", Et, [
          s(v) && !s(n) ? (u(), c("button", {
            key: 0,
            type: "button",
            disabled: s(_),
            onClick: M[2] || (M[2] = //@ts-ignore
            (...x) => s(f) && s(f)(...x))
          }, y(s(_) ? "Loading…" : "Load more"), 9, Nt)) : E("", !0),
          d("button", {
            type: "button",
            disabled: s(m),
            onClick: M[3] || (M[3] = //@ts-ignore
            (...x) => s(F) && s(F)(...x))
          }, " Clear all ", 8, Mt)
        ])
      ], 64))
    ], 8, ft));
  }
}), ta = /* @__PURE__ */ X(Ut, [["__scopeId", "data-v-c786fca6"]]), Bt = ["aria-label"], Ft = { class: "aloha-post-card__header" }, Lt = { class: "aloha-post-card__author" }, qt = ["datetime"], St = {
  key: 0,
  class: "aloha-post-card__warning"
}, Vt = { class: "aloha-post-card__content" }, Ot = {
  key: 1,
  class: "aloha-post-card__content"
}, Dt = {
  key: 2,
  class: "aloha-post-card__poll"
}, Gt = { key: 0 }, Ht = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, Wt = {
  key: 3,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, jt = ["src", "poster", "aria-label"], zt = ["src", "aria-label"], Xt = ["src", "alt"], Jt = /* @__PURE__ */ z({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = C(() => p(e.post.published_at)), a = C(() => {
      const r = e.post.poll;
      if (!r)
        return !1;
      const _ = new Date(r.expires_at).getTime();
      return !Number.isNaN(_) && _ <= Date.now();
    }), i = C(() => {
      const r = e.post.poll;
      return r != null && (!r.hide_totals || a.value);
    });
    function l(r) {
      const _ = e.post.poll;
      return !_ || _.votes_count <= 0 ? 0 : Math.round(r / _.votes_count * 100);
    }
    function p(r) {
      const _ = new Date(r);
      return Number.isNaN(_.getTime()) ? r : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(_);
    }
    return (r, _) => {
      var m;
      return u(), c("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        d("header", Ft, [
          d("span", Lt, "@" + y(o.post.author_id), 1),
          d("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, y(t.value), 9, qt)
        ]),
        o.post.content_warning ? (u(), c("details", St, [
          d("summary", null, "Content warning: " + y(o.post.content_warning), 1),
          d("p", Vt, y(o.post.content), 1)
        ])) : (u(), c("p", Ot, y(o.post.content), 1)),
        o.post.poll ? (u(), c("fieldset", Dt, [
          d("legend", null, [
            D(y(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            a.value ? (u(), c("span", Gt, " (ended)")) : E("", !0)
          ]),
          d("ul", null, [
            (u(!0), c(V, null, W(o.post.poll.options, (n, v) => (u(), c("li", { key: v }, [
              D(y(n.title) + " ", 1),
              i.value ? (u(), c(V, { key: 0 }, [
                d("span", null, "(" + y(n.votes_count) + " votes, " + y(l(n.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (u(), c("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: Ce({ width: `${l(n.votes_count)}%` })
                }, null, 4)) : E("", !0)
              ], 64)) : E("", !0)
            ]))), 128))
          ]),
          i.value ? (u(), c("p", Ht, y(o.post.poll.votes_count) + " votes · " + y(o.post.poll.voters_count) + " voters ", 1)) : E("", !0)
        ])) : E("", !0),
        (m = o.post.attachments) != null && m.length ? (u(), c("ul", Wt, [
          (u(!0), c(V, null, W(o.post.attachments, (n) => (u(), c("li", {
            key: n.id
          }, [
            n.media_type === "video" ? (u(), c("video", {
              key: 0,
              src: n.url,
              poster: n.thumbnail_url ?? void 0,
              "aria-label": n.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, jt)) : n.media_type === "audio" ? (u(), c("audio", {
              key: 1,
              src: n.url,
              "aria-label": n.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, zt)) : (u(), c("img", {
              key: 2,
              src: n.thumbnail_url ?? n.url,
              alt: n.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, Xt))
          ]))), 128))
        ])) : E("", !0)
      ], 8, Bt);
    };
  }
}), ce = /* @__PURE__ */ X(Jt, [["__scopeId", "data-v-d5eef3ce"]]), Kt = ["aria-busy"], Qt = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, Yt = {
  key: 1,
  class: "aloha-composer__status"
}, Zt = ["href"], eo = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, to = {
  key: 0,
  class: "aloha-composer__reply-context"
}, oo = ["for"], ao = ["id", "aria-invalid", "aria-describedby"], so = ["id"], no = { class: "aloha-composer__toggle" }, io = {
  key: 1,
  class: "aloha-composer__field"
}, lo = ["for"], ro = ["id", "aria-invalid"], uo = { class: "aloha-composer__count" }, co = { class: "aloha-composer__field" }, fo = ["for"], po = ["id"], ho = { class: "aloha-composer__field" }, _o = ["for"], vo = ["id"], yo = ["value"], mo = {
  key: 2,
  class: "aloha-composer__error",
  role: "alert"
}, bo = {
  key: 3,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, go = ["disabled"];
let wo = 0;
const $o = /* @__PURE__ */ z({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    defaultVisibility: { default: "public" }
  },
  emits: ["created", "cancelReply"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = ne(), l = He(), { submitting: p, error: r, submit: _, resetError: m } = We(), n = `aloha-composer-${++wo}`, v = P(null), f = P(""), h = P(""), g = P(!1), F = P(
      t.defaultVisibility === "direct" ? "public" : t.defaultVisibility
    ), $ = P("everyone"), k = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], I = P(!1), N = C(() => Array.from(f.value).length), T = C(() => Array.from(h.value).length), w = C(() => N.value > Z), O = C(() => T.value > ee), M = C(() => !l.isEnabled("posts")), x = C(() => {
      switch (l.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), q = C(() => v.value === !0 && !M.value && f.value.trim() !== "" && !w.value && !O.value && !p.value), $e = C(() => r.value instanceof b ? r.value.fields : {}), Te = C(() => i.loginUrl(Ie()));
    se(async () => {
      try {
        v.value = await i.currentUser() !== null;
      } catch {
        v.value = !1;
      }
    });
    async function ke() {
      if (I.value = !1, m(), !q.value)
        return;
      const ie = await _({
        content: f.value,
        visibility: F.value,
        contentWarning: g.value ? h.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: $.value === "everyone" ? null : $.value
      });
      ie !== null && (f.value = "", h.value = "", g.value = !1, I.value = !0, a("created", ie));
    }
    function Ie() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (ie, B) => (u(), c("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(p)
    }, [
      v.value === null ? (u(), c("p", Qt, " Checking your session… ")) : v.value === !1 ? (u(), c("p", Yt, [
        d("a", { href: Te.value }, "Sign in to post", 8, Zt)
      ])) : M.value ? (u(), c("p", eo, " Posting is not available on this instance. " + y(x.value), 1)) : (u(), c("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: Re(ke, ["prevent"])
      }, [
        o.inReplyToId !== null ? (u(), c("div", to, [
          B[6] || (B[6] = d("span", null, "Replying to a post", -1)),
          d("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: B[0] || (B[0] = (L) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : E("", !0),
        d("label", {
          for: `${n}-content`,
          class: "aloha-composer__label"
        }, y(o.inReplyToId !== null ? "Write a reply" : "What's new?"), 9, oo),
        J(d("textarea", {
          id: `${n}-content`,
          "onUpdate:modelValue": B[1] || (B[1] = (L) => f.value = L),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": w.value,
          "aria-describedby": `${n}-count`
        }, null, 8, ao), [
          [pe, f.value]
        ]),
        d("p", {
          id: `${n}-count`,
          class: Ee(["aloha-composer__count", { "aloha-composer__count--over": w.value }])
        }, y(N.value) + " / " + y(s(Z)), 11, so),
        d("label", no, [
          J(d("input", {
            "onUpdate:modelValue": B[2] || (B[2] = (L) => g.value = L),
            type: "checkbox"
          }, null, 512), [
            [Ne, g.value]
          ]),
          B[7] || (B[7] = D(" Content warning ", -1))
        ]),
        g.value ? (u(), c("div", io, [
          d("label", {
            for: `${n}-warning`
          }, "Content warning", 8, lo),
          J(d("input", {
            id: `${n}-warning`,
            "onUpdate:modelValue": B[3] || (B[3] = (L) => h.value = L),
            type: "text",
            "aria-invalid": O.value
          }, null, 8, ro), [
            [pe, h.value]
          ]),
          d("p", uo, y(T.value) + " / " + y(s(ee)), 1)
        ])) : E("", !0),
        d("div", co, [
          d("label", {
            for: `${n}-visibility`
          }, "Visibility", 8, fo),
          J(d("select", {
            id: `${n}-visibility`,
            "onUpdate:modelValue": B[4] || (B[4] = (L) => F.value = L)
          }, [...B[8] || (B[8] = [
            d("option", { value: "public" }, "Public", -1),
            d("option", { value: "unlisted" }, "Unlisted", -1),
            d("option", { value: "followers" }, "Followers only", -1)
          ])], 8, po), [
            [he, F.value]
          ])
        ]),
        d("div", ho, [
          d("label", {
            for: `${n}-reply-policy`
          }, "Who can reply", 8, _o),
          J(d("select", {
            id: `${n}-reply-policy`,
            "onUpdate:modelValue": B[5] || (B[5] = (L) => $.value = L)
          }, [
            (u(), c(V, null, W(k, (L) => d("option", {
              key: L.value,
              value: L.value
            }, y(L.label), 9, yo)), 64))
          ], 8, vo), [
            [he, $.value]
          ])
        ]),
        s(r) ? (u(), c("p", mo, [
          D(y(s(r).message) + " ", 1),
          (u(!0), c(V, null, W($e.value, (L, fe) => (u(), c("span", {
            key: fe,
            class: "aloha-composer__field-error"
          }, y(fe) + ": " + y(L), 1))), 128))
        ])) : E("", !0),
        I.value ? (u(), c("p", bo, " Posted. ")) : E("", !0),
        d("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !q.value
        }, y(s(p) ? "Posting…" : "Post"), 9, go)
      ], 32))
    ], 8, Kt));
  }
}), To = /* @__PURE__ */ X($o, [["__scopeId", "data-v-c2cd96f7"]]), ko = ["aria-busy"], Io = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Po = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ao = ["disabled"], xo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Co = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, Ro = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Eo = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, No = ["disabled"], Mo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Uo = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Bo = ["disabled"], Fo = ["disabled"], Lo = {
  key: 2,
  class: "aloha-post-detail__error",
  role: "alert"
}, qo = ["disabled"], So = /* @__PURE__ */ z({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = Xe(C(() => e.postId)), { post: a, loading: i, error: l, reload: p, replies: r, repliesLoading: _, repliesError: m, hasMoreReplies: n, reloadReplies: v, loadMoreReplies: f } = t, h = P(!1);
    async function g() {
      h.value = !1, await v();
    }
    return (F, $) => (u(), c("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (u(), c("p", Io, " Loading post… ")) : s(l) && s(a) === null ? (u(), c("div", Po, [
        d("p", null, y(s(l).message), 1),
        d("button", {
          type: "button",
          disabled: s(i),
          onClick: $[0] || ($[0] = //@ts-ignore
          (...k) => s(p) && s(p)(...k))
        }, "Try again", 8, Ao)
      ])) : s(a) === null ? (u(), c("p", xo, " Post not found. ")) : (u(), c(V, { key: 3 }, [
        me(ce, { post: s(a) }, null, 8, ["post"]),
        h.value ? (u(), _e(To, {
          key: 1,
          "in-reply-to-id": s(a).id,
          onCreated: g,
          onCancelReply: $[2] || ($[2] = (k) => h.value = !1)
        }, null, 8, ["in-reply-to-id"])) : (u(), c("button", {
          key: 0,
          type: "button",
          class: "aloha-post-detail__reply-toggle",
          onClick: $[1] || ($[1] = (k) => h.value = !0)
        }, " Reply ")),
        d("section", Co, [
          $[7] || ($[7] = d("h3", null, "Replies", -1)),
          s(_) && s(r).length === 0 ? (u(), c("p", Ro, " Loading replies… ")) : s(m) && s(r).length === 0 ? (u(), c("div", Eo, [
            d("p", null, y(s(m).message), 1),
            d("button", {
              type: "button",
              disabled: s(_),
              onClick: $[3] || ($[3] = //@ts-ignore
              (...k) => s(v) && s(v)(...k))
            }, "Try again", 8, No)
          ])) : s(r).length === 0 ? (u(), c("p", Mo, " No replies yet. ")) : (u(), c(V, { key: 3 }, [
            (u(!0), c(V, null, W(s(r), (k) => (u(), _e(ce, {
              key: k.id,
              post: k
            }, null, 8, ["post"]))), 128)),
            s(m) ? (u(), c("p", Uo, [
              D(y(s(m).message) + " ", 1),
              d("button", {
                type: "button",
                disabled: s(_),
                onClick: $[4] || ($[4] = //@ts-ignore
                (...k) => s(v) && s(v)(...k))
              }, "Try again", 8, Bo)
            ])) : E("", !0),
            s(n) ? (u(), c("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(_),
              onClick: $[5] || ($[5] = //@ts-ignore
              (...k) => s(f) && s(f)(...k))
            }, y(s(_) ? "Loading…" : "Load more replies"), 9, Fo)) : E("", !0)
          ], 64))
        ]),
        s(l) ? (u(), c("p", Lo, [
          D(y(s(l).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(i),
            onClick: $[6] || ($[6] = //@ts-ignore
            (...k) => s(p) && s(p)(...k))
          }, "Try again", 8, qo)
        ])) : E("", !0)
      ], 64))
    ], 8, ko));
  }
}), oa = /* @__PURE__ */ X(So, [["__scopeId", "data-v-ccc66763"]]), Vo = ["aria-label", "aria-busy"], Oo = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Do = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Go = ["disabled"], Ho = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Wo = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, jo = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, zo = ["disabled"], Xo = ["disabled"], Jo = /* @__PURE__ */ z({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = C(() => {
      var f;
      return ((f = e.tag) == null ? void 0 : f.trim().replace(/^#/, "")) ?? "";
    }), a = C(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = C(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), l = C(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: p, loading: r, error: _, hasMore: m, loadMore: n, reload: v } = Je(e.limit, e.tag);
    return (f, h) => (u(), c("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(r)
    }, [
      s(r) && s(p).length === 0 ? (u(), c("p", Oo, y(i.value), 1)) : s(_) && s(p).length === 0 ? (u(), c("div", Do, [
        d("p", null, y(s(_).message), 1),
        d("button", {
          type: "button",
          disabled: s(r),
          onClick: h[0] || (h[0] = //@ts-ignore
          (...g) => s(v) && s(v)(...g))
        }, "Try again", 8, Go)
      ])) : s(p).length === 0 ? (u(), c("p", Ho, y(l.value), 1)) : (u(), c(V, { key: 3 }, [
        d("ul", Wo, [
          (u(!0), c(V, null, W(s(p), (g) => (u(), c("li", {
            key: g.id
          }, [
            me(ce, { post: g }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(_) ? (u(), c("p", jo, [
          D(y(s(_).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(r),
            onClick: h[1] || (h[1] = //@ts-ignore
            (...g) => s(n) && s(n)(...g))
          }, "Try again", 8, zo)
        ])) : E("", !0),
        s(m) && !s(_) ? (u(), c("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(r),
          onClick: h[2] || (h[2] = //@ts-ignore
          (...g) => s(n) && s(n)(...g))
        }, y(s(r) ? "Loading…" : "Load more"), 9, Xo)) : E("", !0)
      ], 64))
    ], 8, Vo));
  }
}), aa = /* @__PURE__ */ X(Jo, [["__scopeId", "data-v-af39db1b"]]);
class sa {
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
    this.apiBase = e.apiBase ?? "/api/v1", this.contractVersion = e.contractVersion ?? j, this.user = e.user ?? null, this.capabilitiesValue = e.capabilities ?? { media: !1, atproto: !1 }, this.responses = { ...e.responses ?? {} };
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
    const a = this.responses[Ko(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function Ko(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  ea as ActorHeader,
  Me as CORE_API_VERSION,
  we as CoreApi,
  qe as DEFAULT_NOTIFICATION_LIMIT,
  Le as DEFAULT_TIMELINE_LIMIT,
  sa as FakeHostBridge,
  j as HOST_BRIDGE_CONTRACT_VERSION,
  ee as MAX_CONTENT_WARNING_LENGTH,
  Se as MAX_NOTIFICATION_LIMIT,
  Z as MAX_POST_LENGTH,
  ge as MAX_TIMELINE_LIMIT,
  ta as NotificationList,
  ce as PostCard,
  To as PostComposer,
  oa as PostDetail,
  aa as PublicTimeline,
  re as UI_VERSION,
  b as UiApiError,
  K as UiTransportError,
  Fe as assertHostBridgeCompatible,
  U as coreRoutes,
  Zo as createAlohaUi,
  Ko as fakeRequestKey,
  be as hostBridgeKey,
  de as isUiFailure,
  ue as normalizeNotificationLimit,
  te as normalizeTimelineLimit,
  De as useActorProfile,
  He as useCapabilities,
  We as useComposer,
  Q as useCoreApi,
  ne as useHostBridge,
  je as useNotifications,
  Xe as usePostDetail,
  Je as usePublicTimeline
};
