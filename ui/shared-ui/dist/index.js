var Ce = Object.defineProperty;
var xe = (o, e, t) => e in o ? Ce(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var D = (o, e, t) => xe(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as Ee, ref as R, shallowRef as W, watch as ne, onBeforeUnmount as ie, onMounted as le, toValue as ue, defineComponent as J, computed as P, openBlock as l, createElementBlock as r, unref as s, createElementVNode as c, toDisplayString as b, Fragment as S, createCommentVNode as E, createTextVNode as O, renderList as z, normalizeStyle as qe, withModifiers as Me, withDirectives as Q, vModelText as ce, normalizeClass as Ne, vModelCheckbox as Ue, vModelSelect as ye, createVNode as we, createBlock as be } from "vue";
const de = "0.8.0", Be = "v1", X = 1, Le = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Fe = ["media", "atproto"];
function Se(o) {
  if (typeof o.apiBase != "string" || o.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${de} implements contract ${X}.`
    );
  for (const a of Le)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${de} implements contract ${X}.`
      );
  const e = o.contractVersion === void 0 ? X : o.contractVersion;
  if (!Number.isInteger(e) || e !== X)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${de} (contract ${X}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Fe)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const $e = Symbol("alohasocial.host-bridge");
function ha(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Se(o.bridge), {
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
const M = `/api/${Be}`, F = {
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
class $ extends Error {
  constructor(t, a, i, u = {}) {
    super(i);
    D(this, "status");
    D(this, "code");
    D(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = u;
  }
}
class Y extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function he(o) {
  return o instanceof $ || o instanceof Y;
}
const De = 20, ke = 40, Oe = 20, Ve = 40, oe = 5e3, ae = 200;
function se(o) {
  return o === void 0 || !Number.isFinite(o) ? De : Math.min(ke, Math.max(1, Math.trunc(o)));
}
function pe(o) {
  return o === void 0 || !Number.isFinite(o) ? Oe : Math.min(Ve, Math.max(1, Math.trunc(o)));
}
class Ie {
  constructor(e) {
    this.bridge = e;
  }
  async publicTimelinePage(e = {}) {
    return this.timelinePage(F.publicTimeline, e);
  }
  async hashtagTimelinePage(e, t = {}) {
    const a = e.trim().replace(/^#/, "");
    if (a === "")
      throw new $(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(F.hashtagTimeline(a), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new $(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPostRepliesPage(e, t = {}) {
    if (e === "")
      throw new $(400, "invalid_post_id", "A post id is required.");
    return this.timelinePage(F.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new $(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: F.post(e)
    });
    if (!x(t) || !x(t.post))
      throw new $(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new $(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: F.account(e)
    });
    if (!x(t) || !x(t.account))
      throw new $(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new $(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: F.accountFollow(e)
    });
    return me(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new $(400, "invalid_account_id", "An account id is required.");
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
    if (!x(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new $(502, "invalid_response", "The notification response is incomplete.");
    const i = typeof a.has_more == "boolean", u = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, h = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: i ? a.has_more : a.notifications.length === pe(e.limit),
      nextBefore: u,
      nextBeforeId: h ?? u
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new $(400, "invalid_notification_id", "A notification id is required.");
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
    if (!x(e) || typeof e.cleared != "number")
      throw new $(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: F.notificationsUnreadCount
    });
    if (!x(e) || typeof e.count != "number")
      throw new $(502, "invalid_response", "The unread-count response has no count.");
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
    if (!x(e) || !x(e.capabilities) || !x(e.viewer))
      throw new $(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !x(a))
      throw new $(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [h, f] of Object.entries(a)) {
      if (!x(f) || typeof f.enabled != "boolean")
        throw new $(502, "invalid_response", `The capability "${h}" is malformed.`);
      i[h] = {
        enabled: f.enabled,
        reason: typeof f.reason == "string" ? f.reason : null
      };
    }
    const u = e.viewer;
    if (typeof u.authenticated != "boolean" || !Array.isArray(u.scopes))
      throw new $(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: u.authenticated,
        scopes: u.scopes.filter((h) => typeof h == "string")
      }
    };
  }
  async createPost(e) {
    var d, _;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new $(400, "invalid_post", "A post needs text.");
    if (a > oe)
      throw new $(
        400,
        "invalid_post",
        `A post may be at most ${oe} characters long.`
      );
    const i = ((d = e.contentWarning) == null ? void 0 : d.trim()) ?? "";
    if (Array.from(i).length > ae)
      throw new $(
        400,
        "invalid_post",
        `A content warning may be at most ${ae} characters long.`
      );
    const u = e.visibility ?? "public", h = [...new Set(
      (e.recipientIds ?? []).map((p) => p.trim()).filter((p) => p !== "")
    )];
    if (h.length > 0 && u !== "direct")
      throw new $(
        400,
        "invalid_post",
        "Recipients are only used by direct posts.",
        { recipient_ids: "Recipients are only used by direct posts." }
      );
    const f = e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId.trim() !== "";
    if (u === "direct" && h.length === 0 && !f)
      throw new $(
        400,
        "invalid_post",
        "A direct post needs at least one local recipient.",
        { recipient_ids: "A direct post needs at least one local recipient." }
      );
    const v = {
      content: e.content,
      visibility: u
    };
    i !== "" && (v.content_warning = i), f && (v.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (v.reply_policy = e.replyPolicy);
    const g = ((_ = e.quotedPostId) == null ? void 0 : _.trim()) ?? "";
    g !== "" && (v.quoted_post_id = g), u === "direct" && h.length > 0 && (v.recipient_ids = h);
    const n = await this.request({
      method: "POST",
      path: F.posts,
      body: v
    });
    if (!x(n) || !x(n.post))
      throw new $(502, "invalid_response", "The post response has no post object.");
    return n.post;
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
    if (!x(t) || !Array.isArray(t.feeds))
      throw new $(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new $(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "POST",
      path: F.atprotoFeeds,
      body: a
    });
    if (!x(i) || !x(i.feed))
      throw new $(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new $(400, "invalid_feed", "A feed must be an at:// URI.");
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
    if (!x(t) || !Array.isArray(t.feeds))
      throw new $(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new $(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(ke, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: F.atprotoFeedTimeline,
      query: a
    });
    if (!x(i) || !Array.isArray(i.feed))
      throw new $(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: i.feed,
      cursor: typeof i.cursor == "string" ? i.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new $(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const i = await this.request({
      method: "GET",
      path: F.atprotoFeedGenerator,
      query: a
    });
    if (!x(i) || !x(i.feed))
      throw new $(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var d, _;
    const i = {
      limit: String(se(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (i.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (i.before_id = t.beforeId);
    const u = await this.request({
      method: "GET",
      path: e,
      query: i
    }), h = u == null ? void 0 : u[a];
    if (!u || !Array.isArray(h))
      throw new $(502, "invalid_response", "The timeline response has no posts array.");
    const f = h, v = typeof u.next_before == "string" && u.next_before !== "" ? u.next_before : null, g = typeof u.next_before_id == "string" && u.next_before_id !== "" ? u.next_before_id : null, n = typeof u.has_more == "boolean";
    return {
      posts: f,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: n ? u.has_more : f.length === se(t.limit),
      nextBefore: v ?? (n ? null : ((d = f.at(-1)) == null ? void 0 : d.published_at) ?? null),
      nextBeforeId: g ?? (n ? null : ((_ = f.at(-1)) == null ? void 0 : _.id) ?? null)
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
      throw je(t);
    if (t.body === "")
      return;
    let a;
    try {
      a = JSON.parse(t.body);
    } catch {
      throw new $(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function me(o) {
  if (!x(o) || !x(o.relationship))
    throw new $(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new $(502, "invalid_response", "The relationship response is incomplete.");
  return {
    following: e.following,
    followed_by: e.followed_by,
    blocking: e.blocking,
    muting: e.muting
  };
}
function je(o) {
  let e;
  try {
    e = JSON.parse(o.body);
  } catch {
    return new $(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = x(e) && x(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, u = x(t == null ? void 0 : t.fields) ? Ge(t.fields) : {};
  return new $(o.status, a, i, u);
}
function Ge(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function x(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Z() {
  return new Ie(re());
}
function H(o) {
  return he(o) ? o : new Y();
}
function He(o) {
  const e = Z(), t = R(null), a = R(!0), i = R(!1), u = W(null);
  let h = 0, f = !1;
  async function v() {
    var _;
    const n = o.value.trim(), d = ++h;
    if (u.value = null, n === "") {
      t.value = null, a.value = !1, u.value = new $(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((_ = t.value) == null ? void 0 : _.id) !== n && (t.value = null);
    try {
      const p = await e.getAccount(n);
      !f && d === h && (t.value = p);
    } catch (p) {
      !f && d === h && (u.value = H(p));
    } finally {
      !f && d === h && (a.value = !1);
    }
  }
  async function g() {
    var _, p;
    const n = t.value;
    if (n === null || n.relationship === null || i.value)
      return;
    const d = h;
    i.value = !0, u.value = null;
    try {
      const y = n.relationship.following ? await e.unfollowAccount(n.id) : await e.followAccount(n.id);
      !f && d === h && ((_ = t.value) == null ? void 0 : _.id) === n.id && (t.value = { ...t.value, relationship: y });
    } catch (y) {
      !f && d === h && ((p = t.value) == null ? void 0 : p.id) === n.id && (u.value = H(y));
    } finally {
      !f && d === h && (i.value = !1);
    }
  }
  return ne(o, () => void v(), { immediate: !0 }), ie(() => {
    f = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: u,
    toggleFollow: g,
    reload: v
  };
}
const te = /* @__PURE__ */ new WeakMap();
function We(o, e = !1) {
  let t = te.get(o);
  return (t === void 0 || e) && (t = new Ie(o).capabilities(), te.set(o, t), t.catch(() => {
    te.get(o) === t && te.delete(o);
  })), t;
}
function ze() {
  const o = re(), e = R(null), t = R(null), a = R(!1), i = W(null);
  let u = !1;
  async function h(n) {
    a.value = !0, i.value = null;
    try {
      const d = await We(o, n);
      e.value = d.capabilities, t.value = d.viewer;
    } catch (d) {
      i.value = H(d);
    } finally {
      a.value = !1;
    }
  }
  function f() {
    u || (u = !0, h(!1));
  }
  return f(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: i,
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
function Qe() {
  const o = Z(), e = R(!1), t = W(null);
  async function a(i) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(i);
    } catch (u) {
      return t.value = H(u), null;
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
function Xe(o, e) {
  const t = Z(), a = pe(o), i = R([]), u = R(0), h = R(!0), f = R(!1), v = W(null), g = R(!1);
  let n = !1, d = !1, _ = 0, p = null;
  function y() {
    _++, i.value = [], u.value = 0, g.value = !1, v.value = null, p = null, d = !1, h.value = !0;
  }
  async function w(m) {
    if (m)
      _++, d = !0;
    else if (h.value || !g.value)
      return;
    const N = _, T = m ? null : p;
    if (!m && (T === null || T.before === null && T.beforeId === null)) {
      g.value = !1;
      return;
    }
    h.value = !0, v.value = null;
    try {
      const I = await t.notifications(
        T === null ? { limit: a } : {
          limit: a,
          ...T.before !== null ? { before: T.before } : {},
          ...T.beforeId !== null ? { beforeId: T.beforeId } : {}
        }
      );
      if (n || N !== _)
        return;
      i.value = m ? I.notifications : Je(i.value, I.notifications), u.value = I.unreadCount, p = { before: I.nextBefore, beforeId: I.nextBeforeId }, g.value = I.hasMore && (I.nextBefore !== null || I.nextBeforeId !== null) && (I.nextBefore !== (T == null ? void 0 : T.before) || I.nextBeforeId !== (T == null ? void 0 : T.beforeId));
    } catch (I) {
      !n && N === _ && (v.value = H(I));
    } finally {
      !n && N === _ && (h.value = !1);
    }
  }
  async function A(m) {
    if (f.value)
      return;
    _++;
    const N = _;
    f.value = !0, v.value = null;
    try {
      if (await t.dismissNotification(m), n || _ !== N)
        return;
      const T = i.value.some((I) => I.id === m);
      i.value = i.value.filter((I) => I.id !== m), T && (u.value = Math.max(0, u.value - 1));
    } catch (T) {
      !n && _ === N && (v.value = H(T));
    } finally {
      f.value = !1;
    }
  }
  async function k() {
    if (!f.value) {
      _++, f.value = !0, v.value = null;
      try {
        if (await t.clearNotifications(), n)
          return;
        i.value = [], u.value = 0, g.value = !1, p = null;
      } catch (m) {
        n || (v.value = H(m));
      } finally {
        f.value = !1;
      }
    }
  }
  return e === void 0 ? le(() => {
    w(!0);
  }) : ne(e, (m) => {
    m ? w(!0) : d && y();
  }, { immediate: !0 }), ie(() => {
    n = !0, _++;
  }), {
    notifications: i,
    unreadCount: u,
    loading: h,
    mutating: f,
    error: v,
    hasMore: g,
    loadMore: () => w(!1),
    reload: () => w(!0),
    dismiss: A,
    clear: k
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
  const e = Z(), t = R(null), a = R(!0), i = W(null), u = R([]), h = R(!0), f = W(null), v = R(!1);
  let g = !1, n = 0, d = 0, _ = null, p = null;
  async function y(A) {
    const k = ++d, m = ue(o);
    h.value = !0, f.value = null, A || (u.value = [], v.value = !1, _ = null, p = null);
    try {
      const N = A ? {
        ..._ !== null ? { before: _ } : {},
        ...p !== null ? { beforeId: p } : {}
      } : {}, T = await e.getPostRepliesPage(m, N);
      if (g || k !== d)
        return;
      u.value = A ? [...u.value, ...T.posts] : T.posts, v.value = T.hasMore, _ = T.nextBefore, p = T.nextBeforeId;
    } catch (N) {
      !g && k === d && (f.value = ge(N));
    } finally {
      !g && k === d && (h.value = !1);
    }
  }
  async function w() {
    const A = ++n, k = ue(o);
    a.value = !0, i.value = null, t.value = null, y(!1);
    try {
      const m = await e.getPost(k);
      if (g || A !== n)
        return;
      t.value = m;
    } catch (m) {
      !g && A === n && (i.value = ge(m));
    } finally {
      !g && A === n && (a.value = !1);
    }
  }
  return ne(() => ue(o), () => {
    w();
  }, { immediate: !0 }), ie(() => {
    g = !0, n++, d++;
  }), {
    post: t,
    loading: a,
    error: i,
    replies: u,
    repliesLoading: h,
    repliesError: f,
    hasMoreReplies: v,
    reload: w,
    reloadReplies: () => y(!1),
    loadMoreReplies: () => y(!0)
  };
}
function ge(o) {
  return he(o) ? o : new Y();
}
function Ye(o, e) {
  const t = Z(), a = typeof o == "object" && o !== null && "value" in o ? o : null, i = a === null ? se(o) : null, u = typeof e == "object" && e !== null && "value" in e ? e : null, h = u === null ? (e == null ? void 0 : e.trim()) ?? "" : "", f = R([]), v = R(!0), g = W(null), n = R(!1);
  let d = !1, _ = !1, p = 0, y = null;
  function w() {
    return a === null ? i : se(a.value);
  }
  function A() {
    return u === null ? h : (u.value ?? "").trim().replace(/^#/, "");
  }
  async function k(N) {
    if (N)
      p++, _ = !0;
    else if (v.value || !n.value)
      return;
    const T = p, I = N ? null : y;
    if (!N && (I === null || I.before === null && I.beforeId === null)) {
      n.value = !1;
      return;
    }
    v.value = !0, g.value = null;
    const V = w(), j = A();
    try {
      const B = I === null ? { limit: V } : {
        limit: V,
        ...I.before !== null ? { before: I.before } : {},
        ...I.beforeId !== null ? { beforeId: I.beforeId } : {}
      }, C = j === "" ? await t.publicTimelinePage(B) : await t.hashtagTimelinePage(j, B);
      if (d || T !== p)
        return;
      f.value = N ? C.posts : Ze(f.value, C.posts), y = {
        before: C.nextBefore,
        beforeId: C.nextBeforeId
      }, n.value = C.hasMore && (C.nextBefore !== null || C.nextBeforeId !== null) && (C.nextBefore !== (I == null ? void 0 : I.before) || C.nextBeforeId !== (I == null ? void 0 : I.beforeId));
    } catch (B) {
      !d && T === p && (g.value = et(B));
    } finally {
      !d && T === p && (v.value = !1);
    }
  }
  le(() => {
    k(!0);
  });
  const m = [];
  return u !== null && m.push(u), a !== null && m.push(a), m.length > 0 && ne(m, () => {
    _ && (f.value = [], y = null, n.value = !1, g.value = null, k(!0));
  }), ie(() => {
    d = !0, p++;
  }), {
    posts: f,
    loading: v,
    error: g,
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
}, rt = { class: "aloha-actor__identity" }, ut = { class: "aloha-actor__name" }, ct = { class: "aloha-actor__handle" }, dt = ["disabled", "aria-pressed"], pt = { class: "aloha-actor__counts" }, ft = {
  key: 0,
  class: "aloha-actor__state"
}, ht = {
  key: 1,
  class: "aloha-actor__state"
}, _t = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, vt = /* @__PURE__ */ J({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = P(() => e.accountId), { account: a, loading: i, busy: u, error: h, toggleFollow: f, reload: v } = He(t), g = P(() => {
      var w, A;
      const y = ((A = (w = a.value) == null ? void 0 : w.display_name) == null ? void 0 : A.trim()) ?? "";
      return y === "" ? "?" : Array.from(y).slice(0, 2).join("").toUpperCase();
    }), n = P(() => {
      var y, w;
      return ((w = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : w.blocking) === !0;
    }), d = P(() => {
      var y, w;
      return ((w = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : w.muting) === !0;
    }), _ = P(() => {
      var y;
      return ((y = a.value) == null ? void 0 : y.relationship) != null && !n.value;
    }), p = P(() => {
      var y, w;
      return ((w = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : w.following) === !0;
    });
    return (y, w) => (l(), r("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), r("p", ot, " Loading profile… ")) : s(h) && s(a) === null ? (l(), r("div", at, [
        c("p", null, b(s(h).message), 1),
        c("button", {
          type: "button",
          disabled: s(i),
          onClick: w[0] || (w[0] = //@ts-ignore
          (...A) => s(v) && s(v)(...A))
        }, "Try again", 8, st)
      ])) : s(a) === null ? (l(), r("p", nt, " Account not found. ")) : (l(), r(S, { key: 3 }, [
        c("header", it, [
          c("span", lt, b(g.value), 1),
          c("div", rt, [
            c("h2", ut, b(s(a).display_name), 1),
            c("p", ct, "@" + b(s(a).handle), 1)
          ]),
          _.value ? (l(), r("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(u),
            "aria-pressed": p.value,
            onClick: w[1] || (w[1] = //@ts-ignore
            (...A) => s(f) && s(f)(...A))
          }, b(p.value ? "Unfollow" : "Follow"), 9, dt)) : E("", !0)
        ]),
        c("p", pt, [
          c("span", null, [
            c("strong", null, b(s(a).followers_count), 1),
            w[2] || (w[2] = O(" followers", -1))
          ]),
          c("span", null, [
            c("strong", null, b(s(a).following_count), 1),
            w[3] || (w[3] = O(" following", -1))
          ]),
          n.value ? (l(), r("span", ft, "Blocked")) : d.value ? (l(), r("span", ht, "Muted")) : E("", !0)
        ]),
        s(h) ? (l(), r("p", _t, b(s(h).message), 1)) : E("", !0)
      ], 64))
    ], 8, tt));
  }
}), K = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, _a = /* @__PURE__ */ K(vt, [["__scopeId", "data-v-b933c7e9"]]), yt = ["aria-busy"], bt = { class: "aloha-notifications__header" }, mt = {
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
}, $t = ["href"], kt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, It = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, Tt = ["disabled"], Pt = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Rt = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, At = { class: "aloha-notifications__text" }, Ct = ["onClick"], xt = ["datetime"], Et = { class: "aloha-notifications__actions" }, qt = ["onClick"], Mt = ["disabled", "aria-label", "onClick"], Nt = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Ut = ["disabled"], Bt = { class: "aloha-notifications__footer" }, Lt = ["disabled"], Ft = ["disabled"], St = /* @__PURE__ */ J({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = re(), i = R(null), u = P(() => i.value === !0), {
      notifications: h,
      unreadCount: f,
      loading: v,
      mutating: g,
      error: n,
      hasMore: d,
      loadMore: _,
      reload: p,
      dismiss: y,
      clear: w
    } = Xe(20, u), A = P(() => a.loginUrl(j())), k = P(() => i.value === !1 || n.value instanceof $ && n.value.status === 401), m = {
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
      return m[B.type];
    }
    async function T(B) {
      B.post_id !== null && (await y(B.id), t("open-post", B.post_id));
    }
    async function I(B) {
      await y(B.id), t("open-actor", B.actor_id);
    }
    function V(B) {
      const C = new Date(B);
      return Number.isNaN(C.getTime()) ? B : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(C);
    }
    function j() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (B, C) => (l(), r("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(v)
    }, [
      c("header", bt, [
        C[4] || (C[4] = c("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (l(), r("span", mt, b(s(f)) + " unread ", 1)) : E("", !0)
      ]),
      i.value === null ? (l(), r("p", gt, " Checking your session… ")) : k.value ? (l(), r("p", wt, [
        c("a", { href: A.value }, "Sign in to see notifications", 8, $t)
      ])) : s(v) && s(h).length === 0 ? (l(), r("p", kt, " Loading notifications… ")) : s(n) && s(h).length === 0 ? (l(), r("div", It, [
        c("p", null, b(s(n).message), 1),
        c("button", {
          type: "button",
          disabled: s(v),
          onClick: C[0] || (C[0] = //@ts-ignore
          (...U) => s(p) && s(p)(...U))
        }, "Try again", 8, Tt)
      ])) : s(h).length === 0 ? (l(), r("p", Pt, " No notifications yet. ")) : (l(), r(S, { key: 5 }, [
        c("ul", Rt, [
          (l(!0), r(S, null, z(s(h), (U) => (l(), r("li", {
            key: U.id,
            class: "aloha-notifications__item"
          }, [
            c("p", At, [
              c("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (ee) => I(U)
              }, " @" + b(U.actor_id), 9, Ct),
              O(" " + b(N(U)), 1)
            ]),
            c("time", {
              class: "aloha-notifications__time",
              datetime: U.created_at
            }, b(V(U.created_at)), 9, xt),
            c("div", Et, [
              U.post_id ? (l(), r("button", {
                key: 0,
                type: "button",
                onClick: (ee) => T(U)
              }, " View post ", 8, qt)) : E("", !0),
              c("button", {
                type: "button",
                disabled: s(g),
                "aria-label": `Dismiss notification from ${U.actor_id}`,
                onClick: (ee) => s(y)(U.id)
              }, " Dismiss ", 8, Mt)
            ])
          ]))), 128))
        ]),
        s(n) ? (l(), r("p", Nt, [
          O(b(s(n).message) + " ", 1),
          c("button", {
            type: "button",
            disabled: s(v),
            onClick: C[1] || (C[1] = //@ts-ignore
            (...U) => s(_) && s(_)(...U))
          }, "Try again", 8, Ut)
        ])) : E("", !0),
        c("div", Bt, [
          s(d) && !s(n) ? (l(), r("button", {
            key: 0,
            type: "button",
            disabled: s(v),
            onClick: C[2] || (C[2] = //@ts-ignore
            (...U) => s(_) && s(_)(...U))
          }, b(s(v) ? "Loading…" : "Load more"), 9, Lt)) : E("", !0),
          c("button", {
            type: "button",
            disabled: s(g),
            onClick: C[3] || (C[3] = //@ts-ignore
            (...U) => s(w) && s(w)(...U))
          }, " Clear all ", 8, Ft)
        ])
      ], 64))
    ], 8, yt));
  }
}), va = /* @__PURE__ */ K(St, [["__scopeId", "data-v-5c1ebb69"]]), Dt = ["aria-label"], Ot = { class: "aloha-post-card__header" }, Vt = { class: "aloha-post-card__author" }, jt = ["datetime"], Gt = {
  key: 0,
  class: "aloha-post-card__warning"
}, Ht = { class: "aloha-post-card__content" }, Wt = {
  key: 1,
  class: "aloha-post-card__content"
}, zt = {
  key: 2,
  class: "aloha-post-card__quote"
}, Qt = ["href"], Xt = { key: 1 }, Jt = { key: 2 }, Kt = {
  key: 3,
  class: "aloha-post-card__poll"
}, Yt = { key: 0 }, Zt = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, eo = {
  key: 4,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, to = ["src", "poster", "aria-label"], oo = ["src", "aria-label"], ao = ["src", "alt"], so = /* @__PURE__ */ J({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = P(() => g(e.post.published_at)), a = P(() => {
      const n = e.post.poll;
      if (!n)
        return !1;
      const d = new Date(n.expires_at).getTime();
      return !Number.isNaN(d) && d <= Date.now();
    }), i = P(() => {
      const n = e.post.poll;
      return n != null && (!n.hide_totals || a.value);
    }), u = P(() => {
      var n;
      return ((n = e.post.quoted_object_id) == null ? void 0 : n.trim()) ?? "";
    }), h = P(() => /^https?:\/\//i.test(u.value)), f = P(() => {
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
    function g(n) {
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
      return l(), r("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        c("header", Ot, [
          c("span", Vt, "@" + b(o.post.author_id), 1),
          c("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, b(t.value), 9, jt)
        ]),
        o.post.content_warning ? (l(), r("details", Gt, [
          c("summary", null, "Content warning: " + b(o.post.content_warning), 1),
          c("p", Ht, b(o.post.content), 1)
        ])) : (l(), r("p", Wt, b(o.post.content), 1)),
        u.value ? (l(), r("p", zt, [
          d[0] || (d[0] = c("span", null, "Quoting", -1)),
          h.value ? (l(), r("a", {
            key: 0,
            href: u.value,
            target: "_blank",
            rel: "noopener noreferrer"
          }, b(u.value), 9, Qt)) : (l(), r("span", Xt, b(u.value), 1)),
          f.value ? (l(), r("span", Jt, "(" + b(f.value) + ")", 1)) : E("", !0)
        ])) : E("", !0),
        o.post.poll ? (l(), r("fieldset", Kt, [
          c("legend", null, [
            O(b(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            a.value ? (l(), r("span", Yt, " (ended)")) : E("", !0)
          ]),
          c("ul", null, [
            (l(!0), r(S, null, z(o.post.poll.options, (p, y) => (l(), r("li", { key: y }, [
              O(b(p.title) + " ", 1),
              i.value ? (l(), r(S, { key: 0 }, [
                c("span", null, "(" + b(p.votes_count) + " votes, " + b(v(p.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (l(), r("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: qe({ width: `${v(p.votes_count)}%` })
                }, null, 4)) : E("", !0)
              ], 64)) : E("", !0)
            ]))), 128))
          ]),
          i.value ? (l(), r("p", Zt, b(o.post.poll.votes_count) + " votes · " + b(o.post.poll.voters_count) + " voters ", 1)) : E("", !0)
        ])) : E("", !0),
        (_ = o.post.attachments) != null && _.length ? (l(), r("ul", eo, [
          (l(!0), r(S, null, z(o.post.attachments, (p) => (l(), r("li", {
            key: p.id
          }, [
            p.media_type === "video" ? (l(), r("video", {
              key: 0,
              src: p.url,
              poster: p.thumbnail_url ?? void 0,
              "aria-label": p.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, to)) : p.media_type === "audio" ? (l(), r("audio", {
              key: 1,
              src: p.url,
              "aria-label": p.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, oo)) : (l(), r("img", {
              key: 2,
              src: p.thumbnail_url ?? p.url,
              alt: p.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, ao))
          ]))), 128))
        ])) : E("", !0)
      ], 8, Dt);
    };
  }
}), fe = /* @__PURE__ */ K(so, [["__scopeId", "data-v-48ec233f"]]), no = ["aria-busy"], io = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, lo = {
  key: 1,
  class: "aloha-composer__status"
}, ro = ["href"], uo = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, co = {
  key: 0,
  class: "aloha-composer__reply-context"
}, po = {
  key: 1,
  class: "aloha-composer__quote-context"
}, fo = ["for"], ho = ["id", "aria-invalid", "aria-describedby"], _o = ["id"], vo = { class: "aloha-composer__toggle" }, yo = {
  key: 2,
  class: "aloha-composer__field"
}, bo = ["for"], mo = ["id", "aria-invalid"], go = { class: "aloha-composer__count" }, wo = { class: "aloha-composer__field" }, $o = ["for"], ko = ["id"], Io = {
  key: 3,
  class: "aloha-composer__field"
}, To = ["for"], Po = ["id", "aria-invalid", "aria-describedby"], Ro = ["id"], Ao = { class: "aloha-composer__field" }, Co = ["for"], xo = ["id"], Eo = ["value"], qo = {
  key: 4,
  class: "aloha-composer__error",
  role: "alert"
}, Mo = {
  key: 5,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, No = ["disabled"];
let Uo = 0;
const Bo = /* @__PURE__ */ J({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    quotedPostId: { default: null },
    defaultVisibility: { default: "public" },
    defaultRecipientIds: { default: () => [] }
  },
  emits: ["created", "cancelReply", "cancelQuote"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = re(), u = ze(), { submitting: h, error: f, submit: v, resetError: g } = Qe(), n = `aloha-composer-${++Uo}`, d = R(null), _ = R(""), p = R(""), y = R(!1), w = R(t.defaultVisibility), A = R(t.defaultRecipientIds.join(", ")), k = R("everyone"), m = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], N = R(!1), T = P(() => Array.from(_.value).length), I = P(() => Array.from(p.value).length), V = P(() => T.value > oe), j = P(() => I.value > ae), B = P(() => [...new Set(
      A.value.split(/[\s,;]+/).map((G) => G.trim()).filter((G) => G !== "")
    )]), C = P(() => w.value === "direct" && B.value.length === 0 && t.inReplyToId === null), U = P(() => !u.isEnabled("posts")), ee = P(() => {
      switch (u.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), _e = P(() => d.value === !0 && !U.value && _.value.trim() !== "" && !V.value && !j.value && !C.value && !h.value), Te = P(() => f.value instanceof $ ? f.value.fields : {}), Pe = P(() => i.loginUrl(Ae()));
    le(async () => {
      try {
        d.value = await i.currentUser() !== null;
      } catch {
        d.value = !1;
      }
    });
    async function Re() {
      if (N.value = !1, g(), !_e.value)
        return;
      const G = await v({
        content: _.value,
        visibility: w.value,
        contentWarning: y.value ? p.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: k.value === "everyone" ? null : k.value,
        quotedPostId: t.quotedPostId,
        recipientIds: w.value === "direct" ? B.value : void 0
      });
      G !== null && (_.value = "", p.value = "", A.value = "", y.value = !1, N.value = !0, a("created", G));
    }
    function Ae() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (G, q) => (l(), r("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(h)
    }, [
      d.value === null ? (l(), r("p", io, " Checking your session… ")) : d.value === !1 ? (l(), r("p", lo, [
        c("a", { href: Pe.value }, "Sign in to post", 8, ro)
      ])) : U.value ? (l(), r("p", uo, " Posting is not available on this instance. " + b(ee.value), 1)) : (l(), r("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: Me(Re, ["prevent"])
      }, [
        o.inReplyToId !== null ? (l(), r("div", co, [
          q[8] || (q[8] = c("span", null, "Replying to a post", -1)),
          c("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: q[0] || (q[0] = (L) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : E("", !0),
        o.quotedPostId !== null ? (l(), r("div", po, [
          q[9] || (q[9] = c("span", null, "Quoting a post", -1)),
          c("button", {
            type: "button",
            class: "aloha-composer__quote-cancel",
            onClick: q[1] || (q[1] = (L) => a("cancelQuote"))
          }, " Cancel quote ")
        ])) : E("", !0),
        c("label", {
          for: `${n}-content`,
          class: "aloha-composer__label"
        }, b(o.inReplyToId !== null ? "Write a reply" : o.quotedPostId !== null ? "Write a quote post" : "What's new?"), 9, fo),
        Q(c("textarea", {
          id: `${n}-content`,
          "onUpdate:modelValue": q[2] || (q[2] = (L) => _.value = L),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": V.value,
          "aria-describedby": `${n}-count`
        }, null, 8, ho), [
          [ce, _.value]
        ]),
        c("p", {
          id: `${n}-count`,
          class: Ne(["aloha-composer__count", { "aloha-composer__count--over": V.value }])
        }, b(T.value) + " / " + b(s(oe)), 11, _o),
        c("label", vo, [
          Q(c("input", {
            "onUpdate:modelValue": q[3] || (q[3] = (L) => y.value = L),
            type: "checkbox"
          }, null, 512), [
            [Ue, y.value]
          ]),
          q[10] || (q[10] = O(" Content warning ", -1))
        ]),
        y.value ? (l(), r("div", yo, [
          c("label", {
            for: `${n}-warning`
          }, "Content warning", 8, bo),
          Q(c("input", {
            id: `${n}-warning`,
            "onUpdate:modelValue": q[4] || (q[4] = (L) => p.value = L),
            type: "text",
            "aria-invalid": j.value
          }, null, 8, mo), [
            [ce, p.value]
          ]),
          c("p", go, b(I.value) + " / " + b(s(ae)), 1)
        ])) : E("", !0),
        c("div", wo, [
          c("label", {
            for: `${n}-visibility`
          }, "Visibility", 8, $o),
          Q(c("select", {
            id: `${n}-visibility`,
            "onUpdate:modelValue": q[5] || (q[5] = (L) => w.value = L)
          }, [...q[11] || (q[11] = [
            c("option", { value: "public" }, "Public", -1),
            c("option", { value: "unlisted" }, "Unlisted", -1),
            c("option", { value: "followers" }, "Followers only", -1),
            c("option", { value: "direct" }, "Direct", -1)
          ])], 8, ko), [
            [ye, w.value]
          ])
        ]),
        w.value === "direct" ? (l(), r("div", Io, [
          c("label", {
            for: `${n}-recipients`
          }, "Recipients", 8, To),
          Q(c("input", {
            id: `${n}-recipients`,
            "onUpdate:modelValue": q[6] || (q[6] = (L) => A.value = L),
            type: "text",
            placeholder: "bob, carol",
            "aria-invalid": C.value,
            "aria-describedby": `${n}-recipients-hint`
          }, null, 8, Po), [
            [ce, A.value]
          ]),
          c("p", {
            id: `${n}-recipients-hint`,
            class: "aloha-composer__count"
          }, [
            o.inReplyToId !== null ? (l(), r(S, { key: 0 }, [
              O(" Leave blank to reply to the conversation participants, or add local account IDs separated by commas. ")
            ], 64)) : (l(), r(S, { key: 1 }, [
              O(" Local account IDs, separated by commas. ")
            ], 64))
          ], 8, Ro)
        ])) : E("", !0),
        c("div", Ao, [
          c("label", {
            for: `${n}-reply-policy`
          }, "Who can reply", 8, Co),
          Q(c("select", {
            id: `${n}-reply-policy`,
            "onUpdate:modelValue": q[7] || (q[7] = (L) => k.value = L)
          }, [
            (l(), r(S, null, z(m, (L) => c("option", {
              key: L.value,
              value: L.value
            }, b(L.label), 9, Eo)), 64))
          ], 8, xo), [
            [ye, k.value]
          ])
        ]),
        s(f) ? (l(), r("p", qo, [
          O(b(s(f).message) + " ", 1),
          (l(!0), r(S, null, z(Te.value, (L, ve) => (l(), r("span", {
            key: ve,
            class: "aloha-composer__field-error"
          }, b(ve) + ": " + b(L), 1))), 128))
        ])) : E("", !0),
        N.value ? (l(), r("p", Mo, " Posted. ")) : E("", !0),
        c("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !_e.value
        }, b(s(h) ? "Posting…" : "Post"), 9, No)
      ], 32))
    ], 8, no));
  }
}), Lo = /* @__PURE__ */ K(Bo, [["__scopeId", "data-v-31165af5"]]), Fo = ["aria-busy"], So = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Do = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Oo = ["disabled"], Vo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, jo = {
  key: 0,
  class: "aloha-post-detail__actions"
}, Go = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, Ho = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Wo = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, zo = ["disabled"], Qo = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Xo = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Jo = ["disabled"], Ko = ["disabled"], Yo = {
  key: 2,
  class: "aloha-post-detail__error",
  role: "alert"
}, Zo = ["disabled"], ea = /* @__PURE__ */ J({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = Ke(P(() => e.postId)), { post: a, loading: i, error: u, reload: h, replies: f, repliesLoading: v, repliesError: g, hasMoreReplies: n, reloadReplies: d, loadMoreReplies: _ } = t, p = R(!1), y = R(!1);
    async function w() {
      const A = p.value;
      p.value = !1, y.value = !1, A && await d();
    }
    return (A, k) => (l(), r("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (l(), r("p", So, " Loading post… ")) : s(u) && s(a) === null ? (l(), r("div", Do, [
        c("p", null, b(s(u).message), 1),
        c("button", {
          type: "button",
          disabled: s(i),
          onClick: k[0] || (k[0] = //@ts-ignore
          (...m) => s(h) && s(h)(...m))
        }, "Try again", 8, Oo)
      ])) : s(a) === null ? (l(), r("p", Vo, " Post not found. ")) : (l(), r(S, { key: 3 }, [
        we(fe, { post: s(a) }, null, 8, ["post"]),
        !p.value && !y.value ? (l(), r("div", jo, [
          c("button", {
            type: "button",
            class: "aloha-post-detail__reply-toggle",
            onClick: k[1] || (k[1] = (m) => p.value = !0)
          }, " Reply "),
          c("button", {
            type: "button",
            class: "aloha-post-detail__quote-toggle",
            onClick: k[2] || (k[2] = (m) => y.value = !0)
          }, " Quote ")
        ])) : (l(), be(Lo, {
          key: 1,
          "in-reply-to-id": p.value ? s(a).id : null,
          "quoted-post-id": y.value ? s(a).id : null,
          onCreated: w,
          onCancelReply: k[3] || (k[3] = (m) => p.value = !1),
          onCancelQuote: k[4] || (k[4] = (m) => y.value = !1)
        }, null, 8, ["in-reply-to-id", "quoted-post-id"])),
        c("section", Go, [
          k[9] || (k[9] = c("h3", null, "Replies", -1)),
          s(v) && s(f).length === 0 ? (l(), r("p", Ho, " Loading replies… ")) : s(g) && s(f).length === 0 ? (l(), r("div", Wo, [
            c("p", null, b(s(g).message), 1),
            c("button", {
              type: "button",
              disabled: s(v),
              onClick: k[5] || (k[5] = //@ts-ignore
              (...m) => s(d) && s(d)(...m))
            }, "Try again", 8, zo)
          ])) : s(f).length === 0 ? (l(), r("p", Qo, " No replies yet. ")) : (l(), r(S, { key: 3 }, [
            (l(!0), r(S, null, z(s(f), (m) => (l(), be(fe, {
              key: m.id,
              post: m
            }, null, 8, ["post"]))), 128)),
            s(g) ? (l(), r("p", Xo, [
              O(b(s(g).message) + " ", 1),
              c("button", {
                type: "button",
                disabled: s(v),
                onClick: k[6] || (k[6] = //@ts-ignore
                (...m) => s(d) && s(d)(...m))
              }, "Try again", 8, Jo)
            ])) : E("", !0),
            s(n) ? (l(), r("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(v),
              onClick: k[7] || (k[7] = //@ts-ignore
              (...m) => s(_) && s(_)(...m))
            }, b(s(v) ? "Loading…" : "Load more replies"), 9, Ko)) : E("", !0)
          ], 64))
        ]),
        s(u) ? (l(), r("p", Yo, [
          O(b(s(u).message) + " ", 1),
          c("button", {
            type: "button",
            disabled: s(i),
            onClick: k[8] || (k[8] = //@ts-ignore
            (...m) => s(h) && s(h)(...m))
          }, "Try again", 8, Zo)
        ])) : E("", !0)
      ], 64))
    ], 8, Fo));
  }
}), ya = /* @__PURE__ */ K(ea, [["__scopeId", "data-v-5857a0fb"]]), ta = ["aria-label", "aria-busy"], oa = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, aa = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, sa = ["disabled"], na = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, ia = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, la = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, ra = ["disabled"], ua = ["disabled"], ca = /* @__PURE__ */ J({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = P(() => {
      var _;
      return ((_ = e.tag) == null ? void 0 : _.trim().replace(/^#/, "")) ?? "";
    }), a = P(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = P(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), u = P(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: h, loading: f, error: v, hasMore: g, loadMore: n, reload: d } = Ye(e.limit, e.tag);
    return (_, p) => (l(), r("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(f)
    }, [
      s(f) && s(h).length === 0 ? (l(), r("p", oa, b(i.value), 1)) : s(v) && s(h).length === 0 ? (l(), r("div", aa, [
        c("p", null, b(s(v).message), 1),
        c("button", {
          type: "button",
          disabled: s(f),
          onClick: p[0] || (p[0] = //@ts-ignore
          (...y) => s(d) && s(d)(...y))
        }, "Try again", 8, sa)
      ])) : s(h).length === 0 ? (l(), r("p", na, b(u.value), 1)) : (l(), r(S, { key: 3 }, [
        c("ul", ia, [
          (l(!0), r(S, null, z(s(h), (y) => (l(), r("li", {
            key: y.id
          }, [
            we(fe, { post: y }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(v) ? (l(), r("p", la, [
          O(b(s(v).message) + " ", 1),
          c("button", {
            type: "button",
            disabled: s(f),
            onClick: p[1] || (p[1] = //@ts-ignore
            (...y) => s(n) && s(n)(...y))
          }, "Try again", 8, ra)
        ])) : E("", !0),
        s(g) && !s(v) ? (l(), r("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(f),
          onClick: p[2] || (p[2] = //@ts-ignore
          (...y) => s(n) && s(n)(...y))
        }, b(s(f) ? "Loading…" : "Load more"), 9, ua)) : E("", !0)
      ], 64))
    ], 8, ta));
  }
}), ba = /* @__PURE__ */ K(ca, [["__scopeId", "data-v-af39db1b"]]);
class ma {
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
    this.apiBase = e.apiBase ?? "/api/v1", this.contractVersion = e.contractVersion ?? X, this.user = e.user ?? null, this.capabilitiesValue = e.capabilities ?? { media: !1, atproto: !1 }, this.responses = { ...e.responses ?? {} };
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
    const a = this.responses[da(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function da(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  _a as ActorHeader,
  Be as CORE_API_VERSION,
  Ie as CoreApi,
  Oe as DEFAULT_NOTIFICATION_LIMIT,
  De as DEFAULT_TIMELINE_LIMIT,
  ma as FakeHostBridge,
  X as HOST_BRIDGE_CONTRACT_VERSION,
  ae as MAX_CONTENT_WARNING_LENGTH,
  Ve as MAX_NOTIFICATION_LIMIT,
  oe as MAX_POST_LENGTH,
  ke as MAX_TIMELINE_LIMIT,
  va as NotificationList,
  fe as PostCard,
  Lo as PostComposer,
  ya as PostDetail,
  ba as PublicTimeline,
  de as UI_VERSION,
  $ as UiApiError,
  Y as UiTransportError,
  Se as assertHostBridgeCompatible,
  F as coreRoutes,
  ha as createAlohaUi,
  da as fakeRequestKey,
  $e as hostBridgeKey,
  he as isUiFailure,
  pe as normalizeNotificationLimit,
  se as normalizeTimelineLimit,
  He as useActorProfile,
  ze as useCapabilities,
  Qe as useComposer,
  Z as useCoreApi,
  re as useHostBridge,
  Xe as useNotifications,
  Ke as usePostDetail,
  Ye as usePublicTimeline
};
