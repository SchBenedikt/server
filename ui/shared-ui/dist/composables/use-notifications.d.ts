/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { type Ref, type ShallowRef } from 'vue';
import type { UiFailure } from '../api-error.js';
import type { Notification } from '../types.js';
export interface NotificationsState {
    readonly notifications: Ref<Notification[]>;
    readonly unreadCount: Ref<number>;
    readonly loading: Ref<boolean>;
    readonly mutating: Ref<boolean>;
    readonly error: ShallowRef<UiFailure | null>;
    readonly hasMore: Ref<boolean>;
    loadMore(): Promise<void>;
    reload(): Promise<void>;
    dismiss(id: string): Promise<void>;
    clear(): Promise<void>;
}
/**
 * The first page of unread notifications. The cursor is the server-issued
 * `next_before`/`next_before_id` pair; `hasMore` comes from the server, so
 * a short filtered page does not end the list. A generation guard stops a
 * late page from resurrecting rows a dismiss/clear already removed, and
 * disabling the screen resets the list so re-enabling reloads fresh.
 */
export declare function useNotifications(limit?: number, enabled?: Ref<boolean>): NotificationsState;
