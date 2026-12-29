/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest';
import { featuredPostIds, withoutFeaturedPosts } from './guest-feed';

describe('guest feed highlights', () => {
	it('filters highlighted posts by their local or canonical id', () => {
		const highlights = [
			{ id: 'local-1', object_id: 'https://remote.test/posts/1' },
			{ id: 'local-2', object_id: null },
		];
		const posts = [
			{ id: 'local-1', object_id: 'https://remote.test/posts/1' },
			{ id: 'remote-1', object_id: 'https://remote.test/posts/1' },
			{ id: 'other', object_id: null },
		];

		expect(featuredPostIds(highlights)).toEqual(['local-1', 'https://remote.test/posts/1', 'local-2']);
		expect(withoutFeaturedPosts(posts, featuredPostIds(highlights))).toEqual([{ id: 'other', object_id: null }]);
		expect(posts).toHaveLength(3);
	});

	it('keeps the original feed when every loaded post is highlighted', () => {
		const posts = [{ id: 'only-post', object_id: null }];

		expect(withoutFeaturedPosts(posts, ['only-post'])).toBe(posts);
	});
});