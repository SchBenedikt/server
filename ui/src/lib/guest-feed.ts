/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
interface PostIdentity {
	id: string;
	object_id?: string | null;
}

export function featuredPostIds(posts: readonly PostIdentity[]): string[] {
	return [...new Set(posts.flatMap((post) => [post.id, post.object_id].filter((id): id is string => Boolean(id))))];
}

export function withoutFeaturedPosts<T extends PostIdentity>(posts: T[], featuredIds: readonly string[]): T[] {
	if (featuredIds.length === 0) {
		return posts;
	}

	const excluded = new Set(featuredIds);
	const remaining = posts.filter((post) => !excluded.has(post.id) && !excluded.has(post.object_id ?? ''));

	return remaining.length > 0 ? remaining : posts;
}