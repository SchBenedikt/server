var Ae = Object.defineProperty;
var Ce = (o, e, t) => e in o ? Ae(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var M = (o, e, t) => Ce(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as Ie, ref as $, shallowRef as D, watch as ne, onBeforeUnmount as te, onMounted as oe, toValue as ce, defineComponent as G, computed as T, openBlock as d, createElementBlock as f, unref as s, createElementVNode as n, toDisplayString as m, Fragment as L, createCommentVNode as F, createTextVNode as R, renderList as B, withModifiers as Ee, withDirectives as z, vModelText as ue, normalizeClass as Pe, vModelCheckbox as Ue, vModelSelect as de, createVNode as he } from "vue";
const ie = "0.8.0", Ne = "v1", O = 1, Fe = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Me = ["media", "atproto"];
function qe(o) {
  if (typeof o.apiBase != "string" || o.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${ie} implements contract ${O}.`
    );
  for (const a of Fe)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${ie} implements contract ${O}.`
      );
  const e = o.contractVersion === void 0 ? O : o.contractVersion;
  if (!Number.isInteger(e) || e !== O)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${ie} (contract ${O}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Me)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const _e = Symbol("alohasocial.host-bridge");
function Vo(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return qe(o.bridge), {
    install(e) {
      e.provide(_e, o.bridge);
    }
  };
}
function ae() {
  const o = Ie(_e);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const C = `/api/${Ne}`, I = {
  publicTimeline: `${C}/timelines/public`,
  hashtagTimelinePattern: `${C}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${C}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${C}/posts`,
  postPattern: `${C}/posts/{id}`,
  post: (o) => `${C}/posts/${encodeURIComponent(o)}`,
  accountPattern: `${C}/accounts/{id}`,
  account: (o) => `${C}/accounts/${encodeURIComponent(o)}`,
  accountFollowPattern: `${C}/accounts/{id}/follow`,
  accountFollow: (o) => `${C}/accounts/${encodeURIComponent(o)}/follow`,
  notifications: `${C}/notifications`,
  notificationDismissPattern: `${C}/notifications/{id}/dismiss`,
  notificationDismiss: (o) => `${C}/notifications/${encodeURIComponent(o)}/dismiss`,
  notificationsClear: `${C}/notifications/clear`,
  notificationsUnreadCount: `${C}/notifications/unread_count`,
  capabilities: `${C}/capabilities`,
  atprotoFeeds: `${C}/atproto/feeds`,
  atprotoFeedSuggested: `${C}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${C}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${C}/atproto/feed-generators`
};
class y extends Error {
  constructor(t, a, i, l = {}) {
    super(i);
    M(this, "status");
    M(this, "code");
    M(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = l;
  }
}
class X extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function le(o) {
  return o instanceof y || o instanceof X;
}
const Le = 20, ve = 40, Re = 20, Se = 40, Z = 5e3, ee = 200;
function me(o) {
  return o === void 0 || !Number.isFinite(o) ? Le : Math.min(ve, Math.max(1, Math.trunc(o)));
}
function ye(o) {
  return o === void 0 || !Number.isFinite(o) ? Re : Math.min(Se, Math.max(1, Math.trunc(o)));
}
class be {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimeline(e = {}) {
    return this.timeline(I.publicTimeline, e);
  }
  async hashtagTimeline(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new y(400, "invalid_tag", "A hashtag is required.");
    return this.timeline(I.hashtagTimeline(a), t);
  }
  async getPost(e) {
    if (e === "")
      throw new y(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: I.post(e)
    });
    if (!w(t) || !w(t.post))
      throw new y(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: I.account(e)
    });
    if (!w(t) || !w(t.account))
      throw new y(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: I.accountFollow(e)
    });
    return fe(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: I.accountFollow(e)
    });
    return fe(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(ye(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before);
    const a = await this.request({
      method: "GET",
      path: I.notifications,
      query: t
    });
    if (!w(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new y(502, "invalid_response", "The notification response is incomplete.");
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new y(400, "invalid_notification_id", "A notification id is required.");
    await this.request({
      method: "POST",
      path: I.notificationDismiss(e)
    });
  }
  async clearNotifications() {
    const e = await this.request({
      method: "POST",
      path: I.notificationsClear
    });
    if (!w(e) || typeof e.cleared != "number")
      throw new y(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: I.notificationsUnreadCount
    });
    if (!w(e) || typeof e.count != "number")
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
      path: I.capabilities
    });
    if (!w(e) || !w(e.capabilities) || !w(e.viewer))
      throw new y(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !w(a))
      throw new y(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [r, u] of Object.entries(a)) {
      if (!w(u) || typeof u.enabled != "boolean")
        throw new y(502, "invalid_response", `The capability "${r}" is malformed.`);
      i[r] = {
        enabled: u.enabled,
        reason: typeof u.reason == "string" ? u.reason : null
      };
    }
    const l = e.viewer;
    if (typeof l.authenticated != "boolean" || !Array.isArray(l.scopes))
      throw new y(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: l.authenticated,
        scopes: l.scopes.filter((r) => typeof r == "string")
      }
    };
  }
  async createPost(e) {
    var u;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new y(400, "invalid_post", "A post needs text.");
    if (a > Z)
      throw new y(
        400,
        "invalid_post",
        `A post may be at most ${Z} characters long.`
      );
    const i = ((u = e.contentWarning) == null ? void 0 : u.trim()) ?? "";
    if (Array.from(i).length > ee)
      throw new y(
        400,
        "invalid_post",
        `A content warning may be at most ${ee} characters long.`
      );
    const l = {
      content: e.content,
      visibility: e.visibility ?? "public"
    };
    i !== "" && (l.content_warning = i), e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId !== "" && (l.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (l.reply_policy = e.replyPolicy);
    const r = await this.request({
      method: "POST",
      path: I.posts,
      body: l
    });
    if (!w(r) || !w(r.post))
      throw new y(502, "invalid_response", "The post response has no post object.");
    return r.post;
  }
  /**
   * Saved feed subscriptions for the linked AT identity. Passing
   * `accountDid` scopes the list to that identity; omitting it returns
   * every linked identity's feeds so a host can group them.
   */
  async atprotoFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: I.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!w(t) || !Array.isArray(t.feeds))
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
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "POST",
      path: I.atprotoFeeds,
      body: a
    });
    if (!w(i) || !w(i.feed))
      throw new y(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new y(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t), await this.request({
      method: "DELETE",
      path: I.atprotoFeeds,
      query: a
    });
  }
  async atprotoSuggestedFeeds(e) {
    const t = await this.request({
      method: "GET",
      path: I.atprotoFeedSuggested,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!w(t) || !Array.isArray(t.feeds))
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
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(ve, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: I.atprotoFeedTimeline,
      query: a
    });
    if (!w(i) || !Array.isArray(i.feed))
      throw new y(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: i.feed,
      cursor: typeof i.cursor == "string" ? i.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new y(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const i = await this.request({
      method: "GET",
      path: I.atprotoFeedGenerator,
      query: a
    });
    if (!w(i) || !w(i.feed))
      throw new y(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timeline(e, t) {
    const a = {
      limit: String(me(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (a.before = t.before);
    const i = await this.request({
      method: "GET",
      path: e,
      query: a
    });
    if (!i || !Array.isArray(i.posts))
      throw new y(502, "invalid_response", "The timeline response has no posts array.");
    return i.posts;
  }
  async request(e) {
    let t;
    try {
      t = await this.bridge.request(e);
    } catch {
      throw new X();
    }
    if (t.status < 200 || t.status >= 300)
      throw Ve(t);
    if (t.body === "")
      return;
    let a;
    try {
      a = JSON.parse(t.body);
    } catch {
      throw new y(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function fe(o) {
  if (!w(o) || !w(o.relationship))
    throw new y(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new y(502, "invalid_response", "The relationship response is incomplete.");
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
    return new y(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = w(e) && w(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, l = w(t == null ? void 0 : t.fields) ? xe(t.fields) : {};
  return new y(o.status, a, i, l);
}
function xe(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function w(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function J() {
  return new be(ae());
}
function V(o) {
  return le(o) ? o : new X();
}
function Oe(o) {
  const e = J(), t = $(null), a = $(!0), i = $(!1), l = D(null);
  let r = 0, u = !1;
  async function h() {
    var p;
    const c = o.value.trim(), v = ++r;
    if (l.value = null, c === "") {
      t.value = null, a.value = !1, l.value = new y(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((p = t.value) == null ? void 0 : p.id) !== c && (t.value = null);
    try {
      const _ = await e.getAccount(c);
      !u && v === r && (t.value = _);
    } catch (_) {
      !u && v === r && (l.value = V(_));
    } finally {
      !u && v === r && (a.value = !1);
    }
  }
  async function g() {
    var v;
    const c = t.value;
    if (!(c === null || c.relationship === null || i.value)) {
      i.value = !0, l.value = null;
      try {
        const p = c.relationship.following ? await e.unfollowAccount(c.id) : await e.followAccount(c.id);
        ((v = t.value) == null ? void 0 : v.id) === c.id && (t.value = { ...t.value, relationship: p });
      } catch (p) {
        l.value = V(p);
      } finally {
        i.value = !1;
      }
    }
  }
  return ne(o, () => void h(), { immediate: !0 }), te(() => {
    u = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: l,
    toggleFollow: g,
    reload: h
  };
}
const Y = /* @__PURE__ */ new WeakMap();
function Be(o, e = !1) {
  let t = Y.get(o);
  return (t === void 0 || e) && (t = new be(o).capabilities(), Y.set(o, t), t.catch(() => {
    Y.get(o) === t && Y.delete(o);
  })), t;
}
function De() {
  const o = ae(), e = $(null), t = $(null), a = $(!1), i = D(null);
  let l = !1;
  async function r(c) {
    a.value = !0, i.value = null;
    try {
      const v = await Be(o, c);
      e.value = v.capabilities, t.value = v.viewer;
    } catch (v) {
      i.value = V(v);
    } finally {
      a.value = !1;
    }
  }
  function u() {
    l || (l = !0, r(!1));
  }
  return u(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: i,
    isEnabled: (c) => {
      var p;
      const v = e.value;
      return v === null ? !0 : ((p = v.features[c]) == null ? void 0 : p.enabled) === !0;
    },
    reason: (c) => {
      const v = e.value;
      if (v === null)
        return null;
      const p = v.features[c];
      return p === void 0 ? "not_configured" : p.reason;
    },
    reload: () => r(!0)
  };
}
function Ge() {
  const o = J(), e = $(!1), t = D(null);
  async function a(i) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(i);
    } catch (l) {
      return t.value = V(l), null;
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
function He(o, e) {
  const t = J(), a = ye(o), i = $([]), l = $(0), r = $(!0), u = $(!1), h = D(null), g = $(!1);
  let c = !1, v = !1;
  async function p(k) {
    var x;
    if (k) {
      if (v && r.value)
        return;
      v = !0;
    } else if (r.value || !g.value)
      return;
    const U = k || (x = i.value.at(-1)) == null ? void 0 : x.id;
    if (!k && U === void 0) {
      g.value = !1;
      return;
    }
    r.value = !0, h.value = null;
    try {
      const q = await t.notifications(
        U === void 0 ? { limit: a } : { limit: a, before: U }
      );
      if (c)
        return;
      i.value = k ? q.notifications : We(i.value, q.notifications), l.value = q.unreadCount, g.value = q.notifications.length === a;
    } catch (q) {
      c || (h.value = V(q));
    } finally {
      c || (r.value = !1);
    }
  }
  async function _(k) {
    if (!u.value) {
      u.value = !0, h.value = null;
      try {
        if (await t.dismissNotification(k), c)
          return;
        i.value = i.value.filter((U) => U.id !== k), l.value = Math.max(0, l.value - 1);
      } catch (U) {
        c || (h.value = V(U));
      } finally {
        u.value = !1;
      }
    }
  }
  async function b() {
    if (!u.value) {
      u.value = !0, h.value = null;
      try {
        if (await t.clearNotifications(), c)
          return;
        i.value = [], l.value = 0, g.value = !1;
      } catch (k) {
        c || (h.value = V(k));
      } finally {
        u.value = !1;
      }
    }
  }
  return e === void 0 ? oe(() => {
    p(!0);
  }) : ne(e, (k) => {
    k && !v && p(!0);
  }, { immediate: !0 }), te(() => {
    c = !0;
  }), {
    notifications: i,
    unreadCount: l,
    loading: r,
    mutating: u,
    error: h,
    hasMore: g,
    loadMore: () => p(!1),
    reload: () => p(!0),
    dismiss: _,
    clear: b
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
function je(o) {
  const e = J(), t = $(null), a = $(!0), i = D(null);
  let l = !1, r = 0;
  async function u() {
    const h = ++r, g = ce(o);
    a.value = !0, i.value = null, t.value = null;
    try {
      const c = await e.getPost(g);
      if (l || h !== r)
        return;
      t.value = c;
    } catch (c) {
      !l && h === r && (i.value = ze(c));
    } finally {
      !l && h === r && (a.value = !1);
    }
  }
  return ne(() => ce(o), () => {
    u();
  }, { immediate: !0 }), te(() => {
    l = !0, r++;
  }), {
    post: t,
    loading: a,
    error: i,
    reload: u
  };
}
function ze(o) {
  return le(o) ? o : new X();
}
function Xe(o, e) {
  const t = J(), a = me(o), i = $([]), l = $(!0), r = D(null), u = $(!1);
  let h = !1, g = !1;
  async function c(v) {
    if (v) {
      if (g && l.value)
        return;
      g = !0;
    } else if (l.value || !u.value)
      return;
    const p = v ? void 0 : pe(i.value);
    if (!v && p === void 0) {
      u.value = !1;
      return;
    }
    l.value = !0, r.value = null;
    try {
      const _ = p === void 0 ? { limit: a } : { limit: a, before: p }, b = e === void 0 || e.trim() === "" ? await t.publicTimeline(_) : await t.hashtagTimeline(e, _);
      if (h)
        return;
      i.value = v ? b : Je(i.value, b);
      const k = pe(i.value);
      u.value = b.length === a && k !== void 0 && k !== p;
    } catch (_) {
      h || (r.value = Ke(_));
    } finally {
      h || (l.value = !1);
    }
  }
  return oe(() => {
    c(!0);
  }), te(() => {
    h = !0;
  }), {
    posts: i,
    loading: l,
    error: r,
    hasMore: u,
    loadMore: () => c(!1),
    reload: () => c(!0)
  };
}
function pe(o) {
  var e;
  return (e = o.at(-1)) == null ? void 0 : e.published_at;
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
  return le(o) ? o : new X();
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
}, st = { class: "aloha-actor__identity" }, it = { class: "aloha-actor__name" }, nt = { class: "aloha-actor__handle" }, lt = ["disabled", "aria-pressed"], rt = { class: "aloha-actor__counts" }, ct = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, ut = /* @__PURE__ */ G({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = T(() => e.accountId), { account: a, loading: i, busy: l, error: r, toggleFollow: u, reload: h } = Oe(t), g = T(() => {
      var _, b;
      const p = ((b = (_ = a.value) == null ? void 0 : _.display_name) == null ? void 0 : b.trim()) ?? "";
      return p === "" ? "?" : Array.from(p).slice(0, 2).join("").toUpperCase();
    }), c = T(() => {
      var p;
      return ((p = a.value) == null ? void 0 : p.relationship) != null;
    }), v = T(() => {
      var p, _;
      return ((_ = (p = a.value) == null ? void 0 : p.relationship) == null ? void 0 : _.following) === !0;
    });
    return (p, _) => (d(), f("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (d(), f("p", Ye, " Loading profile… ")) : s(r) && s(a) === null ? (d(), f("div", Ze, [
        n("p", null, m(s(r).message), 1),
        n("button", {
          type: "button",
          disabled: s(i),
          onClick: _[0] || (_[0] = //@ts-ignore
          (...b) => s(h) && s(h)(...b))
        }, "Try again", 8, et)
      ])) : s(a) === null ? (d(), f("p", tt, " Account not found. ")) : (d(), f(L, { key: 3 }, [
        n("header", ot, [
          n("span", at, m(g.value), 1),
          n("div", st, [
            n("h2", it, m(s(a).display_name), 1),
            n("p", nt, "@" + m(s(a).handle), 1)
          ]),
          c.value ? (d(), f("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(l),
            "aria-pressed": v.value,
            onClick: _[1] || (_[1] = //@ts-ignore
            (...b) => s(u) && s(u)(...b))
          }, m(v.value ? "Unfollow" : "Follow"), 9, lt)) : F("", !0)
        ]),
        n("p", rt, [
          n("span", null, [
            n("strong", null, m(s(a).followers_count), 1),
            _[2] || (_[2] = R(" followers", -1))
          ]),
          n("span", null, [
            n("strong", null, m(s(a).following_count), 1),
            _[3] || (_[3] = R(" following", -1))
          ])
        ]),
        s(r) ? (d(), f("p", ct, m(s(r).message), 1)) : F("", !0)
      ], 64))
    ], 8, Qe));
  }
}), H = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, xo = /* @__PURE__ */ H(ut, [["__scopeId", "data-v-f529dfce"]]), dt = ["aria-busy"], ft = { class: "aloha-notifications__header" }, pt = {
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
}, $t = { class: "aloha-notifications__text" }, Tt = ["onClick"], kt = ["datetime"], At = { class: "aloha-notifications__actions" }, Ct = ["onClick"], It = ["disabled", "aria-label", "onClick"], Et = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Pt = ["disabled"], Ut = { class: "aloha-notifications__footer" }, Nt = ["disabled"], Ft = ["disabled"], Mt = /* @__PURE__ */ G({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = ae(), i = $(null), l = T(() => i.value === !0), {
      notifications: r,
      unreadCount: u,
      loading: h,
      mutating: g,
      error: c,
      hasMore: v,
      loadMore: p,
      reload: _,
      dismiss: b,
      clear: k
    } = He(20, l), U = T(() => a.loginUrl(W())), x = T(() => i.value === !1 || c.value instanceof y && c.value.status === 401), q = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    oe(async () => {
      try {
        i.value = await a.currentUser() !== null;
      } catch {
        i.value = !1;
      }
    });
    function K(S) {
      return q[S.type];
    }
    function Q(S) {
      const E = new Date(S);
      return Number.isNaN(E.getTime()) ? S : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(E);
    }
    function W() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (S, E) => (d(), f("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(h)
    }, [
      n("header", ft, [
        E[4] || (E[4] = n("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (d(), f("span", pt, m(s(u)) + " unread ", 1)) : F("", !0)
      ]),
      i.value === null ? (d(), f("p", ht, " Checking your session… ")) : x.value ? (d(), f("p", _t, [
        n("a", { href: U.value }, "Sign in to see notifications", 8, vt)
      ])) : s(h) && s(r).length === 0 ? (d(), f("p", mt, " Loading notifications… ")) : s(c) && s(r).length === 0 ? (d(), f("div", yt, [
        n("p", null, m(s(c).message), 1),
        n("button", {
          type: "button",
          disabled: s(h),
          onClick: E[0] || (E[0] = //@ts-ignore
          (...A) => s(_) && s(_)(...A))
        }, "Try again", 8, bt)
      ])) : s(r).length === 0 ? (d(), f("p", gt, " No notifications yet. ")) : (d(), f(L, { key: 5 }, [
        n("ul", wt, [
          (d(!0), f(L, null, B(s(r), (A) => (d(), f("li", {
            key: A.id,
            class: "aloha-notifications__item"
          }, [
            n("p", $t, [
              n("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (j) => t("open-actor", A.actor_id)
              }, " @" + m(A.actor_id), 9, Tt),
              R(" " + m(K(A)), 1)
            ]),
            n("time", {
              class: "aloha-notifications__time",
              datetime: A.created_at
            }, m(Q(A.created_at)), 9, kt),
            n("div", At, [
              A.post_id ? (d(), f("button", {
                key: 0,
                type: "button",
                onClick: (j) => t("open-post", A.post_id)
              }, " View post ", 8, Ct)) : F("", !0),
              n("button", {
                type: "button",
                disabled: s(g),
                "aria-label": `Dismiss notification from ${A.actor_id}`,
                onClick: (j) => s(b)(A.id)
              }, " Dismiss ", 8, It)
            ])
          ]))), 128))
        ]),
        s(c) ? (d(), f("p", Et, [
          R(m(s(c).message) + " ", 1),
          n("button", {
            type: "button",
            disabled: s(h),
            onClick: E[1] || (E[1] = //@ts-ignore
            (...A) => s(p) && s(p)(...A))
          }, "Try again", 8, Pt)
        ])) : F("", !0),
        n("div", Ut, [
          s(v) && !s(c) ? (d(), f("button", {
            key: 0,
            type: "button",
            disabled: s(h),
            onClick: E[2] || (E[2] = //@ts-ignore
            (...A) => s(p) && s(p)(...A))
          }, m(s(h) ? "Loading…" : "Load more"), 9, Nt)) : F("", !0),
          n("button", {
            type: "button",
            disabled: s(g),
            onClick: E[3] || (E[3] = //@ts-ignore
            (...A) => s(k) && s(k)(...A))
          }, " Clear all ", 8, Ft)
        ])
      ], 64))
    ], 8, dt));
  }
}), Oo = /* @__PURE__ */ H(Mt, [["__scopeId", "data-v-0a02883c"]]), qt = ["aria-label"], Lt = { class: "aloha-post-card__header" }, Rt = { class: "aloha-post-card__author" }, St = ["datetime"], Vt = {
  key: 0,
  class: "aloha-post-card__warning"
}, xt = { class: "aloha-post-card__content" }, Ot = {
  key: 1,
  class: "aloha-post-card__content"
}, Bt = {
  key: 2,
  class: "aloha-post-card__poll"
}, Dt = {
  key: 3,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, Gt = ["src", "alt"], Ht = /* @__PURE__ */ G({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = T(() => a(e.post.published_at));
    function a(i) {
      const l = new Date(i);
      return Number.isNaN(l.getTime()) ? i : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(l);
    }
    return (i, l) => {
      var r;
      return d(), f("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        n("header", Lt, [
          n("span", Rt, "@" + m(o.post.author_id), 1),
          n("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, m(t.value), 9, St)
        ]),
        o.post.content_warning ? (d(), f("details", Vt, [
          n("summary", null, "Content warning: " + m(o.post.content_warning), 1),
          n("p", xt, m(o.post.content), 1)
        ])) : (d(), f("p", Ot, m(o.post.content), 1)),
        o.post.poll ? (d(), f("fieldset", Bt, [
          n("legend", null, m(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
          n("ul", null, [
            (d(!0), f(L, null, B(o.post.poll.options, (u, h) => (d(), f("li", { key: h }, [
              R(m(u.title) + " ", 1),
              n("span", null, "(" + m(u.votes_count) + " votes)", 1)
            ]))), 128))
          ])
        ])) : F("", !0),
        (r = o.post.attachments) != null && r.length ? (d(), f("ul", Dt, [
          (d(!0), f(L, null, B(o.post.attachments, (u) => (d(), f("li", {
            key: u.id
          }, [
            n("img", {
              src: u.thumbnail_url ?? u.url,
              alt: u.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, Gt)
          ]))), 128))
        ])) : F("", !0)
      ], 8, qt);
    };
  }
}), ge = /* @__PURE__ */ H(Ht, [["__scopeId", "data-v-4c582831"]]), Wt = ["aria-busy"], jt = {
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
}, to = ["for"], oo = ["id", "aria-invalid"], ao = { class: "aloha-composer__count" }, so = { class: "aloha-composer__field" }, io = ["for"], no = ["id"], lo = { class: "aloha-composer__field" }, ro = ["for"], co = ["id"], uo = ["value"], fo = {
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
const vo = /* @__PURE__ */ G({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    defaultVisibility: { default: "public" }
  },
  emits: ["created"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = ae(), l = De(), { submitting: r, error: u, submit: h, resetError: g } = Ge(), c = `aloha-composer-${++_o}`, v = $(null), p = $(""), _ = $(""), b = $(!1), k = $(
      t.defaultVisibility === "direct" ? "public" : t.defaultVisibility
    ), U = $("everyone"), x = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], q = $(!1), K = T(() => Array.from(p.value).length), Q = T(() => Array.from(_.value).length), W = T(() => K.value > Z), S = T(() => Q.value > ee), E = T(() => !l.isEnabled("posts")), A = T(() => {
      switch (l.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), j = T(() => v.value === !0 && !E.value && p.value.trim() !== "" && !W.value && !S.value && !r.value), we = T(() => u.value instanceof y ? u.value.fields : {}), $e = T(() => i.loginUrl(ke()));
    oe(async () => {
      try {
        v.value = await i.currentUser() !== null;
      } catch {
        v.value = !1;
      }
    });
    async function Te() {
      if (q.value = !1, g(), !j.value)
        return;
      const se = await h({
        content: p.value,
        visibility: k.value,
        contentWarning: b.value ? _.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: U.value === "everyone" ? null : U.value
      });
      se !== null && (p.value = "", _.value = "", b.value = !1, q.value = !0, a("created", se));
    }
    function ke() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (se, N) => (d(), f("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(r)
    }, [
      v.value === null ? (d(), f("p", jt, " Checking your session… ")) : v.value === !1 ? (d(), f("p", zt, [
        n("a", { href: $e.value }, "Sign in to post", 8, Xt)
      ])) : E.value ? (d(), f("p", Jt, " Posting is not available on this instance. " + m(A.value), 1)) : (d(), f("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: Ee(Te, ["prevent"])
      }, [
        n("label", {
          for: `${c}-content`,
          class: "aloha-composer__label"
        }, "What's new?", 8, Kt),
        z(n("textarea", {
          id: `${c}-content`,
          "onUpdate:modelValue": N[0] || (N[0] = (P) => p.value = P),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": W.value,
          "aria-describedby": `${c}-count`
        }, null, 8, Qt), [
          [ue, p.value]
        ]),
        n("p", {
          id: `${c}-count`,
          class: Pe(["aloha-composer__count", { "aloha-composer__count--over": W.value }])
        }, m(K.value) + " / " + m(s(Z)), 11, Yt),
        n("label", Zt, [
          z(n("input", {
            "onUpdate:modelValue": N[1] || (N[1] = (P) => b.value = P),
            type: "checkbox"
          }, null, 512), [
            [Ue, b.value]
          ]),
          N[5] || (N[5] = R(" Content warning ", -1))
        ]),
        b.value ? (d(), f("div", eo, [
          n("label", {
            for: `${c}-warning`
          }, "Content warning", 8, to),
          z(n("input", {
            id: `${c}-warning`,
            "onUpdate:modelValue": N[2] || (N[2] = (P) => _.value = P),
            type: "text",
            "aria-invalid": S.value
          }, null, 8, oo), [
            [ue, _.value]
          ]),
          n("p", ao, m(Q.value) + " / " + m(s(ee)), 1)
        ])) : F("", !0),
        n("div", so, [
          n("label", {
            for: `${c}-visibility`
          }, "Visibility", 8, io),
          z(n("select", {
            id: `${c}-visibility`,
            "onUpdate:modelValue": N[3] || (N[3] = (P) => k.value = P)
          }, [...N[6] || (N[6] = [
            n("option", { value: "public" }, "Public", -1),
            n("option", { value: "unlisted" }, "Unlisted", -1),
            n("option", { value: "followers" }, "Followers only", -1)
          ])], 8, no), [
            [de, k.value]
          ])
        ]),
        n("div", lo, [
          n("label", {
            for: `${c}-reply-policy`
          }, "Who can reply", 8, ro),
          z(n("select", {
            id: `${c}-reply-policy`,
            "onUpdate:modelValue": N[4] || (N[4] = (P) => U.value = P)
          }, [
            (d(), f(L, null, B(x, (P) => n("option", {
              key: P.value,
              value: P.value
            }, m(P.label), 9, uo)), 64))
          ], 8, co), [
            [de, U.value]
          ])
        ]),
        s(u) ? (d(), f("p", fo, [
          R(m(s(u).message) + " ", 1),
          (d(!0), f(L, null, B(we.value, (P, re) => (d(), f("span", {
            key: re,
            class: "aloha-composer__field-error"
          }, m(re) + ": " + m(P), 1))), 128))
        ])) : F("", !0),
        q.value ? (d(), f("p", po, " Posted. ")) : F("", !0),
        n("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !j.value
        }, m(s(r) ? "Posting…" : "Post"), 9, ho)
      ], 32))
    ], 8, Wt));
  }
}), Bo = /* @__PURE__ */ H(vo, [["__scopeId", "data-v-bade1e38"]]), mo = ["aria-busy"], yo = {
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
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, To = ["disabled"], ko = /* @__PURE__ */ G({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = je(T(() => e.postId)), { post: a, loading: i, error: l, reload: r } = t;
    return (u, h) => (d(), f("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (d(), f("p", yo, " Loading post… ")) : s(l) && s(a) === null ? (d(), f("div", bo, [
        n("p", null, m(s(l).message), 1),
        n("button", {
          type: "button",
          disabled: s(i),
          onClick: h[0] || (h[0] = //@ts-ignore
          (...g) => s(r) && s(r)(...g))
        }, "Try again", 8, go)
      ])) : s(a) === null ? (d(), f("p", wo, " Post not found. ")) : (d(), f(L, { key: 3 }, [
        he(ge, { post: s(a) }, null, 8, ["post"]),
        s(l) ? (d(), f("p", $o, [
          R(m(s(l).message) + " ", 1),
          n("button", {
            type: "button",
            disabled: s(i),
            onClick: h[1] || (h[1] = //@ts-ignore
            (...g) => s(r) && s(r)(...g))
          }, "Try again", 8, To)
        ])) : F("", !0)
      ], 64))
    ], 8, mo));
  }
}), Do = /* @__PURE__ */ H(ko, [["__scopeId", "data-v-4a8b69ef"]]), Ao = ["aria-label", "aria-busy"], Co = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Io = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Eo = ["disabled"], Po = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Uo = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, No = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Fo = ["disabled"], Mo = ["disabled"], qo = /* @__PURE__ */ G({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = T(() => {
      var p;
      return ((p = e.tag) == null ? void 0 : p.trim().replace(/^#/, "")) ?? "";
    }), a = T(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = T(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), l = T(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: r, loading: u, error: h, hasMore: g, loadMore: c, reload: v } = Xe(e.limit, e.tag);
    return (p, _) => (d(), f("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(u)
    }, [
      s(u) && s(r).length === 0 ? (d(), f("p", Co, m(i.value), 1)) : s(h) && s(r).length === 0 ? (d(), f("div", Io, [
        n("p", null, m(s(h).message), 1),
        n("button", {
          type: "button",
          disabled: s(u),
          onClick: _[0] || (_[0] = //@ts-ignore
          (...b) => s(v) && s(v)(...b))
        }, "Try again", 8, Eo)
      ])) : s(r).length === 0 ? (d(), f("p", Po, m(l.value), 1)) : (d(), f(L, { key: 3 }, [
        n("ul", Uo, [
          (d(!0), f(L, null, B(s(r), (b) => (d(), f("li", {
            key: b.id
          }, [
            he(ge, { post: b }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(h) ? (d(), f("p", No, [
          R(m(s(h).message) + " ", 1),
          n("button", {
            type: "button",
            disabled: s(u),
            onClick: _[1] || (_[1] = //@ts-ignore
            (...b) => s(c) && s(c)(...b))
          }, "Try again", 8, Fo)
        ])) : F("", !0),
        s(g) && !s(h) ? (d(), f("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(u),
          onClick: _[2] || (_[2] = //@ts-ignore
          (...b) => s(c) && s(c)(...b))
        }, m(s(u) ? "Loading…" : "Load more"), 9, Mo)) : F("", !0)
      ], 64))
    ], 8, Ao));
  }
}), Go = /* @__PURE__ */ H(qo, [["__scopeId", "data-v-9e35c466"]]);
class Ho {
  constructor(e = {}) {
    M(this, "apiBase");
    M(this, "contractVersion");
    M(this, "calls", []);
    M(this, "loginUrls", []);
    M(this, "navigations", []);
    M(this, "logoutCalls", 0);
    M(this, "user");
    M(this, "capabilitiesValue");
    M(this, "responses");
    this.apiBase = e.apiBase ?? "/api/v1", this.contractVersion = e.contractVersion ?? O, this.user = e.user ?? null, this.capabilitiesValue = e.capabilities ?? { media: !1, atproto: !1 }, this.responses = { ...e.responses ?? {} };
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
    const a = this.responses[Lo(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function Lo(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  xo as ActorHeader,
  Ne as CORE_API_VERSION,
  be as CoreApi,
  Re as DEFAULT_NOTIFICATION_LIMIT,
  Le as DEFAULT_TIMELINE_LIMIT,
  Ho as FakeHostBridge,
  O as HOST_BRIDGE_CONTRACT_VERSION,
  ee as MAX_CONTENT_WARNING_LENGTH,
  Se as MAX_NOTIFICATION_LIMIT,
  Z as MAX_POST_LENGTH,
  ve as MAX_TIMELINE_LIMIT,
  Oo as NotificationList,
  ge as PostCard,
  Bo as PostComposer,
  Do as PostDetail,
  Go as PublicTimeline,
  ie as UI_VERSION,
  y as UiApiError,
  X as UiTransportError,
  qe as assertHostBridgeCompatible,
  I as coreRoutes,
  Vo as createAlohaUi,
  Lo as fakeRequestKey,
  _e as hostBridgeKey,
  le as isUiFailure,
  ye as normalizeNotificationLimit,
  me as normalizeTimelineLimit,
  Oe as useActorProfile,
  De as useCapabilities,
  Ge as useComposer,
  J as useCoreApi,
  ae as useHostBridge,
  He as useNotifications,
  je as usePostDetail,
  Xe as usePublicTimeline
};
