var Pe = Object.defineProperty;
var Ae = (o, e, t) => e in o ? Pe(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var S = (o, e, t) => Ae(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as Ce, ref as P, shallowRef as H, watch as oe, onBeforeUnmount as ae, onMounted as ne, toValue as le, defineComponent as z, computed as R, openBlock as c, createElementBlock as p, unref as n, createElementVNode as u, toDisplayString as y, Fragment as V, createCommentVNode as F, createTextVNode as D, renderList as W, withModifiers as xe, withDirectives as J, vModelText as pe, normalizeClass as Re, vModelCheckbox as Ee, vModelSelect as he, createVNode as me, createBlock as _e } from "vue";
const re = "0.8.0", Me = "v1", j = 1, Ue = [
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
  for (const a of Ne)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const be = Symbol("alohasocial.host-bridge");
function Xo(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Be(o.bridge), {
    install(e) {
      e.provide(be, o.bridge);
    }
  };
}
function se() {
  const o = Ce(be);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const x = `/api/${Me}`, U = {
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
class m extends Error {
  constructor(t, a, s, i = {}) {
    super(s);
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
  return o instanceof m || o instanceof K;
}
const Fe = 20, ge = 40, Le = 20, qe = 40, Z = 5e3, ee = 200;
function te(o) {
  return o === void 0 || !Number.isFinite(o) ? Fe : Math.min(ge, Math.max(1, Math.trunc(o)));
}
function ue(o) {
  return o === void 0 || !Number.isFinite(o) ? Le : Math.min(qe, Math.max(1, Math.trunc(o)));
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
      throw new m(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(U.hashtagTimeline(a), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new m(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPostRepliesPage(e, t = {}) {
    if (e === "")
      throw new m(400, "invalid_post_id", "A post id is required.");
    return this.timelinePage(U.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new m(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: U.post(e)
    });
    if (!A(t) || !A(t.post))
      throw new m(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new m(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: U.account(e)
    });
    if (!A(t) || !A(t.account))
      throw new m(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new m(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: U.accountFollow(e)
    });
    return ve(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new m(400, "invalid_account_id", "An account id is required.");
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
      throw new m(502, "invalid_response", "The notification response is incomplete.");
    const s = typeof a.has_more == "boolean", i = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, d = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: s ? a.has_more : a.notifications.length === ue(e.limit),
      nextBefore: i,
      nextBeforeId: d ?? i
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new m(400, "invalid_notification_id", "A notification id is required.");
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
      throw new m(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: U.notificationsUnreadCount
    });
    if (!A(e) || typeof e.count != "number")
      throw new m(502, "invalid_response", "The unread-count response has no count.");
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
      throw new m(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !A(a))
      throw new m(502, "invalid_response", "The capabilities response has no feature map.");
    const s = {};
    for (const [d, l] of Object.entries(a)) {
      if (!A(l) || typeof l.enabled != "boolean")
        throw new m(502, "invalid_response", `The capability "${d}" is malformed.`);
      s[d] = {
        enabled: l.enabled,
        reason: typeof l.reason == "string" ? l.reason : null
      };
    }
    const i = e.viewer;
    if (typeof i.authenticated != "boolean" || !Array.isArray(i.scopes))
      throw new m(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: s
      },
      viewer: {
        authenticated: i.authenticated,
        scopes: i.scopes.filter((d) => typeof d == "string")
      }
    };
  }
  async createPost(e) {
    var l;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new m(400, "invalid_post", "A post needs text.");
    if (a > Z)
      throw new m(
        400,
        "invalid_post",
        `A post may be at most ${Z} characters long.`
      );
    const s = ((l = e.contentWarning) == null ? void 0 : l.trim()) ?? "";
    if (Array.from(s).length > ee)
      throw new m(
        400,
        "invalid_post",
        `A content warning may be at most ${ee} characters long.`
      );
    const i = {
      content: e.content,
      visibility: e.visibility ?? "public"
    };
    s !== "" && (i.content_warning = s), e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId !== "" && (i.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (i.reply_policy = e.replyPolicy);
    const d = await this.request({
      method: "POST",
      path: U.posts,
      body: i
    });
    if (!A(d) || !A(d.post))
      throw new m(502, "invalid_response", "The post response has no post object.");
    return d.post;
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
      throw new m(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new m(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const s = await this.request({
      method: "POST",
      path: U.atprotoFeeds,
      body: a
    });
    if (!A(s) || !A(s.feed))
      throw new m(502, "invalid_response", "The subscribe response has no feed object.");
    return s.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new m(400, "invalid_feed", "A feed must be an at:// URI.");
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
      throw new m(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new m(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(ge, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const s = await this.request({
      method: "GET",
      path: U.atprotoFeedTimeline,
      query: a
    });
    if (!A(s) || !Array.isArray(s.feed))
      throw new m(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: s.feed,
      cursor: typeof s.cursor == "string" ? s.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new m(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const s = await this.request({
      method: "GET",
      path: U.atprotoFeedGenerator,
      query: a
    });
    if (!A(s) || !A(s.feed))
      throw new m(502, "invalid_response", "The generator response has no feed object.");
    return s.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var _, f;
    const s = {
      limit: String(te(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (s.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (s.before_id = t.beforeId);
    const i = await this.request({
      method: "GET",
      path: e,
      query: s
    }), d = i == null ? void 0 : i[a];
    if (!i || !Array.isArray(d))
      throw new m(502, "invalid_response", "The timeline response has no posts array.");
    const l = d, v = typeof i.next_before == "string" && i.next_before !== "" ? i.next_before : null, g = typeof i.next_before_id == "string" && i.next_before_id !== "" ? i.next_before_id : null, r = typeof i.has_more == "boolean";
    return {
      posts: l,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: r ? i.has_more : l.length === te(t.limit),
      nextBefore: v ?? (r ? null : ((_ = l.at(-1)) == null ? void 0 : _.published_at) ?? null),
      nextBeforeId: g ?? (r ? null : ((f = l.at(-1)) == null ? void 0 : f.id) ?? null)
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
      throw new m(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function ve(o) {
  if (!A(o) || !A(o.relationship))
    throw new m(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new m(502, "invalid_response", "The relationship response is incomplete.");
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
    return new m(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = A(e) && A(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", s = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, i = A(t == null ? void 0 : t.fields) ? Ve(t.fields) : {};
  return new m(o.status, a, s, i);
}
function Ve(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function A(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Q() {
  return new we(se());
}
function G(o) {
  return de(o) ? o : new K();
}
function Oe(o) {
  const e = Q(), t = P(null), a = P(!0), s = P(!1), i = H(null);
  let d = 0, l = !1;
  async function v() {
    var f;
    const r = o.value.trim(), _ = ++d;
    if (i.value = null, r === "") {
      t.value = null, a.value = !1, i.value = new m(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((f = t.value) == null ? void 0 : f.id) !== r && (t.value = null);
    try {
      const h = await e.getAccount(r);
      !l && _ === d && (t.value = h);
    } catch (h) {
      !l && _ === d && (i.value = G(h));
    } finally {
      !l && _ === d && (a.value = !1);
    }
  }
  async function g() {
    var f, h;
    const r = t.value;
    if (r === null || r.relationship === null || s.value)
      return;
    const _ = d;
    s.value = !0, i.value = null;
    try {
      const b = r.relationship.following ? await e.unfollowAccount(r.id) : await e.followAccount(r.id);
      !l && _ === d && ((f = t.value) == null ? void 0 : f.id) === r.id && (t.value = { ...t.value, relationship: b });
    } catch (b) {
      !l && _ === d && ((h = t.value) == null ? void 0 : h.id) === r.id && (i.value = G(b));
    } finally {
      !l && _ === d && (s.value = !1);
    }
  }
  return oe(o, () => void v(), { immediate: !0 }), ae(() => {
    l = !0;
  }), {
    account: t,
    loading: a,
    busy: s,
    error: i,
    toggleFollow: g,
    reload: v
  };
}
const Y = /* @__PURE__ */ new WeakMap();
function De(o, e = !1) {
  let t = Y.get(o);
  return (t === void 0 || e) && (t = new we(o).capabilities(), Y.set(o, t), t.catch(() => {
    Y.get(o) === t && Y.delete(o);
  })), t;
}
function Ge() {
  const o = se(), e = P(null), t = P(null), a = P(!1), s = H(null);
  let i = !1;
  async function d(r) {
    a.value = !0, s.value = null;
    try {
      const _ = await De(o, r);
      e.value = _.capabilities, t.value = _.viewer;
    } catch (_) {
      s.value = G(_);
    } finally {
      a.value = !1;
    }
  }
  function l() {
    i || (i = !0, d(!1));
  }
  return l(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: s,
    isEnabled: (r) => {
      var f;
      const _ = e.value;
      return _ === null ? !0 : ((f = _.features[r]) == null ? void 0 : f.enabled) === !0;
    },
    reason: (r) => {
      const _ = e.value;
      if (_ === null)
        return null;
      const f = _.features[r];
      return f === void 0 ? "not_configured" : f.reason;
    },
    reload: () => d(!0)
  };
}
function He() {
  const o = Q(), e = P(!1), t = H(null);
  async function a(s) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(s);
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
function We(o, e) {
  const t = Q(), a = ue(o), s = P([]), i = P(0), d = P(!0), l = P(!1), v = H(null), g = P(!1);
  let r = !1, _ = !1, f = 0, h = null;
  function b() {
    f++, s.value = [], i.value = 0, g.value = !1, v.value = null, h = null, _ = !1, d.value = !0;
  }
  async function B(k) {
    if (k)
      f++, _ = !0;
    else if (d.value || !g.value)
      return;
    const E = f, T = k ? null : h;
    if (!k && (T === null || T.before === null && T.beforeId === null)) {
      g.value = !1;
      return;
    }
    d.value = !0, v.value = null;
    try {
      const w = await t.notifications(
        T === null ? { limit: a } : {
          limit: a,
          ...T.before !== null ? { before: T.before } : {},
          ...T.beforeId !== null ? { beforeId: T.beforeId } : {}
        }
      );
      if (r || E !== f)
        return;
      s.value = k ? w.notifications : je(s.value, w.notifications), i.value = w.unreadCount, h = { before: w.nextBefore, beforeId: w.nextBeforeId }, g.value = w.hasMore && (w.nextBefore !== null || w.nextBeforeId !== null) && (w.nextBefore !== (T == null ? void 0 : T.before) || w.nextBeforeId !== (T == null ? void 0 : T.beforeId));
    } catch (w) {
      !r && E === f && (v.value = G(w));
    } finally {
      !r && E === f && (d.value = !1);
    }
  }
  async function $(k) {
    if (l.value)
      return;
    f++;
    const E = f;
    l.value = !0, v.value = null;
    try {
      if (await t.dismissNotification(k), r || f !== E)
        return;
      const T = s.value.some((w) => w.id === k);
      s.value = s.value.filter((w) => w.id !== k), T && (i.value = Math.max(0, i.value - 1));
    } catch (T) {
      !r && f === E && (v.value = G(T));
    } finally {
      l.value = !1;
    }
  }
  async function I() {
    if (!l.value) {
      f++, l.value = !0, v.value = null;
      try {
        if (await t.clearNotifications(), r)
          return;
        s.value = [], i.value = 0, g.value = !1, h = null;
      } catch (k) {
        r || (v.value = G(k));
      } finally {
        l.value = !1;
      }
    }
  }
  return e === void 0 ? ne(() => {
    B(!0);
  }) : oe(e, (k) => {
    k ? B(!0) : _ && b();
  }, { immediate: !0 }), ae(() => {
    r = !0, f++;
  }), {
    notifications: s,
    unreadCount: i,
    loading: d,
    mutating: l,
    error: v,
    hasMore: g,
    loadMore: () => B(!1),
    reload: () => B(!0),
    dismiss: $,
    clear: I
  };
}
function je(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function ze(o) {
  const e = Q(), t = P(null), a = P(!0), s = H(null), i = P([]), d = P(!0), l = H(null), v = P(!1);
  let g = !1, r = 0, _ = 0, f = null, h = null;
  async function b($) {
    const I = ++_, k = le(o);
    d.value = !0, l.value = null, $ || (i.value = [], v.value = !1, f = null, h = null);
    try {
      const E = $ ? {
        ...f !== null ? { before: f } : {},
        ...h !== null ? { beforeId: h } : {}
      } : {}, T = await e.getPostRepliesPage(k, E);
      if (g || I !== _)
        return;
      i.value = $ ? [...i.value, ...T.posts] : T.posts, v.value = T.hasMore, f = T.nextBefore, h = T.nextBeforeId;
    } catch (E) {
      !g && I === _ && (l.value = ye(E));
    } finally {
      !g && I === _ && (d.value = !1);
    }
  }
  async function B() {
    const $ = ++r, I = le(o);
    a.value = !0, s.value = null, t.value = null, b(!1);
    try {
      const k = await e.getPost(I);
      if (g || $ !== r)
        return;
      t.value = k;
    } catch (k) {
      !g && $ === r && (s.value = ye(k));
    } finally {
      !g && $ === r && (a.value = !1);
    }
  }
  return oe(() => le(o), () => {
    B();
  }, { immediate: !0 }), ae(() => {
    g = !0, r++, _++;
  }), {
    post: t,
    loading: a,
    error: s,
    replies: i,
    repliesLoading: d,
    repliesError: l,
    hasMoreReplies: v,
    reload: B,
    reloadReplies: () => b(!1),
    loadMoreReplies: () => b(!0)
  };
}
function ye(o) {
  return de(o) ? o : new K();
}
function Xe(o, e) {
  const t = Q(), a = typeof o == "object" && o !== null && "value" in o ? o : null, s = a === null ? te(o) : null, i = typeof e == "object" && e !== null && "value" in e ? e : null, d = i === null ? (e == null ? void 0 : e.trim()) ?? "" : "", l = P([]), v = P(!0), g = H(null), r = P(!1);
  let _ = !1, f = !1, h = 0, b = null;
  function B() {
    return a === null ? s : te(a.value);
  }
  function $() {
    return i === null ? d : (i.value ?? "").trim().replace(/^#/, "");
  }
  async function I(E) {
    if (E)
      h++, f = !0;
    else if (v.value || !r.value)
      return;
    const T = h, w = E ? null : b;
    if (!E && (w === null || w.before === null && w.beforeId === null)) {
      r.value = !1;
      return;
    }
    v.value = !0, g.value = null;
    const O = B(), M = $();
    try {
      const C = w === null ? { limit: O } : {
        limit: O,
        ...w.before !== null ? { before: w.before } : {},
        ...w.beforeId !== null ? { beforeId: w.beforeId } : {}
      }, q = M === "" ? await t.publicTimelinePage(C) : await t.hashtagTimelinePage(M, C);
      if (_ || T !== h)
        return;
      l.value = E ? q.posts : Je(l.value, q.posts), b = {
        before: q.nextBefore,
        beforeId: q.nextBeforeId
      }, r.value = q.hasMore && (q.nextBefore !== null || q.nextBeforeId !== null) && (q.nextBefore !== (w == null ? void 0 : w.before) || q.nextBeforeId !== (w == null ? void 0 : w.beforeId));
    } catch (C) {
      !_ && T === h && (g.value = Ke(C));
    } finally {
      !_ && T === h && (v.value = !1);
    }
  }
  ne(() => {
    I(!0);
  });
  const k = [];
  return i !== null && k.push(i), a !== null && k.push(a), k.length > 0 && oe(k, () => {
    f && (l.value = [], b = null, r.value = !1, g.value = null, I(!0));
  }), ae(() => {
    _ = !0, h++;
  }), {
    posts: l,
    loading: v,
    error: g,
    hasMore: r,
    loadMore: () => I(!1),
    reload: () => I(!0)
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
}, nt = { class: "aloha-actor__identity" }, st = { class: "aloha-actor__name" }, it = { class: "aloha-actor__handle" }, lt = ["disabled", "aria-pressed"], rt = { class: "aloha-actor__counts" }, ut = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, ct = /* @__PURE__ */ z({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = R(() => e.accountId), { account: a, loading: s, busy: i, error: d, toggleFollow: l, reload: v } = Oe(t), g = R(() => {
      var h, b;
      const f = ((b = (h = a.value) == null ? void 0 : h.display_name) == null ? void 0 : b.trim()) ?? "";
      return f === "" ? "?" : Array.from(f).slice(0, 2).join("").toUpperCase();
    }), r = R(() => {
      var f;
      return ((f = a.value) == null ? void 0 : f.relationship) != null;
    }), _ = R(() => {
      var f, h;
      return ((h = (f = a.value) == null ? void 0 : f.relationship) == null ? void 0 : h.following) === !0;
    });
    return (f, h) => (c(), p("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": n(s)
    }, [
      n(s) && n(a) === null ? (c(), p("p", Ye, " Loading profile… ")) : n(d) && n(a) === null ? (c(), p("div", Ze, [
        u("p", null, y(n(d).message), 1),
        u("button", {
          type: "button",
          disabled: n(s),
          onClick: h[0] || (h[0] = //@ts-ignore
          (...b) => n(v) && n(v)(...b))
        }, "Try again", 8, et)
      ])) : n(a) === null ? (c(), p("p", tt, " Account not found. ")) : (c(), p(V, { key: 3 }, [
        u("header", ot, [
          u("span", at, y(g.value), 1),
          u("div", nt, [
            u("h2", st, y(n(a).display_name), 1),
            u("p", it, "@" + y(n(a).handle), 1)
          ]),
          r.value ? (c(), p("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: n(i),
            "aria-pressed": _.value,
            onClick: h[1] || (h[1] = //@ts-ignore
            (...b) => n(l) && n(l)(...b))
          }, y(_.value ? "Unfollow" : "Follow"), 9, lt)) : F("", !0)
        ]),
        u("p", rt, [
          u("span", null, [
            u("strong", null, y(n(a).followers_count), 1),
            h[2] || (h[2] = D(" followers", -1))
          ]),
          u("span", null, [
            u("strong", null, y(n(a).following_count), 1),
            h[3] || (h[3] = D(" following", -1))
          ])
        ]),
        n(d) ? (c(), p("p", ut, y(n(d).message), 1)) : F("", !0)
      ], 64))
    ], 8, Qe));
  }
}), X = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, s] of e)
    t[a] = s;
  return t;
}, Jo = /* @__PURE__ */ X(ct, [["__scopeId", "data-v-5de3573f"]]), dt = ["aria-busy"], ft = { class: "aloha-notifications__header" }, pt = {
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
}, vt = ["href"], yt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, mt = {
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
}, $t = { class: "aloha-notifications__text" }, Tt = ["onClick"], It = ["datetime"], kt = { class: "aloha-notifications__actions" }, Pt = ["onClick"], At = ["disabled", "aria-label", "onClick"], Ct = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, xt = ["disabled"], Rt = { class: "aloha-notifications__footer" }, Et = ["disabled"], Mt = ["disabled"], Ut = /* @__PURE__ */ z({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = se(), s = P(null), i = R(() => s.value === !0), {
      notifications: d,
      unreadCount: l,
      loading: v,
      mutating: g,
      error: r,
      hasMore: _,
      loadMore: f,
      reload: h,
      dismiss: b,
      clear: B
    } = We(20, i), $ = R(() => a.loginUrl(w())), I = R(() => s.value === !1 || r.value instanceof m && r.value.status === 401), k = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    ne(async () => {
      try {
        s.value = await a.currentUser() !== null;
      } catch {
        s.value = !1;
      }
    });
    function E(O) {
      return k[O.type];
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
    return (O, M) => (c(), p("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": n(v)
    }, [
      u("header", ft, [
        M[4] || (M[4] = u("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        s.value ? (c(), p("span", pt, y(n(l)) + " unread ", 1)) : F("", !0)
      ]),
      s.value === null ? (c(), p("p", ht, " Checking your session… ")) : I.value ? (c(), p("p", _t, [
        u("a", { href: $.value }, "Sign in to see notifications", 8, vt)
      ])) : n(v) && n(d).length === 0 ? (c(), p("p", yt, " Loading notifications… ")) : n(r) && n(d).length === 0 ? (c(), p("div", mt, [
        u("p", null, y(n(r).message), 1),
        u("button", {
          type: "button",
          disabled: n(v),
          onClick: M[0] || (M[0] = //@ts-ignore
          (...C) => n(h) && n(h)(...C))
        }, "Try again", 8, bt)
      ])) : n(d).length === 0 ? (c(), p("p", gt, " No notifications yet. ")) : (c(), p(V, { key: 5 }, [
        u("ul", wt, [
          (c(!0), p(V, null, W(n(d), (C) => (c(), p("li", {
            key: C.id,
            class: "aloha-notifications__item"
          }, [
            u("p", $t, [
              u("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (q) => t("open-actor", C.actor_id)
              }, " @" + y(C.actor_id), 9, Tt),
              D(" " + y(E(C)), 1)
            ]),
            u("time", {
              class: "aloha-notifications__time",
              datetime: C.created_at
            }, y(T(C.created_at)), 9, It),
            u("div", kt, [
              C.post_id ? (c(), p("button", {
                key: 0,
                type: "button",
                onClick: (q) => t("open-post", C.post_id)
              }, " View post ", 8, Pt)) : F("", !0),
              u("button", {
                type: "button",
                disabled: n(g),
                "aria-label": `Dismiss notification from ${C.actor_id}`,
                onClick: (q) => n(b)(C.id)
              }, " Dismiss ", 8, At)
            ])
          ]))), 128))
        ]),
        n(r) ? (c(), p("p", Ct, [
          D(y(n(r).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: n(v),
            onClick: M[1] || (M[1] = //@ts-ignore
            (...C) => n(f) && n(f)(...C))
          }, "Try again", 8, xt)
        ])) : F("", !0),
        u("div", Rt, [
          n(_) && !n(r) ? (c(), p("button", {
            key: 0,
            type: "button",
            disabled: n(v),
            onClick: M[2] || (M[2] = //@ts-ignore
            (...C) => n(f) && n(f)(...C))
          }, y(n(v) ? "Loading…" : "Load more"), 9, Et)) : F("", !0),
          u("button", {
            type: "button",
            disabled: n(g),
            onClick: M[3] || (M[3] = //@ts-ignore
            (...C) => n(B) && n(B)(...C))
          }, " Clear all ", 8, Mt)
        ])
      ], 64))
    ], 8, dt));
  }
}), Ko = /* @__PURE__ */ X(Ut, [["__scopeId", "data-v-c786fca6"]]), Nt = ["aria-label"], Bt = { class: "aloha-post-card__header" }, Ft = { class: "aloha-post-card__author" }, Lt = ["datetime"], qt = {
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
    const e = o, t = R(() => a(e.post.published_at));
    function a(s) {
      const i = new Date(s);
      return Number.isNaN(i.getTime()) ? s : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(i);
    }
    return (s, i) => {
      var d;
      return c(), p("article", {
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
        o.post.content_warning ? (c(), p("details", qt, [
          u("summary", null, "Content warning: " + y(o.post.content_warning), 1),
          u("p", St, y(o.post.content), 1)
        ])) : (c(), p("p", Vt, y(o.post.content), 1)),
        o.post.poll ? (c(), p("fieldset", Ot, [
          u("legend", null, y(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
          u("ul", null, [
            (c(!0), p(V, null, W(o.post.poll.options, (l, v) => (c(), p("li", { key: v }, [
              D(y(l.title) + " ", 1),
              u("span", null, "(" + y(l.votes_count) + " votes)", 1)
            ]))), 128))
          ])
        ])) : F("", !0),
        (d = o.post.attachments) != null && d.length ? (c(), p("ul", Dt, [
          (c(!0), p(V, null, W(o.post.attachments, (l) => (c(), p("li", {
            key: l.id
          }, [
            u("img", {
              src: l.thumbnail_url ?? l.url,
              alt: l.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, Gt)
          ]))), 128))
        ])) : F("", !0)
      ], 8, Nt);
    };
  }
}), ce = /* @__PURE__ */ X(Ht, [["__scopeId", "data-v-01db5440"]]), Wt = ["aria-busy"], jt = {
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
}, Kt = {
  key: 0,
  class: "aloha-composer__reply-context"
}, Qt = ["for"], Yt = ["id", "aria-invalid", "aria-describedby"], Zt = ["id"], eo = { class: "aloha-composer__toggle" }, to = {
  key: 1,
  class: "aloha-composer__field"
}, oo = ["for"], ao = ["id", "aria-invalid"], no = { class: "aloha-composer__count" }, so = { class: "aloha-composer__field" }, io = ["for"], lo = ["id"], ro = { class: "aloha-composer__field" }, uo = ["for"], co = ["id"], fo = ["value"], po = {
  key: 2,
  class: "aloha-composer__error",
  role: "alert"
}, ho = {
  key: 3,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, _o = ["disabled"];
let vo = 0;
const yo = /* @__PURE__ */ z({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    defaultVisibility: { default: "public" }
  },
  emits: ["created", "cancelReply"],
  setup(o, { emit: e }) {
    const t = o, a = e, s = se(), i = Ge(), { submitting: d, error: l, submit: v, resetError: g } = He(), r = `aloha-composer-${++vo}`, _ = P(null), f = P(""), h = P(""), b = P(!1), B = P(
      t.defaultVisibility === "direct" ? "public" : t.defaultVisibility
    ), $ = P("everyone"), I = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], k = P(!1), E = R(() => Array.from(f.value).length), T = R(() => Array.from(h.value).length), w = R(() => E.value > Z), O = R(() => T.value > ee), M = R(() => !i.isEnabled("posts")), C = R(() => {
      switch (i.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), q = R(() => _.value === !0 && !M.value && f.value.trim() !== "" && !w.value && !O.value && !d.value), $e = R(() => l.value instanceof m ? l.value.fields : {}), Te = R(() => s.loginUrl(ke()));
    ne(async () => {
      try {
        _.value = await s.currentUser() !== null;
      } catch {
        _.value = !1;
      }
    });
    async function Ie() {
      if (k.value = !1, g(), !q.value)
        return;
      const ie = await v({
        content: f.value,
        visibility: B.value,
        contentWarning: b.value ? h.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: $.value === "everyone" ? null : $.value
      });
      ie !== null && (f.value = "", h.value = "", b.value = !1, k.value = !0, a("created", ie));
    }
    function ke() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (ie, N) => (c(), p("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": n(d)
    }, [
      _.value === null ? (c(), p("p", jt, " Checking your session… ")) : _.value === !1 ? (c(), p("p", zt, [
        u("a", { href: Te.value }, "Sign in to post", 8, Xt)
      ])) : M.value ? (c(), p("p", Jt, " Posting is not available on this instance. " + y(C.value), 1)) : (c(), p("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: xe(Ie, ["prevent"])
      }, [
        o.inReplyToId !== null ? (c(), p("div", Kt, [
          N[6] || (N[6] = u("span", null, "Replying to a post", -1)),
          u("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: N[0] || (N[0] = (L) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : F("", !0),
        u("label", {
          for: `${r}-content`,
          class: "aloha-composer__label"
        }, y(o.inReplyToId !== null ? "Write a reply" : "What's new?"), 9, Qt),
        J(u("textarea", {
          id: `${r}-content`,
          "onUpdate:modelValue": N[1] || (N[1] = (L) => f.value = L),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": w.value,
          "aria-describedby": `${r}-count`
        }, null, 8, Yt), [
          [pe, f.value]
        ]),
        u("p", {
          id: `${r}-count`,
          class: Re(["aloha-composer__count", { "aloha-composer__count--over": w.value }])
        }, y(E.value) + " / " + y(n(Z)), 11, Zt),
        u("label", eo, [
          J(u("input", {
            "onUpdate:modelValue": N[2] || (N[2] = (L) => b.value = L),
            type: "checkbox"
          }, null, 512), [
            [Ee, b.value]
          ]),
          N[7] || (N[7] = D(" Content warning ", -1))
        ]),
        b.value ? (c(), p("div", to, [
          u("label", {
            for: `${r}-warning`
          }, "Content warning", 8, oo),
          J(u("input", {
            id: `${r}-warning`,
            "onUpdate:modelValue": N[3] || (N[3] = (L) => h.value = L),
            type: "text",
            "aria-invalid": O.value
          }, null, 8, ao), [
            [pe, h.value]
          ]),
          u("p", no, y(T.value) + " / " + y(n(ee)), 1)
        ])) : F("", !0),
        u("div", so, [
          u("label", {
            for: `${r}-visibility`
          }, "Visibility", 8, io),
          J(u("select", {
            id: `${r}-visibility`,
            "onUpdate:modelValue": N[4] || (N[4] = (L) => B.value = L)
          }, [...N[8] || (N[8] = [
            u("option", { value: "public" }, "Public", -1),
            u("option", { value: "unlisted" }, "Unlisted", -1),
            u("option", { value: "followers" }, "Followers only", -1)
          ])], 8, lo), [
            [he, B.value]
          ])
        ]),
        u("div", ro, [
          u("label", {
            for: `${r}-reply-policy`
          }, "Who can reply", 8, uo),
          J(u("select", {
            id: `${r}-reply-policy`,
            "onUpdate:modelValue": N[5] || (N[5] = (L) => $.value = L)
          }, [
            (c(), p(V, null, W(I, (L) => u("option", {
              key: L.value,
              value: L.value
            }, y(L.label), 9, fo)), 64))
          ], 8, co), [
            [he, $.value]
          ])
        ]),
        n(l) ? (c(), p("p", po, [
          D(y(n(l).message) + " ", 1),
          (c(!0), p(V, null, W($e.value, (L, fe) => (c(), p("span", {
            key: fe,
            class: "aloha-composer__field-error"
          }, y(fe) + ": " + y(L), 1))), 128))
        ])) : F("", !0),
        k.value ? (c(), p("p", ho, " Posted. ")) : F("", !0),
        u("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !q.value
        }, y(n(d) ? "Posting…" : "Post"), 9, _o)
      ], 32))
    ], 8, Wt));
  }
}), mo = /* @__PURE__ */ X(yo, [["__scopeId", "data-v-c2cd96f7"]]), bo = ["aria-busy"], go = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, wo = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, $o = ["disabled"], To = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Io = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, ko = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Po = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ao = ["disabled"], Co = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, xo = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ro = ["disabled"], Eo = ["disabled"], Mo = {
  key: 2,
  class: "aloha-post-detail__error",
  role: "alert"
}, Uo = ["disabled"], No = /* @__PURE__ */ z({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = ze(R(() => e.postId)), { post: a, loading: s, error: i, reload: d, replies: l, repliesLoading: v, repliesError: g, hasMoreReplies: r, reloadReplies: _, loadMoreReplies: f } = t, h = P(!1);
    async function b() {
      h.value = !1, await _();
    }
    return (B, $) => (c(), p("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": n(s)
    }, [
      n(s) && n(a) === null ? (c(), p("p", go, " Loading post… ")) : n(i) && n(a) === null ? (c(), p("div", wo, [
        u("p", null, y(n(i).message), 1),
        u("button", {
          type: "button",
          disabled: n(s),
          onClick: $[0] || ($[0] = //@ts-ignore
          (...I) => n(d) && n(d)(...I))
        }, "Try again", 8, $o)
      ])) : n(a) === null ? (c(), p("p", To, " Post not found. ")) : (c(), p(V, { key: 3 }, [
        me(ce, { post: n(a) }, null, 8, ["post"]),
        h.value ? (c(), _e(mo, {
          key: 1,
          "in-reply-to-id": n(a).id,
          onCreated: b,
          onCancelReply: $[2] || ($[2] = (I) => h.value = !1)
        }, null, 8, ["in-reply-to-id"])) : (c(), p("button", {
          key: 0,
          type: "button",
          class: "aloha-post-detail__reply-toggle",
          onClick: $[1] || ($[1] = (I) => h.value = !0)
        }, " Reply ")),
        u("section", Io, [
          $[7] || ($[7] = u("h3", null, "Replies", -1)),
          n(v) && n(l).length === 0 ? (c(), p("p", ko, " Loading replies… ")) : n(g) && n(l).length === 0 ? (c(), p("div", Po, [
            u("p", null, y(n(g).message), 1),
            u("button", {
              type: "button",
              disabled: n(v),
              onClick: $[3] || ($[3] = //@ts-ignore
              (...I) => n(_) && n(_)(...I))
            }, "Try again", 8, Ao)
          ])) : n(l).length === 0 ? (c(), p("p", Co, " No replies yet. ")) : (c(), p(V, { key: 3 }, [
            (c(!0), p(V, null, W(n(l), (I) => (c(), _e(ce, {
              key: I.id,
              post: I
            }, null, 8, ["post"]))), 128)),
            n(g) ? (c(), p("p", xo, [
              D(y(n(g).message) + " ", 1),
              u("button", {
                type: "button",
                disabled: n(v),
                onClick: $[4] || ($[4] = //@ts-ignore
                (...I) => n(_) && n(_)(...I))
              }, "Try again", 8, Ro)
            ])) : F("", !0),
            n(r) ? (c(), p("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: n(v),
              onClick: $[5] || ($[5] = //@ts-ignore
              (...I) => n(f) && n(f)(...I))
            }, y(n(v) ? "Loading…" : "Load more replies"), 9, Eo)) : F("", !0)
          ], 64))
        ]),
        n(i) ? (c(), p("p", Mo, [
          D(y(n(i).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: n(s),
            onClick: $[6] || ($[6] = //@ts-ignore
            (...I) => n(d) && n(d)(...I))
          }, "Try again", 8, Uo)
        ])) : F("", !0)
      ], 64))
    ], 8, bo));
  }
}), Qo = /* @__PURE__ */ X(No, [["__scopeId", "data-v-ccc66763"]]), Bo = ["aria-label", "aria-busy"], Fo = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Lo = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, qo = ["disabled"], So = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Vo = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Oo = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Do = ["disabled"], Go = ["disabled"], Ho = /* @__PURE__ */ z({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = R(() => {
      var f;
      return ((f = e.tag) == null ? void 0 : f.trim().replace(/^#/, "")) ?? "";
    }), a = R(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), s = R(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), i = R(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: d, loading: l, error: v, hasMore: g, loadMore: r, reload: _ } = Xe(e.limit, e.tag);
    return (f, h) => (c(), p("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": n(l)
    }, [
      n(l) && n(d).length === 0 ? (c(), p("p", Fo, y(s.value), 1)) : n(v) && n(d).length === 0 ? (c(), p("div", Lo, [
        u("p", null, y(n(v).message), 1),
        u("button", {
          type: "button",
          disabled: n(l),
          onClick: h[0] || (h[0] = //@ts-ignore
          (...b) => n(_) && n(_)(...b))
        }, "Try again", 8, qo)
      ])) : n(d).length === 0 ? (c(), p("p", So, y(i.value), 1)) : (c(), p(V, { key: 3 }, [
        u("ul", Vo, [
          (c(!0), p(V, null, W(n(d), (b) => (c(), p("li", {
            key: b.id
          }, [
            me(ce, { post: b }, null, 8, ["post"])
          ]))), 128))
        ]),
        n(v) ? (c(), p("p", Oo, [
          D(y(n(v).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: n(l),
            onClick: h[1] || (h[1] = //@ts-ignore
            (...b) => n(r) && n(r)(...b))
          }, "Try again", 8, Do)
        ])) : F("", !0),
        n(g) && !n(v) ? (c(), p("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: n(l),
          onClick: h[2] || (h[2] = //@ts-ignore
          (...b) => n(r) && n(r)(...b))
        }, y(n(l) ? "Loading…" : "Load more"), 9, Go)) : F("", !0)
      ], 64))
    ], 8, Bo));
  }
}), Yo = /* @__PURE__ */ X(Ho, [["__scopeId", "data-v-af39db1b"]]);
class Zo {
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
    const a = this.responses[Wo(e)] ?? this.responses[`${e.method} ${e.path}`];
    if (a === void 0)
      throw new Error(`FakeHostBridge has no response for ${e.method} ${e.path}.`);
    const s = typeof a == "function" ? await a(e) : a;
    return {
      status: s.status ?? 200,
      headers: s.headers ?? {},
      body: s.body ?? ""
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
function Wo(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  Jo as ActorHeader,
  Me as CORE_API_VERSION,
  we as CoreApi,
  Le as DEFAULT_NOTIFICATION_LIMIT,
  Fe as DEFAULT_TIMELINE_LIMIT,
  Zo as FakeHostBridge,
  j as HOST_BRIDGE_CONTRACT_VERSION,
  ee as MAX_CONTENT_WARNING_LENGTH,
  qe as MAX_NOTIFICATION_LIMIT,
  Z as MAX_POST_LENGTH,
  ge as MAX_TIMELINE_LIMIT,
  Ko as NotificationList,
  ce as PostCard,
  mo as PostComposer,
  Qo as PostDetail,
  Yo as PublicTimeline,
  re as UI_VERSION,
  m as UiApiError,
  K as UiTransportError,
  Be as assertHostBridgeCompatible,
  U as coreRoutes,
  Xo as createAlohaUi,
  Wo as fakeRequestKey,
  be as hostBridgeKey,
  de as isUiFailure,
  ue as normalizeNotificationLimit,
  te as normalizeTimelineLimit,
  Oe as useActorProfile,
  Ge as useCapabilities,
  He as useComposer,
  Q as useCoreApi,
  se as useHostBridge,
  We as useNotifications,
  ze as usePostDetail,
  Xe as usePublicTimeline
};
