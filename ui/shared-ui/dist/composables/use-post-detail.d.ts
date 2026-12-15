/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { type MaybeRefOrGetter, type Ref, type ShallowRef } from 'vue';
import { type UiFailure } from '../api-error.js';
import type { Post } from '../types.js';
export interface PostDetailState {
    readonly post: Ref<Post | null>;
    readonly loading: Ref<boolean>;
    readonly error: ShallowRef<UiFailure | null>;
    readonly replies: Ref<Post[]>;
    readonly repliesLoading: Ref<boolean>;
    readonly repliesError: ShallowRef<UiFailure | null>;
    readonly hasMoreReplies: Ref<boolean>;
    reload(): Promise<void>;
    reloadReplies(): Promise<void>;
    loadMoreReplies(): Promise<void>;
}
/**
 * Loads one post by its opaque core id, plus its direct replies.
 * The routes are public, so a signed-out reader gets the same
 * projection as the timeline; the composable still leaves 401
 * handling to the host bridge and never navigates on its own.
 *
 * Replies load independently of the post: a replies failure
 * surfaces beside the thread instead of blanking a post that
 * loaded fine. Request ids make prop changes safe: a late
 * response for the previous post id cannot overwrite the new
 * detail view (post and replies tracked separately).
 */
export declare function usePostDetail(postId: MaybeRefOrGetter<string>): PostDetailState;
