var je = Object.defineProperty;
var Ge = (o, e, t) => e in o ? je(o, e, { enumerable: !0, configurable: !0, writable: !0, value: t }) : o[e] = t;
var G = (o, e, t) => Ge(o, typeof e != "symbol" ? e + "" : e, t);
import { inject as He, ref as B, shallowRef as X, watch as te, onBeforeUnmount as ce, onMounted as de, toValue as he, defineComponent as K, computed as U, openBlock as n, createElementBlock as l, unref as s, createElementVNode as r, toDisplayString as b, Fragment as O, createCommentVNode as q, createTextVNode as D, renderList as Q, normalizeStyle as We, withModifiers as ze, withDirectives as W, vModelText as se, normalizeClass as Qe, vModelCheckbox as ne, vModelSelect as ve, createVNode as Ee, createBlock as Ce } from "vue";
const _e = "0.8.0", Xe = "v1", J = 1, Je = [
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
      `HostBridge.apiBase must be a non-empty string; @alohasocial/ui ${_e} implements contract ${J}.`
    );
  for (const a of Je)
    if (typeof o[a] != "function")
      throw new Error(
        `HostBridge is missing the required "${a}" method; @alohasocial/ui ${_e} implements contract ${J}.`
      );
  const e = o.contractVersion === void 0 ? J : o.contractVersion;
  if (!Number.isInteger(e) || e !== J)
    throw new Error(
      `HostBridge contract ${String(e)} is not supported by @alohasocial/ui ${_e} (contract ${J}). Upgrade @alohasocial/ui and alohasocial/core together.`
    );
  const t = o.capabilities();
  for (const a of Ke)
    if (typeof (t == null ? void 0 : t[a]) != "boolean")
      throw new Error(
        `HostBridge.capabilities() must return a boolean "${a}" field; use false when the host does not provide it.`
      );
}
const Be = Symbol("alohasocial.host-bridge");
function Ya(o) {
  if (!o.bridge)
    throw new Error("createAlohaUi() needs a HostBridge.");
  return Ye(o.bridge), {
    install(e) {
      e.provide(Be, o.bridge);
    }
  };
}
function pe() {
  const o = He(Be);
  if (!o)
    throw new Error("No Aloha Social HostBridge was provided; install createAlohaUi() at the page boundary.");
  return o;
}
const N = `/api/${Xe}`, F = {
  publicTimeline: `${N}/timelines/public`,
  hashtagTimelinePattern: `${N}/timelines/tag/{tag}`,
  hashtagTimeline: (o) => `${N}/timelines/tag/${encodeURIComponent(o)}`,
  posts: `${N}/posts`,
  postPattern: `${N}/posts/{id}`,
  post: (o) => `${N}/posts/${encodeURIComponent(o)}`,
  postRepliesPattern: `${N}/posts/{id}/replies`,
  postReplies: (o) => `${N}/posts/${encodeURIComponent(o)}/replies`,
  postPollVotesPattern: `${N}/posts/{id}/poll/votes`,
  postPollVotes: (o) => `${N}/posts/${encodeURIComponent(o)}/poll/votes`,
  postFavouritePattern: `${N}/posts/{id}/favourite`,
  postFavourite: (o) => `${N}/posts/${encodeURIComponent(o)}/favourite`,
  postBookmarkPattern: `${N}/posts/{id}/bookmark`,
  postBookmark: (o) => `${N}/posts/${encodeURIComponent(o)}/bookmark`,
  postBoostPattern: `${N}/posts/{id}/boost`,
  postBoost: (o) => `${N}/posts/${encodeURIComponent(o)}/boost`,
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
class k extends Error {
  constructor(t, a, i, c = {}) {
    super(i);
    G(this, "status");
    G(this, "code");
    G(this, "fields");
    this.name = "UiApiError", this.status = t, this.code = a, this.fields = c;
  }
}
class oe extends Error {
  constructor(e = "The server could not be reached.") {
    super(e), this.name = "UiTransportError";
  }
}
function be(o) {
  return o instanceof k || o instanceof oe;
}
const Ze = 20, Ue = 40, et = 20, tt = 40, ie = 5e3, re = 200;
function ue(o) {
  return o === void 0 || !Number.isFinite(o) ? Ze : Math.min(Ue, Math.max(1, Math.trunc(o)));
}
function me(o) {
  return o === void 0 || !Number.isFinite(o) ? et : Math.min(tt, Math.max(1, Math.trunc(o)));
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
      throw new k(400, "invalid_tag", "A hashtag is required.");
    return this.timelinePage(F.hashtagTimeline(a), t);
  }
  async publicTimeline(e = {}) {
    return (await this.publicTimelinePage(e)).posts;
  }
  async hashtagTimeline(e, t = {}) {
    if (e.trim().replace(/^#/, "") === "")
      throw new k(400, "invalid_tag", "A hashtag is required.");
    return (await this.hashtagTimelinePage(e, t)).posts;
  }
  async getPostRepliesPage(e, t = {}) {
    if (e === "")
      throw new k(400, "invalid_post_id", "A post id is required.");
    return this.timelinePage(F.postReplies(e), t, "replies");
  }
  async getPostReplies(e, t = {}) {
    return (await this.getPostRepliesPage(e, t)).posts;
  }
  async getPost(e) {
    if (e === "")
      throw new k(400, "invalid_post_id", "A post id is required.");
    const t = await this.request({
      method: "GET",
      path: F.post(e)
    });
    if (!M(t) || !M(t.post))
      throw new k(502, "invalid_response", "The post response has no post object.");
    return t.post;
  }
  async getAccount(e) {
    if (e.trim() === "")
      throw new k(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "GET",
      path: F.account(e)
    });
    if (!M(t) || !M(t.account))
      throw new k(502, "invalid_response", "The account response has no account object.");
    return t.account;
  }
  async followAccount(e) {
    if (e.trim() === "")
      throw new k(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "POST",
      path: F.accountFollow(e)
    });
    return Re(t);
  }
  async unfollowAccount(e) {
    if (e.trim() === "")
      throw new k(400, "invalid_account_id", "An account id is required.");
    const t = await this.request({
      method: "DELETE",
      path: F.accountFollow(e)
    });
    return Re(t);
  }
  async notifications(e = {}) {
    const t = {
      limit: String(me(e.limit))
    };
    e.before !== void 0 && e.before !== "" && (t.before = e.before), e.beforeId !== void 0 && e.beforeId !== "" && (t.before_id = e.beforeId);
    const a = await this.request({
      method: "GET",
      path: F.notifications,
      query: t
    });
    if (!M(a) || !Array.isArray(a.notifications) || typeof a.unread_count != "number")
      throw new k(502, "invalid_response", "The notification response is incomplete.");
    const i = typeof a.has_more == "boolean", c = typeof a.next_before == "string" && a.next_before !== "" ? a.next_before : null, p = typeof a.next_before_id == "string" && a.next_before_id !== "" ? a.next_before_id : null;
    return {
      notifications: a.notifications,
      unreadCount: a.unread_count,
      // Older cores omit the cursor metadata; fall back to the page
      // length so a host on an old core keeps paging as before.
      hasMore: i ? a.has_more : a.notifications.length === me(e.limit),
      nextBefore: c,
      nextBeforeId: p ?? c
    };
  }
  async dismissNotification(e) {
    if (e.trim() === "")
      throw new k(400, "invalid_notification_id", "A notification id is required.");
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
    if (!M(e) || typeof e.cleared != "number")
      throw new k(502, "invalid_response", "The clear response has no count.");
    return e.cleared;
  }
  async notificationUnreadCount() {
    const e = await this.request({
      method: "GET",
      path: F.notificationsUnreadCount
    });
    if (!M(e) || typeof e.count != "number")
      throw new k(502, "invalid_response", "The unread-count response has no count.");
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
    if (!M(e) || !M(e.capabilities) || !M(e.viewer))
      throw new k(502, "invalid_response", "The capabilities response is incomplete.");
    const t = e.capabilities, a = t.features;
    if (typeof t.version != "number" || !M(a))
      throw new k(502, "invalid_response", "The capabilities response has no feature map.");
    const i = {};
    for (const [p, f] of Object.entries(a)) {
      if (!M(f) || typeof f.enabled != "boolean")
        throw new k(502, "invalid_response", `The capability "${p}" is malformed.`);
      i[p] = {
        enabled: f.enabled,
        reason: typeof f.reason == "string" ? f.reason : null
      };
    }
    const c = e.viewer;
    if (typeof c.authenticated != "boolean" || !Array.isArray(c.scopes))
      throw new k(502, "invalid_response", "The capabilities viewer section is malformed.");
    return {
      capabilities: {
        version: t.version,
        features: i
      },
      viewer: {
        authenticated: c.authenticated,
        scopes: c.scopes.filter((p) => typeof p == "string")
      }
    };
  }
  async createPost(e) {
    var w, y;
    const t = e.content.trim(), a = Array.from(t).length;
    if (a === 0)
      throw new k(400, "invalid_post", "A post needs text.");
    if (a > ie)
      throw new k(
        400,
        "invalid_post",
        `A post may be at most ${ie} characters long.`
      );
    const i = ((w = e.contentWarning) == null ? void 0 : w.trim()) ?? "";
    if (Array.from(i).length > re)
      throw new k(
        400,
        "invalid_post",
        `A content warning may be at most ${re} characters long.`
      );
    const c = e.visibility ?? "public", p = [...new Set(
      (e.recipientIds ?? []).map((v) => v.trim()).filter((v) => v !== "")
    )];
    if (p.length > 0 && c !== "direct")
      throw new k(
        400,
        "invalid_post",
        "Recipients are only used by direct posts.",
        { recipient_ids: "Recipients are only used by direct posts." }
      );
    const f = e.inReplyToId !== void 0 && e.inReplyToId !== null && e.inReplyToId.trim() !== "";
    if (c === "direct" && p.length === 0 && !f)
      throw new k(
        400,
        "invalid_post",
        "A direct post needs at least one local recipient.",
        { recipient_ids: "A direct post needs at least one local recipient." }
      );
    const g = {
      content: e.content,
      visibility: c
    };
    i !== "" && (g.content_warning = i), f && (g.in_reply_to_id = e.inReplyToId), e.replyPolicy !== void 0 && e.replyPolicy !== null && e.replyPolicy !== "" && (g.reply_policy = e.replyPolicy);
    const I = ((y = e.quotedPostId) == null ? void 0 : y.trim()) ?? "";
    I !== "" && (g.quoted_post_id = I);
    let u = null;
    if (e.poll !== void 0 && e.poll !== null) {
      const v = e.poll.options.map(($) => $.trim());
      if (v.length < 2 || v.length > 4 || v.some(($) => $ === "" || Array.from($).length > 50))
        throw new k(
          400,
          "invalid_post",
          "A poll needs between 2 and 4 options of at most 50 characters.",
          { poll: "A poll needs between 2 and 4 options of at most 50 characters." }
        );
      const d = e.poll.expiresInSeconds;
      if (!Number.isInteger(d) || d < 300 || d > 604800)
        throw new k(
          400,
          "invalid_post",
          "A poll expiry must be between 300 and 604800 seconds.",
          { poll: "A poll expiry must be between 300 and 604800 seconds." }
        );
      u = {
        options: v,
        multiple: e.poll.multiple ?? !1,
        hide_totals: e.poll.hideTotals ?? !1,
        expires_in: d
      };
    }
    c === "direct" && p.length > 0 && (g.recipient_ids = p), u !== null && (g.poll = u);
    const h = [...new Set(
      (e.attachmentIds ?? []).map((v) => v.trim()).filter((v) => v !== "")
    )];
    h.length > 0 && (g.attachment_ids = h);
    const _ = await this.request({
      method: "POST",
      path: F.posts,
      body: g
    });
    if (!M(_) || !M(_.post))
      throw new k(502, "invalid_response", "The post response has no post object.");
    return _.post;
  }
  /**
   * Vote in a local poll. The core validates the positions (range,
   * duplicates, single vs multiple choice) and answers the updated
   * poll projection with `voted`/`own_votes` merged in; an identical
   * retry is idempotent there, so callers may simply retry.
   */
  async votePoll(e, t) {
    if (e.trim() === "")
      throw new k(400, "invalid_post", "A poll vote needs a post id.");
    if (t.length === 0 || t.some((i) => !Number.isInteger(i) || i < 0))
      throw new k(
        400,
        "invalid_post",
        "choices must be a non-empty list of poll option positions.",
        { choices: "choices must be a non-empty list of poll option positions." }
      );
    const a = await this.request({
      method: "POST",
      path: F.postPollVotes(e),
      body: { choices: t }
    });
    if (!M(a) || !M(a.poll))
      throw new k(502, "invalid_response", "The poll vote response has no poll object.");
    return a.poll;
  }
  /** Favourite a post (idempotent); answers the post with `favourited` set. */
  async favouritePost(e) {
    return this.engagementPost("POST", F.postFavourite(e));
  }
  /** Remove the viewer's favourite from a post (no-op when absent). */
  async unfavouritePost(e) {
    return this.engagementPost("DELETE", F.postFavourite(e));
  }
  /** Bookmark a post privately (idempotent); answers with `bookmarked` set. */
  async bookmarkPost(e) {
    return this.engagementPost("POST", F.postBookmark(e));
  }
  /** Remove the viewer's bookmark from a post (no-op when absent). */
  async unbookmarkPost(e) {
    return this.engagementPost("DELETE", F.postBookmark(e));
  }
  /** Boost (share) a post; answers the created or stored boost. */
  async boostPost(e) {
    const t = await this.request({
      method: "POST",
      path: F.postBoost(e)
    });
    if (!M(t) || !M(t.boost))
      throw new k(502, "invalid_response", "The boost response has no boost object.");
    return t.boost;
  }
  /** Remove the viewer's boost from a post (no-op when absent). */
  async unboostPost(e) {
    await this.request({ method: "DELETE", path: F.postBoost(e) });
  }
  async engagementPost(e, t) {
    const a = await this.request({ method: e, path: t });
    if (!M(a) || !M(a.post))
      throw new k(502, "invalid_response", "The engagement response has no post object.");
    return a.post;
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
    if (!M(t) || !Array.isArray(t.feeds))
      throw new k(502, "invalid_response", "The feed list response has no feeds array.");
    return t.feeds;
  }
  /**
   * Saves a generator. The core resolves it on the AppView first, so an
   * unknown or non-generator URI fails before anything is stored.
   */
  async subscribeAtprotoFeed(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new k(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.pinned !== void 0 && (a.pinned = t.pinned), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "POST",
      path: F.atprotoFeeds,
      body: a
    });
    if (!M(i) || !M(i.feed))
      throw new k(502, "invalid_response", "The subscribe response has no feed object.");
    return i.feed;
  }
  async unsubscribeAtprotoFeed(e, t) {
    if (!e.startsWith("at://"))
      throw new k(400, "invalid_feed", "A feed must be an at:// URI.");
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
    if (!M(t) || !Array.isArray(t.feeds))
      throw new k(502, "invalid_response", "The suggested-feeds response has no feeds array.");
    return t.feeds;
  }
  /**
   * One bounded page of a generator. `cursor` is the AppView's own token;
   * the UI passes it back unchanged on the next page.
   */
  async atprotoFeedTimeline(e, t = {}) {
    if (!e.startsWith("at://"))
      throw new k(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { feed: e };
    t.limit !== void 0 && (a.limit = String(Math.min(Ue, Math.max(1, Math.trunc(t.limit))))), t.cursor !== void 0 && t.cursor !== "" && (a.cursor = t.cursor), t.accountDid !== void 0 && t.accountDid !== "" && (a.account_did = t.accountDid);
    const i = await this.request({
      method: "GET",
      path: F.atprotoFeedTimeline,
      query: a
    });
    if (!M(i) || !Array.isArray(i.feed))
      throw new k(502, "invalid_response", "The feed timeline response has no feed array.");
    return {
      feed: i.feed,
      cursor: typeof i.cursor == "string" ? i.cursor : null
    };
  }
  /** Resolves a generator without subscribing — the preview card. */
  async atprotoFeedGenerator(e, t) {
    if (!e.startsWith("at://"))
      throw new k(400, "invalid_feed", "A feed must be an at:// URI.");
    const a = { uri: e };
    t !== void 0 && t !== "" && (a.account_did = t);
    const i = await this.request({
      method: "GET",
      path: F.atprotoFeedGenerator,
      query: a
    });
    if (!M(i) || !M(i.feed))
      throw new k(502, "invalid_response", "The generator response has no feed object.");
    return i.feed;
  }
  async timelinePage(e, t, a = "posts") {
    var h, _;
    const i = {
      limit: String(ue(t.limit))
    };
    t.before !== void 0 && t.before !== "" && (i.before = t.before), t.beforeId !== void 0 && t.beforeId !== "" && (i.before_id = t.beforeId);
    const c = await this.request({
      method: "GET",
      path: e,
      query: i
    }), p = c == null ? void 0 : c[a];
    if (!c || !Array.isArray(p))
      throw new k(502, "invalid_response", "The timeline response has no posts array.");
    const f = p, g = typeof c.next_before == "string" && c.next_before !== "" ? c.next_before : null, I = typeof c.next_before_id == "string" && c.next_before_id !== "" ? c.next_before_id : null, u = typeof c.has_more == "boolean";
    return {
      posts: f,
      // Older cores omit the cursor metadata. Fall back to the last
      // row's timestamp/id so an old core still pages, knowing the
      // identical-timestamp seam stays with that core.
      hasMore: u ? c.has_more : f.length === ue(t.limit),
      nextBefore: g ?? (u ? null : ((h = f.at(-1)) == null ? void 0 : h.published_at) ?? null),
      nextBeforeId: I ?? (u ? null : ((_ = f.at(-1)) == null ? void 0 : _.id) ?? null)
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
      throw new oe();
    }
    if (t.status < 200 || t.status >= 300)
      throw ot(t);
    if (t.body === "")
      return;
    let a;
    try {
      a = JSON.parse(t.body);
    } catch {
      throw new k(502, "invalid_response", "The server returned invalid JSON.");
    }
    return a;
  }
}
function Re(o) {
  if (!M(o) || !M(o.relationship))
    throw new k(502, "invalid_response", "The relationship response is missing.");
  const e = o.relationship;
  if (typeof e.following != "boolean" || typeof e.followed_by != "boolean" || typeof e.blocking != "boolean" || typeof e.muting != "boolean")
    throw new k(502, "invalid_response", "The relationship response is incomplete.");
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
    return new k(o.status, "http_error", `The request failed with status ${o.status}.`);
  }
  const t = M(e) && M(e.error) ? e.error : null, a = typeof (t == null ? void 0 : t.code) == "string" && t.code !== "" ? t.code : "http_error", i = typeof (t == null ? void 0 : t.message) == "string" && t.message !== "" ? t.message : `The request failed with status ${o.status}.`, c = M(t == null ? void 0 : t.fields) ? at(t.fields) : {};
  return new k(o.status, a, i, c);
}
function at(o) {
  const e = {};
  for (const [t, a] of Object.entries(o))
    typeof a == "string" && (e[t] = a);
  return e;
}
function M(o) {
  return typeof o == "object" && o !== null && !Array.isArray(o);
}
function Y() {
  return new qe(pe());
}
function z(o) {
  return be(o) ? o : new oe();
}
function st(o) {
  const e = Y(), t = B(null), a = B(!0), i = B(!1), c = X(null);
  let p = 0, f = !1;
  async function g() {
    var _;
    const u = o.value.trim(), h = ++p;
    if (c.value = null, u === "") {
      t.value = null, a.value = !1, c.value = new k(400, "invalid_account_id", "An account id is required.");
      return;
    }
    a.value = !0, ((_ = t.value) == null ? void 0 : _.id) !== u && (t.value = null);
    try {
      const w = await e.getAccount(u);
      !f && h === p && (t.value = w);
    } catch (w) {
      !f && h === p && (c.value = z(w));
    } finally {
      !f && h === p && (a.value = !1);
    }
  }
  async function I() {
    var _, w;
    const u = t.value;
    if (u === null || u.relationship === null || i.value)
      return;
    const h = p;
    i.value = !0, c.value = null;
    try {
      const y = u.relationship.following ? await e.unfollowAccount(u.id) : await e.followAccount(u.id);
      !f && h === p && ((_ = t.value) == null ? void 0 : _.id) === u.id && (t.value = { ...t.value, relationship: y });
    } catch (y) {
      !f && h === p && ((w = t.value) == null ? void 0 : w.id) === u.id && (c.value = z(y));
    } finally {
      !f && h === p && (i.value = !1);
    }
  }
  return te(o, () => void g(), { immediate: !0 }), ce(() => {
    f = !0;
  }), {
    account: t,
    loading: a,
    busy: i,
    error: c,
    toggleFollow: I,
    reload: g
  };
}
const le = /* @__PURE__ */ new WeakMap();
function nt(o, e = !1) {
  let t = le.get(o);
  return (t === void 0 || e) && (t = new qe(o).capabilities(), le.set(o, t), t.catch(() => {
    le.get(o) === t && le.delete(o);
  })), t;
}
function lt() {
  const o = pe(), e = B(null), t = B(null), a = B(!1), i = X(null);
  let c = !1;
  async function p(u) {
    a.value = !0, i.value = null;
    try {
      const h = await nt(o, u);
      e.value = h.capabilities, t.value = h.viewer;
    } catch (h) {
      i.value = z(h);
    } finally {
      a.value = !1;
    }
  }
  function f() {
    c || (c = !0, p(!1));
  }
  return f(), {
    manifest: e,
    viewer: t,
    loading: a,
    error: i,
    isEnabled: (u) => {
      var _;
      const h = e.value;
      return h === null ? !0 : ((_ = h.features[u]) == null ? void 0 : _.enabled) === !0;
    },
    reason: (u) => {
      const h = e.value;
      if (h === null)
        return null;
      const _ = h.features[u];
      return _ === void 0 ? "not_configured" : _.reason;
    },
    reload: () => p(!0)
  };
}
function it() {
  const o = Y(), e = B(!1), t = X(null);
  async function a(i) {
    if (e.value)
      return null;
    e.value = !0, t.value = null;
    try {
      return await o.createPost(i);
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
  const t = Y(), a = me(o), i = B([]), c = B(0), p = B(!0), f = B(!1), g = X(null), I = B(!1);
  let u = !1, h = !1, _ = 0, w = null;
  function y() {
    _++, i.value = [], c.value = 0, I.value = !1, g.value = null, w = null, h = !1, p.value = !0;
  }
  async function v(R) {
    if (R)
      _++, h = !0;
    else if (p.value || !I.value)
      return;
    const m = _, P = R ? null : w;
    if (!R && (P === null || P.before === null && P.beforeId === null)) {
      I.value = !1;
      return;
    }
    p.value = !0, g.value = null;
    try {
      const x = await t.notifications(
        P === null ? { limit: a } : {
          limit: a,
          ...P.before !== null ? { before: P.before } : {},
          ...P.beforeId !== null ? { beforeId: P.beforeId } : {}
        }
      );
      if (u || m !== _)
        return;
      i.value = R ? x.notifications : ut(i.value, x.notifications), c.value = x.unreadCount, w = { before: x.nextBefore, beforeId: x.nextBeforeId }, I.value = x.hasMore && (x.nextBefore !== null || x.nextBeforeId !== null) && (x.nextBefore !== (P == null ? void 0 : P.before) || x.nextBeforeId !== (P == null ? void 0 : P.beforeId));
    } catch (x) {
      !u && m === _ && (g.value = z(x));
    } finally {
      !u && m === _ && (p.value = !1);
    }
  }
  async function d(R) {
    if (f.value)
      return;
    _++;
    const m = _;
    f.value = !0, g.value = null;
    try {
      if (await t.dismissNotification(R), u || _ !== m)
        return;
      const P = i.value.some((x) => x.id === R);
      i.value = i.value.filter((x) => x.id !== R), P && (c.value = Math.max(0, c.value - 1));
    } catch (P) {
      !u && _ === m && (g.value = z(P));
    } finally {
      f.value = !1;
    }
  }
  async function $() {
    if (!f.value) {
      _++, f.value = !0, g.value = null;
      try {
        if (await t.clearNotifications(), u)
          return;
        i.value = [], c.value = 0, I.value = !1, w = null;
      } catch (R) {
        u || (g.value = z(R));
      } finally {
        f.value = !1;
      }
    }
  }
  return e === void 0 ? de(() => {
    v(!0);
  }) : te(e, (R) => {
    R ? v(!0) : h && y();
  }, { immediate: !0 }), ce(() => {
    u = !0, _++;
  }), {
    notifications: i,
    unreadCount: c,
    loading: p,
    mutating: f,
    error: g,
    hasMore: I,
    loadMore: () => v(!1),
    reload: () => v(!0),
    dismiss: d,
    clear: $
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
  const e = Y(), t = B(null), a = B(!0), i = X(null), c = B([]), p = B(!0), f = X(null), g = B(!1);
  let I = !1, u = 0, h = 0, _ = null, w = null;
  async function y(d) {
    const $ = ++h, R = he(o);
    p.value = !0, f.value = null, d || (c.value = [], g.value = !1, _ = null, w = null);
    try {
      const m = d ? {
        ..._ !== null ? { before: _ } : {},
        ...w !== null ? { beforeId: w } : {}
      } : {}, P = await e.getPostRepliesPage(R, m);
      if (I || $ !== h)
        return;
      c.value = d ? [...c.value, ...P.posts] : P.posts, g.value = P.hasMore, _ = P.nextBefore, w = P.nextBeforeId;
    } catch (m) {
      !I && $ === h && (f.value = xe(m));
    } finally {
      !I && $ === h && (p.value = !1);
    }
  }
  async function v() {
    const d = ++u, $ = he(o);
    a.value = !0, i.value = null, t.value = null, y(!1);
    try {
      const R = await e.getPost($);
      if (I || d !== u)
        return;
      t.value = R;
    } catch (R) {
      !I && d === u && (i.value = xe(R));
    } finally {
      !I && d === u && (a.value = !1);
    }
  }
  return te(() => he(o), () => {
    v();
  }, { immediate: !0 }), ce(() => {
    I = !0, u++, h++;
  }), {
    post: t,
    loading: a,
    error: i,
    replies: c,
    repliesLoading: p,
    repliesError: f,
    hasMoreReplies: g,
    reload: v,
    reloadReplies: () => y(!1),
    loadMoreReplies: () => y(!0)
  };
}
function xe(o) {
  return be(o) ? o : new oe();
}
function dt(o, e) {
  const t = Y(), a = typeof o == "object" && o !== null && "value" in o ? o : null, i = a === null ? ue(o) : null, c = typeof e == "object" && e !== null && "value" in e ? e : null, p = c === null ? (e == null ? void 0 : e.trim()) ?? "" : "", f = B([]), g = B(!0), I = X(null), u = B(!1);
  let h = !1, _ = !1, w = 0, y = null;
  function v() {
    return a === null ? i : ue(a.value);
  }
  function d() {
    return c === null ? p : (c.value ?? "").trim().replace(/^#/, "");
  }
  async function $(m) {
    if (m)
      w++, _ = !0;
    else if (g.value || !u.value)
      return;
    const P = w, x = m ? null : y;
    if (!m && (x === null || x.before === null && x.beforeId === null)) {
      u.value = !1;
      return;
    }
    g.value = !0, I.value = null;
    const S = v(), E = d();
    try {
      const T = x === null ? { limit: S } : {
        limit: S,
        ...x.before !== null ? { before: x.before } : {},
        ...x.beforeId !== null ? { beforeId: x.beforeId } : {}
      }, L = E === "" ? await t.publicTimelinePage(T) : await t.hashtagTimelinePage(E, T);
      if (h || P !== w)
        return;
      f.value = m ? L.posts : pt(f.value, L.posts), y = {
        before: L.nextBefore,
        beforeId: L.nextBeforeId
      }, u.value = L.hasMore && (L.nextBefore !== null || L.nextBeforeId !== null) && (L.nextBefore !== (x == null ? void 0 : x.before) || L.nextBeforeId !== (x == null ? void 0 : x.beforeId));
    } catch (T) {
      !h && P === w && (I.value = ft(T));
    } finally {
      !h && P === w && (g.value = !1);
    }
  }
  de(() => {
    $(!0);
  });
  const R = [];
  return c !== null && R.push(c), a !== null && R.push(a), R.length > 0 && te(R, () => {
    _ && (f.value = [], y = null, u.value = !1, I.value = null, $(!0));
  }), ce(() => {
    h = !0, w++;
  }), {
    posts: f,
    loading: g,
    error: I,
    hasMore: u,
    loadMore: () => $(!1),
    reload: () => $(!0)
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
  return be(o) ? o : new oe();
}
const ht = ["aria-busy"], vt = {
  key: 0,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, _t = {
  key: 1,
  class: "aloha-actor__error",
  role: "alert"
}, mt = ["disabled"], yt = {
  key: 2,
  class: "aloha-actor__status",
  role: "status",
  "aria-live": "polite"
}, bt = { class: "aloha-actor__header" }, gt = {
  class: "aloha-actor__avatar",
  "aria-hidden": "true"
}, wt = { class: "aloha-actor__identity" }, $t = { class: "aloha-actor__name" }, kt = { class: "aloha-actor__handle" }, Tt = ["disabled", "aria-pressed"], It = { class: "aloha-actor__counts" }, Pt = {
  key: 0,
  class: "aloha-actor__state"
}, At = {
  key: 1,
  class: "aloha-actor__state"
}, Ct = {
  key: 0,
  class: "aloha-actor__error",
  role: "alert"
}, Rt = /* @__PURE__ */ K({
  __name: "ActorHeader",
  props: {
    accountId: {}
  },
  setup(o) {
    const e = o, t = U(() => e.accountId), { account: a, loading: i, busy: c, error: p, toggleFollow: f, reload: g } = st(t), I = U(() => {
      var v, d;
      const y = ((d = (v = a.value) == null ? void 0 : v.display_name) == null ? void 0 : d.trim()) ?? "";
      return y === "" ? "?" : Array.from(y).slice(0, 2).join("").toUpperCase();
    }), u = U(() => {
      var y, v;
      return ((v = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : v.blocking) === !0;
    }), h = U(() => {
      var y, v;
      return ((v = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : v.muting) === !0;
    }), _ = U(() => {
      var y;
      return ((y = a.value) == null ? void 0 : y.relationship) != null && !u.value;
    }), w = U(() => {
      var y, v;
      return ((v = (y = a.value) == null ? void 0 : y.relationship) == null ? void 0 : v.following) === !0;
    });
    return (y, v) => (n(), l("section", {
      class: "aloha-actor",
      "aria-label": "Account profile",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (n(), l("p", vt, " Loading profile… ")) : s(p) && s(a) === null ? (n(), l("div", _t, [
        r("p", null, b(s(p).message), 1),
        r("button", {
          type: "button",
          disabled: s(i),
          onClick: v[0] || (v[0] = //@ts-ignore
          (...d) => s(g) && s(g)(...d))
        }, "Try again", 8, mt)
      ])) : s(a) === null ? (n(), l("p", yt, " Account not found. ")) : (n(), l(O, { key: 3 }, [
        r("header", bt, [
          r("span", gt, b(I.value), 1),
          r("div", wt, [
            r("h2", $t, b(s(a).display_name), 1),
            r("p", kt, "@" + b(s(a).handle), 1)
          ]),
          _.value ? (n(), l("button", {
            key: 0,
            class: "aloha-actor__follow",
            type: "button",
            disabled: s(c),
            "aria-pressed": w.value,
            onClick: v[1] || (v[1] = //@ts-ignore
            (...d) => s(f) && s(f)(...d))
          }, b(w.value ? "Unfollow" : "Follow"), 9, Tt)) : q("", !0)
        ]),
        r("p", It, [
          r("span", null, [
            r("strong", null, b(s(a).followers_count), 1),
            v[2] || (v[2] = D(" followers", -1))
          ]),
          r("span", null, [
            r("strong", null, b(s(a).following_count), 1),
            v[3] || (v[3] = D(" following", -1))
          ]),
          u.value ? (n(), l("span", Pt, "Blocked")) : h.value ? (n(), l("span", At, "Muted")) : q("", !0)
        ]),
        s(p) ? (n(), l("p", Ct, b(s(p).message), 1)) : q("", !0)
      ], 64))
    ], 8, ht));
  }
}), Z = (o, e) => {
  const t = o.__vccOpts || o;
  for (const [a, i] of e)
    t[a] = i;
  return t;
}, Za = /* @__PURE__ */ Z(Rt, [["__scopeId", "data-v-b933c7e9"]]), xt = ["aria-busy"], Et = { class: "aloha-notifications__header" }, Bt = {
  key: 0,
  class: "aloha-notifications__badge",
  "aria-live": "polite"
}, Ut = {
  key: 0,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, qt = {
  key: 1,
  class: "aloha-notifications__status"
}, Mt = ["href"], Nt = {
  key: 2,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Ft = {
  key: 3,
  class: "aloha-notifications__error",
  role: "alert"
}, Lt = ["disabled"], St = {
  key: 4,
  class: "aloha-notifications__status",
  role: "status",
  "aria-live": "polite"
}, Vt = {
  class: "aloha-notifications__list",
  "aria-label": "Notification events"
}, Ot = { class: "aloha-notifications__text" }, Dt = ["onClick"], jt = ["datetime"], Gt = { class: "aloha-notifications__actions" }, Ht = ["onClick"], Wt = ["disabled", "aria-label", "onClick"], zt = {
  key: 0,
  class: "aloha-notifications__error",
  role: "alert"
}, Qt = ["disabled"], Xt = { class: "aloha-notifications__footer" }, Jt = ["disabled"], Kt = ["disabled"], Yt = /* @__PURE__ */ K({
  __name: "NotificationList",
  emits: ["open-post", "open-actor"],
  setup(o, { emit: e }) {
    const t = e, a = pe(), i = B(null), c = U(() => i.value === !0), {
      notifications: p,
      unreadCount: f,
      loading: g,
      mutating: I,
      error: u,
      hasMore: h,
      loadMore: _,
      reload: w,
      dismiss: y,
      clear: v
    } = rt(20, c), d = U(() => a.loginUrl(E())), $ = U(() => i.value === !1 || u.value instanceof k && u.value.status === 401), R = {
      favourite: "favourited your post",
      follow: "followed you",
      mention: "mentioned you",
      reblog: "boosted your post"
    };
    de(async () => {
      try {
        i.value = await a.currentUser() !== null;
      } catch {
        i.value = !1;
      }
    });
    function m(T) {
      return R[T.type];
    }
    async function P(T) {
      T.post_id !== null && (await y(T.id), t("open-post", T.post_id));
    }
    async function x(T) {
      await y(T.id), t("open-actor", T.actor_id);
    }
    function S(T) {
      const L = new Date(T);
      return Number.isNaN(L.getTime()) ? T : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format(L);
    }
    function E() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (T, L) => (n(), l("section", {
      class: "aloha-notifications",
      "aria-label": "Notifications",
      "aria-busy": s(g)
    }, [
      r("header", Et, [
        L[4] || (L[4] = r("h2", { class: "aloha-notifications__title" }, "Notifications", -1)),
        i.value ? (n(), l("span", Bt, b(s(f)) + " unread ", 1)) : q("", !0)
      ]),
      i.value === null ? (n(), l("p", Ut, " Checking your session… ")) : $.value ? (n(), l("p", qt, [
        r("a", { href: d.value }, "Sign in to see notifications", 8, Mt)
      ])) : s(g) && s(p).length === 0 ? (n(), l("p", Nt, " Loading notifications… ")) : s(u) && s(p).length === 0 ? (n(), l("div", Ft, [
        r("p", null, b(s(u).message), 1),
        r("button", {
          type: "button",
          disabled: s(g),
          onClick: L[0] || (L[0] = //@ts-ignore
          (...V) => s(w) && s(w)(...V))
        }, "Try again", 8, Lt)
      ])) : s(p).length === 0 ? (n(), l("p", St, " No notifications yet. ")) : (n(), l(O, { key: 5 }, [
        r("ul", Vt, [
          (n(!0), l(O, null, Q(s(p), (V) => (n(), l("li", {
            key: V.id,
            class: "aloha-notifications__item"
          }, [
            r("p", Ot, [
              r("button", {
                class: "aloha-notifications__actor",
                type: "button",
                onClick: (ee) => x(V)
              }, " @" + b(V.actor_id), 9, Dt),
              D(" " + b(m(V)), 1)
            ]),
            r("time", {
              class: "aloha-notifications__time",
              datetime: V.created_at
            }, b(S(V.created_at)), 9, jt),
            r("div", Gt, [
              V.post_id ? (n(), l("button", {
                key: 0,
                type: "button",
                onClick: (ee) => P(V)
              }, " View post ", 8, Ht)) : q("", !0),
              r("button", {
                type: "button",
                disabled: s(I),
                "aria-label": `Dismiss notification from ${V.actor_id}`,
                onClick: (ee) => s(y)(V.id)
              }, " Dismiss ", 8, Wt)
            ])
          ]))), 128))
        ]),
        s(u) ? (n(), l("p", zt, [
          D(b(s(u).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(g),
            onClick: L[1] || (L[1] = //@ts-ignore
            (...V) => s(_) && s(_)(...V))
          }, "Try again", 8, Qt)
        ])) : q("", !0),
        r("div", Xt, [
          s(h) && !s(u) ? (n(), l("button", {
            key: 0,
            type: "button",
            disabled: s(g),
            onClick: L[2] || (L[2] = //@ts-ignore
            (...V) => s(_) && s(_)(...V))
          }, b(s(g) ? "Loading…" : "Load more"), 9, Jt)) : q("", !0),
          r("button", {
            type: "button",
            disabled: s(I),
            onClick: L[3] || (L[3] = //@ts-ignore
            (...V) => s(v) && s(v)(...V))
          }, " Clear all ", 8, Kt)
        ])
      ], 64))
    ], 8, xt));
  }
}), es = /* @__PURE__ */ Z(Yt, [["__scopeId", "data-v-5c1ebb69"]]), Zt = ["aria-label"], eo = { class: "aloha-post-card__header" }, to = { class: "aloha-post-card__author" }, oo = ["datetime"], ao = {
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
  class: "aloha-post-card__poll-option"
}, ho = ["type", "name", "value", "checked", "onChange"], vo = {
  key: 0,
  class: "aloha-post-card__poll-total"
}, _o = {
  key: 1,
  class: "aloha-post-card__poll-voted"
}, mo = ["disabled"], yo = {
  key: 4,
  class: "aloha-post-card__attachments",
  "aria-label": "Attachments"
}, bo = ["src", "poster", "aria-label"], go = ["src", "aria-label"], wo = ["src", "alt"], $o = {
  key: 5,
  class: "aloha-post-card__actions"
}, ko = ["aria-pressed"], To = ["aria-pressed"], Io = ["aria-pressed"], Po = /* @__PURE__ */ K({
  __name: "PostCard",
  props: {
    post: {},
    allowVoting: { type: Boolean, default: !1 },
    allowActions: { type: Boolean, default: !1 }
  },
  emits: ["vote", "favourite", "bookmark", "boost"],
  setup(o, { emit: e }) {
    const t = o, a = e, i = B([]);
    te(() => t.post.id, () => {
      i.value = [];
    });
    const c = U(() => t.allowVoting && t.post.poll !== void 0 && t.post.poll !== null && t.post.poll.voted !== !0), p = U(() => {
      const d = t.post.poll;
      if (!d || d.voted !== !0 || !d.own_votes || d.own_votes.length === 0)
        return null;
      const $ = d.own_votes.map((R) => {
        var m;
        return (m = d.options[R]) == null ? void 0 : m.title;
      }).filter((R) => R !== void 0);
      return $.length > 0 ? $.join(", ") : null;
    });
    function f(d, $) {
      var R;
      (R = t.post.poll) != null && R.multiple ? i.value = $ ? [.../* @__PURE__ */ new Set([...i.value, d])].sort((m, P) => m - P) : i.value.filter((m) => m !== d) : i.value = $ ? [d] : [];
    }
    const g = U(() => v(t.post.published_at)), I = U(() => {
      const d = t.post.poll;
      if (!d)
        return !1;
      const $ = new Date(d.expires_at).getTime();
      return !Number.isNaN($) && $ <= Date.now();
    }), u = U(() => {
      const d = t.post.poll;
      return d != null && (!d.hide_totals || I.value);
    }), h = U(() => {
      var d;
      return ((d = t.post.quoted_object_id) == null ? void 0 : d.trim()) ?? "";
    }), _ = U(() => /^https?:\/\//i.test(h.value)), w = U(() => {
      switch (t.post.quote_state) {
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
    function y(d) {
      const $ = t.post.poll;
      return !$ || $.votes_count <= 0 ? 0 : Math.round(d / $.votes_count * 100);
    }
    function v(d) {
      const $ = new Date(d);
      return Number.isNaN($.getTime()) ? d : new Intl.DateTimeFormat(void 0, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit"
      }).format($);
    }
    return (d, $) => {
      var R;
      return n(), l("article", {
        class: "aloha-post-card",
        "aria-label": `Post by ${o.post.author_id}`
      }, [
        r("header", eo, [
          r("span", to, "@" + b(o.post.author_id), 1),
          r("time", {
            class: "aloha-post-card__time",
            datetime: o.post.published_at
          }, b(g.value), 9, oo)
        ]),
        o.post.content_warning ? (n(), l("details", ao, [
          r("summary", null, "Content warning: " + b(o.post.content_warning), 1),
          r("p", so, b(o.post.content), 1)
        ])) : (n(), l("p", no, b(o.post.content), 1)),
        h.value ? (n(), l("p", lo, [
          $[4] || ($[4] = r("span", null, "Quoting", -1)),
          _.value ? (n(), l("a", {
            key: 0,
            href: h.value,
            target: "_blank",
            rel: "noopener noreferrer"
          }, b(h.value), 9, io)) : (n(), l("span", ro, b(h.value), 1)),
          w.value ? (n(), l("span", uo, "(" + b(w.value) + ")", 1)) : q("", !0)
        ])) : q("", !0),
        o.post.poll ? (n(), l("fieldset", co, [
          r("legend", null, [
            D(b(o.post.poll.multiple ? "Poll (multiple choice)" : "Poll"), 1),
            I.value ? (n(), l("span", po, " (ended)")) : q("", !0)
          ]),
          r("ul", null, [
            (n(!0), l(O, null, Q(o.post.poll.options, (m, P) => (n(), l("li", { key: P }, [
              c.value && !I.value ? (n(), l("label", fo, [
                r("input", {
                  type: o.post.poll.multiple ? "checkbox" : "radio",
                  name: `aloha-poll-${o.post.id}`,
                  value: P,
                  checked: i.value.includes(P),
                  onChange: (x) => f(P, x.target.checked)
                }, null, 40, ho),
                D(" " + b(m.title), 1)
              ])) : (n(), l(O, { key: 1 }, [
                D(b(m.title), 1)
              ], 64)),
              u.value ? (n(), l(O, { key: 2 }, [
                r("span", null, "(" + b(m.votes_count) + " votes, " + b(y(m.votes_count)) + "%)", 1),
                o.post.poll.votes_count > 0 ? (n(), l("span", {
                  key: 0,
                  class: "aloha-post-card__poll-bar",
                  role: "presentation",
                  style: We({ width: `${y(m.votes_count)}%` })
                }, null, 4)) : q("", !0)
              ], 64)) : q("", !0)
            ]))), 128))
          ]),
          u.value ? (n(), l("p", vo, b(o.post.poll.votes_count) + " votes · " + b(o.post.poll.voters_count) + " voters ", 1)) : q("", !0),
          p.value ? (n(), l("p", _o, " You voted for: " + b(p.value), 1)) : q("", !0),
          c.value && !I.value ? (n(), l("button", {
            key: 2,
            type: "button",
            class: "aloha-post-card__poll-vote",
            disabled: i.value.length === 0,
            onClick: $[0] || ($[0] = (m) => a("vote", o.post.id, [...i.value].sort((P, x) => P - x)))
          }, " Vote ", 8, mo)) : q("", !0)
        ])) : q("", !0),
        (R = o.post.attachments) != null && R.length ? (n(), l("ul", yo, [
          (n(!0), l(O, null, Q(o.post.attachments, (m) => (n(), l("li", {
            key: m.id
          }, [
            m.media_type === "video" ? (n(), l("video", {
              key: 0,
              src: m.url,
              poster: m.thumbnail_url ?? void 0,
              "aria-label": m.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, bo)) : m.media_type === "audio" ? (n(), l("audio", {
              key: 1,
              src: m.url,
              "aria-label": m.alt_text ?? void 0,
              controls: "",
              preload: "none"
            }, null, 8, go)) : (n(), l("img", {
              key: 2,
              src: m.thumbnail_url ?? m.url,
              alt: m.alt_text ?? "",
              loading: "lazy",
              decoding: "async"
            }, null, 8, wo))
          ]))), 128))
        ])) : q("", !0),
        o.allowActions ? (n(), l("div", $o, [
          r("button", {
            type: "button",
            "aria-pressed": o.post.favourited === !0,
            onClick: $[1] || ($[1] = (m) => a("favourite", o.post.id))
          }, b(o.post.favourited ? "Favourited" : "Favourite"), 9, ko),
          r("button", {
            type: "button",
            "aria-pressed": o.post.bookmarked === !0,
            onClick: $[2] || ($[2] = (m) => a("bookmark", o.post.id))
          }, b(o.post.bookmarked ? "Bookmarked" : "Bookmark"), 9, To),
          r("button", {
            type: "button",
            "aria-pressed": o.post.boosted === !0,
            onClick: $[3] || ($[3] = (m) => a("boost", o.post.id))
          }, b(o.post.boosted ? "Boosted" : "Boost"), 9, Io)
        ])) : q("", !0)
      ], 8, Zt);
    };
  }
}), ye = /* @__PURE__ */ Z(Po, [["__scopeId", "data-v-4d88d8d7"]]), Ao = ["aria-busy"], Co = {
  key: 0,
  class: "aloha-composer__status",
  role: "status",
  "aria-live": "polite"
}, Ro = {
  key: 1,
  class: "aloha-composer__status"
}, xo = ["href"], Eo = {
  key: 2,
  class: "aloha-composer__status",
  role: "status"
}, Bo = {
  key: 0,
  class: "aloha-composer__reply-context"
}, Uo = {
  key: 1,
  class: "aloha-composer__quote-context"
}, qo = ["for"], Mo = ["id", "aria-invalid", "aria-describedby"], No = ["id"], Fo = {
  key: 2,
  class: "aloha-composer__attachments",
  "aria-label": "Attached media"
}, Lo = ["src", "alt"], So = {
  key: 1,
  class: "aloha-composer__attachment-kind"
}, Vo = ["aria-label", "onClick"], Oo = { class: "aloha-composer__toggle" }, Do = {
  key: 3,
  class: "aloha-composer__field"
}, jo = ["for"], Go = ["id", "aria-invalid"], Ho = { class: "aloha-composer__count" }, Wo = { class: "aloha-composer__toggle" }, zo = {
  key: 4,
  class: "aloha-composer__poll"
}, Qo = ["for"], Xo = ["id", "onUpdate:modelValue", "aria-invalid"], Jo = ["aria-label", "onClick"], Ko = { class: "aloha-composer__toggle" }, Yo = { class: "aloha-composer__toggle" }, Zo = { class: "aloha-composer__field" }, ea = ["for"], ta = ["id"], oa = ["value"], aa = {
  key: 1,
  class: "aloha-composer__count"
}, sa = { class: "aloha-composer__field" }, na = ["for"], la = ["id"], ia = {
  key: 5,
  class: "aloha-composer__field"
}, ra = ["for"], ua = ["id", "aria-invalid", "aria-describedby"], ca = ["id"], da = { class: "aloha-composer__field" }, pa = ["for"], fa = ["id"], ha = ["value"], va = {
  key: 6,
  class: "aloha-composer__error",
  role: "alert"
}, _a = {
  key: 7,
  class: "aloha-composer__success",
  role: "status",
  "aria-live": "polite"
}, ma = ["disabled"];
let ya = 0;
const ba = /* @__PURE__ */ K({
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
    const t = o, a = e, i = pe(), c = lt(), { submitting: p, error: f, submit: g, resetError: I } = it(), u = `aloha-composer-${++ya}`, h = B(null), _ = B(""), w = B(""), y = B(!1), v = B(t.defaultVisibility), d = B(t.defaultRecipientIds.join(", ")), $ = B([...t.defaultAttachments]), R = B(!1), m = B(["", ""]), P = B(!1), x = B(!1), S = B(3600), E = [
      { value: 300, label: "5 minutes" },
      { value: 3600, label: "1 hour" },
      { value: 86400, label: "1 day" },
      { value: 604800, label: "7 days" }
    ], T = B("everyone"), L = [
      { value: "everyone", label: "Everyone" },
      { value: "followers", label: "Followers" },
      { value: "following", label: "Accounts I follow" },
      { value: "mentioned", label: "Mentioned accounts" },
      { value: "nobody", label: "Nobody (author only)" }
    ], V = B(!1), ee = U(() => Array.from(_.value).length), ge = U(() => Array.from(w.value).length), fe = U(() => ee.value > ie), we = U(() => ge.value > re), $e = U(() => [...new Set(
      d.value.split(/[\s,;]+/).map((j) => j.trim()).filter((j) => j !== "")
    )]), ke = U(() => v.value === "direct" && $e.value.length === 0 && t.inReplyToId === null), ae = U(() => m.value.map((j) => j.trim())), Te = U(() => R.value && (ae.value.length < 2 || ae.value.length > 4 || ae.value.some((j) => j === "" || Array.from(j).length > 50)));
    function Me() {
      m.value.length < 4 && (m.value = [...m.value, ""]);
    }
    function Ne(j) {
      $.value = $.value.filter((C) => C.id !== j);
    }
    function Fe(j) {
      m.value.length > 2 && (m.value = m.value.filter((C, A) => A !== j));
    }
    const Ie = U(() => !c.isEnabled("posts")), Le = U(() => {
      switch (c.reason("posts")) {
        case "disabled":
          return "It has been disabled by the instance administrator.";
        case "not_configured":
          return "It is not configured on this instance.";
        default:
          return "It is currently unavailable.";
      }
    }), Pe = U(() => h.value === !0 && !Ie.value && _.value.trim() !== "" && !fe.value && !we.value && !ke.value && !Te.value && !p.value), Se = U(() => f.value instanceof k ? f.value.fields : {}), Ve = U(() => i.loginUrl(De()));
    de(async () => {
      try {
        h.value = await i.currentUser() !== null;
      } catch {
        h.value = !1;
      }
    });
    async function Oe() {
      if (V.value = !1, I(), !Pe.value)
        return;
      const j = await g({
        content: _.value,
        visibility: v.value,
        contentWarning: y.value ? w.value : null,
        inReplyToId: t.inReplyToId,
        replyPolicy: T.value === "everyone" ? null : T.value,
        quotedPostId: t.quotedPostId,
        recipientIds: v.value === "direct" ? $e.value : void 0,
        poll: R.value ? {
          options: ae.value,
          multiple: P.value,
          hideTotals: x.value,
          expiresInSeconds: S.value
        } : void 0,
        attachmentIds: $.value.map((C) => C.id)
      });
      j !== null && (_.value = "", w.value = "", d.value = "", $.value = [], R.value = !1, m.value = ["", ""], P.value = !1, x.value = !1, S.value = 3600, y.value = !1, V.value = !0, a("created", j));
    }
    function De() {
      return typeof window > "u" ? "/" : window.location.pathname + window.location.search;
    }
    return (j, C) => (n(), l("section", {
      class: "aloha-composer",
      "aria-label": "Write a post",
      "aria-busy": s(p)
    }, [
      h.value === null ? (n(), l("p", Co, " Checking your session… ")) : h.value === !1 ? (n(), l("p", Ro, [
        r("a", { href: Ve.value }, "Sign in to post", 8, xo)
      ])) : Ie.value ? (n(), l("p", Eo, " Posting is not available on this instance. " + b(Le.value), 1)) : (n(), l("form", {
        key: 3,
        class: "aloha-composer__form",
        onSubmit: ze(Oe, ["prevent"])
      }, [
        o.inReplyToId !== null ? (n(), l("div", Bo, [
          C[12] || (C[12] = r("span", null, "Replying to a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__reply-cancel",
            onClick: C[0] || (C[0] = (A) => a("cancelReply"))
          }, " Cancel reply ")
        ])) : q("", !0),
        o.quotedPostId !== null ? (n(), l("div", Uo, [
          C[13] || (C[13] = r("span", null, "Quoting a post", -1)),
          r("button", {
            type: "button",
            class: "aloha-composer__quote-cancel",
            onClick: C[1] || (C[1] = (A) => a("cancelQuote"))
          }, " Cancel quote ")
        ])) : q("", !0),
        r("label", {
          for: `${u}-content`,
          class: "aloha-composer__label"
        }, b(o.inReplyToId !== null ? "Write a reply" : o.quotedPostId !== null ? "Write a quote post" : "What's new?"), 9, qo),
        W(r("textarea", {
          id: `${u}-content`,
          "onUpdate:modelValue": C[2] || (C[2] = (A) => _.value = A),
          class: "aloha-composer__content",
          rows: "4",
          "aria-invalid": fe.value,
          "aria-describedby": `${u}-count`
        }, null, 8, Mo), [
          [se, _.value]
        ]),
        r("p", {
          id: `${u}-count`,
          class: Qe(["aloha-composer__count", { "aloha-composer__count--over": fe.value }])
        }, b(ee.value) + " / " + b(s(ie)), 11, No),
        $.value.length > 0 ? (n(), l("ul", Fo, [
          (n(!0), l(O, null, Q($.value, (A) => (n(), l("li", {
            key: A.id,
            class: "aloha-composer__attachment"
          }, [
            A.media_type === "image" ? (n(), l("img", {
              key: 0,
              src: A.thumbnail_url ?? A.url,
              alt: A.alt_text ?? ""
            }, null, 8, Lo)) : (n(), l("span", So, b(A.media_type), 1)),
            r("button", {
              type: "button",
              "aria-label": `Remove attachment ${A.alt_text ?? A.id}`,
              onClick: (H) => Ne(A.id)
            }, " Remove ", 8, Vo)
          ]))), 128))
        ])) : q("", !0),
        r("label", Oo, [
          W(r("input", {
            "onUpdate:modelValue": C[3] || (C[3] = (A) => y.value = A),
            type: "checkbox"
          }, null, 512), [
            [ne, y.value]
          ]),
          C[14] || (C[14] = D(" Content warning ", -1))
        ]),
        y.value ? (n(), l("div", Do, [
          r("label", {
            for: `${u}-warning`
          }, "Content warning", 8, jo),
          W(r("input", {
            id: `${u}-warning`,
            "onUpdate:modelValue": C[4] || (C[4] = (A) => w.value = A),
            type: "text",
            "aria-invalid": we.value
          }, null, 8, Go), [
            [se, w.value]
          ]),
          r("p", Ho, b(ge.value) + " / " + b(s(re)), 1)
        ])) : q("", !0),
        r("label", Wo, [
          W(r("input", {
            "onUpdate:modelValue": C[5] || (C[5] = (A) => R.value = A),
            type: "checkbox"
          }, null, 512), [
            [ne, R.value]
          ]),
          C[15] || (C[15] = D(" Add poll ", -1))
        ]),
        R.value ? (n(), l("fieldset", zo, [
          C[18] || (C[18] = r("legend", null, "Poll", -1)),
          (n(!0), l(O, null, Q(m.value, (A, H) => (n(), l("div", {
            key: H,
            class: "aloha-composer__poll-option"
          }, [
            r("label", {
              for: `${u}-poll-option-${H}`
            }, "Option " + b(H + 1), 9, Qo),
            W(r("input", {
              id: `${u}-poll-option-${H}`,
              "onUpdate:modelValue": (Ae) => m.value[H] = Ae,
              type: "text",
              "aria-invalid": A.trim() !== "" && Array.from(A.trim()).length > 50
            }, null, 8, Xo), [
              [se, m.value[H]]
            ]),
            m.value.length > 2 ? (n(), l("button", {
              key: 0,
              type: "button",
              "aria-label": `Remove poll option ${H + 1}`,
              onClick: (Ae) => Fe(H)
            }, " Remove ", 8, Jo)) : q("", !0)
          ]))), 128)),
          m.value.length < 4 ? (n(), l("button", {
            key: 0,
            type: "button",
            class: "aloha-composer__poll-add",
            onClick: Me
          }, " Add option ")) : q("", !0),
          r("label", Ko, [
            W(r("input", {
              "onUpdate:modelValue": C[6] || (C[6] = (A) => P.value = A),
              type: "checkbox"
            }, null, 512), [
              [ne, P.value]
            ]),
            C[16] || (C[16] = D(" Multiple choice ", -1))
          ]),
          r("label", Yo, [
            W(r("input", {
              "onUpdate:modelValue": C[7] || (C[7] = (A) => x.value = A),
              type: "checkbox"
            }, null, 512), [
              [ne, x.value]
            ]),
            C[17] || (C[17] = D(" Hide totals until the poll ends ", -1))
          ]),
          r("div", Zo, [
            r("label", {
              for: `${u}-poll-expiry`
            }, "Poll ends after", 8, ea),
            W(r("select", {
              id: `${u}-poll-expiry`,
              "onUpdate:modelValue": C[8] || (C[8] = (A) => S.value = A)
            }, [
              (n(), l(O, null, Q(E, (A) => r("option", {
                key: A.value,
                value: A.value
              }, b(A.label), 9, oa)), 64))
            ], 8, ta), [
              [ve, S.value]
            ])
          ]),
          Te.value ? (n(), l("p", aa, " A poll needs 2 to 4 options of at most 50 characters. ")) : q("", !0)
        ])) : q("", !0),
        r("div", sa, [
          r("label", {
            for: `${u}-visibility`
          }, "Visibility", 8, na),
          W(r("select", {
            id: `${u}-visibility`,
            "onUpdate:modelValue": C[9] || (C[9] = (A) => v.value = A)
          }, [...C[19] || (C[19] = [
            r("option", { value: "public" }, "Public", -1),
            r("option", { value: "unlisted" }, "Unlisted", -1),
            r("option", { value: "followers" }, "Followers only", -1),
            r("option", { value: "direct" }, "Direct", -1)
          ])], 8, la), [
            [ve, v.value]
          ])
        ]),
        v.value === "direct" ? (n(), l("div", ia, [
          r("label", {
            for: `${u}-recipients`
          }, "Recipients", 8, ra),
          W(r("input", {
            id: `${u}-recipients`,
            "onUpdate:modelValue": C[10] || (C[10] = (A) => d.value = A),
            type: "text",
            placeholder: "bob, carol",
            "aria-invalid": ke.value,
            "aria-describedby": `${u}-recipients-hint`
          }, null, 8, ua), [
            [se, d.value]
          ]),
          r("p", {
            id: `${u}-recipients-hint`,
            class: "aloha-composer__count"
          }, [
            o.inReplyToId !== null ? (n(), l(O, { key: 0 }, [
              D(" Leave blank to reply to the conversation participants, or add local account IDs separated by commas. ")
            ], 64)) : (n(), l(O, { key: 1 }, [
              D(" Local account IDs, separated by commas. ")
            ], 64))
          ], 8, ca)
        ])) : q("", !0),
        r("div", da, [
          r("label", {
            for: `${u}-reply-policy`
          }, "Who can reply", 8, pa),
          W(r("select", {
            id: `${u}-reply-policy`,
            "onUpdate:modelValue": C[11] || (C[11] = (A) => T.value = A)
          }, [
            (n(), l(O, null, Q(L, (A) => r("option", {
              key: A.value,
              value: A.value
            }, b(A.label), 9, ha)), 64))
          ], 8, fa), [
            [ve, T.value]
          ])
        ]),
        s(f) ? (n(), l("p", va, [
          D(b(s(f).message) + " ", 1),
          (n(!0), l(O, null, Q(Se.value, (A, H) => (n(), l("span", {
            key: H,
            class: "aloha-composer__field-error"
          }, b(H) + ": " + b(A), 1))), 128))
        ])) : q("", !0),
        V.value ? (n(), l("p", _a, " Posted. ")) : q("", !0),
        r("button", {
          class: "aloha-composer__submit",
          type: "submit",
          disabled: !Pe.value
        }, b(s(p) ? "Posting…" : "Post"), 9, ma)
      ], 32))
    ], 8, Ao));
  }
}), ga = /* @__PURE__ */ Z(ba, [["__scopeId", "data-v-d3900d73"]]), wa = ["aria-busy"], $a = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, ka = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ta = ["disabled"], Ia = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Pa = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, Aa = {
  key: 1,
  class: "aloha-post-detail__actions"
}, Ca = {
  class: "aloha-post-detail__replies",
  "aria-label": "Replies"
}, Ra = {
  key: 0,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, xa = {
  key: 1,
  class: "aloha-post-detail__error",
  role: "alert"
}, Ea = ["disabled"], Ba = {
  key: 2,
  class: "aloha-post-detail__status",
  role: "status",
  "aria-live": "polite"
}, Ua = {
  key: 0,
  class: "aloha-post-detail__error",
  role: "alert"
}, qa = ["disabled"], Ma = ["disabled"], Na = {
  key: 3,
  class: "aloha-post-detail__error",
  role: "alert"
}, Fa = ["disabled"], La = /* @__PURE__ */ K({
  __name: "PostDetail",
  props: {
    postId: {}
  },
  setup(o) {
    const e = o, t = ct(U(() => e.postId)), { post: a, loading: i, error: c, reload: p, replies: f, repliesLoading: g, repliesError: I, hasMoreReplies: u, reloadReplies: h, loadMoreReplies: _ } = t, w = B(!1), y = B(!1), v = Y(), d = B(null);
    async function $(S) {
      var E;
      d.value = null;
      try {
        a.value = ((E = a.value) == null ? void 0 : E.favourited) === !0 ? await v.unfavouritePost(S) : await v.favouritePost(S);
      } catch (T) {
        d.value = z(T).message;
      }
    }
    async function R(S) {
      var E;
      d.value = null;
      try {
        a.value = ((E = a.value) == null ? void 0 : E.bookmarked) === !0 ? await v.unbookmarkPost(S) : await v.bookmarkPost(S);
      } catch (T) {
        d.value = z(T).message;
      }
    }
    async function m(S) {
      d.value = null;
      const E = a.value;
      if (E !== null)
        try {
          E.boosted === !0 ? (await v.unboostPost(S), a.value = { ...E, boosted: !1 }) : (await v.boostPost(S), a.value = { ...E, boosted: !0 });
        } catch (T) {
          d.value = z(T).message;
        }
    }
    async function P(S, E) {
      d.value = null;
      try {
        await v.votePoll(S, E), await p();
      } catch (T) {
        d.value = z(T).message;
      }
    }
    async function x() {
      const S = w.value;
      w.value = !1, y.value = !1, S && await h();
    }
    return (S, E) => (n(), l("section", {
      class: "aloha-post-detail",
      "aria-label": "Post detail",
      "aria-busy": s(i)
    }, [
      s(i) && s(a) === null ? (n(), l("p", $a, " Loading post… ")) : s(c) && s(a) === null ? (n(), l("div", ka, [
        r("p", null, b(s(c).message), 1),
        r("button", {
          type: "button",
          disabled: s(i),
          onClick: E[0] || (E[0] = //@ts-ignore
          (...T) => s(p) && s(p)(...T))
        }, "Try again", 8, Ta)
      ])) : s(a) === null ? (n(), l("p", Ia, " Post not found. ")) : (n(), l(O, { key: 3 }, [
        Ee(ye, {
          post: s(a),
          "allow-voting": "",
          "allow-actions": "",
          onVote: P,
          onFavourite: $,
          onBookmark: R,
          onBoost: m
        }, null, 8, ["post"]),
        d.value ? (n(), l("p", Pa, b(d.value), 1)) : q("", !0),
        !w.value && !y.value ? (n(), l("div", Aa, [
          r("button", {
            type: "button",
            class: "aloha-post-detail__reply-toggle",
            onClick: E[1] || (E[1] = (T) => w.value = !0)
          }, " Reply "),
          r("button", {
            type: "button",
            class: "aloha-post-detail__quote-toggle",
            onClick: E[2] || (E[2] = (T) => y.value = !0)
          }, " Quote ")
        ])) : (n(), Ce(ga, {
          key: 2,
          "in-reply-to-id": w.value ? s(a).id : null,
          "quoted-post-id": y.value ? s(a).id : null,
          onCreated: x,
          onCancelReply: E[3] || (E[3] = (T) => w.value = !1),
          onCancelQuote: E[4] || (E[4] = (T) => y.value = !1)
        }, null, 8, ["in-reply-to-id", "quoted-post-id"])),
        r("section", Ca, [
          E[9] || (E[9] = r("h3", null, "Replies", -1)),
          s(g) && s(f).length === 0 ? (n(), l("p", Ra, " Loading replies… ")) : s(I) && s(f).length === 0 ? (n(), l("div", xa, [
            r("p", null, b(s(I).message), 1),
            r("button", {
              type: "button",
              disabled: s(g),
              onClick: E[5] || (E[5] = //@ts-ignore
              (...T) => s(h) && s(h)(...T))
            }, "Try again", 8, Ea)
          ])) : s(f).length === 0 ? (n(), l("p", Ba, " No replies yet. ")) : (n(), l(O, { key: 3 }, [
            (n(!0), l(O, null, Q(s(f), (T) => (n(), Ce(ye, {
              key: T.id,
              post: T
            }, null, 8, ["post"]))), 128)),
            s(I) ? (n(), l("p", Ua, [
              D(b(s(I).message) + " ", 1),
              r("button", {
                type: "button",
                disabled: s(g),
                onClick: E[6] || (E[6] = //@ts-ignore
                (...T) => s(h) && s(h)(...T))
              }, "Try again", 8, qa)
            ])) : q("", !0),
            s(u) ? (n(), l("button", {
              key: 1,
              type: "button",
              class: "aloha-post-detail__more",
              disabled: s(g),
              onClick: E[7] || (E[7] = //@ts-ignore
              (...T) => s(_) && s(_)(...T))
            }, b(s(g) ? "Loading…" : "Load more replies"), 9, Ma)) : q("", !0)
          ], 64))
        ]),
        s(c) ? (n(), l("p", Na, [
          D(b(s(c).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(i),
            onClick: E[8] || (E[8] = //@ts-ignore
            (...T) => s(p) && s(p)(...T))
          }, "Try again", 8, Fa)
        ])) : q("", !0)
      ], 64))
    ], 8, wa));
  }
}), ts = /* @__PURE__ */ Z(La, [["__scopeId", "data-v-274be839"]]), Sa = ["aria-label", "aria-busy"], Va = {
  key: 0,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Oa = {
  key: 1,
  class: "aloha-timeline__error",
  role: "alert"
}, Da = ["disabled"], ja = {
  key: 2,
  class: "aloha-timeline__status",
  role: "status",
  "aria-live": "polite"
}, Ga = {
  class: "aloha-timeline__list",
  "aria-label": "Posts"
}, Ha = {
  key: 0,
  class: "aloha-timeline__error",
  role: "alert"
}, Wa = ["disabled"], za = ["disabled"], Qa = /* @__PURE__ */ K({
  __name: "PublicTimeline",
  props: {
    limit: { default: 20 },
    tag: {}
  },
  setup(o) {
    const e = o, t = U(() => {
      var _;
      return ((_ = e.tag) == null ? void 0 : _.trim().replace(/^#/, "")) ?? "";
    }), a = U(() => t.value === "" ? "Public timeline" : `Hashtag #${t.value} timeline`), i = U(() => t.value === "" ? "Loading public timeline…" : `Loading hashtag #${t.value}…`), c = U(() => t.value === "" ? "No posts yet." : `No posts for #${t.value} yet.`), { posts: p, loading: f, error: g, hasMore: I, loadMore: u, reload: h } = dt(e.limit, e.tag);
    return (_, w) => (n(), l("section", {
      class: "aloha-timeline",
      "aria-label": a.value,
      "aria-busy": s(f)
    }, [
      s(f) && s(p).length === 0 ? (n(), l("p", Va, b(i.value), 1)) : s(g) && s(p).length === 0 ? (n(), l("div", Oa, [
        r("p", null, b(s(g).message), 1),
        r("button", {
          type: "button",
          disabled: s(f),
          onClick: w[0] || (w[0] = //@ts-ignore
          (...y) => s(h) && s(h)(...y))
        }, "Try again", 8, Da)
      ])) : s(p).length === 0 ? (n(), l("p", ja, b(c.value), 1)) : (n(), l(O, { key: 3 }, [
        r("ul", Ga, [
          (n(!0), l(O, null, Q(s(p), (y) => (n(), l("li", {
            key: y.id
          }, [
            Ee(ye, { post: y }, null, 8, ["post"])
          ]))), 128))
        ]),
        s(g) ? (n(), l("p", Ha, [
          D(b(s(g).message) + " ", 1),
          r("button", {
            type: "button",
            disabled: s(f),
            onClick: w[1] || (w[1] = //@ts-ignore
            (...y) => s(u) && s(u)(...y))
          }, "Try again", 8, Wa)
        ])) : q("", !0),
        s(I) && !s(g) ? (n(), l("button", {
          key: 1,
          class: "aloha-timeline__more",
          type: "button",
          disabled: s(f),
          onClick: w[2] || (w[2] = //@ts-ignore
          (...y) => s(u) && s(u)(...y))
        }, b(s(f) ? "Loading…" : "Load more"), 9, za)) : q("", !0)
      ], 64))
    ], 8, Sa));
  }
}), os = /* @__PURE__ */ Z(Qa, [["__scopeId", "data-v-af39db1b"]]);
class as {
  constructor(e = {}) {
    G(this, "apiBase");
    G(this, "contractVersion");
    G(this, "calls", []);
    G(this, "loginUrls", []);
    G(this, "navigations", []);
    G(this, "logoutCalls", 0);
    G(this, "user");
    G(this, "capabilitiesValue");
    G(this, "responses");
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
    const a = this.responses[Xa(e)] ?? this.responses[`${e.method} ${e.path}`];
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
function Xa(o) {
  const e = o.query === void 0 ? "" : new URLSearchParams(
    Object.entries(o.query).sort(([t], [a]) => t.localeCompare(a))
  ).toString();
  return `${o.method} ${o.path}${e === "" ? "" : `?${e}`}`;
}
export {
  Za as ActorHeader,
  Xe as CORE_API_VERSION,
  qe as CoreApi,
  et as DEFAULT_NOTIFICATION_LIMIT,
  Ze as DEFAULT_TIMELINE_LIMIT,
  as as FakeHostBridge,
  J as HOST_BRIDGE_CONTRACT_VERSION,
  re as MAX_CONTENT_WARNING_LENGTH,
  tt as MAX_NOTIFICATION_LIMIT,
  ie as MAX_POST_LENGTH,
  Ue as MAX_TIMELINE_LIMIT,
  es as NotificationList,
  ye as PostCard,
  ga as PostComposer,
  ts as PostDetail,
  os as PublicTimeline,
  _e as UI_VERSION,
  k as UiApiError,
  oe as UiTransportError,
  Ye as assertHostBridgeCompatible,
  F as coreRoutes,
  Ya as createAlohaUi,
  Xa as fakeRequestKey,
  Be as hostBridgeKey,
  be as isUiFailure,
  me as normalizeNotificationLimit,
  ue as normalizeTimelineLimit,
  st as useActorProfile,
  lt as useCapabilities,
  it as useComposer,
  Y as useCoreApi,
  pe as useHostBridge,
  rt as useNotifications,
  ct as usePostDetail,
  dt as usePublicTimeline
};
