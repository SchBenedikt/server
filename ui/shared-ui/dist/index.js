var xe = Object.defineProperty;
var Ce = (o, e, t) => e in o ? xe(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var D = (o, e, t) => Ce(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as Ee, ref as P, shallowRef as W, watch as ne, onBeforeUnmount as ie, onMounted as le, toValue as ce, defineComponent as K, computed as R, openBlock as l, createElementBlock as c, unref as s, createElementVNode as d, toDisplayString as b, Fragment as q, createCommentVNode as E, createTextVNode as V, renderList as z, normalizeStyle as Me, withModifiers as Ne, withDirectives as X, vModelText as ue, normalizeClass as Ue, vModelCheckbox as Be, vModelSelect as ye, createVNode as we, createBlock as be } from "vue";
const de = "0.8.0", Le = "v1", J = 1, Fe = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Se = ["media", "atproto"];
function qe(o) {
  if (typeof o.apiBase != "string" || o.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${de} implements contract ${J}.`
    );
  for (const a of Fe)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${de} implements contract ${J}.`
      );
  const e = o.contractVersion === void 0 ? J : o.contractVersion;
  if (!Number.isInteger(e) || e !== J)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${de} (contract ${J}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Se)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const $e = Symbol("alohasocial.host-bridge");
function ra(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return qe(o.bridge), {
    install(e) {
      e.provide($e, o.bridge);
    }
  };
}
function re() {
  const o = Ee($e);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const M = `/api/${Le}`, F = {
  publicTimeline: `${M}/timelines/public`,
  hashtagTimelinePattern: `${M}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${M}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${M}/posts`,
  postPattern: `${M}/posts/{id}`,
  post: (o) => `${M}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${M}/posts/{id}/replies`,
  postReplies: (o) => `${M}/posts/${encodeURIComponent(o)}/replies`,
  accountPattern: `${M}/accounts/{id}`,
  account: (o) => `${M}/accounts/${encodeURIComponent(o)}`,
  accountFollowPattern: `${M}/accounts/{id}/follow`,
  accountFollow: (o) => `${M}/accounts/${encodeURIComponent(o)}/follow`,
  notifications: `${M}/notifications`,
  notificationDismissPattern: `${M}/notifications/{id}/dismiss`,
  notificationDismiss: (o) => `${M}/notifications/${encodeURIComponent(o)}/dismiss`,
  notificationsClear: `${M}/notifications/clear`,
  notificationsUnreadCount: `${M}/notifications/unread_count`,
  capabilities: `${M}/capabilities`,
  atprotoFeeds: `${M}/atproto/feeds`,
  atprotoFeedSuggested: `${M}/atproto/feeds/suggested`,
  atprotoFeedTimeline: `${M}/atproto/feeds/timeline`,
  atprotoFeedGenerator: `${M}/atproto/feed-generators`
};
class w extends Error {
  constructor(t, a, i, r = {}) {
    super(i);
    D(this, "status");
    D(this, "code");
    D(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = r;
  }
}
class Y extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function he(o) {
  return o instanceof w || o instanceof Y;
}
const De = 20, Te = 40, Ve = 20, Oe = 40, oe = 5e3, ae = 200;
function se(o) {
  return o === void 0 || !Number.isFinite(o) ? De : Math.min(Te, Math.max(1, Math.trunc(o)));
}
function pe(o) {
  return o === void 0 || !Number.isFinite(o) ? Ve : Math.min(Oe, Math.max(1, Math.trunc(o)));
}
class ke {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimelinePage(e = {}) {
    return this.timelinePage(F.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new w(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(F.hashtagTimeline(a), t);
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
    return this.timelinePage(F.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new w(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: F.post(e)
    });
    if (!C(t) || !C(t.post))
      throw new w(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: F.account(e)
    });
    if (!C(t) || !C(t.account))
      throw new w(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: F.accountFollow(e)
    });
    return me(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: F.accountFollow(e)
    });
    return me(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(pe(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before), e.beforeId !== void 0 && e.beforeId !== "" && (t.before_id = e.beforeId);
    const a = await this.request({
      method: "GET",
      path: F.notifications,
      query: t
    });
    if (!C(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new w(502, "invalid_response", "The notification response is incomplete.");
    const i = typeof a.has_more == "boolean", r = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, p = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: i ? a.has_more : a.notifications.length === pe(e.limit),
      nextBefore: r,
      nextBeforeId: p ?? r
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_notification_id", "A notification id is required.");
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
    if (!C(e) || typeof e.cleared != "number")
      throw new w(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: F.notificationsUnreadCount
    });
    if (!C(e) || typeof e.count != "number")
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
      path: F.capabilities
    });
    if (!C(e) || !C(e.capabilities) || !C(e.viewer))
      throw new w(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !C(a))
      throw new w(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [p, u] of Object.entries(a)) {
      if (!C(u) || typeof u.enabled != "boolean")
        throw new w(502, "invalid_response", `The capability "${p}" is malformed.`);
      i[p] = {
        enabled: u.enabled,
        reason: typeof u.reason == "string" ? u.reason : null
      };
    }
    const r = e.viewer;
    if (typeof r.authenticated != "boolean" || !Array.isArray(r.scopes))
      throw new w(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: r.authenticated,
        scopes: r.scopes.filter((p) => typeof p == "string")
      }
    };
  }
  async createPost(e) {
    var n;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new w(400, "invalid_post", "A post needs text.");
    if (a > oe)
      throw new w(
        400,
        "invalid_post",
        `A post may be at most ${oe} characters long.`
      );
    const i = ((n = e.contentWarning) == null ? void 0 : n.trim()) ?? "";
    if (Array.from(i).length > ae)
      throw new w(
        400,
        "invalid_post",
        `A content warning may be at most ${ae} characters long.`
      );
    const r = e.visibility ?? "public", p = [...new Set(
      (e.recipientIds ?? []).map((h) => h.trim()).filter((h) => h !== "")
    )];
    if (p.length > 0 && r !== "direct")
      throw new w(
        400,
        "invalid_post",
        "Recipients are only used by direct posts.",
        { recipient_ids: "Recipients are only used by direct posts." }
      );
    const u = e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId.trim() !== "";
    if (r === "direct" && p.length === 0 && !u)
      throw new w(
        400,
        "invalid_post",
        "A direct post needs at least one local recipient.",
        { recipient_ids: "A direct post needs at least one local recipient." }
      );
    const f = {
      content: e.content,
      visibility: r
    };
    i !== "" && (f.content_warning = i), u && (f.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (f.reply_policy = e.replyPolicy), r === "direct" && p.length > 0 && (f.recipient_ids = p);
    const m = await this.request({
      method: "POST",
      path: F.posts,
      body: f
    });
    if (!C(m) || !C(m.post))
      throw new w(502, "invalid_response", "The post response has no post object.");
    return m.post;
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
    if (!C(t) || !Array.isArray(t.feeds))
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
      path: F.atprotoFeeds,
      body: a
    });
    if (!C(i) || !C(i.feed))
      throw new w(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new w(400, "invalid_feed", "A feed must be an at:// URI.");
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
    if (!C(t) || !Array.isArray(t.feeds))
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
    t.limit !== void 0 && (a.limit = String(Math.min(Te, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: F.atprotoFeedTimeline,
      query: a
    });
    if (!C(i) || !Array.isArray(i.feed))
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
      path: F.atprotoFeedGenerator,
      query: a
    });
    if (!C(i) || !C(i.feed))
      throw new w(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var h, _;
    const i = {
      limit: String(se(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (i.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (i.before_id = t.beforeId);
    const r = await this.request({
      method: "GET",
      path: e,
      query: i
    }), p = r == null ? void 0 : r[a];
    if (!r || !Array.isArray(p))
      throw new w(502, "invalid_response", "The timeline response has no posts array.");
    const u = p, f = typeof r.next_before == "string" && r.next_before !== "" ? r.next_before : null, m = typeof r.next_before_id == "string" && r.next_before_id !== "" ? r.next_before_id : null, n = typeof r.has_more == "boolean";
    return {
      posts: u,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: n ? r.has_more : u.length === se(t.limit),
      nextBefore: f ?? (n ? null : ((h = u.at(-1)) == null ? void 0 : h.published_at) ?? null),
      nextBeforeId: m ?? (n ? null : ((_ = u.at(-1)) == null ? void 0 : _.id) ?? null)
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
      throw new Y();
    }
    if (t.status < 200 || t.status >= 300)
      throw Ge(t);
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
function me(o) {
  if (!C(o) || !C(o.relationship))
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
function Ge(o) {
  let e;
  try {
    e = JSON.parse(o.body);
  } catch {
    return new w(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = C(e) && C(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, r = C(t == null ? void 0 : t.fields) ? He(t.fields) : {};
  return new w(o.status, a, i, r);
}
function He(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function C(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Z() {
  return new ke(re());
}
function j(o) {
  return he(o) ? o : new Y();
}
function je(o) {
  const e = Z(), t = P(null), a = P(!0), i = P(!1), r = W(null);
  let p = 0, u = !1;
  async function f() {
    var _;
    const n = o.value.trim(), h = ++p;
    if (r.value = null, n === "") {
      t.value = null, a.value = !1, r.value = new w(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((_ = t.value) == null ? void 0 : _.id) !== n && (t.value = null);
    try {
      const y = await e.getAccount(n);
      !u && h === p && (t.value = y);
    } catch (y) {
      !u && h === p && (r.value = j(y));
    } finally {
      !u && h === p && (a.value = !1);
    }
  }
  async function m() {
    var _, y;
    const n = t.value;
    if (n === null || n.relationship === null || i.value)
      return;
    const h = p;
    i.value = !0, r.value = null;
    try {
      const v = n.relationship.following ? await e.unfollowAccount(n.id) : await e.followAccount(n.id);
      !u && h === p && ((_ = t.value) == null ? void 0 : _.id) === n.id && (t.value = { ...t.value, relationship: v });
    } catch (v) {
      !u && h === p && ((y = t.value) == null ? void 0 : y.id) === n.id && (r.value = j(v));
    } finally {
      !u && h === p && (i.value = !1);
    }
  }
  return ne(o, () => void f(), { immediate: !0 }), ie(() => {
    u = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: r,
    toggleFollow: m,
    reload: f
  };
}
const te = /* @__PURE__ */ new WeakMap();
function We(o, e = !1) {
  let t = te.get(o);
  return (t === void 0 || e) && (t = new ke(o).capabilities(), te.set(o, t), t.catch(() => {
    te.get(o) === t && te.delete(o);
  })), t;
}
function ze() {
  const o = re(), e = P(null), t = P(null), a = P(!1), i = W(null);
  let r = !1;
  async function p(n) {
    a.value = !0, i.value = null;
    try {
      const h = await We(o, n);
      e.value = h.capabilities, t.value = h.viewer;
    } catch (h) {
      i.value = j(h);
    } finally {
      a.value = !1;
    }
  }
  function u() {
    r || (r = !0, p(!1));
  }
  return u(), {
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
    reload: () => p(!0)
  };
}
function Xe() {
  const o = Z(), e = P(!1), t = W(null);
  async function a(i) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(i);
    } catch (r) {
      return t.value = j(r), null;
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
function Je(o, e) {
  const t = Z(), a = pe(o), i = P([]), r = P(0), p = P(!0), u = P(!1), f = W(null), m = P(!1);
  let n = !1, h = !1, _ = 0, y = null;
  function v() {
    _++, i.value = [], r.value = 0, m.value = !1, f.value = null, y = null, h = !1, p.value = !0;
  }
  async function $(A) {
    if (A)
      _++, h = !0;
    else if (p.value || !m.value)
      return;
    const N = _, I = A ? null : y;
    if (!A && (I === null || I.before === null && I.beforeId === null)) {
      m.value = !1;
      return;
    }
    p.value = !0, f.value = null;
    try {
      const T = await t.notifications(
        I === null ? { limit: a } : {
          limit: a,
          ...I.before !== null ? { before: I.before } : {},
          ...I.beforeId !== null ? { beforeId: I.beforeId } : {}
        }
      );
      if (n || N !== _)
        return;
      i.value = A ? T.notifications : Ke(i.value, T.notifications), r.value = T.unreadCount, y = { before: T.nextBefore, beforeId: T.nextBeforeId }, m.value = T.hasMore && (T.nextBefore !== null || T.nextBeforeId !== null) && (T.nextBefore !== (I == null ? void 0 : I.before) || T.nextBeforeId !== (I == null ? void 0 : I.beforeId));
    } catch (T) {
      !n && N === _ && (f.value = j(T));
    } finally {
      !n && N === _ && (p.value = !1);
    }
  }
  async function g(A) {
    if (u.value)
      return;
    _++;
    const N = _;
    u.value = !0, f.value = null;
    try {
      if (await t.dismissNotification(A), n || _ !== N)
        return;
      const I = i.value.some((T) => T.id === A);
      i.value = i.value.filter((T) => T.id !== A), I && (r.value = Math.max(0, r.value - 1));
    } catch (I) {
      !n && _ === N && (f.value = j(I));
    } finally {
      u.value = !1;
    }
  }
  async function k() {
    if (!u.value) {
      _++, u.value = !0, f.value = null;
      try {
        if (await t.clearNotifications(), n)
          return;
        i.value = [], r.value = 0, m.value = !1, y = null;
      } catch (A) {
        n || (f.value = j(A));
      } finally {
        u.value = !1;
      }
    }
  }
  return e === void 0 ? le(() => {
    $(!0);
  }) : ne(e, (A) => {
    A ? $(!0) : h && v();
  }, { immediate: !0 }), ie(() => {
    n = !0, _++;
  }), {
    notifications: i,
    unreadCount: r,
    loading: p,
    mutating: u,
    error: f,
    hasMore: m,
    loadMore: () => $(!1),
    reload: () => $(!0),
    dismiss: g,
    clear: k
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
  const e = Z(), t = P(null), a = P(!0), i = W(null), r = P([]), p = P(!0), u = W(null), f = P(!1);
  let m = !1, n = 0, h = 0, _ = null, y = null;
  async function v(g) {
    const k = ++h, A = ce(o);
    p.value = !0, u.value = null, g || (r.value = [], f.value = !1, _ = null, y = null);
    try {
      const N = g ? {
        ..._ !== null ? { before: _ } : {},
        ...y !== null ? { beforeId: y } : {}
      } : {}, I = await e.getPostRepliesPage(A, N);
      if (m || k !== h)
        return;
      r.value = g ? [...r.value, ...I.posts] : I.posts, f.value = I.hasMore, _ = I.nextBefore, y = I.nextBeforeId;
    } catch (N) {
      !m && k === h && (u.value = ge(N));
    } finally {
      !m && k === h && (p.value = !1);
    }
  }
  async function $() {
    const g = ++n, k = ce(o);
    a.value = !0, i.value = null, t.value = null, v(!1);
    try {
      const A = await e.getPost(k);
      if (m || g !== n)
        return;
      t.value = A;
    } catch (A) {
      !m && g === n && (i.value = ge(A));
    } finally {
      !m && g === n && (a.value = !1);
    }
  }
  return ne(() => ce(o), () => {
    $();
  }, { immediate: !0 }), ie(() => {
    m = !0, n++, h++;
  }), {
    post: t,
    loading: a,
    error: i,
    replies: r,
    repliesLoading: p,
    repliesError: u,
    hasMoreReplies: f,
    reload: $,
    reloadReplies: () => v(!1),
    loadMoreReplies: () => v(!0)
  };
}
function ge(o) {
  return he(o) ? o : new Y();
}
function Ye(o, e) {
  const t = Z(), a = typeof o == "object" && o !== null && "value" in o ? o : null, i = a === null ? se(o) : null, r = typeof e == "object" && e !== null && "value" in e ? e : null, p = r === null ? (e == null ? void 0 : e.trim()) ?? "" : "", u = P([]), f = P(!0), m = W(null), n = P(!1);
  let h = !1, _ = !1, y = 0, v = null;
  function $() {
    return a === null ? i : se(a.value);
  }
  function g() {
    return r === null ? p : (r.value ?? "").trim().replace(/^#/, "");
  }
  async function k(N) {
    if (N)
      y++, _ = !0;
    else if (f.value || !n.value)
      return;
    const I = y, T = N ? null : v;
    if (!N && (T === null || T.before === null && T.beforeId === null)) {
      n.value = !1;
      return;
    }
    f.value = !0, m.value = null;
    const O = $(), G = g();
    try {
      const B = T === null ? { limit: O } : {
        limit: O,
        ...T.before !== null ? { before: T.before } : {},
        ...T.beforeId !== null ? { beforeId: T.beforeId } : {}
      }, x = G === "" ? await t.publicTimelinePage(B) : await t.hashtagTimelinePage(G, B);
      if (h || I !== y)
        return;
      u.value = N ? x.posts : Ze(u.value, x.posts), v = {
        before: x.nextBefore,
        beforeId: x.nextBeforeId
      }, n.value = x.hasMore && (x.nextBefore !== null || x.nextBeforeId !== null) && (x.nextBefore !== (T == null ? void 0 : T.before) || x.nextBeforeId !== (T == null ? void 0 : T.beforeId));
    } catch (B) {
      !h && I === y && (m.value = et(B));
    } finally {
      !h && I === y && (f.value = !1);
    }
  }
  le(() => {
    k(!0);
  });
  const A = [];
  return r !== null && A.push(r), a !== null && A.push(a), A.length > 0 && ne(A, () => {
    _ && (u.value = [], v = null, n.value = !1, m.value = null, k(!0));
  }), ie(() => {
    h = !0, y++;
  }), {
    posts: u,
    loading: f,
    error: m,
    hasMore: n,
    loadMore: () => k(!1),
    reload: () => k(!0)
  };
}
function Ze(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function et(o) {
  return he(o) ? o : new Y();
}
const tt = ["aria-busy"], ot = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, at = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, st = ["disabled"], nt = {
  key: 2,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, it = { class: "aloha-actor__header" }, lt = {
  class: "aloha-actor__avatar",
  "aria-hidden": "true"
}, rt = { class: "aloha-actor__identity" }, ct = { class: "aloha-actor__name" }, ut = { class: "aloha-actor__handle" }, dt = ["disabled", "aria-pressed"], pt = { class: "aloha-actor__counts" }, ft = {
  key: 0,
  class: "aloha-actor__state"
}, ht = {
  key: 1,
  class: "aloha-actor__state"
}, _t = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, vt = /* @__PURE__ */ K({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = R(() => e.accountId), { account: a, loading: i, busy: r, error: p, toggleFollow: u, reload: f } = je(t), m = R(() => {
      var $, g;
      const v = ((g = ($ = a.value) == null ? void 0 : $.display_name) == null ? void 0 : g.trim()) ?? "";
      return v === "" ? "?" : Array.from(v).slice(0, 2).join("").toUpperCase();
    }), n = R(() => {
      var v, $;
      return (($ = (v = a.value) == null ? void 0 : v.relationship) == null ? void 0 : $.blocking) === !0;
    }), h = R(() => {
      var v, $;
      return (($ = (v = a.value) == null ? void 0 : v.relationship) == null ? void 0 : $.muting) === !0;
    }), _ = R(() => {
      var v;
      return ((v = a.value) == null ? void 0 : v.relationship) != null && !n.value;
    }), y = R(() => {
      var v, $;
      return (($ = (v = a.value) == null ? void 0 : v.relationship) == null ? void 0 : $.following) === !0;
    });
    return (v, $) => (l(), c("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), c("p", ot, " Loading profile… ")) : s(p) && s(a) === null ? (l(), c("div", at, [
        d("p", null, b(s(p).message), 1),
        d("button", {
          type: "button",
          disabled: s(i),
          onClick: $[0] || ($[0] = //@ts-ignore
          (...g) => s(f) && s(f)(...g))
        }, "Try again", 8, st)
      ])) : s(a) === null ? (l(), c("p", nt, " Account not found. ")) : (l(), c(q, { key: 3 }, [
        d("header", it, [
          d("span", lt, b(m.value), 1),
          d("div", rt, [
            d("h2", ct, b(s(a).display_name), 1),
            d("p", ut, "@" + b(s(a).handle), 1)
          ]),
          _.value ? (l(), c("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(r),
            "aria-pressed": y.value,
            onClick: $[1] || ($[1] = //@ts-ignore
            (...g) => s(u) && s(u)(...g))
          }, b(y.value ? "Unfollow" : "Follow"), 9, dt)) : E("", !0)
        ]),
        d("p", pt, [
          d("span", null, [
            d("strong", null, b(s(a).followers_count), 1),
            $[2] || ($[2] = V(" followers", -1))
          ]),
          d("span", null, [
            d("strong", null, b(s(a).following_count), 1),
            $[3] || ($[3] = V(" following", -1))
          ]),
          n.value ? (l(), c("span", ft, "Blocked")) : h.value ? (l(), c("span", ht, "Muted")) : E("", !0)
        ]),
        s(p) ? (l(), c("p", _t, b(s(p).message), 1)) : E("", !0)
      ], 64))
    ], 8, tt));
  }
}), Q = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, ca = /* @__PURE__ */ Q(vt, [["__scopeId", "data-v-b933c7e9"]]), yt = ["aria-busy"], bt = { class: "aloha-notifications__header" }, mt = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, gt = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, wt = {
  key: 1,
  class: "aloha-notifications__status"
}, $t = ["href"], Tt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, kt = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, It = ["disabled"], Pt = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Rt = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, At = { class: "aloha-notifications__text" }, xt = ["onClick"], Ct = ["datetime"], Et = { class: "aloha-notifications__actions" }, Mt = ["onClick"], Nt = ["disabled", "aria-label", "onClick"], Ut = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Bt = ["disabled"], Lt = { class: "aloha-notifications__footer" }, Ft = ["disabled"], St = ["disabled"], qt = /* @__PURE__ */ K({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = re(), i = P(null), r = R(() => i.value === !0), {
      notifications: p,
      unreadCount: u,
      loading: f,
      mutating: m,
      error: n,
      hasMore: h,
      loadMore: _,
      reload: y,
      dismiss: v,
      clear: $
    } = Je(20, r), g = R(() => a.loginUrl(G())), k = R(() => i.value === !1 || n.value instanceof w && n.value.status === 401), A = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    le(async () => {
      try {
        i.value = await a.currentUser() !== null;
      } catch {
        i.value = !1;
      }
    });
    function N(B) {
      return A[B.type];
    }
    async function I(B) {
      B.post_id !== null && (await v(B.id), t("open-post", B.post_id));
    }
    async function T(B) {
      await v(B.id), t("open-actor", B.actor_id);
    }
    function O(B) {
      const x = new Date(B);
      return Number.isNaN(x.getTime()) ? B : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(x);
    }
    function G() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (B, x) => (l(), c("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(f)
    }, [
      d("header", bt, [
        x[4] || (x[4] = d("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (l(), c("span", mt, b(s(u)) + " unread ", 1)) : E("", !0)
      ]),
      i.value === null ? (l(), c("p", gt, " Checking your session… ")) : k.value ? (l(), c("p", wt, [
        d("a", { href: g.value }, "Sign in to see notifications", 8, $t)
      ])) : s(f) && s(p).length === 0 ? (l(), c("p", Tt, " Loading notifications… ")) : s(n) && s(p).length === 0 ? (l(), c("div", kt, [
        d("p", null, b(s(n).message), 1),
        d("button", {
          type: "button",
          disabled: s(f),
          onClick: x[0] || (x[0] = //@ts-ignore
          (...U) => s(y) && s(y)(...U))
        }, "Try again", 8, It)
      ])) : s(p).length === 0 ? (l(), c("p", Pt, " No notifications yet. ")) : (l(), c(q, { key: 5 }, [
        d("ul", Rt, [
          (l(!0), c(q, null, z(s(p), (U) => (l(), c("li", {
            key: U.id,
            class: "aloha-notifications__item"
          }, [
            d("p", At, [
              d("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (ee) => T(U)
              }, " @" + b(U.actor_id), 9, xt),
              V(" " + b(N(U)), 1)
            ]),
            d("time", {
              class: "aloha-notifications__time",
              datetime: U.created_at
            }, b(O(U.created_at)), 9, Ct),
            d("div", Et, [
              U.post_id ? (l(), c("button", {
                key: 0,
                type: "button",
                onClick: (ee) => I(U)
              }, " View post ", 8, Mt)) : E("", !0),
              d("button", {
                type: "button",
                disabled: s(m),
                "aria-label": `Dismiss notification from ${U.actor_id}`,
                onClick: (ee) => s(v)(U.id)
              }, " Dismiss ", 8, Nt)
            ])
          ]))), 128))
        ]),
        s(n) ? (l(), c("p", Ut, [
          V(b(s(n).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(f),
            onClick: x[1] || (x[1] = //@ts-ignore
            (...U) => s(_) && s(_)(...U))
          }, "Try again", 8, Bt)
        ])) : E("", !0),
        d("div", Lt, [
          s(h) && !s(n) ? (l(), c("button", {
            key: 0,
            type: "button",
            disabled: s(f),
            onClick: x[2] || (x[2] = //@ts-ignore
            (...U) => s(_) && s(_)(...U))
          }, b(s(f) ? "Loading…" : "Load more"), 9, Ft)) : E("", !0),
          d("button", {
            type: "button",
            disabled: s(m),
            onClick: x[3] || (x[3] = //@ts-ignore
            (...U) => s($) && s($)(...U))
          }, " Clear all ", 8, St)
        ])
      ], 64))
    ], 8, yt));
  }
}), ua = /* @__PURE__ */ Q(qt, [["__scopeId", "data-v-5c1ebb69"]]), Dt = ["aria-label"], Vt = { class: "aloha-post-card__header" }, Ot = { class: "aloha-post-card__author" }, Gt = ["datetime"], Ht = {
  key: 0,
  class: "aloha-post-card__warning"
}, jt = { class: "aloha-post-card__content" }, Wt = {
  key: 1,
  class: "aloha-post-card__content"
}, zt = {
  key: 2,
  class: "aloha-post-card__poll"
}, Xt = { key: 0 }, Jt = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, Kt = {
  key: 3,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, Qt = ["src", "poster", "aria-label"], Yt = ["src", "aria-label"], Zt = ["src", "alt"], eo = /* @__PURE__ */ K({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = R(() => p(e.post.published_at)), a = R(() => {
      const u = e.post.poll;
      if (!u)
        return !1;
      const f = new Date(u.expires_at).getTime();
      return !Number.isNaN(f) && f <= Date.now();
    }), i = R(() => {
      const u = e.post.poll;
      return u != null && (!u.hide_totals || a.value);
    });
    function r(u) {
      const f = e.post.poll;
      return !f || f.votes_count <= 0 ? 0 : Math.round(u / f.votes_count * 100);
    }
    function p(u) {
      const f = new Date(u);
      return Number.isNaN(f.getTime()) ? u : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(f);
    }
    return (u, f) => {
      var m;
      return l(), c("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        d("header", Vt, [
          d("span", Ot, "@" + b(o.post.author_id), 1),
          d("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, b(t.value), 9, Gt)
        ]),
        o.post.content_warning ? (l(), c("details", Ht, [
          d("summary", null, "Content warning: " + b(o.post.content_warning), 1),
          d("p", jt, b(o.post.content), 1)
        ])) : (l(), c("p", Wt, b(o.post.content), 1)),
        o.post.poll ? (l(), c("fieldset", zt, [
          d("legend", null, [
            V(b(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            a.value ? (l(), c("span", Xt, " (ended)")) : E("", !0)
          ]),
          d("ul", null, [
            (l(!0), c(q, null, z(o.post.poll.options, (n, h) => (l(), c("li", { key: h }, [
              V(b(n.title) + " ", 1),
              i.value ? (l(), c(q, { key: 0 }, [
                d("span", null, "(" + b(n.votes_count) + " votes, " + b(r(n.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (l(), c("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: Me({ width: `${r(n.votes_count)}%` })
                }, null, 4)) : E("", !0)
              ], 64)) : E("", !0)
            ]))), 128))
          ]),
          i.value ? (l(), c("p", Jt, b(o.post.poll.votes_count) + " votes · " + b(o.post.poll.voters_count) + " voters ", 1)) : E("", !0)
        ])) : E("", !0),
        (m = o.post.attachments) != null && m.length ? (l(), c("ul", Kt, [
          (l(!0), c(q, null, z(o.post.attachments, (n) => (l(), c("li", {
            key: n.id
          }, [
            n.media_type === "video" ? (l(), c("video", {
              key: 0,
              src: n.url,
              poster: n.thumbnail_url ?? void 0,
              "aria-label": n.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, Qt)) : n.media_type === "audio" ? (l(), c("audio", {
              key: 1,
              src: n.url,
              "aria-label": n.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, Yt)) : (l(), c("img", {
              key: 2,
              src: n.thumbnail_url ?? n.url,
              alt: n.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, Zt))
          ]))), 128))
        ])) : E("", !0)
      ], 8, Dt);
    };
  }
}), fe = /* @__PURE__ */ Q(eo, [["__scopeId", "data-v-d5eef3ce"]]), to = ["aria-busy"], oo = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, ao = {
  key: 1,
  class: "aloha-composer__status"
}, so = ["href"], no = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, io = {
  key: 0,
  class: "aloha-composer__reply-context"
}, lo = ["for"], ro = ["id", "aria-invalid", "aria-describedby"], co = ["id"], uo = { class: "aloha-composer__toggle" }, po = {
  key: 1,
  class: "aloha-composer__field"
}, fo = ["for"], ho = ["id", "aria-invalid"], _o = { class: "aloha-composer__count" }, vo = { class: "aloha-composer__field" }, yo = ["for"], bo = ["id"], mo = {
  key: 2,
  class: "aloha-composer__field"
}, go = ["for"], wo = ["id", "aria-invalid", "aria-describedby"], $o = ["id"], To = { class: "aloha-composer__field" }, ko = ["for"], Io = ["id"], Po = ["value"], Ro = {
  key: 3,
  class: "aloha-composer__error",
  role: "alert"
}, Ao = {
  key: 4,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, xo = ["disabled"];
let Co = 0;
const Eo = /* @__PURE__ */ K({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    defaultVisibility: { default: "public" },
    defaultRecipientIds: { default: () => [] }
  },
  emits: ["created", "cancelReply"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = re(), r = ze(), { submitting: p, error: u, submit: f, resetError: m } = Xe(), n = `aloha-composer-${++Co}`, h = P(null), _ = P(""), y = P(""), v = P(!1), $ = P(t.defaultVisibility), g = P(t.defaultRecipientIds.join(", ")), k = P("everyone"), A = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], N = P(!1), I = R(() => Array.from(_.value).length), T = R(() => Array.from(y.value).length), O = R(() => I.value > oe), G = R(() => T.value > ae), B = R(() => [...new Set(
      g.value.split(/[\s,;]+/).map((H) => H.trim()).filter((H) => H !== "")
    )]), x = R(() => $.value === "direct" && B.value.length === 0 && t.inReplyToId === null), U = R(() => !r.isEnabled("posts")), ee = R(() => {
      switch (r.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), _e = R(() => h.value === !0 && !U.value && _.value.trim() !== "" && !O.value && !G.value && !x.value && !p.value), Ie = R(() => u.value instanceof w ? u.value.fields : {}), Pe = R(() => i.loginUrl(Ae()));
    le(async () => {
      try {
        h.value = await i.currentUser() !== null;
      } catch {
        h.value = !1;
      }
    });
    async function Re() {
      if (N.value = !1, m(), !_e.value)
        return;
      const H = await f({
        content: _.value,
        visibility: $.value,
        contentWarning: v.value ? y.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: k.value === "everyone" ? null : k.value,
        recipientIds: $.value === "direct" ? B.value : void 0
      });
      H !== null && (_.value = "", y.value = "", g.value = "", v.value = !1, N.value = !0, a("created", H));
    }
    function Ae() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (H, L) => (l(), c("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(p)
    }, [
      h.value === null ? (l(), c("p", oo, " Checking your session… ")) : h.value === !1 ? (l(), c("p", ao, [
        d("a", { href: Pe.value }, "Sign in to post", 8, so)
      ])) : U.value ? (l(), c("p", no, " Posting is not available on this instance. " + b(ee.value), 1)) : (l(), c("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: Ne(Re, ["prevent"])
      }, [
        o.inReplyToId !== null ? (l(), c("div", io, [
          L[7] || (L[7] = d("span", null, "Replying to a post", -1)),
          d("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: L[0] || (L[0] = (S) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : E("", !0),
        d("label", {
          for: `${n}-content`,
          class: "aloha-composer__label"
        }, b(o.inReplyToId !== null ? "Write a reply" : "What's new?"), 9, lo),
        X(d("textarea", {
          id: `${n}-content`,
          "onUpdate:modelValue": L[1] || (L[1] = (S) => _.value = S),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": O.value,
          "aria-describedby": `${n}-count`
        }, null, 8, ro), [
          [ue, _.value]
        ]),
        d("p", {
          id: `${n}-count`,
          class: Ue(["aloha-composer__count", { "aloha-composer__count--over": O.value }])
        }, b(I.value) + " / " + b(s(oe)), 11, co),
        d("label", uo, [
          X(d("input", {
            "onUpdate:modelValue": L[2] || (L[2] = (S) => v.value = S),
            type: "checkbox"
          }, null, 512), [
            [Be, v.value]
          ]),
          L[8] || (L[8] = V(" Content warning ", -1))
        ]),
        v.value ? (l(), c("div", po, [
          d("label", {
            for: `${n}-warning`
          }, "Content warning", 8, fo),
          X(d("input", {
            id: `${n}-warning`,
            "onUpdate:modelValue": L[3] || (L[3] = (S) => y.value = S),
            type: "text",
            "aria-invalid": G.value
          }, null, 8, ho), [
            [ue, y.value]
          ]),
          d("p", _o, b(T.value) + " / " + b(s(ae)), 1)
        ])) : E("", !0),
        d("div", vo, [
          d("label", {
            for: `${n}-visibility`
          }, "Visibility", 8, yo),
          X(d("select", {
            id: `${n}-visibility`,
            "onUpdate:modelValue": L[4] || (L[4] = (S) => $.value = S)
          }, [...L[9] || (L[9] = [
            d("option", { value: "public" }, "Public", -1),
            d("option", { value: "unlisted" }, "Unlisted", -1),
            d("option", { value: "followers" }, "Followers only", -1),
            d("option", { value: "direct" }, "Direct", -1)
          ])], 8, bo), [
            [ye, $.value]
          ])
        ]),
        $.value === "direct" ? (l(), c("div", mo, [
          d("label", {
            for: `${n}-recipients`
          }, "Recipients", 8, go),
          X(d("input", {
            id: `${n}-recipients`,
            "onUpdate:modelValue": L[5] || (L[5] = (S) => g.value = S),
            type: "text",
            placeholder: "bob, carol",
            "aria-invalid": x.value,
            "aria-describedby": `${n}-recipients-hint`
          }, null, 8, wo), [
            [ue, g.value]
          ]),
          d("p", {
            id: `${n}-recipients-hint`,
            class: "aloha-composer__count"
          }, [
            o.inReplyToId !== null ? (l(), c(q, { key: 0 }, [
              V(" Leave blank to reply to the conversation participants, or add local account IDs separated by commas. ")
            ], 64)) : (l(), c(q, { key: 1 }, [
              V(" Local account IDs, separated by commas. ")
            ], 64))
          ], 8, $o)
        ])) : E("", !0),
        d("div", To, [
          d("label", {
            for: `${n}-reply-policy`
          }, "Who can reply", 8, ko),
          X(d("select", {
            id: `${n}-reply-policy`,
            "onUpdate:modelValue": L[6] || (L[6] = (S) => k.value = S)
          }, [
            (l(), c(q, null, z(A, (S) => d("option", {
              key: S.value,
              value: S.value
            }, b(S.label), 9, Po)), 64))
          ], 8, Io), [
            [ye, k.value]
          ])
        ]),
        s(u) ? (l(), c("p", Ro, [
          V(b(s(u).message) + " ", 1),
          (l(!0), c(q, null, z(Ie.value, (S, ve) => (l(), c("span", {
            key: ve,
            class: "aloha-composer__field-error"
          }, b(ve) + ": " + b(S), 1))), 128))
        ])) : E("", !0),
        N.value ? (l(), c("p", Ao, " Posted. ")) : E("", !0),
        d("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !_e.value
        }, b(s(p) ? "Posting…" : "Post"), 9, xo)
      ], 32))
    ], 8, to));
  }
}), Mo = /* @__PURE__ */ Q(Eo, [["__scopeId", "data-v-b4df1d0e"]]), No = ["aria-busy"], Uo = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Bo = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Lo = ["disabled"], Fo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, So = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, qo = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Do = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Vo = ["disabled"], Oo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Go = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ho = ["disabled"], jo = ["disabled"], Wo = {
  key: 2,
  class: "aloha-post-detail__error",
  role: "alert"
}, zo = ["disabled"], Xo = /* @__PURE__ */ K({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = Qe(R(() => e.postId)), { post: a, loading: i, error: r, reload: p, replies: u, repliesLoading: f, repliesError: m, hasMoreReplies: n, reloadReplies: h, loadMoreReplies: _ } = t, y = P(!1);
    async function v() {
      y.value = !1, await h();
    }
    return ($, g) => (l(), c("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), c("p", Uo, " Loading post… ")) : s(r) && s(a) === null ? (l(), c("div", Bo, [
        d("p", null, b(s(r).message), 1),
        d("button", {
          type: "button",
          disabled: s(i),
          onClick: g[0] || (g[0] = //@ts-ignore
          (...k) => s(p) && s(p)(...k))
        }, "Try again", 8, Lo)
      ])) : s(a) === null ? (l(), c("p", Fo, " Post not found. ")) : (l(), c(q, { key: 3 }, [
        we(fe, { post: s(a) }, null, 8, ["post"]),
        y.value ? (l(), be(Mo, {
          key: 1,
          "in-reply-to-id": s(a).id,
          onCreated: v,
          onCancelReply: g[2] || (g[2] = (k) => y.value = !1)
        }, null, 8, ["in-reply-to-id"])) : (l(), c("button", {
          key: 0,
          type: "button",
          class: "aloha-post-detail__reply-toggle",
          onClick: g[1] || (g[1] = (k) => y.value = !0)
        }, " Reply ")),
        d("section", So, [
          g[7] || (g[7] = d("h3", null, "Replies", -1)),
          s(f) && s(u).length === 0 ? (l(), c("p", qo, " Loading replies… ")) : s(m) && s(u).length === 0 ? (l(), c("div", Do, [
            d("p", null, b(s(m).message), 1),
            d("button", {
              type: "button",
              disabled: s(f),
              onClick: g[3] || (g[3] = //@ts-ignore
              (...k) => s(h) && s(h)(...k))
            }, "Try again", 8, Vo)
          ])) : s(u).length === 0 ? (l(), c("p", Oo, " No replies yet. ")) : (l(), c(q, { key: 3 }, [
            (l(!0), c(q, null, z(s(u), (k) => (l(), be(fe, {
              key: k.id,
              post: k
            }, null, 8, ["post"]))), 128)),
            s(m) ? (l(), c("p", Go, [
              V(b(s(m).message) + " ", 1),
              d("button", {
                type: "button",
                disabled: s(f),
                onClick: g[4] || (g[4] = //@ts-ignore
                (...k) => s(h) && s(h)(...k))
              }, "Try again", 8, Ho)
            ])) : E("", !0),
            s(n) ? (l(), c("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(f),
              onClick: g[5] || (g[5] = //@ts-ignore
              (...k) => s(_) && s(_)(...k))
            }, b(s(f) ? "Loading…" : "Load more replies"), 9, jo)) : E("", !0)
          ], 64))
        ]),
        s(r) ? (l(), c("p", Wo, [
          V(b(s(r).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(i),
            onClick: g[6] || (g[6] = //@ts-ignore
            (...k) => s(p) && s(p)(...k))
          }, "Try again", 8, zo)
        ])) : E("", !0)
      ], 64))
    ], 8, No));
  }
}), da = /* @__PURE__ */ Q(Xo, [["__scopeId", "data-v-ccc66763"]]), Jo = ["aria-label", "aria-busy"], Ko = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Qo = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Yo = ["disabled"], Zo = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, ea = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, ta = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, oa = ["disabled"], aa = ["disabled"], sa = /* @__PURE__ */ K({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = R(() => {
      var _;
      return ((_ = e.tag) == null ? void 0 : _.trim().replace(/^#/, "")) ?? "";
    }), a = R(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = R(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), r = R(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: p, loading: u, error: f, hasMore: m, loadMore: n, reload: h } = Ye(e.limit, e.tag);
    return (_, y) => (l(), c("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(u)
    }, [
      s(u) && s(p).length === 0 ? (l(), c("p", Ko, b(i.value), 1)) : s(f) && s(p).length === 0 ? (l(), c("div", Qo, [
        d("p", null, b(s(f).message), 1),
        d("button", {
          type: "button",
          disabled: s(u),
          onClick: y[0] || (y[0] = //@ts-ignore
          (...v) => s(h) && s(h)(...v))
        }, "Try again", 8, Yo)
      ])) : s(p).length === 0 ? (l(), c("p", Zo, b(r.value), 1)) : (l(), c(q, { key: 3 }, [
        d("ul", ea, [
          (l(!0), c(q, null, z(s(p), (v) => (l(), c("li", {
            key: v.id
          }, [
            we(fe, { post: v }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(f) ? (l(), c("p", ta, [
          V(b(s(f).message) + " ", 1),
          d("button", {
            type: "button",
            disabled: s(u),
            onClick: y[1] || (y[1] = //@ts-ignore
            (...v) => s(n) && s(n)(...v))
          }, "Try again", 8, oa)
        ])) : E("", !0),
        s(m) && !s(f) ? (l(), c("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(u),
          onClick: y[2] || (y[2] = //@ts-ignore
          (...v) => s(n) && s(n)(...v))
        }, b(s(u) ? "Loading…" : "Load more"), 9, aa)) : E("", !0)
      ], 64))
    ], 8, Jo));
  }
}), pa = /* @__PURE__ */ Q(sa, [["__scopeId", "data-v-af39db1b"]]);
class fa {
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
    const a = this.responses[na(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function na(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  ca as ActorHeader,
  Le as CORE_API_VERSION,
  ke as CoreApi,
  Ve as DEFAULT_NOTIFICATION_LIMIT,
  De as DEFAULT_TIMELINE_LIMIT,
  fa as FakeHostBridge,
  J as HOST_BRIDGE_CONTRACT_VERSION,
  ae as MAX_CONTENT_WARNING_LENGTH,
  Oe as MAX_NOTIFICATION_LIMIT,
  oe as MAX_POST_LENGTH,
  Te as MAX_TIMELINE_LIMIT,
  ua as NotificationList,
  fe as PostCard,
  Mo as PostComposer,
  da as PostDetail,
  pa as PublicTimeline,
  de as UI_VERSION,
  w as UiApiError,
  Y as UiTransportError,
  qe as assertHostBridgeCompatible,
  F as coreRoutes,
  ra as createAlohaUi,
  na as fakeRequestKey,
  $e as hostBridgeKey,
  he as isUiFailure,
  pe as normalizeNotificationLimit,
  se as normalizeTimelineLimit,
  je as useActorProfile,
  ze as useCapabilities,
  Xe as useComposer,
  Z as useCoreApi,
  re as useHostBridge,
  Je as useNotifications,
  Qe as usePostDetail,
  Ye as usePublicTimeline
};
