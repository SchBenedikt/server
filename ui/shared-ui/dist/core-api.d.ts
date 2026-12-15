import type { HostBridge } from './host-bridge.js';
import type { Account, AtprotoFeedGenerator, AtprotoFeedPage, AtprotoFeedSubscription, Boost, CreatePostInput, NotificationPage, Poll, Post, Relationship, TimelinePage, UiCapabilitiesReport } from './types.js';
export declare const DEFAULT_TIMELINE_LIMIT = 20;
export declare const MAX_TIMELINE_LIMIT = 40;
export declare const DEFAULT_NOTIFICATION_LIMIT = 20;
export declare const MAX_NOTIFICATION_LIMIT = 40;
/** Mirrors PostService::MAX_CONTENT_LENGTH for an early, friendly error. */
export declare const MAX_POST_LENGTH = 5000;
/** Mirrors PostService::MAX_CONTENT_WARNING_LENGTH. */
export declare const MAX_CONTENT_WARNING_LENGTH = 200;
export interface PublicTimelineOptions {
    limit?: number;
    before?: string;
    /** Tie-breaker of the previous page's last row; sent as `before_id`. */
    beforeId?: string;
}
/**
 * Clamp like the core route does. The backend remains authoritative; this
 * keeps a component's default and the API contract aligned without creating
 * a second validation model.
 */
export declare function normalizeTimelineLimit(limit: number | undefined): number;
export declare function normalizeNotificationLimit(limit: number | undefined): number;
/**
 * Typed reads over the core routes. The bridge is the only transport; this
 * class never calls fetch() and never reads a host global.
 */
export declare class CoreApi {
    private readonly bridge;
    constructor(bridge: HostBridge);
    publicTimelinePage(options?: PublicTimelineOptions): Promise<TimelinePage>;
    hashtagTimelinePage(tag: string, options?: PublicTimelineOptions): Promise<TimelinePage>;
    publicTimeline(options?: PublicTimelineOptions): Promise<Post[]>;
    hashtagTimeline(tag: string, options?: PublicTimelineOptions): Promise<Post[]>;
    getPostRepliesPage(id: string, options?: PublicTimelineOptions): Promise<TimelinePage>;
    getPostReplies(id: string, options?: PublicTimelineOptions): Promise<Post[]>;
    getPost(id: string): Promise<Post>;
    getAccount(id: string): Promise<Account>;
    followAccount(id: string): Promise<Relationship>;
    unfollowAccount(id: string): Promise<Relationship>;
    notifications(options?: {
        limit?: number;
        before?: string;
        beforeId?: string;
    }): Promise<NotificationPage>;
    dismissNotification(id: string): Promise<void>;
    clearNotifications(): Promise<number>;
    notificationUnreadCount(): Promise<number>;
    /**
     * The instance feature manifest plus the viewer section. The endpoint is
     * public; an older core without it answers 404 and the caller treats the
     * manifest as unknown rather than as "everything off".
     */
    capabilities(): Promise<UiCapabilitiesReport>;
    createPost(input: CreatePostInput): Promise<Post>;
    /**
     * Vote in a local poll. The core validates the positions (range,
     * duplicates, single vs multiple choice) and answers the updated
     * poll projection with `voted`/`own_votes` merged in; an identical
     * retry is idempotent there, so callers may simply retry.
     */
    votePoll(postId: string, choices: number[]): Promise<Poll>;
    /** Favourite a post (idempotent); answers the post with `favourited` set. */
    favouritePost(postId: string): Promise<Post>;
    /** Remove the viewer's favourite from a post (no-op when absent). */
    unfavouritePost(postId: string): Promise<Post>;
    /** Bookmark a post privately (idempotent); answers with `bookmarked` set. */
    bookmarkPost(postId: string): Promise<Post>;
    /** Remove the viewer's bookmark from a post (no-op when absent). */
    unbookmarkPost(postId: string): Promise<Post>;
    /** Boost (share) a post; answers the created or stored boost. */
    boostPost(postId: string): Promise<Boost>;
    /** Remove the viewer's boost from a post (no-op when absent). */
    unboostPost(postId: string): Promise<void>;
    private engagementPost;
    /**
     * Saved feed subscriptions for the linked AT identity. Passing
     * `accountDid` scopes the list to that identity; omitting it returns
     * every linked identity's feeds so a host can group them.
     */
    atprotoFeeds(accountDid?: string): Promise<AtprotoFeedSubscription[]>;
    /**
     * Saves a generator. The core resolves it on the AppView first, so an
     * unknown or non-generator URI fails before anything is stored.
     */
    subscribeAtprotoFeed(feed: string, options?: {
        pinned?: boolean;
        accountDid?: string;
    }): Promise<AtprotoFeedSubscription>;
    unsubscribeAtprotoFeed(feed: string, accountDid?: string): Promise<void>;
    atprotoSuggestedFeeds(accountDid?: string): Promise<AtprotoFeedGenerator[]>;
    /**
     * One bounded page of a generator. `cursor` is the AppView's own token;
     * the UI passes it back unchanged on the next page.
     */
    atprotoFeedTimeline(feed: string, options?: {
        limit?: number;
        cursor?: string;
        accountDid?: string;
    }): Promise<AtprotoFeedPage>;
    /** Resolves a generator without subscribing — the preview card. */
    atprotoFeedGenerator(feed: string, accountDid?: string): Promise<AtprotoFeedGenerator>;
    private timelinePage;
    private timeline;
    private request;
}
