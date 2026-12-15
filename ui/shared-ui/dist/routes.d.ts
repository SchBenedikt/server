/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
export declare const coreRoutes: {
    readonly publicTimeline: "/api/v1/timelines/public";
    readonly hashtagTimelinePattern: "/api/v1/timelines/tag/{tag}";
    readonly hashtagTimeline: (tag: string) => string;
    readonly posts: "/api/v1/posts";
    readonly postPattern: "/api/v1/posts/{id}";
    readonly post: (id: string) => string;
    readonly postRepliesPattern: "/api/v1/posts/{id}/replies";
    readonly postReplies: (id: string) => string;
    readonly postPollVotesPattern: "/api/v1/posts/{id}/poll/votes";
    readonly postPollVotes: (id: string) => string;
    readonly postFavouritePattern: "/api/v1/posts/{id}/favourite";
    readonly postFavourite: (id: string) => string;
    readonly postBookmarkPattern: "/api/v1/posts/{id}/bookmark";
    readonly postBookmark: (id: string) => string;
    readonly postBoostPattern: "/api/v1/posts/{id}/boost";
    readonly postBoost: (id: string) => string;
    readonly accountPattern: "/api/v1/accounts/{id}";
    readonly account: (id: string) => string;
    readonly accountFollowPattern: "/api/v1/accounts/{id}/follow";
    readonly accountFollow: (id: string) => string;
    readonly notifications: "/api/v1/notifications";
    readonly notificationDismissPattern: "/api/v1/notifications/{id}/dismiss";
    readonly notificationDismiss: (id: string) => string;
    readonly notificationsClear: "/api/v1/notifications/clear";
    readonly notificationsUnreadCount: "/api/v1/notifications/unread_count";
    readonly capabilities: "/api/v1/capabilities";
    readonly atprotoFeeds: "/api/v1/atproto/feeds";
    readonly atprotoFeedSuggested: "/api/v1/atproto/feeds/suggested";
    readonly atprotoFeedTimeline: "/api/v1/atproto/feeds/timeline";
    readonly atprotoFeedGenerator: "/api/v1/atproto/feed-generators";
};
