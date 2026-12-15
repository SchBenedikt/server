var Pe = Object.defineProperty;
var Ae = (o, e, t) => e in o ? Pe(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var S = (o, e, t) => Ae(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as xe, ref as A, shallowRef as H, watch as oe, onBeforeUnmount as ae, onMounted as se, toValue as le, defineComponent as z, computed as C, openBlock as u, createElementBlock as c, unref as s, createElementVNode as d, toDisplayString as b, Fragment as V, createCommentVNode as M, createTextVNode as D, renderList as W, normalizeStyle as Ce, withModifiers as Re, withDirectives as J, vModelText as pe, normalizeClass as Ee, vModelCheckbox as Me, vModelSelect as he, createVNode as be, createBlock as _e } from "vue";
const re = "0.8.0", Ne = "v1", j = 1, Ue = [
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
const me = Symbol("alohasocial.host-bridge");
function ta(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Fe(o.bridge), {
    install(e) {
      e.provide(me, o.bridge);
    }
  };
}
function ne() {
  const o = xe(me);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const E = `/api/${Ne}`, B = {
  publicTimeline: `${E}/timelines/public`,
  hashtagTimelinePattern: `${E}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${E}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${E}/posts`,
  postPattern: `${E}/posts/{id}`,
  post: (o) => `${E}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${E}/posts/{id}/replies`,
  postReplies: (o) => `${E}/posts/${encodeURIComponent(o)}/replies`,
  accountPattern: `${E}/accounts/{id}`,
  account: (o) => `${E}/accounts/${encodeURIComponent(o)}`,
  accountFollowPattern: `${E}/accounts/{id}/follow`,
  accountFollow: (o) => `${E}/accounts/${encodeURIComponent(o)}/follow`,
  notifications: `${E}/notifications`,
  notificationDismissPattern: `${E}/notifications/{id}/dismiss`,
  notificationDismiss: (o) => `${E}/notifications/${encodeURIComponent(o)}/dismiss`,
  notificationsClear: `${E}/notifications/clear`,
  notificationsUnreadCount: `${E}/notifications/unread_count`,
  capabilities: `${E}/capabilities`,
  atprotoFeeds: `${E}/atproto/feeds`,
  atprotoFeedSuggested: `${E}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${E}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${E}/atproto/feed-generators`
};
class w extends Error {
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
  return o instanceof w || o instanceof K;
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
    return this.timelinePage(B.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new w(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(B.hashtagTimeline(a), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new w(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPostRepliesPage(e, t = {}) {
    if (e === "")
      throw new w(400, "invalid_post_id", "A post id is required.");
    return this.timelinePage(B.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new w(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: B.post(e)
    });
    if (!x(t) || !x(t.post))
      throw new w(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: B.account(e)
    });
    if (!x(t) || !x(t.account))
      throw new w(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: B.accountFollow(e)
    });
    return ve(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: B.accountFollow(e)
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
      path: B.notifications,
      query: t
    });
    if (!x(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new w(502, "invalid_response", "The notification response is incomplete.");
    const i = typeof a.has_more == "boolean", l = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, f = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: i ? a.has_more : a.notifications.length === ue(e.limit),
      nextBefore: l,
      nextBeforeId: f ?? l
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_notification_id", "A notification id is required.");
    await this.request({
      method: "POST",
      path: B.notificationDismiss(e)
    });
  }
  async clearNotifications() {
    const e = await this.request({
      method: "POST",
      path: B.notificationsClear
    });
    if (!x(e) || typeof e.cleared != "number")
      throw new w(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: B.notificationsUnreadCount
    });
    if (!x(e) || typeof e.count != "number")
      throw new w(502, "invalid_response", "The unread-count response has no count.");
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
      path: B.capabilities
    });
    if (!x(e) || !x(e.capabilities) || !x(e.viewer))
      throw new w(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !x(a))
      throw new w(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [f, r] of Object.entries(a)) {
      if (!x(r) || typeof r.enabled != "boolean")
        throw new w(502, "invalid_response", `The capability "${f}" is malformed.`);
      i[f] = {
        enabled: r.enabled,
        reason: typeof r.reason == "string" ? r.reason : null
      };
    }
    const l = e.viewer;
    if (typeof l.authenticated != "boolean" || !Array.isArray(l.scopes))
      throw new w(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: l.authenticated,
        scopes: l.scopes.filter((f) => typeof f == "string")
      }
    };
  }
  async createPost(e) {
    var r;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new w(400, "invalid_post", "A post needs text.");
    if (a > Z)
      throw new w(
        400,
        "invalid_post",
        `A post may be at most ${Z} characters long.`
      );
    const i = ((r = e.contentWarning) == null ? void 0 : r.trim()) ?? "";
    if (Array.from(i).length > ee)
      throw new w(
        400,
        "invalid_post",
        `A content warning may be at most ${ee} characters long.`
      );
    const l = {
      content: e.content,
      visibility: e.visibility ?? "public"
    };
    i !== "" && (l.content_warning = i), e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId !== "" && (l.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (l.reply_policy = e.replyPolicy);
    const f = await this.request({
      method: "POST",
      path: B.posts,
      body: l
    });
    if (!x(f) || !x(f.post))
      throw new w(502, "invalid_response", "The post response has no post object.");
    return f.post;
  }
  /**
   * Saved feed subscriptions for the linked AT identity. Passing
   * `accountDid` scopes the list to that identity; omitting it returns
   * every linked identity's feeds so a host can group them.
   */
  async atprotoFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: B.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!x(t) || !Array.isArray(t.feeds))
      throw new w(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new w(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "POST",
      path: B.atprotoFeeds,
      body: a
    });
    if (!x(i) || !x(i.feed))
      throw new w(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new w(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t), await this.request({
      method: "DELETE",
      path: B.atprotoFeeds,
      query: a
    });
  }
  async atprotoSuggestedFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: B.atprotoFeedSuggested,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!x(t) || !Array.isArray(t.feeds))
      throw new w(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new w(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(ge, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: B.atprotoFeedTimeline,
      query: a
    });
    if (!x(i) || !Array.isArray(i.feed))
      throw new w(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: i.feed,
      cursor: typeof i.cursor == "string" ? i.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new w(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const i = await this.request({
      method: "GET",
      path: B.atprotoFeedGenerator,
      query: a
    });
    if (!x(i) || !x(i.feed))
      throw new w(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var h, _;
    const i = {
      limit: String(te(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (i.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (i.before_id = t.beforeId);
    const l = await this.request({
      method: "GET",
      path: e,
      query: i
    }), f = l == null ? void 0 : l[a];
    if (!l || !Array.isArray(f))
      throw new w(502, "invalid_response", "The timeline response has no posts array.");
    const r = f, p = typeof l.next_before == "string" && l.next_before !== "" ? l.next_before : null, g = typeof l.next_before_id == "string" && l.next_before_id !== "" ? l.next_before_id : null, n = typeof l.has_more == "boolean";
    return {
      posts: r,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: n ? l.has_more : r.length === te(t.limit),
      nextBefore: p ?? (n ? null : ((h = r.at(-1)) == null ? void 0 : h.published_at) ?? null),
      nextBeforeId: g ?? (n ? null : ((_ = r.at(-1)) == null ? void 0 : _.id) ?? null)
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
      throw new w(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function ve(o) {
  if (!x(o) || !x(o.relationship))
    throw new w(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new w(502, "invalid_response", "The relationship response is incomplete.");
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
    return new w(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = x(e) && x(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, l = x(t == null ? void 0 : t.fields) ? Oe(t.fields) : {};
  return new w(o.status, a, i, l);
}
function Oe(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function x(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Q() {
  return new we(ne());
}
function G(o) {
  return de(o) ? o : new K();
}
function De(o) {
  const e = Q(), t = A(null), a = A(!0), i = A(!1), l = H(null);
  let f = 0, r = !1;
  async function p() {
    var _;
    const n = o.value.trim(), h = ++f;
    if (l.value = null, n === "") {
      t.value = null, a.value = !1, l.value = new w(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((_ = t.value) == null ? void 0 : _.id) !== n && (t.value = null);
    try {
      const y = await e.getAccount(n);
      !r && h === f && (t.value = y);
    } catch (y) {
      !r && h === f && (l.value = G(y));
    } finally {
      !r && h === f && (a.value = !1);
    }
  }
  async function g() {
    var _, y;
    const n = t.value;
    if (n === null || n.relationship === null || i.value)
      return;
    const h = f;
    i.value = !0, l.value = null;
    try {
      const v = n.relationship.following ? await e.unfollowAccount(n.id) : await e.followAccount(n.id);
      !r && h === f && ((_ = t.value) == null ? void 0 : _.id) === n.id && (t.value = { ...t.value, relationship: v });
    } catch (v) {
      !r && h === f && ((y = t.value) == null ? void 0 : y.id) === n.id && (l.value = G(v));
    } finally {
      !r && h === f && (i.value = !1);
    }
  }
  return oe(o, () => void p(), { immediate: !0 }), ae(() => {
    r = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: l,
    toggleFollow: g,
    reload: p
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
  const o = ne(), e = A(null), t = A(null), a = A(!1), i = H(null);
  let l = !1;
  async function f(n) {
    a.value = !0, i.value = null;
    try {
      const h = await Ge(o, n);
      e.value = h.capabilities, t.value = h.viewer;
    } catch (h) {
      i.value = G(h);
    } finally {
      a.value = !1;
    }
  }
  function r() {
    l || (l = !0, f(!1));
  }
  return r(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: i,
    isEnabled: (n) => {
      var _;
      const h = e.value;
      return h === null ? !0 : ((_ = h.features[n]) == null ? void 0 : _.enabled) === !0;
    },
    reason: (n) => {
      const h = e.value;
      if (h === null)
        return null;
      const _ = h.features[n];
      return _ === void 0 ? "not_configured" : _.reason;
    },
    reload: () => f(!0)
  };
}
function We() {
  const o = Q(), e = A(!1), t = H(null);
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
  const t = Q(), a = ue(o), i = A([]), l = A(0), f = A(!0), r = A(!1), p = H(null), g = A(!1);
  let n = !1, h = !1, _ = 0, y = null;
  function v() {
    _++, i.value = [], l.value = 0, g.value = !1, p.value = null, y = null, h = !1, f.value = !0;
  }
  async function $(P) {
    if (P)
      _++, h = !0;
    else if (f.value || !g.value)
      return;
    const N = _, k = P ? null : y;
    if (!P && (k === null || k.before === null && k.beforeId === null)) {
      g.value = !1;
      return;
    }
    f.value = !0, p.value = null;
    try {
      const T = await t.notifications(
        k === null ? { limit: a } : {
          limit: a,
          ...k.before !== null ? { before: k.before } : {},
          ...k.beforeId !== null ? { beforeId: k.beforeId } : {}
        }
      );
      if (n || N !== _)
        return;
      i.value = P ? T.notifications : ze(i.value, T.notifications), l.value = T.unreadCount, y = { before: T.nextBefore, beforeId: T.nextBeforeId }, g.value = T.hasMore && (T.nextBefore !== null || T.nextBeforeId !== null) && (T.nextBefore !== (k == null ? void 0 : k.before) || T.nextBeforeId !== (k == null ? void 0 : k.beforeId));
    } catch (T) {
      !n && N === _ && (p.value = G(T));
    } finally {
      !n && N === _ && (f.value = !1);
    }
  }
  async function m(P) {
    if (r.value)
      return;
    _++;
    const N = _;
    r.value = !0, p.value = null;
    try {
      if (await t.dismissNotification(P), n || _ !== N)
        return;
      const k = i.value.some((T) => T.id === P);
      i.value = i.value.filter((T) => T.id !== P), k && (l.value = Math.max(0, l.value - 1));
    } catch (k) {
      !n && _ === N && (p.value = G(k));
    } finally {
      r.value = !1;
    }
  }
  async function I() {
    if (!r.value) {
      _++, r.value = !0, p.value = null;
      try {
        if (await t.clearNotifications(), n)
          return;
        i.value = [], l.value = 0, g.value = !1, y = null;
      } catch (P) {
        n || (p.value = G(P));
      } finally {
        r.value = !1;
      }
    }
  }
  return e === void 0 ? se(() => {
    $(!0);
  }) : oe(e, (P) => {
    P ? $(!0) : h && v();
  }, { immediate: !0 }), ae(() => {
    n = !0, _++;
  }), {
    notifications: i,
    unreadCount: l,
    loading: f,
    mutating: r,
    error: p,
    hasMore: g,
    loadMore: () => $(!1),
    reload: () => $(!0),
    dismiss: m,
    clear: I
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
  const e = Q(), t = A(null), a = A(!0), i = H(null), l = A([]), f = A(!0), r = H(null), p = A(!1);
  let g = !1, n = 0, h = 0, _ = null, y = null;
  async function v(m) {
    const I = ++h, P = le(o);
    f.value = !0, r.value = null, m || (l.value = [], p.value = !1, _ = null, y = null);
    try {
      const N = m ? {
        ..._ !== null ? { before: _ } : {},
        ...y !== null ? { beforeId: y } : {}
      } : {}, k = await e.getPostRepliesPage(P, N);
      if (g || I !== h)
        return;
      l.value = m ? [...l.value, ...k.posts] : k.posts, p.value = k.hasMore, _ = k.nextBefore, y = k.nextBeforeId;
    } catch (N) {
      !g && I === h && (r.value = ye(N));
    } finally {
      !g && I === h && (f.value = !1);
    }
  }
  async function $() {
    const m = ++n, I = le(o);
    a.value = !0, i.value = null, t.value = null, v(!1);
    try {
      const P = await e.getPost(I);
      if (g || m !== n)
        return;
      t.value = P;
    } catch (P) {
      !g && m === n && (i.value = ye(P));
    } finally {
      !g && m === n && (a.value = !1);
    }
  }
  return oe(() => le(o), () => {
    $();
  }, { immediate: !0 }), ae(() => {
    g = !0, n++, h++;
  }), {
    post: t,
    loading: a,
    error: i,
    replies: l,
    repliesLoading: f,
    repliesError: r,
    hasMoreReplies: p,
    reload: $,
    reloadReplies: () => v(!1),
    loadMoreReplies: () => v(!0)
  };
}
function ye(o) {
  return de(o) ? o : new K();
}
function Je(o, e) {
  const t = Q(), a = typeof o == "object" && o !== null && "value" in o ? o : null, i = a === null ? te(o) : null, l = typeof e == "object" && e !== null && "value" in e ? e : null, f = l === null ? (e == null ? void 0 : e.trim()) ?? "" : "", r = A([]), p = A(!0), g = H(null), n = A(!1);
  let h = !1, _ = !1, y = 0, v = null;
  function $() {
    return a === null ? i : te(a.value);
  }
  function m() {
    return l === null ? f : (l.value ?? "").trim().replace(/^#/, "");
  }
  async function I(N) {
    if (N)
      y++, _ = !0;
    else if (p.value || !n.value)
      return;
    const k = y, T = N ? null : v;
    if (!N && (T === null || T.before === null && T.beforeId === null)) {
      n.value = !1;
      return;
    }
    p.value = !0, g.value = null;
    const O = $(), U = m();
    try {
      const R = T === null ? { limit: O } : {
        limit: O,
        ...T.before !== null ? { before: T.before } : {},
        ...T.beforeId !== null ? { beforeId: T.beforeId } : {}
      }, q = U === "" ? await t.publicTimelinePage(R) : await t.hashtagTimelinePage(U, R);
      if (h || k !== y)
        return;
      r.value = N ? q.posts : Ke(r.value, q.posts), v = {
        before: q.nextBefore,
        beforeId: q.nextBeforeId
      }, n.value = q.hasMore && (q.nextBefore !== null || q.nextBeforeId !== null) && (q.nextBefore !== (T == null ? void 0 : T.before) || q.nextBeforeId !== (T == null ? void 0 : T.beforeId));
    } catch (R) {
      !h && k === y && (g.value = Qe(R));
    } finally {
      !h && k === y && (p.value = !1);
    }
  }
  se(() => {
    I(!0);
  });
  const P = [];
  return l !== null && P.push(l), a !== null && P.push(a), P.length > 0 && oe(P, () => {
    _ && (r.value = [], v = null, n.value = !1, g.value = null, I(!0));
  }), ae(() => {
    h = !0, y++;
  }), {
    posts: r,
    loading: p,
    error: g,
    hasMore: n,
    loadMore: () => I(!1),
    reload: () => I(!0)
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
  class: "aloha-actor__state"
}, dt = {
  key: 1,
  class: "aloha-actor__state"
}, ft = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, pt = /* @__PURE__ */ z({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = C(() => e.accountId), { account: a, loading: i, busy: l, error: f, toggleFollow: r, reload: p } = De(t), g = C(() => {
      var $, m;
      const v = ((m = ($ = a.value) == null ? void 0 : $.display_name) == null ? void 0 : m.trim()) ?? "";
      return v === "" ? "?" : Array.from(v).slice(0, 2).join("").toUpperCase();
    }), n = C(() => {
      var v, $;
      return (($ = (v = a.value) == null ? void 0 : v.relationship) == null ? void 0 : $.blocking) === !0;
    }), h = C(() => {
      var v, $;
      return (($ = (v = a.value) == null ? void 0 : v.relationship) == null ? void 0 : $.muting) === !0;
    }), _ = C(() => {
      var v;
      return ((v = a.value) == null ? void 0 : v.relationship) != null && !n.value;
    }), y = C(() => {
      var v, $;
      return (($ = (v = a.value) == null ? void 0 : v.relationship) == null ? void 0 : $.following) === !0;
    });
    return (v, $) => (u(), c("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (u(), c("p", Ze, " Loading profile… ")) : s(f) && s(a) === null ? (u(), c("div", et, [
        d("p", null, b(s(f).message), 1),
        d("button", {
          type: "button",
          disabled: s(i),
          onClick: $[0] || ($[0] = //@ts-ignore
          (...m) => s(p) && s(p)(...m))
        }, "Try again", 8, tt)
      ])) : s(a) === null ? (u(), c("p", ot, " Account not found. ")) : (u(), c(V, { key: 3 }, [
        d("header", at, [
          d("span", st, b(g.value), 1),
          d("div", nt, [
            d("h2", it, b(s(a).display_name), 1),
            d("p", lt, "@" + b(s(a).handle), 1)
          ]),
          _.value ? (u(), c("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(l),
            "aria-pressed": y.value,
            onClick: $[1] || ($[1] = //@ts-ignore
            (...m) => s(r) && s(r)(...m))
          }, b(y.value ? "Unfollow" : "Follow"), 9, rt)) : M("", !0)
        ]),
        d("p", ut, [
          d("span", null, [
            d("strong", null, b(s(a).followers_count), 1),
            $[2] || ($[2] = D(" followers", -1))
          ]),
          d("span", null, [
            d("strong", null, b(s(a).following_count), 1),
            $[3] || ($[3] = D(" following", -1))
          ]),
          n.value ? (u(), c("span", ct, "Blocked")) : h.value ? (u(), c("span", dt, "Muted")) : M("", !0)
        ]),
        s(f) ? (u(), c("p", ft, b(s(f).message), 1)) : M("", !0)
      ], 64))
    ], 8, Ye));
  }
}), X = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, oa = /* @__PURE__ */ X(pt, [["__scopeId", "data-v-b933c7e9"]]), ht = ["aria-busy"], _t = { class: "aloha-notifications__header" }, vt = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, yt = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, bt = {
  key: 1,
  class: "aloha-notifications__status"
}, mt = ["href"], gt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, wt = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, $t = ["disabled"], Tt = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, kt = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, It = { class: "aloha-notifications__text" }, Pt = ["onClick"], At = ["datetime"], xt = { class: "aloha-notifications__actions" }, Ct = ["onClick"], Rt = ["disabled", "aria-label", "onClick"], Et = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Mt = ["disabled"], Nt = { class: "aloha-notifications__footer" }, Ut = ["disabled"], Bt = ["disabled"], Ft = /* @__PURE__ */ z({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = ne(), i = A(null), l = C(() => i.value === !0), {
      notifications: f,
      unreadCount: r,
      loading: p,
      mutating: g,
      error: n,
      hasMore: h,
      loadMore: _,
      reload: y,
      dismiss: v,
      clear: $
    } = je(20, l), m = C(() => a.loginUrl(T())), I = C(() => i.value === !1 || n.value instanceof w && n.value.status === 401), P = {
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
      return P[O.type];
    }
    function k(O) {
      const U = new Date(O);
      return Number.isNaN(U.getTime()) ? O : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(U);
    }
    function T() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (O, U) => (u(), c("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(p)
    }, [
      d("header", _t, [
        U[4] || (U[4] = d("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (u(), c("span", vt, b(s(r)) + " unread ", 1)) : M("", !0)
      ]),
      i.value === null ? (u(), c("p", yt, " Checking your session… ")) : I.value ? (u(), c("p", bt, [
        d("a", { href: m.value }, "Sign in to see notifications", 8, mt)
      ])) : s(p) && s(f).length === 0 ? (u(), c("p", gt, " Loading notifications… ")) : s(n) && s(f).length === 0 ? (u(), c("div", wt, [
        d("p", null, b(s(n).message), 1),
        d("button", {
          type: "button",
          disabled: s(p),
          onClick: U[0] || (U[0] = //@ts-ignore
          (...R) => s(y) && s(y)(...R))
        }, "Try again", 8, $t)
      ])) : s(f).length === 0 ? (u(), c("p", Tt, " No notifications yet. ")) : (u(), c(V, { key: 5 }, [
        d("ul", kt, [
          (u(!0), c(V, null, W(s(f), (R) => (u(), c("li", {
            key: R.id,
            class: "aloha-notifications__item"
          }, [
            d("p", It, [
              d("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (q) => t("open-actor", R.actor_id)
              }, " @" + b(R.actor_id), 9, Pt),
              D(" " + b(N(R)), 1)
            ]),
            d("time", {
              class: "aloha-notifications__time",
              datetime: R.created_at
            }, b(k(R.created_at)), 9, At),
            d("div", xt, [
              R.post_id ? (u(), c("button", {
                key: 0,
                type: "button",
                onClick: (q) => t("open-post", R.post_id)
              }, " View post ", 8, Ct)) : M("", !0),
              d("button", {
                type: "button",
                disabled: s(g),
                "aria-label": `Dismiss notification from ${R.actor_id}`,
                onClick: (q) => s(v)(R.id)
              }, " Dismiss ", 8, Rt)
            ])
          ]))), 128))
        ]),
        s(n) ? (u(), c("p", Et, [
          D(b(s(n).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(p),
            onClick: U[1] || (U[1] = //@ts-ignore
            (...R) => s(_) && s(_)(...R))
          }, "Try again", 8, Mt)
        ])) : M("", !0),
        d("div", Nt, [
          s(h) && !s(n) ? (u(), c("button", {
            key: 0,
            type: "button",
            disabled: s(p),
            onClick: U[2] || (U[2] = //@ts-ignore
            (...R) => s(_) && s(_)(...R))
          }, b(s(p) ? "Loading…" : "Load more"), 9, Ut)) : M("", !0),
          d("button", {
            type: "button",
            disabled: s(g),
            onClick: U[3] || (U[3] = //@ts-ignore
            (...R) => s($) && s($)(...R))
          }, " Clear all ", 8, Bt)
        ])
      ], 64))
    ], 8, ht));
  }
}), aa = /* @__PURE__ */ X(Ft, [["__scopeId", "data-v-c786fca6"]]), Lt = ["aria-label"], qt = { class: "aloha-post-card__header" }, St = { class: "aloha-post-card__author" }, Vt = ["datetime"], Ot = {
  key: 0,
  class: "aloha-post-card__warning"
}, Dt = { class: "aloha-post-card__content" }, Gt = {
  key: 1,
  class: "aloha-post-card__content"
}, Ht = {
  key: 2,
  class: "aloha-post-card__poll"
}, Wt = { key: 0 }, jt = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, zt = {
  key: 3,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, Xt = ["src", "poster", "aria-label"], Jt = ["src", "aria-label"], Kt = ["src", "alt"], Qt = /* @__PURE__ */ z({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = C(() => f(e.post.published_at)), a = C(() => {
      const r = e.post.poll;
      if (!r)
        return !1;
      const p = new Date(r.expires_at).getTime();
      return !Number.isNaN(p) && p <= Date.now();
    }), i = C(() => {
      const r = e.post.poll;
      return r != null && (!r.hide_totals || a.value);
    });
    function l(r) {
      const p = e.post.poll;
      return !p || p.votes_count <= 0 ? 0 : Math.round(r / p.votes_count * 100);
    }
    function f(r) {
      const p = new Date(r);
      return Number.isNaN(p.getTime()) ? r : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(p);
    }
    return (r, p) => {
      var g;
      return u(), c("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        d("header", qt, [
          d("span", St, "@" + b(o.post.author_id), 1),
          d("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, b(t.value), 9, Vt)
        ]),
        o.post.content_warning ? (u(), c("details", Ot, [
          d("summary", null, "Content warning: " + b(o.post.content_warning), 1),
          d("p", Dt, b(o.post.content), 1)
        ])) : (u(), c("p", Gt, b(o.post.content), 1)),
        o.post.poll ? (u(), c("fieldset", Ht, [
          d("legend", null, [
            D(b(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            a.value ? (u(), c("span", Wt, " (ended)")) : M("", !0)
          ]),
          d("ul", null, [
            (u(!0), c(V, null, W(o.post.poll.options, (n, h) => (u(), c("li", { key: h }, [
              D(b(n.title) + " ", 1),
              i.value ? (u(), c(V, { key: 0 }, [
                d("span", null, "(" + b(n.votes_count) + " votes, " + b(l(n.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (u(), c("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: Ce({ width: `${l(n.votes_count)}%` })
                }, null, 4)) : M("", !0)
              ], 64)) : M("", !0)
            ]))), 128))
          ]),
          i.value ? (u(), c("p", jt, b(o.post.poll.votes_count) + " votes · " + b(o.post.poll.voters_count) + " voters ", 1)) : M("", !0)
        ])) : M("", !0),
        (g = o.post.attachments) != null && g.length ? (u(), c("ul", zt, [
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
            }, null, 8, Xt)) : n.media_type === "audio" ? (u(), c("audio", {
              key: 1,
              src: n.url,
              "aria-label": n.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, Jt)) : (u(), c("img", {
              key: 2,
              src: n.thumbnail_url ?? n.url,
              alt: n.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, Kt))
          ]))), 128))
        ])) : M("", !0)
      ], 8, Lt);
    };
  }
}), ce = /* @__PURE__ */ X(Qt, [["__scopeId", "data-v-d5eef3ce"]]), Yt = ["aria-busy"], Zt = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, eo = {
  key: 1,
  class: "aloha-composer__status"
}, to = ["href"], oo = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, ao = {
  key: 0,
  class: "aloha-composer__reply-context"
}, so = ["for"], no = ["id", "aria-invalid", "aria-describedby"], io = ["id"], lo = { class: "aloha-composer__toggle" }, ro = {
  key: 1,
  class: "aloha-composer__field"
}, uo = ["for"], co = ["id", "aria-invalid"], fo = { class: "aloha-composer__count" }, po = { class: "aloha-composer__field" }, ho = ["for"], _o = ["id"], vo = { class: "aloha-composer__field" }, yo = ["for"], bo = ["id"], mo = ["value"], go = {
  key: 2,
  class: "aloha-composer__error",
  role: "alert"
}, wo = {
  key: 3,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, $o = ["disabled"];
let To = 0;
const ko = /* @__PURE__ */ z({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    defaultVisibility: { default: "public" }
  },
  emits: ["created", "cancelReply"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = ne(), l = He(), { submitting: f, error: r, submit: p, resetError: g } = We(), n = `aloha-composer-${++To}`, h = A(null), _ = A(""), y = A(""), v = A(!1), $ = A(
      t.defaultVisibility === "direct" ? "public" : t.defaultVisibility
    ), m = A("everyone"), I = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], P = A(!1), N = C(() => Array.from(_.value).length), k = C(() => Array.from(y.value).length), T = C(() => N.value > Z), O = C(() => k.value > ee), U = C(() => !l.isEnabled("posts")), R = C(() => {
      switch (l.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), q = C(() => h.value === !0 && !U.value && _.value.trim() !== "" && !T.value && !O.value && !f.value), $e = C(() => r.value instanceof w ? r.value.fields : {}), Te = C(() => i.loginUrl(Ie()));
    se(async () => {
      try {
        h.value = await i.currentUser() !== null;
      } catch {
        h.value = !1;
      }
    });
    async function ke() {
      if (P.value = !1, g(), !q.value)
        return;
      const ie = await p({
        content: _.value,
        visibility: $.value,
        contentWarning: v.value ? y.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: m.value === "everyone" ? null : m.value
      });
      ie !== null && (_.value = "", y.value = "", v.value = !1, P.value = !0, a("created", ie));
    }
    function Ie() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (ie, F) => (u(), c("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(f)
    }, [
      h.value === null ? (u(), c("p", Zt, " Checking your session… ")) : h.value === !1 ? (u(), c("p", eo, [
        d("a", { href: Te.value }, "Sign in to post", 8, to)
      ])) : U.value ? (u(), c("p", oo, " Posting is not available on this instance. " + b(R.value), 1)) : (u(), c("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: Re(ke, ["prevent"])
      }, [
        o.inReplyToId !== null ? (u(), c("div", ao, [
          F[6] || (F[6] = d("span", null, "Replying to a post", -1)),
          d("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: F[0] || (F[0] = (L) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : M("", !0),
        d("label", {
          for: `${n}-content`,
          class: "aloha-composer__label"
        }, b(o.inReplyToId !== null ? "Write a reply" : "What's new?"), 9, so),
        J(d("textarea", {
          id: `${n}-content`,
          "onUpdate:modelValue": F[1] || (F[1] = (L) => _.value = L),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": T.value,
          "aria-describedby": `${n}-count`
        }, null, 8, no), [
          [pe, _.value]
        ]),
        d("p", {
          id: `${n}-count`,
          class: Ee(["aloha-composer__count", { "aloha-composer__count--over": T.value }])
        }, b(N.value) + " / " + b(s(Z)), 11, io),
        d("label", lo, [
          J(d("input", {
            "onUpdate:modelValue": F[2] || (F[2] = (L) => v.value = L),
            type: "checkbox"
          }, null, 512), [
            [Me, v.value]
          ]),
          F[7] || (F[7] = D(" Content warning ", -1))
        ]),
        v.value ? (u(), c("div", ro, [
          d("label", {
            for: `${n}-warning`
          }, "Content warning", 8, uo),
          J(d("input", {
            id: `${n}-warning`,
            "onUpdate:modelValue": F[3] || (F[3] = (L) => y.value = L),
            type: "text",
            "aria-invalid": O.value
          }, null, 8, co), [
            [pe, y.value]
          ]),
          d("p", fo, b(k.value) + " / " + b(s(ee)), 1)
        ])) : M("", !0),
        d("div", po, [
          d("label", {
            for: `${n}-visibility`
          }, "Visibility", 8, ho),
          J(d("select", {
            id: `${n}-visibility`,
            "onUpdate:modelValue": F[4] || (F[4] = (L) => $.value = L)
          }, [...F[8] || (F[8] = [
            d("option", { value: "public" }, "Public", -1),
            d("option", { value: "unlisted" }, "Unlisted", -1),
            d("option", { value: "followers" }, "Followers only", -1)
          ])], 8, _o), [
            [he, $.value]
          ])
        ]),
        d("div", vo, [
          d("label", {
            for: `${n}-reply-policy`
          }, "Who can reply", 8, yo),
          J(d("select", {
            id: `${n}-reply-policy`,
            "onUpdate:modelValue": F[5] || (F[5] = (L) => m.value = L)
          }, [
            (u(), c(V, null, W(I, (L) => d("option", {
              key: L.value,
              value: L.value
            }, b(L.label), 9, mo)), 64))
          ], 8, bo), [
            [he, m.value]
          ])
        ]),
        s(r) ? (u(), c("p", go, [
          D(b(s(r).message) + " ", 1),
          (u(!0), c(V, null, W($e.value, (L, fe) => (u(), c("span", {
            key: fe,
            class: "aloha-composer__field-error"
          }, b(fe) + ": " + b(L), 1))), 128))
        ])) : M("", !0),
        P.value ? (u(), c("p", wo, " Posted. ")) : M("", !0),
        d("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !q.value
        }, b(s(f) ? "Posting…" : "Post"), 9, $o)
      ], 32))
    ], 8, Yt));
  }
}), Io = /* @__PURE__ */ X(ko, [["__scopeId", "data-v-c2cd96f7"]]), Po = ["aria-busy"], Ao = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, xo = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Co = ["disabled"], Ro = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Eo = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, Mo = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, No = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Uo = ["disabled"], Bo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Fo = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Lo = ["disabled"], qo = ["disabled"], So = {
  key: 2,
  class: "aloha-post-detail__error",
  role: "alert"
}, Vo = ["disabled"], Oo = /* @__PURE__ */ z({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = Xe(C(() => e.postId)), { post: a, loading: i, error: l, reload: f, replies: r, repliesLoading: p, repliesError: g, hasMoreReplies: n, reloadReplies: h, loadMoreReplies: _ } = t, y = A(!1);
    async function v() {
      y.value = !1, await h();
    }
    return ($, m) => (u(), c("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (u(), c("p", Ao, " Loading post… ")) : s(l) && s(a) === null ? (u(), c("div", xo, [
        d("p", null, b(s(l).message), 1),
        d("button", {
          type: "button",
          disabled: s(i),
          onClick: m[0] || (m[0] = //@ts-ignore
          (...I) => s(f) && s(f)(...I))
        }, "Try again", 8, Co)
      ])) : s(a) === null ? (u(), c("p", Ro, " Post not found. ")) : (u(), c(V, { key: 3 }, [
        be(ce, { post: s(a) }, null, 8, ["post"]),
        y.value ? (u(), _e(Io, {
          key: 1,
          "in-reply-to-id": s(a).id,
          onCreated: v,
          onCancelReply: m[2] || (m[2] = (I) => y.value = !1)
        }, null, 8, ["in-reply-to-id"])) : (u(), c("button", {
          key: 0,
          type: "button",
          class: "aloha-post-detail__reply-toggle",
          onClick: m[1] || (m[1] = (I) => y.value = !0)
        }, " Reply ")),
        d("section", Eo, [
          m[7] || (m[7] = d("h3", null, "Replies", -1)),
          s(p) && s(r).length === 0 ? (u(), c("p", Mo, " Loading replies… ")) : s(g) && s(r).length === 0 ? (u(), c("div", No, [
            d("p", null, b(s(g).message), 1),
            d("button", {
              type: "button",
              disabled: s(p),
              onClick: m[3] || (m[3] = //@ts-ignore
              (...I) => s(h) && s(h)(...I))
            }, "Try again", 8, Uo)
          ])) : s(r).length === 0 ? (u(), c("p", Bo, " No replies yet. ")) : (u(), c(V, { key: 3 }, [
            (u(!0), c(V, null, W(s(r), (I) => (u(), _e(ce, {
              key: I.id,
              post: I
            }, null, 8, ["post"]))), 128)),
            s(g) ? (u(), c("p", Fo, [
              D(b(s(g).message) + " ", 1),
              d("button", {
                type: "button",
                disabled: s(p),
                onClick: m[4] || (m[4] = //@ts-ignore
                (...I) => s(h) && s(h)(...I))
              }, "Try again", 8, Lo)
            ])) : M("", !0),
            s(n) ? (u(), c("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(p),
              onClick: m[5] || (m[5] = //@ts-ignore
              (...I) => s(_) && s(_)(...I))
            }, b(s(p) ? "Loading…" : "Load more replies"), 9, qo)) : M("", !0)
          ], 64))
        ]),
        s(l) ? (u(), c("p", So, [
          D(b(s(l).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(i),
            onClick: m[6] || (m[6] = //@ts-ignore
            (...I) => s(f) && s(f)(...I))
          }, "Try again", 8, Vo)
        ])) : M("", !0)
      ], 64))
    ], 8, Po));
  }
}), sa = /* @__PURE__ */ X(Oo, [["__scopeId", "data-v-ccc66763"]]), Do = ["aria-label", "aria-busy"], Go = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Ho = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Wo = ["disabled"], jo = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, zo = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Xo = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Jo = ["disabled"], Ko = ["disabled"], Qo = /* @__PURE__ */ z({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = C(() => {
      var _;
      return ((_ = e.tag) == null ? void 0 : _.trim().replace(/^#/, "")) ?? "";
    }), a = C(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = C(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), l = C(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: f, loading: r, error: p, hasMore: g, loadMore: n, reload: h } = Je(e.limit, e.tag);
    return (_, y) => (u(), c("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(r)
    }, [
      s(r) && s(f).length === 0 ? (u(), c("p", Go, b(i.value), 1)) : s(p) && s(f).length === 0 ? (u(), c("div", Ho, [
        d("p", null, b(s(p).message), 1),
        d("button", {
          type: "button",
          disabled: s(r),
          onClick: y[0] || (y[0] = //@ts-ignore
          (...v) => s(h) && s(h)(...v))
        }, "Try again", 8, Wo)
      ])) : s(f).length === 0 ? (u(), c("p", jo, b(l.value), 1)) : (u(), c(V, { key: 3 }, [
        d("ul", zo, [
          (u(!0), c(V, null, W(s(f), (v) => (u(), c("li", {
            key: v.id
          }, [
            be(ce, { post: v }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(p) ? (u(), c("p", Xo, [
          D(b(s(p).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(r),
            onClick: y[1] || (y[1] = //@ts-ignore
            (...v) => s(n) && s(n)(...v))
          }, "Try again", 8, Jo)
        ])) : M("", !0),
        s(g) && !s(p) ? (u(), c("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(r),
          onClick: y[2] || (y[2] = //@ts-ignore
          (...v) => s(n) && s(n)(...v))
        }, b(s(r) ? "Loading…" : "Load more"), 9, Ko)) : M("", !0)
      ], 64))
    ], 8, Do));
  }
}), na = /* @__PURE__ */ X(Qo, [["__scopeId", "data-v-af39db1b"]]);
class ia {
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
    const a = this.responses[Yo(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function Yo(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  oa as ActorHeader,
  Ne as CORE_API_VERSION,
  we as CoreApi,
  qe as DEFAULT_NOTIFICATION_LIMIT,
  Le as DEFAULT_TIMELINE_LIMIT,
  ia as FakeHostBridge,
  j as HOST_BRIDGE_CONTRACT_VERSION,
  ee as MAX_CONTENT_WARNING_LENGTH,
  Se as MAX_NOTIFICATION_LIMIT,
  Z as MAX_POST_LENGTH,
  ge as MAX_TIMELINE_LIMIT,
  aa as NotificationList,
  ce as PostCard,
  Io as PostComposer,
  sa as PostDetail,
  na as PublicTimeline,
  re as UI_VERSION,
  w as UiApiError,
  K as UiTransportError,
  Fe as assertHostBridgeCompatible,
  B as coreRoutes,
  ta as createAlohaUi,
  Yo as fakeRequestKey,
  me as hostBridgeKey,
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
