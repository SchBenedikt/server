var Ve = Object.defineProperty;
var De = (o, e, t) => e in o ? Ve(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var D = (o, e, t) => De(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as je, ref as A, shallowRef as Q, watch as ue, onBeforeUnmount as ce, onMounted as de, toValue as he, defineComponent as K, computed as C, openBlock as i, createElementBlock as r, unref as s, createElementVNode as l, toDisplayString as b, Fragment as S, createCommentVNode as E, createTextVNode as O, renderList as W, normalizeStyle as Ge, withModifiers as He, withDirectives as G, vModelText as ae, normalizeClass as We, vModelCheckbox as se, vModelSelect as _e, createVNode as Ce, createBlock as Ae } from "vue";
const ve = "0.8.0", ze = "v1", J = 1, Qe = [
  "currentUser",
  "request",
  "loginUrl",
  "logout",
  "navigate",
  "capabilities"
], Xe = ["media", "atproto"];
function Je(o) {
  if (typeof o.apiBase != "string" || o.apiBase.length === 0)
    throw new Error(
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${ve} implements contract ${J}.`
    );
  for (const a of Qe)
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
  for (const a of Xe)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const Ee = Symbol("alohasocial.host-bridge");
function La(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Je(o.bridge), {
    install(e) {
      e.provide(Ee, o.bridge);
    }
  };
}
function pe() {
  const o = je(Ee);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const N = `/api/${ze}`, F = {
  publicTimeline: `${N}/timelines/public`,
  hashtagTimelinePattern: `${N}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${N}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${N}/posts`,
  postPattern: `${N}/posts/{id}`,
  post: (o) => `${N}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${N}/posts/{id}/replies`,
  postReplies: (o) => `${N}/posts/${encodeURIComponent(o)}/replies`,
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
class w extends Error {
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
  return o instanceof w || o instanceof ee;
}
const Ke = 20, Ue = 40, Ye = 20, Ze = 40, le = 5e3, ie = 200;
function re(o) {
  return o === void 0 || !Number.isFinite(o) ? Ke : Math.min(Ue, Math.max(1, Math.trunc(o)));
}
function ye(o) {
  return o === void 0 || !Number.isFinite(o) ? Ye : Math.min(Ze, Math.max(1, Math.trunc(o)));
}
class qe {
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
    if (!q(t) || !q(t.post))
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
    if (!q(t) || !q(t.account))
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
    return xe(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new w(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: F.accountFollow(e)
    });
    return xe(t);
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
      throw new w(502, "invalid_response", "The notification response is incomplete.");
    const u = typeof a.has_more == "boolean", c = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, _ = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: u ? a.has_more : a.notifications.length === ye(e.limit),
      nextBefore: c,
      nextBeforeId: _ ?? c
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
    if (!q(e) || typeof e.cleared != "number")
      throw new w(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: F.notificationsUnreadCount
    });
    if (!q(e) || typeof e.count != "number")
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
    if (!q(e) || !q(e.capabilities) || !q(e.viewer))
      throw new w(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !q(a))
      throw new w(502, "invalid_response", "The capabilities response has no feature map.");
    const u = {};
    for (const [_, f] of Object.entries(a)) {
      if (!q(f) || typeof f.enabled != "boolean")
        throw new w(502, "invalid_response", `The capability "${_}" is malformed.`);
      u[_] = {
        enabled: f.enabled,
        reason: typeof f.reason == "string" ? f.reason : null
      };
    }
    const c = e.viewer;
    if (typeof c.authenticated != "boolean" || !Array.isArray(c.scopes))
      throw new w(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: u
      },
      viewer: {
        authenticated: c.authenticated,
        scopes: c.scopes.filter((_) => typeof _ == "string")
      }
    };
  }
  async createPost(e) {
    var v, p;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new w(400, "invalid_post", "A post needs text.");
    if (a > le)
      throw new w(
        400,
        "invalid_post",
        `A post may be at most ${le} characters long.`
      );
    const u = ((v = e.contentWarning) == null ? void 0 : v.trim()) ?? "";
    if (Array.from(u).length > ie)
      throw new w(
        400,
        "invalid_post",
        `A content warning may be at most ${ie} characters long.`
      );
    const c = e.visibility ?? "public", _ = [...new Set(
      (e.recipientIds ?? []).map((h) => h.trim()).filter((h) => h !== "")
    )];
    if (_.length > 0 && c !== "direct")
      throw new w(
        400,
        "invalid_post",
        "Recipients are only used by direct posts.",
        { recipient_ids: "Recipients are only used by direct posts." }
      );
    const f = e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId.trim() !== "";
    if (c === "direct" && _.length === 0 && !f)
      throw new w(
        400,
        "invalid_post",
        "A direct post needs at least one local recipient.",
        { recipient_ids: "A direct post needs at least one local recipient." }
      );
    const y = {
      content: e.content,
      visibility: c
    };
    u !== "" && (y.content_warning = u), f && (y.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (y.reply_policy = e.replyPolicy);
    const $ = ((p = e.quotedPostId) == null ? void 0 : p.trim()) ?? "";
    $ !== "" && (y.quoted_post_id = $);
    let n = null;
    if (e.poll !== void 0 && e.poll !== null) {
      const h = e.poll.options.map((R) => R.trim());
      if (h.length < 2 || h.length > 4 || h.some((R) => R === "" || Array.from(R).length > 50))
        throw new w(
          400,
          "invalid_post",
          "A poll needs between 2 and 4 options of at most 50 characters.",
          { poll: "A poll needs between 2 and 4 options of at most 50 characters." }
        );
      const g = e.poll.expiresInSeconds;
      if (!Number.isInteger(g) || g < 300 || g > 604800)
        throw new w(
          400,
          "invalid_post",
          "A poll expiry must be between 300 and 604800 seconds.",
          { poll: "A poll expiry must be between 300 and 604800 seconds." }
        );
      n = {
        options: h,
        multiple: e.poll.multiple ?? !1,
        hide_totals: e.poll.hideTotals ?? !1,
        expires_in: g
      };
    }
    c === "direct" && _.length > 0 && (y.recipient_ids = _), n !== null && (y.poll = n);
    const d = await this.request({
      method: "POST",
      path: F.posts,
      body: y
    });
    if (!q(d) || !q(d.post))
      throw new w(502, "invalid_response", "The post response has no post object.");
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
      path: F.atprotoFeeds,
      ...e === void 0 ? {} : { query: { account_did: e } }
    });
    if (!q(t) || !Array.isArray(t.feeds))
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
    const u = await this.request({
      method: "POST",
      path: F.atprotoFeeds,
      body: a
    });
    if (!q(u) || !q(u.feed))
      throw new w(502, "invalid_response", "The subscribe response has no feed object.");
    return u.feed;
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
    if (!q(t) || !Array.isArray(t.feeds))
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
    t.limit !== void 0 && (a.limit = String(Math.min(Ue, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const u = await this.request({
      method: "GET",
      path: F.atprotoFeedTimeline,
      query: a
    });
    if (!q(u) || !Array.isArray(u.feed))
      throw new w(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: u.feed,
      cursor: typeof u.cursor == "string" ? u.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new w(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const u = await this.request({
      method: "GET",
      path: F.atprotoFeedGenerator,
      query: a
    });
    if (!q(u) || !q(u.feed))
      throw new w(502, "invalid_response", "The generator response has no feed object.");
    return u.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var d, v;
    const u = {
      limit: String(re(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (u.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (u.before_id = t.beforeId);
    const c = await this.request({
      method: "GET",
      path: e,
      query: u
    }), _ = c == null ? void 0 : c[a];
    if (!c || !Array.isArray(_))
      throw new w(502, "invalid_response", "The timeline response has no posts array.");
    const f = _, y = typeof c.next_before == "string" && c.next_before !== "" ? c.next_before : null, $ = typeof c.next_before_id == "string" && c.next_before_id !== "" ? c.next_before_id : null, n = typeof c.has_more == "boolean";
    return {
      posts: f,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: n ? c.has_more : f.length === re(t.limit),
      nextBefore: y ?? (n ? null : ((d = f.at(-1)) == null ? void 0 : d.published_at) ?? null),
      nextBeforeId: $ ?? (n ? null : ((v = f.at(-1)) == null ? void 0 : v.id) ?? null)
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
      throw et(t);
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
function xe(o) {
  if (!q(o) || !q(o.relationship))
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
function et(o) {
  let e;
  try {
    e = JSON.parse(o.body);
  } catch {
    return new w(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = q(e) && q(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", u = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, c = q(t == null ? void 0 : t.fields) ? tt(t.fields) : {};
  return new w(o.status, a, u, c);
}
function tt(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function q(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function te() {
  return new qe(pe());
}
function z(o) {
  return be(o) ? o : new ee();
}
function ot(o) {
  const e = te(), t = A(null), a = A(!0), u = A(!1), c = Q(null);
  let _ = 0, f = !1;
  async function y() {
    var v;
    const n = o.value.trim(), d = ++_;
    if (c.value = null, n === "") {
      t.value = null, a.value = !1, c.value = new w(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((v = t.value) == null ? void 0 : v.id) !== n && (t.value = null);
    try {
      const p = await e.getAccount(n);
      !f && d === _ && (t.value = p);
    } catch (p) {
      !f && d === _ && (c.value = z(p));
    } finally {
      !f && d === _ && (a.value = !1);
    }
  }
  async function $() {
    var v, p;
    const n = t.value;
    if (n === null || n.relationship === null || u.value)
      return;
    const d = _;
    u.value = !0, c.value = null;
    try {
      const h = n.relationship.following ? await e.unfollowAccount(n.id) : await e.followAccount(n.id);
      !f && d === _ && ((v = t.value) == null ? void 0 : v.id) === n.id && (t.value = { ...t.value, relationship: h });
    } catch (h) {
      !f && d === _ && ((p = t.value) == null ? void 0 : p.id) === n.id && (c.value = z(h));
    } finally {
      !f && d === _ && (u.value = !1);
    }
  }
  return ue(o, () => void y(), { immediate: !0 }), ce(() => {
    f = !0;
  }), {
    account: t,
    loading: a,
    busy: u,
    error: c,
    toggleFollow: $,
    reload: y
  };
}
const ne = /* @__PURE__ */ new WeakMap();
function at(o, e = !1) {
  let t = ne.get(o);
  return (t === void 0 || e) && (t = new qe(o).capabilities(), ne.set(o, t), t.catch(() => {
    ne.get(o) === t && ne.delete(o);
  })), t;
}
function st() {
  const o = pe(), e = A(null), t = A(null), a = A(!1), u = Q(null);
  let c = !1;
  async function _(n) {
    a.value = !0, u.value = null;
    try {
      const d = await at(o, n);
      e.value = d.capabilities, t.value = d.viewer;
    } catch (d) {
      u.value = z(d);
    } finally {
      a.value = !1;
    }
  }
  function f() {
    c || (c = !0, _(!1));
  }
  return f(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: u,
    isEnabled: (n) => {
      var v;
      const d = e.value;
      return d === null ? !0 : ((v = d.features[n]) == null ? void 0 : v.enabled) === !0;
    },
    reason: (n) => {
      const d = e.value;
      if (d === null)
        return null;
      const v = d.features[n];
      return v === void 0 ? "not_configured" : v.reason;
    },
    reload: () => _(!0)
  };
}
function nt() {
  const o = te(), e = A(!1), t = Q(null);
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
function lt(o, e) {
  const t = te(), a = ye(o), u = A([]), c = A(0), _ = A(!0), f = A(!1), y = Q(null), $ = A(!1);
  let n = !1, d = !1, v = 0, p = null;
  function h() {
    v++, u.value = [], c.value = 0, $.value = !1, y.value = null, p = null, d = !1, _.value = !0;
  }
  async function g(m) {
    if (m)
      v++, d = !0;
    else if (_.value || !$.value)
      return;
    const M = v, x = m ? null : p;
    if (!m && (x === null || x.before === null && x.beforeId === null)) {
      $.value = !1;
      return;
    }
    _.value = !0, y.value = null;
    try {
      const T = await t.notifications(
        x === null ? { limit: a } : {
          limit: a,
          ...x.before !== null ? { before: x.before } : {},
          ...x.beforeId !== null ? { beforeId: x.beforeId } : {}
        }
      );
      if (n || M !== v)
        return;
      u.value = m ? T.notifications : it(u.value, T.notifications), c.value = T.unreadCount, p = { before: T.nextBefore, beforeId: T.nextBeforeId }, $.value = T.hasMore && (T.nextBefore !== null || T.nextBeforeId !== null) && (T.nextBefore !== (x == null ? void 0 : x.before) || T.nextBeforeId !== (x == null ? void 0 : x.beforeId));
    } catch (T) {
      !n && M === v && (y.value = z(T));
    } finally {
      !n && M === v && (_.value = !1);
    }
  }
  async function R(m) {
    if (f.value)
      return;
    v++;
    const M = v;
    f.value = !0, y.value = null;
    try {
      if (await t.dismissNotification(m), n || v !== M)
        return;
      const x = u.value.some((T) => T.id === m);
      u.value = u.value.filter((T) => T.id !== m), x && (c.value = Math.max(0, c.value - 1));
    } catch (x) {
      !n && v === M && (y.value = z(x));
    } finally {
      f.value = !1;
    }
  }
  async function k() {
    if (!f.value) {
      v++, f.value = !0, y.value = null;
      try {
        if (await t.clearNotifications(), n)
          return;
        u.value = [], c.value = 0, $.value = !1, p = null;
      } catch (m) {
        n || (y.value = z(m));
      } finally {
        f.value = !1;
      }
    }
  }
  return e === void 0 ? de(() => {
    g(!0);
  }) : ue(e, (m) => {
    m ? g(!0) : d && h();
  }, { immediate: !0 }), ce(() => {
    n = !0, v++;
  }), {
    notifications: u,
    unreadCount: c,
    loading: _,
    mutating: f,
    error: y,
    hasMore: $,
    loadMore: () => g(!1),
    reload: () => g(!0),
    dismiss: R,
    clear: k
  };
}
function it(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function rt(o) {
  const e = te(), t = A(null), a = A(!0), u = Q(null), c = A([]), _ = A(!0), f = Q(null), y = A(!1);
  let $ = !1, n = 0, d = 0, v = null, p = null;
  async function h(R) {
    const k = ++d, m = he(o);
    _.value = !0, f.value = null, R || (c.value = [], y.value = !1, v = null, p = null);
    try {
      const M = R ? {
        ...v !== null ? { before: v } : {},
        ...p !== null ? { beforeId: p } : {}
      } : {}, x = await e.getPostRepliesPage(m, M);
      if ($ || k !== d)
        return;
      c.value = R ? [...c.value, ...x.posts] : x.posts, y.value = x.hasMore, v = x.nextBefore, p = x.nextBeforeId;
    } catch (M) {
      !$ && k === d && (f.value = Re(M));
    } finally {
      !$ && k === d && (_.value = !1);
    }
  }
  async function g() {
    const R = ++n, k = he(o);
    a.value = !0, u.value = null, t.value = null, h(!1);
    try {
      const m = await e.getPost(k);
      if ($ || R !== n)
        return;
      t.value = m;
    } catch (m) {
      !$ && R === n && (u.value = Re(m));
    } finally {
      !$ && R === n && (a.value = !1);
    }
  }
  return ue(() => he(o), () => {
    g();
  }, { immediate: !0 }), ce(() => {
    $ = !0, n++, d++;
  }), {
    post: t,
    loading: a,
    error: u,
    replies: c,
    repliesLoading: _,
    repliesError: f,
    hasMoreReplies: y,
    reload: g,
    reloadReplies: () => h(!1),
    loadMoreReplies: () => h(!0)
  };
}
function Re(o) {
  return be(o) ? o : new ee();
}
function ut(o, e) {
  const t = te(), a = typeof o == "object" && o !== null && "value" in o ? o : null, u = a === null ? re(o) : null, c = typeof e == "object" && e !== null && "value" in e ? e : null, _ = c === null ? (e == null ? void 0 : e.trim()) ?? "" : "", f = A([]), y = A(!0), $ = Q(null), n = A(!1);
  let d = !1, v = !1, p = 0, h = null;
  function g() {
    return a === null ? u : re(a.value);
  }
  function R() {
    return c === null ? _ : (c.value ?? "").trim().replace(/^#/, "");
  }
  async function k(M) {
    if (M)
      p++, v = !0;
    else if (y.value || !n.value)
      return;
    const x = p, T = M ? null : h;
    if (!M && (T === null || T.before === null && T.beforeId === null)) {
      n.value = !1;
      return;
    }
    y.value = !0, $.value = null;
    const X = g(), H = R();
    try {
      const L = T === null ? { limit: X } : {
        limit: X,
        ...T.before !== null ? { before: T.before } : {},
        ...T.beforeId !== null ? { beforeId: T.beforeId } : {}
      }, U = H === "" ? await t.publicTimelinePage(L) : await t.hashtagTimelinePage(H, L);
      if (d || x !== p)
        return;
      f.value = M ? U.posts : ct(f.value, U.posts), h = {
        before: U.nextBefore,
        beforeId: U.nextBeforeId
      }, n.value = U.hasMore && (U.nextBefore !== null || U.nextBeforeId !== null) && (U.nextBefore !== (T == null ? void 0 : T.before) || U.nextBeforeId !== (T == null ? void 0 : T.beforeId));
    } catch (L) {
      !d && x === p && ($.value = dt(L));
    } finally {
      !d && x === p && (y.value = !1);
    }
  }
  de(() => {
    k(!0);
  });
  const m = [];
  return c !== null && m.push(c), a !== null && m.push(a), m.length > 0 && ue(m, () => {
    v && (f.value = [], h = null, n.value = !1, $.value = null, k(!0));
  }), ce(() => {
    d = !0, p++;
  }), {
    posts: f,
    loading: y,
    error: $,
    hasMore: n,
    loadMore: () => k(!1),
    reload: () => k(!0)
  };
}
function ct(o, e) {
  const t = /* @__PURE__ */ new Map();
  for (const a of o)
    t.set(a.id, a);
  for (const a of e)
    t.set(a.id, a);
  return [...t.values()];
}
function dt(o) {
  return be(o) ? o : new ee();
}
const pt = ["aria-busy"], ft = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, ht = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, _t = ["disabled"], vt = {
  key: 2,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, yt = { class: "aloha-actor__header" }, mt = {
  class: "aloha-actor__avatar",
  "aria-hidden": "true"
}, bt = { class: "aloha-actor__identity" }, gt = { class: "aloha-actor__name" }, wt = { class: "aloha-actor__handle" }, $t = ["disabled", "aria-pressed"], kt = { class: "aloha-actor__counts" }, It = {
  key: 0,
  class: "aloha-actor__state"
}, Tt = {
  key: 1,
  class: "aloha-actor__state"
}, Pt = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, At = /* @__PURE__ */ K({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = C(() => e.accountId), { account: a, loading: u, busy: c, error: _, toggleFollow: f, reload: y } = ot(t), $ = C(() => {
      var g, R;
      const h = ((R = (g = a.value) == null ? void 0 : g.display_name) == null ? void 0 : R.trim()) ?? "";
      return h === "" ? "?" : Array.from(h).slice(0, 2).join("").toUpperCase();
    }), n = C(() => {
      var h, g;
      return ((g = (h = a.value) == null ? void 0 : h.relationship) == null ? void 0 : g.blocking) === !0;
    }), d = C(() => {
      var h, g;
      return ((g = (h = a.value) == null ? void 0 : h.relationship) == null ? void 0 : g.muting) === !0;
    }), v = C(() => {
      var h;
      return ((h = a.value) == null ? void 0 : h.relationship) != null && !n.value;
    }), p = C(() => {
      var h, g;
      return ((g = (h = a.value) == null ? void 0 : h.relationship) == null ? void 0 : g.following) === !0;
    });
    return (h, g) => (i(), r("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(u)
    }, [
      s(u) && s(a) === null ? (i(), r("p", ft, " Loading profile… ")) : s(_) && s(a) === null ? (i(), r("div", ht, [
        l("p", null, b(s(_).message), 1),
        l("button", {
          type: "button",
          disabled: s(u),
          onClick: g[0] || (g[0] = //@ts-ignore
          (...R) => s(y) && s(y)(...R))
        }, "Try again", 8, _t)
      ])) : s(a) === null ? (i(), r("p", vt, " Account not found. ")) : (i(), r(S, { key: 3 }, [
        l("header", yt, [
          l("span", mt, b($.value), 1),
          l("div", bt, [
            l("h2", gt, b(s(a).display_name), 1),
            l("p", wt, "@" + b(s(a).handle), 1)
          ]),
          v.value ? (i(), r("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(c),
            "aria-pressed": p.value,
            onClick: g[1] || (g[1] = //@ts-ignore
            (...R) => s(f) && s(f)(...R))
          }, b(p.value ? "Unfollow" : "Follow"), 9, $t)) : E("", !0)
        ]),
        l("p", kt, [
          l("span", null, [
            l("strong", null, b(s(a).followers_count), 1),
            g[2] || (g[2] = O(" followers", -1))
          ]),
          l("span", null, [
            l("strong", null, b(s(a).following_count), 1),
            g[3] || (g[3] = O(" following", -1))
          ]),
          n.value ? (i(), r("span", It, "Blocked")) : d.value ? (i(), r("span", Tt, "Muted")) : E("", !0)
        ]),
        s(_) ? (i(), r("p", Pt, b(s(_).message), 1)) : E("", !0)
      ], 64))
    ], 8, pt));
  }
}), Y = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, u] of e)
    t[a] = u;
  return t;
}, Fa = /* @__PURE__ */ Y(At, [["__scopeId", "data-v-b933c7e9"]]), xt = ["aria-busy"], Rt = { class: "aloha-notifications__header" }, Ct = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, Et = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Ut = {
  key: 1,
  class: "aloha-notifications__status"
}, qt = ["href"], Mt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Nt = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, Bt = ["disabled"], Lt = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Ft = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, St = { class: "aloha-notifications__text" }, Ot = ["onClick"], Vt = ["datetime"], Dt = { class: "aloha-notifications__actions" }, jt = ["onClick"], Gt = ["disabled", "aria-label", "onClick"], Ht = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Wt = ["disabled"], zt = { class: "aloha-notifications__footer" }, Qt = ["disabled"], Xt = ["disabled"], Jt = /* @__PURE__ */ K({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = pe(), u = A(null), c = C(() => u.value === !0), {
      notifications: _,
      unreadCount: f,
      loading: y,
      mutating: $,
      error: n,
      hasMore: d,
      loadMore: v,
      reload: p,
      dismiss: h,
      clear: g
    } = lt(20, c), R = C(() => a.loginUrl(H())), k = C(() => u.value === !1 || n.value instanceof w && n.value.status === 401), m = {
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
    function M(L) {
      return m[L.type];
    }
    async function x(L) {
      L.post_id !== null && (await h(L.id), t("open-post", L.post_id));
    }
    async function T(L) {
      await h(L.id), t("open-actor", L.actor_id);
    }
    function X(L) {
      const U = new Date(L);
      return Number.isNaN(U.getTime()) ? L : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(U);
    }
    function H() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (L, U) => (i(), r("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(y)
    }, [
      l("header", Rt, [
        U[4] || (U[4] = l("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        u.value ? (i(), r("span", Ct, b(s(f)) + " unread ", 1)) : E("", !0)
      ]),
      u.value === null ? (i(), r("p", Et, " Checking your session… ")) : k.value ? (i(), r("p", Ut, [
        l("a", { href: R.value }, "Sign in to see notifications", 8, qt)
      ])) : s(y) && s(_).length === 0 ? (i(), r("p", Mt, " Loading notifications… ")) : s(n) && s(_).length === 0 ? (i(), r("div", Nt, [
        l("p", null, b(s(n).message), 1),
        l("button", {
          type: "button",
          disabled: s(y),
          onClick: U[0] || (U[0] = //@ts-ignore
          (...B) => s(p) && s(p)(...B))
        }, "Try again", 8, Bt)
      ])) : s(_).length === 0 ? (i(), r("p", Lt, " No notifications yet. ")) : (i(), r(S, { key: 5 }, [
        l("ul", Ft, [
          (i(!0), r(S, null, W(s(_), (B) => (i(), r("li", {
            key: B.id,
            class: "aloha-notifications__item"
          }, [
            l("p", St, [
              l("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (Z) => T(B)
              }, " @" + b(B.actor_id), 9, Ot),
              O(" " + b(M(B)), 1)
            ]),
            l("time", {
              class: "aloha-notifications__time",
              datetime: B.created_at
            }, b(X(B.created_at)), 9, Vt),
            l("div", Dt, [
              B.post_id ? (i(), r("button", {
                key: 0,
                type: "button",
                onClick: (Z) => x(B)
              }, " View post ", 8, jt)) : E("", !0),
              l("button", {
                type: "button",
                disabled: s($),
                "aria-label": `Dismiss notification from ${B.actor_id}`,
                onClick: (Z) => s(h)(B.id)
              }, " Dismiss ", 8, Gt)
            ])
          ]))), 128))
        ]),
        s(n) ? (i(), r("p", Ht, [
          O(b(s(n).message) + " ", 1),
          l("button", {
            type: "button",
            disabled: s(y),
            onClick: U[1] || (U[1] = //@ts-ignore
            (...B) => s(v) && s(v)(...B))
          }, "Try again", 8, Wt)
        ])) : E("", !0),
        l("div", zt, [
          s(d) && !s(n) ? (i(), r("button", {
            key: 0,
            type: "button",
            disabled: s(y),
            onClick: U[2] || (U[2] = //@ts-ignore
            (...B) => s(v) && s(v)(...B))
          }, b(s(y) ? "Loading…" : "Load more"), 9, Qt)) : E("", !0),
          l("button", {
            type: "button",
            disabled: s($),
            onClick: U[3] || (U[3] = //@ts-ignore
            (...B) => s(g) && s(g)(...B))
          }, " Clear all ", 8, Xt)
        ])
      ], 64))
    ], 8, xt));
  }
}), Sa = /* @__PURE__ */ Y(Jt, [["__scopeId", "data-v-5c1ebb69"]]), Kt = ["aria-label"], Yt = { class: "aloha-post-card__header" }, Zt = { class: "aloha-post-card__author" }, eo = ["datetime"], to = {
  key: 0,
  class: "aloha-post-card__warning"
}, oo = { class: "aloha-post-card__content" }, ao = {
  key: 1,
  class: "aloha-post-card__content"
}, so = {
  key: 2,
  class: "aloha-post-card__quote"
}, no = ["href"], lo = { key: 1 }, io = { key: 2 }, ro = {
  key: 3,
  class: "aloha-post-card__poll"
}, uo = { key: 0 }, co = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, po = {
  key: 4,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, fo = ["src", "poster", "aria-label"], ho = ["src", "aria-label"], _o = ["src", "alt"], vo = /* @__PURE__ */ K({
  __name: "PostCard",
  props: {
    post: {}
  },
  setup(o) {
    const e = o, t = C(() => $(e.post.published_at)), a = C(() => {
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
    }), _ = C(() => /^https?:\/\//i.test(c.value)), f = C(() => {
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
    function y(n) {
      const d = e.post.poll;
      return !d || d.votes_count <= 0 ? 0 : Math.round(n / d.votes_count * 100);
    }
    function $(n) {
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
      var v;
      return i(), r("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        l("header", Yt, [
          l("span", Zt, "@" + b(o.post.author_id), 1),
          l("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, b(t.value), 9, eo)
        ]),
        o.post.content_warning ? (i(), r("details", to, [
          l("summary", null, "Content warning: " + b(o.post.content_warning), 1),
          l("p", oo, b(o.post.content), 1)
        ])) : (i(), r("p", ao, b(o.post.content), 1)),
        c.value ? (i(), r("p", so, [
          d[0] || (d[0] = l("span", null, "Quoting", -1)),
          _.value ? (i(), r("a", {
            key: 0,
            href: c.value,
            target: "_blank",
            rel: "noopener noreferrer"
          }, b(c.value), 9, no)) : (i(), r("span", lo, b(c.value), 1)),
          f.value ? (i(), r("span", io, "(" + b(f.value) + ")", 1)) : E("", !0)
        ])) : E("", !0),
        o.post.poll ? (i(), r("fieldset", ro, [
          l("legend", null, [
            O(b(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            a.value ? (i(), r("span", uo, " (ended)")) : E("", !0)
          ]),
          l("ul", null, [
            (i(!0), r(S, null, W(o.post.poll.options, (p, h) => (i(), r("li", { key: h }, [
              O(b(p.title) + " ", 1),
              u.value ? (i(), r(S, { key: 0 }, [
                l("span", null, "(" + b(p.votes_count) + " votes, " + b(y(p.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (i(), r("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: Ge({ width: `${y(p.votes_count)}%` })
                }, null, 4)) : E("", !0)
              ], 64)) : E("", !0)
            ]))), 128))
          ]),
          u.value ? (i(), r("p", co, b(o.post.poll.votes_count) + " votes · " + b(o.post.poll.voters_count) + " voters ", 1)) : E("", !0)
        ])) : E("", !0),
        (v = o.post.attachments) != null && v.length ? (i(), r("ul", po, [
          (i(!0), r(S, null, W(o.post.attachments, (p) => (i(), r("li", {
            key: p.id
          }, [
            p.media_type === "video" ? (i(), r("video", {
              key: 0,
              src: p.url,
              poster: p.thumbnail_url ?? void 0,
              "aria-label": p.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, fo)) : p.media_type === "audio" ? (i(), r("audio", {
              key: 1,
              src: p.url,
              "aria-label": p.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, ho)) : (i(), r("img", {
              key: 2,
              src: p.thumbnail_url ?? p.url,
              alt: p.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, _o))
          ]))), 128))
        ])) : E("", !0)
      ], 8, Kt);
    };
  }
}), me = /* @__PURE__ */ Y(vo, [["__scopeId", "data-v-48ec233f"]]), yo = ["aria-busy"], mo = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, bo = {
  key: 1,
  class: "aloha-composer__status"
}, go = ["href"], wo = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, $o = {
  key: 0,
  class: "aloha-composer__reply-context"
}, ko = {
  key: 1,
  class: "aloha-composer__quote-context"
}, Io = ["for"], To = ["id", "aria-invalid", "aria-describedby"], Po = ["id"], Ao = { class: "aloha-composer__toggle" }, xo = {
  key: 2,
  class: "aloha-composer__field"
}, Ro = ["for"], Co = ["id", "aria-invalid"], Eo = { class: "aloha-composer__count" }, Uo = { class: "aloha-composer__toggle" }, qo = {
  key: 3,
  class: "aloha-composer__poll"
}, Mo = ["for"], No = ["id", "onUpdate:modelValue", "aria-invalid"], Bo = ["aria-label", "onClick"], Lo = { class: "aloha-composer__toggle" }, Fo = { class: "aloha-composer__toggle" }, So = { class: "aloha-composer__field" }, Oo = ["for"], Vo = ["id"], Do = ["value"], jo = {
  key: 1,
  class: "aloha-composer__count"
}, Go = { class: "aloha-composer__field" }, Ho = ["for"], Wo = ["id"], zo = {
  key: 4,
  class: "aloha-composer__field"
}, Qo = ["for"], Xo = ["id", "aria-invalid", "aria-describedby"], Jo = ["id"], Ko = { class: "aloha-composer__field" }, Yo = ["for"], Zo = ["id"], ea = ["value"], ta = {
  key: 5,
  class: "aloha-composer__error",
  role: "alert"
}, oa = {
  key: 6,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, aa = ["disabled"];
let sa = 0;
const na = /* @__PURE__ */ K({
  __name: "PostComposer",
  props: {
    inReplyToId: { default: null },
    quotedPostId: { default: null },
    defaultVisibility: { default: "public" },
    defaultRecipientIds: { default: () => [] }
  },
  emits: ["created", "cancelReply", "cancelQuote"],
  setup(o, { emit: e }) {
    const t = o, a = e, u = pe(), c = st(), { submitting: _, error: f, submit: y, resetError: $ } = nt(), n = `aloha-composer-${++sa}`, d = A(null), v = A(""), p = A(""), h = A(!1), g = A(t.defaultVisibility), R = A(t.defaultRecipientIds.join(", ")), k = A(!1), m = A(["", ""]), M = A(!1), x = A(!1), T = A(3600), X = [
      { value: 300, label: "5 minutes" },
      { value: 3600, label: "1 hour" },
      { value: 86400, label: "1 day" },
      { value: 604800, label: "7 days" }
    ], H = A("everyone"), L = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], U = A(!1), B = C(() => Array.from(v.value).length), Z = C(() => Array.from(p.value).length), fe = C(() => B.value > le), ge = C(() => Z.value > ie), we = C(() => [...new Set(
      R.value.split(/[\s,;]+/).map((V) => V.trim()).filter((V) => V !== "")
    )]), $e = C(() => g.value === "direct" && we.value.length === 0 && t.inReplyToId === null), oe = C(() => m.value.map((V) => V.trim())), ke = C(() => k.value && (oe.value.length < 2 || oe.value.length > 4 || oe.value.some((V) => V === "" || Array.from(V).length > 50)));
    function Me() {
      m.value.length < 4 && (m.value = [...m.value, ""]);
    }
    function Ne(V) {
      m.value.length > 2 && (m.value = m.value.filter((I, P) => P !== V));
    }
    const Ie = C(() => !c.isEnabled("posts")), Be = C(() => {
      switch (c.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), Te = C(() => d.value === !0 && !Ie.value && v.value.trim() !== "" && !fe.value && !ge.value && !$e.value && !ke.value && !_.value), Le = C(() => f.value instanceof w ? f.value.fields : {}), Fe = C(() => u.loginUrl(Oe()));
    de(async () => {
      try {
        d.value = await u.currentUser() !== null;
      } catch {
        d.value = !1;
      }
    });
    async function Se() {
      if (U.value = !1, $(), !Te.value)
        return;
      const V = await y({
        content: v.value,
        visibility: g.value,
        contentWarning: h.value ? p.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: H.value === "everyone" ? null : H.value,
        quotedPostId: t.quotedPostId,
        recipientIds: g.value === "direct" ? we.value : void 0,
        poll: k.value ? {
          options: oe.value,
          multiple: M.value,
          hideTotals: x.value,
          expiresInSeconds: T.value
        } : void 0
      });
      V !== null && (v.value = "", p.value = "", R.value = "", k.value = !1, m.value = ["", ""], M.value = !1, x.value = !1, T.value = 3600, h.value = !1, U.value = !0, a("created", V));
    }
    function Oe() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (V, I) => (i(), r("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(_)
    }, [
      d.value === null ? (i(), r("p", mo, " Checking your session… ")) : d.value === !1 ? (i(), r("p", bo, [
        l("a", { href: Fe.value }, "Sign in to post", 8, go)
      ])) : Ie.value ? (i(), r("p", wo, " Posting is not available on this instance. " + b(Be.value), 1)) : (i(), r("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: He(Se, ["prevent"])
      }, [
        o.inReplyToId !== null ? (i(), r("div", $o, [
          I[12] || (I[12] = l("span", null, "Replying to a post", -1)),
          l("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: I[0] || (I[0] = (P) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : E("", !0),
        o.quotedPostId !== null ? (i(), r("div", ko, [
          I[13] || (I[13] = l("span", null, "Quoting a post", -1)),
          l("button", {
            type: "button",
            class: "aloha-composer__quote-cancel",
            onClick: I[1] || (I[1] = (P) => a("cancelQuote"))
          }, " Cancel quote ")
        ])) : E("", !0),
        l("label", {
          for: `${n}-content`,
          class: "aloha-composer__label"
        }, b(o.inReplyToId !== null ? "Write a reply" : o.quotedPostId !== null ? "Write a quote post" : "What's new?"), 9, Io),
        G(l("textarea", {
          id: `${n}-content`,
          "onUpdate:modelValue": I[2] || (I[2] = (P) => v.value = P),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": fe.value,
          "aria-describedby": `${n}-count`
        }, null, 8, To), [
          [ae, v.value]
        ]),
        l("p", {
          id: `${n}-count`,
          class: We(["aloha-composer__count", { "aloha-composer__count--over": fe.value }])
        }, b(B.value) + " / " + b(s(le)), 11, Po),
        l("label", Ao, [
          G(l("input", {
            "onUpdate:modelValue": I[3] || (I[3] = (P) => h.value = P),
            type: "checkbox"
          }, null, 512), [
            [se, h.value]
          ]),
          I[14] || (I[14] = O(" Content warning ", -1))
        ]),
        h.value ? (i(), r("div", xo, [
          l("label", {
            for: `${n}-warning`
          }, "Content warning", 8, Ro),
          G(l("input", {
            id: `${n}-warning`,
            "onUpdate:modelValue": I[4] || (I[4] = (P) => p.value = P),
            type: "text",
            "aria-invalid": ge.value
          }, null, 8, Co), [
            [ae, p.value]
          ]),
          l("p", Eo, b(Z.value) + " / " + b(s(ie)), 1)
        ])) : E("", !0),
        l("label", Uo, [
          G(l("input", {
            "onUpdate:modelValue": I[5] || (I[5] = (P) => k.value = P),
            type: "checkbox"
          }, null, 512), [
            [se, k.value]
          ]),
          I[15] || (I[15] = O(" Add poll ", -1))
        ]),
        k.value ? (i(), r("fieldset", qo, [
          I[18] || (I[18] = l("legend", null, "Poll", -1)),
          (i(!0), r(S, null, W(m.value, (P, j) => (i(), r("div", {
            key: j,
            class: "aloha-composer__poll-option"
          }, [
            l("label", {
              for: `${n}-poll-option-${j}`
            }, "Option " + b(j + 1), 9, Mo),
            G(l("input", {
              id: `${n}-poll-option-${j}`,
              "onUpdate:modelValue": (Pe) => m.value[j] = Pe,
              type: "text",
              "aria-invalid": P.trim() !== "" && Array.from(P.trim()).length > 50
            }, null, 8, No), [
              [ae, m.value[j]]
            ]),
            m.value.length > 2 ? (i(), r("button", {
              key: 0,
              type: "button",
              "aria-label": `Remove poll option ${j + 1}`,
              onClick: (Pe) => Ne(j)
            }, " Remove ", 8, Bo)) : E("", !0)
          ]))), 128)),
          m.value.length < 4 ? (i(), r("button", {
            key: 0,
            type: "button",
            class: "aloha-composer__poll-add",
            onClick: Me
          }, " Add option ")) : E("", !0),
          l("label", Lo, [
            G(l("input", {
              "onUpdate:modelValue": I[6] || (I[6] = (P) => M.value = P),
              type: "checkbox"
            }, null, 512), [
              [se, M.value]
            ]),
            I[16] || (I[16] = O(" Multiple choice ", -1))
          ]),
          l("label", Fo, [
            G(l("input", {
              "onUpdate:modelValue": I[7] || (I[7] = (P) => x.value = P),
              type: "checkbox"
            }, null, 512), [
              [se, x.value]
            ]),
            I[17] || (I[17] = O(" Hide totals until the poll ends ", -1))
          ]),
          l("div", So, [
            l("label", {
              for: `${n}-poll-expiry`
            }, "Poll ends after", 8, Oo),
            G(l("select", {
              id: `${n}-poll-expiry`,
              "onUpdate:modelValue": I[8] || (I[8] = (P) => T.value = P)
            }, [
              (i(), r(S, null, W(X, (P) => l("option", {
                key: P.value,
                value: P.value
              }, b(P.label), 9, Do)), 64))
            ], 8, Vo), [
              [_e, T.value]
            ])
          ]),
          ke.value ? (i(), r("p", jo, " A poll needs 2 to 4 options of at most 50 characters. ")) : E("", !0)
        ])) : E("", !0),
        l("div", Go, [
          l("label", {
            for: `${n}-visibility`
          }, "Visibility", 8, Ho),
          G(l("select", {
            id: `${n}-visibility`,
            "onUpdate:modelValue": I[9] || (I[9] = (P) => g.value = P)
          }, [...I[19] || (I[19] = [
            l("option", { value: "public" }, "Public", -1),
            l("option", { value: "unlisted" }, "Unlisted", -1),
            l("option", { value: "followers" }, "Followers only", -1),
            l("option", { value: "direct" }, "Direct", -1)
          ])], 8, Wo), [
            [_e, g.value]
          ])
        ]),
        g.value === "direct" ? (i(), r("div", zo, [
          l("label", {
            for: `${n}-recipients`
          }, "Recipients", 8, Qo),
          G(l("input", {
            id: `${n}-recipients`,
            "onUpdate:modelValue": I[10] || (I[10] = (P) => R.value = P),
            type: "text",
            placeholder: "bob, carol",
            "aria-invalid": $e.value,
            "aria-describedby": `${n}-recipients-hint`
          }, null, 8, Xo), [
            [ae, R.value]
          ]),
          l("p", {
            id: `${n}-recipients-hint`,
            class: "aloha-composer__count"
          }, [
            o.inReplyToId !== null ? (i(), r(S, { key: 0 }, [
              O(" Leave blank to reply to the conversation participants, or add local account IDs separated by commas. ")
            ], 64)) : (i(), r(S, { key: 1 }, [
              O(" Local account IDs, separated by commas. ")
            ], 64))
          ], 8, Jo)
        ])) : E("", !0),
        l("div", Ko, [
          l("label", {
            for: `${n}-reply-policy`
          }, "Who can reply", 8, Yo),
          G(l("select", {
            id: `${n}-reply-policy`,
            "onUpdate:modelValue": I[11] || (I[11] = (P) => H.value = P)
          }, [
            (i(), r(S, null, W(L, (P) => l("option", {
              key: P.value,
              value: P.value
            }, b(P.label), 9, ea)), 64))
          ], 8, Zo), [
            [_e, H.value]
          ])
        ]),
        s(f) ? (i(), r("p", ta, [
          O(b(s(f).message) + " ", 1),
          (i(!0), r(S, null, W(Le.value, (P, j) => (i(), r("span", {
            key: j,
            class: "aloha-composer__field-error"
          }, b(j) + ": " + b(P), 1))), 128))
        ])) : E("", !0),
        U.value ? (i(), r("p", oa, " Posted. ")) : E("", !0),
        l("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !Te.value
        }, b(s(_) ? "Posting…" : "Post"), 9, aa)
      ], 32))
    ], 8, yo));
  }
}), la = /* @__PURE__ */ Y(na, [["__scopeId", "data-v-3dbedffa"]]), ia = ["aria-busy"], ra = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, ua = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, ca = ["disabled"], da = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, pa = {
  key: 0,
  class: "aloha-post-detail__actions"
}, fa = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, ha = {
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
  class: "aloha-post-detail__error",
  role: "alert"
}, ba = ["disabled"], ga = ["disabled"], wa = {
  key: 2,
  class: "aloha-post-detail__error",
  role: "alert"
}, $a = ["disabled"], ka = /* @__PURE__ */ K({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = rt(C(() => e.postId)), { post: a, loading: u, error: c, reload: _, replies: f, repliesLoading: y, repliesError: $, hasMoreReplies: n, reloadReplies: d, loadMoreReplies: v } = t, p = A(!1), h = A(!1);
    async function g() {
      const R = p.value;
      p.value = !1, h.value = !1, R && await d();
    }
    return (R, k) => (i(), r("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(u)
    }, [
      s(u) && s(a) === null ? (i(), r("p", ra, " Loading post… ")) : s(c) && s(a) === null ? (i(), r("div", ua, [
        l("p", null, b(s(c).message), 1),
        l("button", {
          type: "button",
          disabled: s(u),
          onClick: k[0] || (k[0] = //@ts-ignore
          (...m) => s(_) && s(_)(...m))
        }, "Try again", 8, ca)
      ])) : s(a) === null ? (i(), r("p", da, " Post not found. ")) : (i(), r(S, { key: 3 }, [
        Ce(me, { post: s(a) }, null, 8, ["post"]),
        !p.value && !h.value ? (i(), r("div", pa, [
          l("button", {
            type: "button",
            class: "aloha-post-detail__reply-toggle",
            onClick: k[1] || (k[1] = (m) => p.value = !0)
          }, " Reply "),
          l("button", {
            type: "button",
            class: "aloha-post-detail__quote-toggle",
            onClick: k[2] || (k[2] = (m) => h.value = !0)
          }, " Quote ")
        ])) : (i(), Ae(la, {
          key: 1,
          "in-reply-to-id": p.value ? s(a).id : null,
          "quoted-post-id": h.value ? s(a).id : null,
          onCreated: g,
          onCancelReply: k[3] || (k[3] = (m) => p.value = !1),
          onCancelQuote: k[4] || (k[4] = (m) => h.value = !1)
        }, null, 8, ["in-reply-to-id", "quoted-post-id"])),
        l("section", fa, [
          k[9] || (k[9] = l("h3", null, "Replies", -1)),
          s(y) && s(f).length === 0 ? (i(), r("p", ha, " Loading replies… ")) : s($) && s(f).length === 0 ? (i(), r("div", _a, [
            l("p", null, b(s($).message), 1),
            l("button", {
              type: "button",
              disabled: s(y),
              onClick: k[5] || (k[5] = //@ts-ignore
              (...m) => s(d) && s(d)(...m))
            }, "Try again", 8, va)
          ])) : s(f).length === 0 ? (i(), r("p", ya, " No replies yet. ")) : (i(), r(S, { key: 3 }, [
            (i(!0), r(S, null, W(s(f), (m) => (i(), Ae(me, {
              key: m.id,
              post: m
            }, null, 8, ["post"]))), 128)),
            s($) ? (i(), r("p", ma, [
              O(b(s($).message) + " ", 1),
              l("button", {
                type: "button",
                disabled: s(y),
                onClick: k[6] || (k[6] = //@ts-ignore
                (...m) => s(d) && s(d)(...m))
              }, "Try again", 8, ba)
            ])) : E("", !0),
            s(n) ? (i(), r("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(y),
              onClick: k[7] || (k[7] = //@ts-ignore
              (...m) => s(v) && s(v)(...m))
            }, b(s(y) ? "Loading…" : "Load more replies"), 9, ga)) : E("", !0)
          ], 64))
        ]),
        s(c) ? (i(), r("p", wa, [
          O(b(s(c).message) + " ", 1),
          l("button", {
            type: "button",
            disabled: s(u),
            onClick: k[8] || (k[8] = //@ts-ignore
            (...m) => s(_) && s(_)(...m))
          }, "Try again", 8, $a)
        ])) : E("", !0)
      ], 64))
    ], 8, ia));
  }
}), Oa = /* @__PURE__ */ Y(ka, [["__scopeId", "data-v-5857a0fb"]]), Ia = ["aria-label", "aria-busy"], Ta = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Pa = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Aa = ["disabled"], xa = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Ra = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Ca = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Ea = ["disabled"], Ua = ["disabled"], qa = /* @__PURE__ */ K({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = C(() => {
      var v;
      return ((v = e.tag) == null ? void 0 : v.trim().replace(/^#/, "")) ?? "";
    }), a = C(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), u = C(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), c = C(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: _, loading: f, error: y, hasMore: $, loadMore: n, reload: d } = ut(e.limit, e.tag);
    return (v, p) => (i(), r("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(f)
    }, [
      s(f) && s(_).length === 0 ? (i(), r("p", Ta, b(u.value), 1)) : s(y) && s(_).length === 0 ? (i(), r("div", Pa, [
        l("p", null, b(s(y).message), 1),
        l("button", {
          type: "button",
          disabled: s(f),
          onClick: p[0] || (p[0] = //@ts-ignore
          (...h) => s(d) && s(d)(...h))
        }, "Try again", 8, Aa)
      ])) : s(_).length === 0 ? (i(), r("p", xa, b(c.value), 1)) : (i(), r(S, { key: 3 }, [
        l("ul", Ra, [
          (i(!0), r(S, null, W(s(_), (h) => (i(), r("li", {
            key: h.id
          }, [
            Ce(me, { post: h }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(y) ? (i(), r("p", Ca, [
          O(b(s(y).message) + " ", 1),
          l("button", {
            type: "button",
            disabled: s(f),
            onClick: p[1] || (p[1] = //@ts-ignore
            (...h) => s(n) && s(n)(...h))
          }, "Try again", 8, Ea)
        ])) : E("", !0),
        s($) && !s(y) ? (i(), r("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(f),
          onClick: p[2] || (p[2] = //@ts-ignore
          (...h) => s(n) && s(n)(...h))
        }, b(s(f) ? "Loading…" : "Load more"), 9, Ua)) : E("", !0)
      ], 64))
    ], 8, Ia));
  }
}), Va = /* @__PURE__ */ Y(qa, [["__scopeId", "data-v-af39db1b"]]);
class Da {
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
    const a = this.responses[Ma(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function Ma(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  Fa as ActorHeader,
  ze as CORE_API_VERSION,
  qe as CoreApi,
  Ye as DEFAULT_NOTIFICATION_LIMIT,
  Ke as DEFAULT_TIMELINE_LIMIT,
  Da as FakeHostBridge,
  J as HOST_BRIDGE_CONTRACT_VERSION,
  ie as MAX_CONTENT_WARNING_LENGTH,
  Ze as MAX_NOTIFICATION_LIMIT,
  le as MAX_POST_LENGTH,
  Ue as MAX_TIMELINE_LIMIT,
  Sa as NotificationList,
  me as PostCard,
  la as PostComposer,
  Oa as PostDetail,
  Va as PublicTimeline,
  ve as UI_VERSION,
  w as UiApiError,
  ee as UiTransportError,
  Je as assertHostBridgeCompatible,
  F as coreRoutes,
  La as createAlohaUi,
  Ma as fakeRequestKey,
  Ee as hostBridgeKey,
  be as isUiFailure,
  ye as normalizeNotificationLimit,
  re as normalizeTimelineLimit,
  ot as useActorProfile,
  st as useCapabilities,
  nt as useComposer,
  te as useCoreApi,
  pe as useHostBridge,
  lt as useNotifications,
  rt as usePostDetail,
  ut as usePublicTimeline
};
