/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { RemoteEngagementUpdate, TimelineItem } from './types';

const posts = vi.fn();
const announcePostCreated = vi.fn();
const announcePostUpdated = vi.fn();
const announcePostDeleted = vi.fn();
const announceEngagement = vi.fn();
const applyEngagementUpdate = vi.fn();

vi.mock('./api', () => ({
	getApi: () => ({ posts }),
}));
vi.mock('./events', () => ({
	announcePostCreated,
	announcePostUpdated,
	announcePostDeleted,
	announceEngagement,
}));
vi.mock('./interactions', () => ({
	applyEngagementUpdate,
}));

const { dispatchLiveUpdates } = await import('./live');

function item(id: string): TimelineItem {
	return { id } as unknown as TimelineItem;
}

function engagement(id: string): RemoteEngagementUpdate {
	return { id, object_id: `obj-${id}`, likes_count: 1, boosts_count: 0, replies_count: 0 };
}

const empty = { created: [], edited: [], deleted: [], engagement: [] };

describe('dispatchLiveUpdates', () => {
	beforeEach(() => {
		vi.clearAllMocks();
	});

	it('hydrates created and edited ids in a single posts call', async () => {
		posts.mockResolvedValue({ a: item('a'), b: item('b') });
		await dispatchLiveUpdates({ ...empty, created: ['a'], edited: ['b'] });
		expect(posts).toHaveBeenCalledTimes(1);
		expect(posts).toHaveBeenCalledWith(['a', 'b']);
		expect(announcePostCreated).toHaveBeenCalledWith(item('a'), true);
		expect(announcePostUpdated).toHaveBeenCalledWith(item('b'));
	});

	it('announces an id present in both created and edited as created and updated', async () => {
		// The created announcement may only queue a pending card; the update
		// announcement is what repaints an already-open one.
		posts.mockResolvedValue({ a: item('a') });
		await dispatchLiveUpdates({ ...empty, created: ['a'], edited: ['a'] });
		expect(announcePostCreated).toHaveBeenCalledTimes(1);
		expect(announcePostUpdated).toHaveBeenCalledTimes(1);
	});

	it('skips ids the posts endpoint cannot hydrate', async () => {
		posts.mockResolvedValue({});
		await dispatchLiveUpdates({ ...empty, created: ['gone'], edited: ['gone-too'] });
		expect(announcePostCreated).not.toHaveBeenCalled();
		expect(announcePostUpdated).not.toHaveBeenCalled();
	});

	it('announces deletions without hydrating', async () => {
		await dispatchLiveUpdates({ ...empty, deleted: ['x', 'y'] });
		expect(announcePostDeleted).toHaveBeenNthCalledWith(1, 'x', true);
		expect(announcePostDeleted).toHaveBeenNthCalledWith(2, 'y', true);
		expect(posts).not.toHaveBeenCalled();
	});

	it('applies engagement snapshots to cards and the event bus', async () => {
		const update = engagement('e1');
		await dispatchLiveUpdates({ ...empty, engagement: [update] });
		expect(applyEngagementUpdate).toHaveBeenCalledWith(update);
		expect(announceEngagement).toHaveBeenCalledWith(update);
	});

	it('does not call posts for an empty payload', async () => {
		await dispatchLiveUpdates(empty);
		expect(posts).not.toHaveBeenCalled();
	});
});
