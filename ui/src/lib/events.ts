/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { RemoteEngagementUpdate, TimelineItem } from './types';

type PostListener = (post: TimelineItem, live?: boolean) => void;
type DeleteListener = (postId: string, live?: boolean) => void;
type EngagementListener = (update: RemoteEngagementUpdate) => void;

const createdListeners = new Set<PostListener>();
const updatedListeners = new Set<PostListener>();
const deletedListeners = new Set<DeleteListener>();
const engagementListeners = new Set<EngagementListener>();
const resyncListeners = new Set<() => void>();

export function onPostCreated(listener: PostListener): () => void {
	createdListeners.add(listener);
	return () => createdListeners.delete(listener);
}

export function onPostUpdated(listener: PostListener): () => void {
	updatedListeners.add(listener);
	return () => updatedListeners.delete(listener);
}

export function onPostDeleted(listener: DeleteListener): () => void {
	deletedListeners.add(listener);
	return () => deletedListeners.delete(listener);
}

export function announcePostCreated(post: TimelineItem, live = false): void {
	for (const listener of createdListeners) {
		listener(post, live);
	}
}

export function announcePostUpdated(post: TimelineItem): void {
	for (const listener of updatedListeners) {
		listener(post);
	}
}

export function announcePostDeleted(postId: string, live = false): void {
	for (const listener of deletedListeners) {
		listener(postId, live);
	}
}

export function onEngagement(listener: EngagementListener): () => void {
	engagementListeners.add(listener);
	return () => engagementListeners.delete(listener);
}

export function announceEngagement(update: RemoteEngagementUpdate): void {
	for (const listener of engagementListeners) {
		listener(update);
	}
}

/**
 * The server clamped an update cursor older than its lookback window, so
 * events between the client's cursor and the window floor were dropped.
 * Listeners must resync from scratch instead of trusting incremental ids.
 */
export function onFeedResync(listener: () => void): () => void {
	resyncListeners.add(listener);
	return () => resyncListeners.delete(listener);
}

export function announceFeedResync(): void {
	for (const listener of resyncListeners) {
		listener();
	}
}
