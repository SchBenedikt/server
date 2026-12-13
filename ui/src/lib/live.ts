/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { onUnmounted, type Ref, watch } from 'vue';
import { getApi } from './api';
import { announceEngagement, announceFeedResync, announcePostCreated, announcePostDeleted, announcePostUpdated } from './events';
import { applyEngagementUpdate } from './interactions';
import type { RemoteEngagementUpdate } from './types';

const POLL_INTERVAL_MS = 15_000;

export interface LiveUpdatesPayload {
	created: string[];
	edited: string[];
	deleted: string[];
	engagement: RemoteEngagementUpdate[];
}

/**
 * Turns one `/updates` payload into event-bus announcements. Hydrates
 * created and edited ids in a single `posts` call. An id in both lists is
 * announced as created and updated: the created announcement may only queue
 * a pending card, while the update is what repaints an already-open one.
 */
export async function dispatchLiveUpdates(data: LiveUpdatesPayload): Promise<void> {
	for (const id of data.deleted) {
		announcePostDeleted(id, true);
	}

	const hydrate = [...new Set([...data.created, ...data.edited])];
	if (hydrate.length > 0) {
		const posts = await getApi().posts(hydrate);
		for (const id of data.created) {
			const post = posts[id];
			if (post !== undefined) {
				announcePostCreated(post, true);
			}
		}
		for (const id of data.edited) {
			const post = posts[id];
			if (post !== undefined) {
				announcePostUpdated(post);
			}
		}
	}

	// Origin counters change without a post row changing. Apply the
	// snapshot to the open cards so an idle tab catches up on its own.
	for (const update of data.engagement) {
		applyEngagementUpdate(update);
		announceEngagement(update);
	}
}

/**
 * Keeps an open page current without a websocket.
 *
 * The host exposes a cheap cursor endpoint that only reports ids of posts the
 * viewer may already see, plus deletions. The poller hydrates those ids once
 * and pushes them through the existing event bus, so timelines, threads and
 * notification counts update in place instead of reloading the page.
 *
 * Hidden tabs do not poll, and a failed poll never surfaces an error: the next
 * tick retries with the same cursor.
 */
export function useLiveUpdates(enabled: Ref<boolean>): void {
	let cursor = new Date().toISOString();
	let timer = 0;
	let busy = false;

	async function poll(): Promise<void> {
		if (busy || !enabled.value || document.visibilityState !== 'visible') {
			return;
		}

		busy = true;
		try {
			const data = await getApi().updates(cursor);
			// The server clamps cursors older than its lookback window and
			// reports the effective `since`. A moved window means events were
			// dropped silently, so listeners must resync instead of trusting
			// the incremental ids alone.
			if (typeof data.since === 'string' && data.since !== '' && data.since !== cursor) {
				announceFeedResync();
			}
			// Advance the cursor only after the payload was fully dispatched:
			// advancing first meant a transient hydration failure permanently
			// dropped that poll's creations/edits (the next poll resumed past
			// them). On failure the same cursor retries next tick.
			await dispatchLiveUpdates(data);
			cursor = data.cursor;
		} catch {
			// Best effort: keep the cursor and retry on the next tick.
		} finally {
			busy = false;
		}
	}

	watch(enabled, (value) => {
		if (value) {
			cursor = new Date().toISOString();
			void poll();
		}
	}, { immediate: true });

	if (typeof window !== 'undefined') {
		// Returning to a hidden tab should catch up immediately instead of
		// waiting for the next interval tick — the feed may be half an
		// interval stale otherwise.
		const onVisibility = (): void => {
			if (document.visibilityState === 'visible') {
				void poll();
			}
		};
		document.addEventListener('visibilitychange', onVisibility);

		timer = window.setInterval(() => {
			void poll();
		}, POLL_INTERVAL_MS);

		onUnmounted(() => {
			document.removeEventListener('visibilitychange', onVisibility);
			if (timer !== 0) {
				window.clearInterval(timer);
			}
		});
	}
}
