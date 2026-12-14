var Ie = Object.defineProperty;
var ke = (a, e, t) => e in a ? Ie(a, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : a[e] = t;
var R = (a, e, t) => ke(a, typeof e != "symbol" ? e + "" : e, t);
import { inject as Ae, ref as k, shallowRef as W, watch as oe, onBeforeUnmount as ae, onMounted as ne, toValue as de, defineComponent as z, computed as P, openBlock as d, createElementBlock as f, unref as s, createElementVNode as u, toDisplayString as m, Fragment as O, createCommentVNode as B, createTextVNode as D, renderList as j, withModifiers as Pe, withDirectives as J, vModelText as fe, normalizeClass as xe, vModelCheckbox as Ce, vModelSelect as he, createVNode as _e } from "vue";
const le = "0.8.0", Ee = "v1", H = 1, Ue = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Ne = ["media", "atproto"];
function Me(a) {
  if (typeof a.apiBase != "string" || a.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${le} implements contract ${H}.`
    );
  for (const o of Ue)
    if (typeof a[o] != "function")
      throw new Error(
        `HostBridge is missing the required "${o}" method; @alohasocial/ui ${le} implements contract ${H}.`
      );
  const e = a.contractVersion === void 0 ? H : a.contractVersion;
  if (!Number.isInteger(e) || e !== H)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${le} (contract ${H}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = a.capabilities();
  for (const o of Ne)
    if (typeof (t == null ? void 0 : t[o]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${o}" field; use false when the host does not provide it.`
      );
}
const ve = Symbol("alohasocial.host-bridge");
function Ro(a) {
  if (!a.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Me(a.bridge), {
    install(e) {
      e.provide(ve, a.bridge);
    }
  };
}
function se() {
  const a = Ae(ve);
  if (!a)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return a;
}
const x = `/api/${Ee}`, E = {
  publicTimeline: `${x}/timelines/public`,
  hashtagTimelinePattern: `${x}/timelines/tag/{tag}`,
  hashtagTimeline: (a) => `${x}/timelines/tag/${encodeURIComponent(a)}`,
  posts: `${x}/posts`,
  postPattern: `${x}/posts/{id}`,
  post: (a) => `${x}/posts/${encodeURIComponent(a)}`,
  accountPattern: `${x}/accounts/{id}`,
  account: (a) => `${x}/accounts/${encodeURIComponent(a)}`,
  accountFollowPattern: `${x}/accounts/{id}/follow`,
  accountFollow: (a) => `${x}/accounts/${encodeURIComponent(a)}/follow`,
  notifications: `${x}/notifications`,
  notificationDismissPattern: `${x}/notifications/{id}/dismiss`,
  notificationDismiss: (a) => `${x}/notifications/${encodeURIComponent(a)}/dismiss`,
  notificationsClear: `${x}/notifications/clear`,
  notificationsUnreadCount: `${x}/notifications/unread_count`,
  capabilities: `${x}/capabilities`,
  atprotoFeeds: `${x}/atproto/feeds`,
  atprotoFeedSuggested: `${x}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${x}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${x}/atproto/feed-generators`
};
class y extends Error {
  constructor(t, o, n, i = {}) {
    super(n);
    R(this, "status");
    R(this, "code");
    R(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = o, this.fields = i;
  }
}
class K extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function ce(a) {
  return a instanceof y || a instanceof K;
}
const Fe = 20, me = 40, Be = 20, Le = 40, Z = 5e3, ee = 200;
function te(a) {
  return a === void 0 || !Number.isFinite(a) ? Fe : Math.min(me, Math.max(1, Math.trunc(a)));
}
function re(a) {
  return a === void 0 || !Number.isFinite(a) ? Be : Math.min(Le, Math.max(1, Math.trunc(a)));
}
class ye {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimelinePage(e = {}) {
    return this.timelinePage(E.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const o = e.trim().replace(/^#/, "");
    if (o === "")
      throw new y(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(E.hashtagTimeline(o), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new y(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new y(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: E.post(e)
    });
    if (!T(t) || !T(t.post))
      throw new y(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: E.account(e)
    });
    if (!T(t) || !T(t.account))
      throw new y(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: E.accountFollow(e)
    });
    return pe(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: E.accountFollow(e)
    });
    return pe(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(re(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before), e.beforeId !== void 0 && e.beforeId !== "" && (t.before_id = e.beforeId);
    const o = await this.request({
      method: "GET",
      path: E.notifications,
      query: t
    });
    if (!T(o) || !Array.isArray(o.notifications) || typeof o.unread_count != "number")
      throw new y(502, "invalid_response", "The notification response is incomplete.");
    const n = typeof o.has_more == "boolean", i = typeof o.next_before == "string" && o.next_before !== "" ? o.next_before : null, l = typeof o.next_before_id == "string" && o.next_before_id !== "" ? o.next_before_id : null;
    return {
      notifications: o.notifications,
      unreadCount: o.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: n ? o.has_more : o.notifications.length === re(e.limit),
      nextBefore: i,
      nextBeforeId: l ?? i
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_notification_id", "A notification id is required.");
    await this.request({
      method: "POST",
      path: E.notificationDismiss(e)
    });
  }
  async clearNotifications() {
    const e = await this.request({
      method: "POST",
      path: E.notificationsClear
    });
    if (!T(e) || typeof e.cleared != "number")
      throw new y(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: E.notificationsUnreadCount
    });
    if (!T(e) || typeof e.count != "number")
      throw new y(502, "invalid_response", "The unread-count response has no count.");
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
      path: E.capabilities
    });
    if (!T(e) || !T(e.capabilities) || !T(e.viewer))
      throw new y(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, o = t.features;
    if (typeof t.version != "number" || !T(o))
      throw new y(502, "invalid_response", "The capabilities response has no feature map.");
    const n = {};
    for (const [l, c] of Object.entries(o)) {
      if (!T(c) || typeof c.enabled != "boolean")
        throw new y(502, "invalid_response", `The capability "${l}" is malformed.`);
      n[l] = {
        enabled: c.enabled,
        reason: typeof c.reason == "string" ? c.reason : null
      };
    }
    const i = e.viewer;
    if (typeof i.authenticated != "boolean" || !Array.isArray(i.scopes))
      throw new y(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: n
      },
      viewer: {
        authenticated: i.authenticated,
        scopes: i.scopes.filter((l) => typeof l == "string")
      }
    };
  }
  async createPost(e) {
    var c;
    const t = e.content.trim(), o = Array.from(t).length;
    if (o === 0)
      throw new y(400, "invalid_post", "A post needs text.");
    if (o > Z)
      throw new y(
        400,
        "invalid_post",
        `A post may be at most ${Z} characters long.`
      );
    const n = ((c = e.contentWarning) == null ? void 0 : c.trim()) ?? "";
    if (Array.from(n).length > ee)
      throw new y(
        400,
        "invalid_post",
        `A content warning may be at most ${ee} characters long.`
      );
    const i = {
      content: e.content,
      visibility: e.visibility ?? "public"
    };
    n !== "" && (i.content_warning = n), e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId !== "" && (i.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (i.reply_policy = e.replyPolicy);
    const l = await this.request({
      method: "POST",
      path: E.posts,
      body: i
    });
    if (!T(l) || !T(l.post))
      throw new y(502, "invalid_response", "The post response has no post object.");
    return l.post;
  }
  /**
   * Saved feed subscriptions for the linked AT identity. Passing
   * `accountDid` scopes the list to that identity; omitting it returns
   * every linked identity's feeds so a host can group them.
   */
  async atprotoFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: E.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!T(t) || !Array.isArray(t.feeds))
      throw new y(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new y(400, "invalid_feed", "A feed must be an at:// URI.");
    const o = { feed: e };
    t.pinned !== void 0 && (o.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (o.account_did = t.accountDid);
    const n = await this.request({
      method: "POST",
      path: E.atprotoFeeds,
      body: o
    });
    if (!T(n) || !T(n.feed))
      throw new y(502, "invalid_response", "The subscribe response has no feed object.");
    return n.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new y(400, "invalid_feed", "A feed must be an at:// URI.");
    const o = { uri: e };
    t !== void 0 && t !== "" && (o.account_did = t), await this.request({
      method: "DELETE",
      path: E.atprotoFeeds,
      query: o
    });
  }
  async atprotoSuggestedFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: E.atprotoFeedSuggested,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!T(t) || !Array.isArray(t.feeds))
      throw new y(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new y(400, "invalid_feed", "A feed must be an at:// URI.");
    const o = { feed: e };
    t.limit !== void 0 && (o.limit = String(Math.min(me, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (o.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (o.account_did = t.accountDid);
    const n = await this.request({
      method: "GET",
      path: E.atprotoFeedTimeline,
      query: o
    });
    if (!T(n) || !Array.isArray(n.feed))
      throw new y(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: n.feed,
      cursor: typeof n.cursor == "string" ? n.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new y(400, "invalid_feed", "A feed must be an at:// URI.");
    const o = { uri: e };
    t !== void 0 && t !== "" && (o.account_did = t);
    const n = await this.request({
      method: "GET",
      path: E.atprotoFeedGenerator,
      query: o
    });
    if (!T(n) || !T(n.feed))
      throw new y(502, "invalid_response", "The generator response has no feed object.");
    return n.feed;
  }
  async timelinePage(e, t) {
    var w, r;
    const o = {
      limit: String(te(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (o.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (o.before_id = t.beforeId);
    const n = await this.request({
      method: "GET",
      path: e,
      query: o
    });
    if (!n || !Array.isArray(n.posts))
      throw new y(502, "invalid_response", "The timeline response has no posts array.");
    const i = n.posts, l = typeof n.next_before == "string" && n.next_before !== "" ? n.next_before : null, c = typeof n.next_before_id == "string" && n.next_before_id !== "" ? n.next_before_id : null, p = typeof n.has_more == "boolean";
    return {
      posts: i,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: p ? n.has_more : i.length === te(t.limit),
      nextBefore: l ?? (p ? null : ((w = i.at(-1)) == null ? void 0 : w.published_at) ?? null),
      nextBeforeId: c ?? (p ? null : ((r = i.at(-1)) == null ? void 0 : r.id) ?? null)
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
      throw Re(t);
    if (t.body === "")
      return;
    let o;
    try {
      o = JSON.parse(t.body);
    } catch {
      throw new y(502, "invalid_response", "The server returned invalid JSON.");
    }
    return o;
  }
}
function pe(a) {
  if (!T(a) || !T(a.relationship))
    throw new y(502, "invalid_response", "The relationship response is missing.");
  const e = a.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new y(502, "invalid_response", "The relationship response is incomplete.");
  return {
    following: e.following,
    followed_by: e.followed_by,
    blocking: e.blocking,
    muting: e.muting
  };
}
function Re(a) {
  let e;
  try {
    e = JSON.parse(a.body);
  } catch {
    return new y(a.status, "http_error", `The request failed with status ${a.status}.`);
  }
  const t = T(e) && T(e.error) ? e.error : null, o = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", n = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${a.status}.`, i = T(t == null ? void 0 : t.fields) ? Se(t.fields) : {};
  return new y(a.status, o, n, i);
}
function Se(a) {
  const e = {};
  for (const [t, o] of Object.entries(a))
    typeof o == "string" && (e[t] = o);
  return e;
}
function T(a) {
  return typeof a == "object" && a !== null && !Array.isArray(a);
}
function Q() {
  return new ye(se());
}
function G(a) {
  return ce(a) ? a : new K();
}
function qe(a) {
  const e = Q(), t = k(null), o = k(!0), n = k(!1), i = W(null);
  let l = 0, c = !1;
  async function p() {
    var h;
    const r = a.value.trim(), v = ++l;
    if (i.value = null, r === "") {
      t.value = null, o.value = !1, i.value = new y(400, "invalid_account_id", "An account id is required.");
      return;
    }
    o.value = !0, ((h = t.value) == null ? void 0 : h.id) !== r && (t.value = null);
    try {
      const _ = await e.getAccount(r);
      !c && v === l && (t.value = _);
    } catch (_) {
      !c && v === l && (i.value = G(_));
    } finally {
      !c && v === l && (o.value = !1);
    }
  }
  async function w() {
    var h, _;
    const r = t.value;
    if (r === null || r.relationship === null || n.value)
      return;
    const v = l;
    n.value = !0, i.value = null;
    try {
      const g = r.relationship.following ? await e.unfollowAccount(r.id) : await e.followAccount(r.id);
      !c && v === l && ((h = t.value) == null ? void 0 : h.id) === r.id && (t.value = { ...t.value, relationship: g });
    } catch (g) {
      !c && v === l && ((_ = t.value) == null ? void 0 : _.id) === r.id && (i.value = G(g));
    } finally {
      !c && v === l && (n.value = !1);
    }
  }
  return oe(a, () => void p(), { immediate: !0 }), ae(() => {
    c = !0;
  }), {
    account: t,
    loading: o,
    busy: n,
    error: i,
    toggleFollow: w,
    reload: p
  };
}
const Y = /* @__PURE__ */ new WeakMap();
function Ve(a, e = !1) {
  let t = Y.get(a);
  return (t === void 0 || e) && (t = new ye(a).capabilities(), Y.set(a, t), t.catch(() => {
    Y.get(a) === t && Y.delete(a);
  })), t;
}
function Oe() {
  const a = se(), e = k(null), t = k(null), o = k(!1), n = W(null);
  let i = !1;
  async function l(r) {
    o.value = !0, n.value = null;
    try {
      const v = await Ve(a, r);
      e.value = v.capabilities, t.value = v.viewer;
    } catch (v) {
      n.value = G(v);
    } finally {
      o.value = !1;
    }
  }
  function c() {
    i || (i = !0, l(!1));
  }
  return c(), {
    manifest: e,
    viewer: t,
    loading: o,
    error: n,
    isEnabled: (r) => {
      var h;
      const v = e.value;
      return v === null ? !0 : ((h = v.features[r]) == null ? void 0 : h.enabled) === !0;
    },
    reason: (r) => {
      const v = e.value;
      if (v === null)
        return null;
      const h = v.features[r];
      return h === void 0 ? "not_configured" : h.reason;
    },
    reload: () => l(!0)
  };
}
function De() {
  const a = Q(), e = k(!1), t = W(null);
  async function o(n) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await a.createPost(n);
    } catch (i) {
      return t.value = G(i), null;
    } finally {
      e.value = !1;
    }
  }
  return {
    submitting: e,
    error: t,
    submit: o,
    resetError: () => {
      t.value = null;
    }
  };
}
function Ge(a, e) {
  const t = Q(), o = re(a), n = k([]), i = k(0), l = k(!0), c = k(!1), p = W(null), w = k(!1);
  let r = !1, v = !1, h = 0, _ = null;
  function g() {
    h++, n.value = [], i.value = 0, w.value = !1, p.value = null, _ = null, v = !1, l.value = !0;
  }
  async function L(A) {
    if (A)
      h++, v = !0;
    else if (l.value || !w.value)
      return;
    const U = h, $ = A ? null : _;
    if (!A && ($ === null || $.before === null && $.beforeId === null)) {
      w.value = !1;
      return;
    }
    l.value = !0, p.value = null;
    try {
      const b = await t.notifications(
        $ === null ? { limit: o } : {
          limit: o,
          ...$.before !== null ? { before: $.before } : {},
          ...$.beforeId !== null ? { beforeId: $.beforeId } : {}
        }
      );
      if (r || U !== h)
        return;
      n.value = A ? b.notifications : He(n.value, b.notifications), i.value = b.unreadCount, _ = { before: b.nextBefore, beforeId: b.nextBeforeId }, w.value = b.hasMore && (b.nextBefore !== null || b.nextBeforeId !== null) && (b.nextBefore !== ($ == null ? void 0 : $.before) || b.nextBeforeId !== ($ == null ? void 0 : $.beforeId));
    } catch (b) {
      !r && U === h && (p.value = G(b));
    } finally {
      !r && U === h && (l.value = !1);
    }
  }
  async function q(A) {
    if (c.value)
      return;
    h++;
    const U = h;
    c.value = !0, p.value = null;
    try {
      if (await t.dismissNotification(A), r || h !== U)
        return;
      const $ = n.value.some((b) => b.id === A);
      n.value = n.value.filter((b) => b.id !== A), $ && (i.value = Math.max(0, i.value - 1));
    } catch ($) {
      !r && h === U && (p.value = G($));
    } finally {
      c.value = !1;
    }
  }
  async function V() {
    if (!c.value) {
      h++, c.value = !0, p.value = null;
      try {
        if (await t.clearNotifications(), r)
          return;
        n.value = [], i.value = 0, w.value = !1, _ = null;
      } catch (A) {
        r || (p.value = G(A));
      } finally {
        c.value = !1;
      }
    }
  }
  return e === void 0 ? ne(() => {
    L(!0);
  }) : oe(e, (A) => {
    A ? L(!0) : v && g();
  }, { immediate: !0 }), ae(() => {
    r = !0, h++;
  }), {
    notifications: n,
    unreadCount: i,
    loading: l,
    mutating: c,
    error: p,
    hasMore: w,
    loadMore: () => L(!1),
    reload: () => L(!0),
    dismiss: q,
    clear: V
  };
}
function He(a, e) {
  const t = /* @__PURE__ */ new Map();
  for (const o of a)
    t.set(o.id, o);
  for (const o of e)
    t.set(o.id, o);
  return [...t.values()];
}
function je(a) {
  const e = Q(), t = k(null), o = k(!0), n = W(null);
  let i = !1, l = 0;
  async function c() {
    const p = ++l, w = de(a);
    o.value = !0, n.value = null, t.value = null;
    try {
      const r = await e.getPost(w);
      if (i || p !== l)
        return;
      t.value = r;
    } catch (r) {
      !i && p === l && (n.value = We(r));
    } finally {
      !i && p === l && (o.value = !1);
    }
  }
  return oe(() => de(a), () => {
    c();
  }, { immediate: !0 }), ae(() => {
    i = !0, l++;
  }), {
    post: t,
    loading: o,
    error: n,
    reload: c
  };
}
function We(a) {
  return ce(a) ? a : new K();
}
function ze(a, e) {
  const t = Q(), o = typeof a == "object" && a !== null && "value" in a ? a : null, n = o === null ? te(a) : null, i = typeof e == "object" && e !== null && "value" in e ? e : null, l = i === null ? (e == null ? void 0 : e.trim()) ?? "" : "", c = k([]), p = k(!0), w = W(null), r = k(!1);
  let v = !1, h = !1, _ = 0, g = null;
  function L() {
    return o === null ? n : te(o.value);
  }
  function q() {
    return i === null ? l : (i.value ?? "").trim().replace(/^#/, "");
  }
  async function V(U) {
    if (U)
      _++, h = !0;
    else if (p.value || !r.value)
      return;
    const $ = _, b = U ? null : g;
    if (!U && (b === null || b.before === null && b.beforeId === null)) {
      r.value = !1;
      return;
    }
    p.value = !0, w.value = null;
    const S = L(), C = q();
    try {
      const I = b === null ? { limit: S } : {
        limit: S,
        ...b.before !== null ? { before: b.before } : {},
        ...b.beforeId !== null ? { beforeId: b.beforeId } : {}
      }, N = C === "" ? await t.publicTimelinePage(I) : await t.hashtagTimelinePage(C, I);
      if (v || $ !== _)
        return;
      c.value = U ? N.posts : Xe(c.value, N.posts), g = {
        before: N.nextBefore,
        beforeId: N.nextBeforeId
      }, r.value = N.hasMore && (N.nextBefore !== null || N.nextBeforeId !== null) && (N.nextBefore !== (b == null ? void 0 : b.before) || N.nextBeforeId !== (b == null ? void 0 : b.beforeId));
    } catch (I) {
      !v && $ === _ && (w.value = Je(I));
    } finally {
      !v && $ === _ && (p.value = !1);
    }
  }
  ne(() => {
    V(!0);
  });
  const A = [];
  return i !== null && A.push(i), o !== null && A.push(o), A.length > 0 && oe(A, () => {
    h && (c.value = [], g = null, r.value = !1, w.value = null, V(!0));
  }), ae(() => {
    v = !0, _++;
  }), {
    posts: c,
    loading: p,
    error: w,
    hasMore: r,
    loadMore: () => V(!1),
    reload: () => V(!0)
  };
}
function Xe(a, e) {
  const t = /* @__PURE__ */ new Map();
  for (const o of a)
    t.set(o.id, o);
  for (const o of e)
    t.set(o.id, o);
  return [...t.values()];
}
function Je(a) {
  return ce(a) ? a : new K();
}
const Ke = ["aria-busy"], Qe = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, Ye = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, Ze = ["disabled"], et = {
  key: 2,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, tt = { class: "aloha-actor__header" }, ot = {
  class: "aloha-actor__avatar",
  "aria-hidden": "true"
}, at = { class: "aloha-actor__identity" }, nt = { class: "aloha-actor__name" }, st = { class: "aloha-actor__handle" }, it = ["disabled", "aria-pressed"], lt = { class: "aloha-actor__counts" }, rt = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, ct = /* @__PURE__ */ z({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(a) {
    const e = a, t = P(() => e.accountId), { account: o, loading: n, busy: i, error: l, toggleFollow: c, reload: p } = qe(t), w = P(() => {
      var _, g;
      const h = ((g = (_ = o.value) == null ? void 0 : _.display_name) == null ? void 0 : g.trim()) ?? "";
      return h === "" ? "?" : Array.from(h).slice(0, 2).join("").toUpperCase();
    }), r = P(() => {
      var h;
      return ((h = o.value) == null ? void 0 : h.relationship) != null;
    }), v = P(() => {
      var h, _;
      return ((_ = (h = o.value) == null ? void 0 : h.relationship) == null ? void 0 : _.following) === !0;
    });
    return (h, _) => (d(), f("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(n)
    }, [
      s(n) && s(o) === null ? (d(), f("p", Qe, " Loading profile… ")) : s(l) && s(o) === null ? (d(), f("div", Ye, [
        u("p", null, m(s(l).message), 1),
        u("button", {
          type: "button",
          disabled: s(n),
          onClick: _[0] || (_[0] = //@ts-ignore
          (...g) => s(p) && s(p)(...g))
        }, "Try again", 8, Ze)
      ])) : s(o) === null ? (d(), f("p", et, " Account not found. ")) : (d(), f(O, { key: 3 }, [
        u("header", tt, [
          u("span", ot, m(w.value), 1),
          u("div", at, [
            u("h2", nt, m(s(o).display_name), 1),
            u("p", st, "@" + m(s(o).handle), 1)
          ]),
          r.value ? (d(), f("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(i),
            "aria-pressed": v.value,
            onClick: _[1] || (_[1] = //@ts-ignore
            (...g) => s(c) && s(c)(...g))
          }, m(v.value ? "Unfollow" : "Follow"), 9, it)) : B("", !0)
        ]),
        u("p", lt, [
          u("span", null, [
            u("strong", null, m(s(o).followers_count), 1),
            _[2] || (_[2] = D(" followers", -1))
          ]),
          u("span", null, [
            u("strong", null, m(s(o).following_count), 1),
            _[3] || (_[3] = D(" following", -1))
          ])
        ]),
        s(l) ? (d(), f("p", rt, m(s(l).message), 1)) : B("", !0)
      ], 64))
    ], 8, Ke));
  }
}), X = (a, e) => {
  const t = a.__vccOpts || a;
  for (const [o, n] of e)
    t[o] = n;
  return t;
}, So = /* @__PURE__ */ X(ct, [["__scopeId", "data-v-5de3573f"]]), ut = ["aria-busy"], dt = { class: "aloha-notifications__header" }, ft = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, ht = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, pt = {
  key: 1,
  class: "aloha-notifications__status"
}, _t = ["href"], vt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, mt = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, yt = ["disabled"], bt = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, gt = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, wt = { class: "aloha-notifications__text" }, $t = ["onClick"], Tt = ["datetime"], It = { class: "aloha-notifications__actions" }, kt = ["onClick"], At = ["disabled", "aria-label", "onClick"], Pt = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, xt = ["disabled"], Ct = { class: "aloha-notifications__footer" }, Et = ["disabled"], Ut = ["disabled"], Nt = /* @__PURE__ */ z({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(a, { emit: e }) {
    const t = e, o = se(), n = k(null), i = P(() => n.value === !0), {
      notifications: l,
      unreadCount: c,
      loading: p,
      mutating: w,
      error: r,
      hasMore: v,
      loadMore: h,
      reload: _,
      dismiss: g,
      clear: L
    } = Ge(20, i), q = P(() => o.loginUrl(b())), V = P(() => n.value === !1 || r.value instanceof y && r.value.status === 401), A = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    ne(async () => {
      try {
        n.value = await o.currentUser() !== null;
      } catch {
        n.value = !1;
      }
    });
    function U(S) {
      return A[S.type];
    }
    function $(S) {
      const C = new Date(S);
      return Number.isNaN(C.getTime()) ? S : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(C);
    }
    function b() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (S, C) => (d(), f("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(p)
    }, [
      u("header", dt, [
        C[4] || (C[4] = u("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        n.value ? (d(), f("span", ft, m(s(c)) + " unread ", 1)) : B("", !0)
      ]),
      n.value === null ? (d(), f("p", ht, " Checking your session… ")) : V.value ? (d(), f("p", pt, [
        u("a", { href: q.value }, "Sign in to see notifications", 8, _t)
      ])) : s(p) && s(l).length === 0 ? (d(), f("p", vt, " Loading notifications… ")) : s(r) && s(l).length === 0 ? (d(), f("div", mt, [
        u("p", null, m(s(r).message), 1),
        u("button", {
          type: "button",
          disabled: s(p),
          onClick: C[0] || (C[0] = //@ts-ignore
          (...I) => s(_) && s(_)(...I))
        }, "Try again", 8, yt)
      ])) : s(l).length === 0 ? (d(), f("p", bt, " No notifications yet. ")) : (d(), f(O, { key: 5 }, [
        u("ul", gt, [
          (d(!0), f(O, null, j(s(l), (I) => (d(), f("li", {
            key: I.id,
            class: "aloha-notifications__item"
          }, [
            u("p", wt, [
              u("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (N) => t("open-actor", I.actor_id)
              }, " @" + m(I.actor_id), 9, $t),
              D(" " + m(U(I)), 1)
            ]),
            u("time", {
              class: "aloha-notifications__time",
              datetime: I.created_at
            }, m($(I.created_at)), 9, Tt),
            u("div", It, [
              I.post_id ? (d(), f("button", {
                key: 0,
                type: "button",
                onClick: (N) => t("open-post", I.post_id)
              }, " View post ", 8, kt)) : B("", !0),
              u("button", {
                type: "button",
                disabled: s(w),
                "aria-label": `Dismiss notification from ${I.actor_id}`,
                onClick: (N) => s(g)(I.id)
              }, " Dismiss ", 8, At)
            ])
          ]))), 128))
        ]),
        s(r) ? (d(), f("p", Pt, [
          D(m(s(r).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: s(p),
            onClick: C[1] || (C[1] = //@ts-ignore
            (...I) => s(h) && s(h)(...I))
          }, "Try again", 8, xt)
        ])) : B("", !0),
        u("div", Ct, [
          s(v) && !s(r) ? (d(), f("button", {
            key: 0,
            type: "button",
            disabled: s(p),
            onClick: C[2] || (C[2] = //@ts-ignore
            (...I) => s(h) && s(h)(...I))
          }, m(s(p) ? "Loading…" : "Load more"), 9, Et)) : B("", !0),
          u("button", {
            type: "button",
            disabled: s(w),
            onClick: C[3] || (C[3] = //@ts-ignore
            (...I) => s(L) && s(L)(...I))
          }, " Clear all ", 8, Ut)
        ])
      ], 64))
    ], 8, ut));
  }
}), qo = /* @__PURE__ */ X(Nt, [["__scopeId", "data-v-c786fca6"]]), Mt = ["aria-label"], Ft = { class: "aloha-post-card__header" }, Bt = { class: "aloha-post-card__author" }, Lt = ["datetime"], Rt = {
  key: 0,
  class: "aloha-post-card__warning"
}, St = { class: "aloha-post-card__content" }, qt = {
  key: 1,
  class: "aloha-post-card__content"
}, Vt = {
  key: 2,
  class: "aloha-post-card__poll"
}, Ot = {
  key: 3,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, Dt = ["src", "alt"], Gt = /* @__PURE__ */ z({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(a) {
    const e = a, t = P(() => o(e.post.published_at));
    function o(n) {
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
      var l;
      return d(), f("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${a.post.author_id}`
      }, [
        u("header", Ft, [
          u("span", Bt, "@" + m(a.post.author_id), 1),
          u("time", {
            class: "aloha-post-card__time",
            datetime: a.post.published_at
          }, m(t.value), 9, Lt)
        ]),
        a.post.content_warning ? (d(), f("details", Rt, [
          u("summary", null, "Content warning: " + m(a.post.content_warning), 1),
          u("p", St, m(a.post.content), 1)
        ])) : (d(), f("p", qt, m(a.post.content), 1)),
        a.post.poll ? (d(), f("fieldset", Vt, [
          u("legend", null, m(a.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
          u("ul", null, [
            (d(!0), f(O, null, j(a.post.poll.options, (c, p) => (d(), f("li", { key: p }, [
              D(m(c.title) + " ", 1),
              u("span", null, "(" + m(c.votes_count) + " votes)", 1)
            ]))), 128))
          ])
        ])) : B("", !0),
        (l = a.post.attachments) != null && l.length ? (d(), f("ul", Ot, [
          (d(!0), f(O, null, j(a.post.attachments, (c) => (d(), f("li", {
            key: c.id
          }, [
            u("img", {
              src: c.thumbnail_url ?? c.url,
              alt: c.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, Dt)
          ]))), 128))
        ])) : B("", !0)
      ], 8, Mt);
    };
  }
}), be = /* @__PURE__ */ X(Gt, [["__scopeId", "data-v-01db5440"]]), Ht = ["aria-busy"], jt = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, Wt = {
  key: 1,
  class: "aloha-composer__status"
}, zt = ["href"], Xt = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, Jt = ["for"], Kt = ["id", "aria-invalid", "aria-describedby"], Qt = ["id"], Yt = { class: "aloha-composer__toggle" }, Zt = {
  key: 0,
  class: "aloha-composer__field"
}, eo = ["for"], to = ["id", "aria-invalid"], oo = { class: "aloha-composer__count" }, ao = { class: "aloha-composer__field" }, no = ["for"], so = ["id"], io = { class: "aloha-composer__field" }, lo = ["for"], ro = ["id"], co = ["value"], uo = {
  key: 1,
  class: "aloha-composer__error",
  role: "alert"
}, fo = {
  key: 2,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, ho = ["disabled"];
let po = 0;
const _o = /* @__PURE__ */ z({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    defaultVisibility: { default: "public" }
  },
  emits: ["created"],
  setup(a, { emit: e }) {
    const t = a, o = e, n = se(), i = Oe(), { submitting: l, error: c, submit: p, resetError: w } = De(), r = `aloha-composer-${++po}`, v = k(null), h = k(""), _ = k(""), g = k(!1), L = k(
      t.defaultVisibility === "direct" ? "public" : t.defaultVisibility
    ), q = k("everyone"), V = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], A = k(!1), U = P(() => Array.from(h.value).length), $ = P(() => Array.from(_.value).length), b = P(() => U.value > Z), S = P(() => $.value > ee), C = P(() => !i.isEnabled("posts")), I = P(() => {
      switch (i.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), N = P(() => v.value === !0 && !C.value && h.value.trim() !== "" && !b.value && !S.value && !l.value), ge = P(() => c.value instanceof y ? c.value.fields : {}), we = P(() => n.loginUrl(Te()));
    ne(async () => {
      try {
        v.value = await n.currentUser() !== null;
      } catch {
        v.value = !1;
      }
    });
    async function $e() {
      if (A.value = !1, w(), !N.value)
        return;
      const ie = await p({
        content: h.value,
        visibility: L.value,
        contentWarning: g.value ? _.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: q.value === "everyone" ? null : q.value
      });
      ie !== null && (h.value = "", _.value = "", g.value = !1, A.value = !0, o("created", ie));
    }
    function Te() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (ie, F) => (d(), f("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(l)
    }, [
      v.value === null ? (d(), f("p", jt, " Checking your session… ")) : v.value === !1 ? (d(), f("p", Wt, [
        u("a", { href: we.value }, "Sign in to post", 8, zt)
      ])) : C.value ? (d(), f("p", Xt, " Posting is not available on this instance. " + m(I.value), 1)) : (d(), f("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: Pe($e, ["prevent"])
      }, [
        u("label", {
          for: `${r}-content`,
          class: "aloha-composer__label"
        }, "What's new?", 8, Jt),
        J(u("textarea", {
          id: `${r}-content`,
          "onUpdate:modelValue": F[0] || (F[0] = (M) => h.value = M),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": b.value,
          "aria-describedby": `${r}-count`
        }, null, 8, Kt), [
          [fe, h.value]
        ]),
        u("p", {
          id: `${r}-count`,
          class: xe(["aloha-composer__count", { "aloha-composer__count--over": b.value }])
        }, m(U.value) + " / " + m(s(Z)), 11, Qt),
        u("label", Yt, [
          J(u("input", {
            "onUpdate:modelValue": F[1] || (F[1] = (M) => g.value = M),
            type: "checkbox"
          }, null, 512), [
            [Ce, g.value]
          ]),
          F[5] || (F[5] = D(" Content warning ", -1))
        ]),
        g.value ? (d(), f("div", Zt, [
          u("label", {
            for: `${r}-warning`
          }, "Content warning", 8, eo),
          J(u("input", {
            id: `${r}-warning`,
            "onUpdate:modelValue": F[2] || (F[2] = (M) => _.value = M),
            type: "text",
            "aria-invalid": S.value
          }, null, 8, to), [
            [fe, _.value]
          ]),
          u("p", oo, m($.value) + " / " + m(s(ee)), 1)
        ])) : B("", !0),
        u("div", ao, [
          u("label", {
            for: `${r}-visibility`
          }, "Visibility", 8, no),
          J(u("select", {
            id: `${r}-visibility`,
            "onUpdate:modelValue": F[3] || (F[3] = (M) => L.value = M)
          }, [...F[6] || (F[6] = [
            u("option", { value: "public" }, "Public", -1),
            u("option", { value: "unlisted" }, "Unlisted", -1),
            u("option", { value: "followers" }, "Followers only", -1)
          ])], 8, so), [
            [he, L.value]
          ])
        ]),
        u("div", io, [
          u("label", {
            for: `${r}-reply-policy`
          }, "Who can reply", 8, lo),
          J(u("select", {
            id: `${r}-reply-policy`,
            "onUpdate:modelValue": F[4] || (F[4] = (M) => q.value = M)
          }, [
            (d(), f(O, null, j(V, (M) => u("option", {
              key: M.value,
              value: M.value
            }, m(M.label), 9, co)), 64))
          ], 8, ro), [
            [he, q.value]
          ])
        ]),
        s(c) ? (d(), f("p", uo, [
          D(m(s(c).message) + " ", 1),
          (d(!0), f(O, null, j(ge.value, (M, ue) => (d(), f("span", {
            key: ue,
            class: "aloha-composer__field-error"
          }, m(ue) + ": " + m(M), 1))), 128))
        ])) : B("", !0),
        A.value ? (d(), f("p", fo, " Posted. ")) : B("", !0),
        u("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !N.value
        }, m(s(l) ? "Posting…" : "Post"), 9, ho)
      ], 32))
    ], 8, Ht));
  }
}), Vo = /* @__PURE__ */ X(_o, [["__scopeId", "data-v-866188ef"]]), vo = ["aria-busy"], mo = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, yo = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, bo = ["disabled"], go = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, wo = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, $o = ["disabled"], To = /* @__PURE__ */ z({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(a) {
    const e = a, t = je(P(() => e.postId)), { post: o, loading: n, error: i, reload: l } = t;
    return (c, p) => (d(), f("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(n)
    }, [
      s(n) && s(o) === null ? (d(), f("p", mo, " Loading post… ")) : s(i) && s(o) === null ? (d(), f("div", yo, [
        u("p", null, m(s(i).message), 1),
        u("button", {
          type: "button",
          disabled: s(n),
          onClick: p[0] || (p[0] = //@ts-ignore
          (...w) => s(l) && s(l)(...w))
        }, "Try again", 8, bo)
      ])) : s(o) === null ? (d(), f("p", go, " Post not found. ")) : (d(), f(O, { key: 3 }, [
        _e(be, { post: s(o) }, null, 8, ["post"]),
        s(i) ? (d(), f("p", wo, [
          D(m(s(i).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: s(n),
            onClick: p[1] || (p[1] = //@ts-ignore
            (...w) => s(l) && s(l)(...w))
          }, "Try again", 8, $o)
        ])) : B("", !0)
      ], 64))
    ], 8, vo));
  }
}), Oo = /* @__PURE__ */ X(To, [["__scopeId", "data-v-9fcf3b73"]]), Io = ["aria-label", "aria-busy"], ko = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Ao = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Po = ["disabled"], xo = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Co = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Eo = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Uo = ["disabled"], No = ["disabled"], Mo = /* @__PURE__ */ z({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(a) {
    const e = a, t = P(() => {
      var h;
      return ((h = e.tag) == null ? void 0 : h.trim().replace(/^#/, "")) ?? "";
    }), o = P(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), n = P(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), i = P(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: l, loading: c, error: p, hasMore: w, loadMore: r, reload: v } = ze(e.limit, e.tag);
    return (h, _) => (d(), f("section", {
      class: "aloha-timeline",
      "aria-label": o.value,
      "aria-busy": s(c)
    }, [
      s(c) && s(l).length === 0 ? (d(), f("p", ko, m(n.value), 1)) : s(p) && s(l).length === 0 ? (d(), f("div", Ao, [
        u("p", null, m(s(p).message), 1),
        u("button", {
          type: "button",
          disabled: s(c),
          onClick: _[0] || (_[0] = //@ts-ignore
          (...g) => s(v) && s(v)(...g))
        }, "Try again", 8, Po)
      ])) : s(l).length === 0 ? (d(), f("p", xo, m(i.value), 1)) : (d(), f(O, { key: 3 }, [
        u("ul", Co, [
          (d(!0), f(O, null, j(s(l), (g) => (d(), f("li", {
            key: g.id
          }, [
            _e(be, { post: g }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(p) ? (d(), f("p", Eo, [
          D(m(s(p).message) + " ", 1),
          u("button", {
            type: "button",
            disabled: s(c),
            onClick: _[1] || (_[1] = //@ts-ignore
            (...g) => s(r) && s(r)(...g))
          }, "Try again", 8, Uo)
        ])) : B("", !0),
        s(w) && !s(p) ? (d(), f("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(c),
          onClick: _[2] || (_[2] = //@ts-ignore
          (...g) => s(r) && s(r)(...g))
        }, m(s(c) ? "Loading…" : "Load more"), 9, No)) : B("", !0)
      ], 64))
    ], 8, Io));
  }
}), Do = /* @__PURE__ */ X(Mo, [["__scopeId", "data-v-af39db1b"]]);
class Go {
  constructor(e = {}) {
    R(this, "apiBase");
    R(this, "contractVersion");
    R(this, "calls", []);
    R(this, "loginUrls", []);
    R(this, "navigations", []);
    R(this, "logoutCalls", 0);
    R(this, "user");
    R(this, "capabilitiesValue");
    R(this, "responses");
    this.apiBase = e.apiBase ?? "/api/v1", this.contractVersion = e.contractVersion ?? H, this.user = e.user ?? null, this.capabilitiesValue = e.capabilities ?? { media: !1, atproto: !1 }, this.responses = { ...e.responses ?? {} };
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
    const o = this.responses[Fo(e)] ?? this.responses[`${e.method} ${e.path}`];
    if (o === void 0)
      throw new Error(`FakeHostBridge has no response for ${e.method} ${e.path}.`);
    const n = typeof o == "function" ? await o(e) : o;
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
function Fo(a) {
  const e = a.query === void 0 ? "" : new URLSearchParams(
    Object.entries(a.query).sort(([t], [o]) => t.localeCompare(o))
  ).toString();
  return `${a.method} ${a.path}${e === "" ? "" : `?${e}`}`;
}
export {
  So as ActorHeader,
  Ee as CORE_API_VERSION,
  ye as CoreApi,
  Be as DEFAULT_NOTIFICATION_LIMIT,
  Fe as DEFAULT_TIMELINE_LIMIT,
  Go as FakeHostBridge,
  H as HOST_BRIDGE_CONTRACT_VERSION,
  ee as MAX_CONTENT_WARNING_LENGTH,
  Le as MAX_NOTIFICATION_LIMIT,
  Z as MAX_POST_LENGTH,
  me as MAX_TIMELINE_LIMIT,
  qo as NotificationList,
  be as PostCard,
  Vo as PostComposer,
  Oo as PostDetail,
  Do as PublicTimeline,
  le as UI_VERSION,
  y as UiApiError,
  K as UiTransportError,
  Me as assertHostBridgeCompatible,
  E as coreRoutes,
  Ro as createAlohaUi,
  Fo as fakeRequestKey,
  ve as hostBridgeKey,
  ce as isUiFailure,
  re as normalizeNotificationLimit,
  te as normalizeTimelineLimit,
  qe as useActorProfile,
  Oe as useCapabilities,
  De as useComposer,
  Q as useCoreApi,
  se as useHostBridge,
  Ge as useNotifications,
  je as usePostDetail,
  ze as usePublicTimeline
};
