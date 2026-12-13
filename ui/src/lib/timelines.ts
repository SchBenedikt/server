/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, onUnmounted, ref, watch } from 'vue';
import { ApiError, getApi, hydrateTimelineBoosts, loadErrorMessage } from './api';
import { onEngagement, onPostCreated, onPostDeleted, onPostUpdated } from './events';
import { primeAuthorNames } from './account';
import { appState } from './state';
import type { FeedInterest, TimelineItem } from './types';

export type FeedKind = 'home' | 'for-you' | 'trending' | 'public' | 'federated' | 'tag' | 'followed';

export interface TimelineSource {
	kind: FeedKind;
	tag?: string;
	media?: 'image' | 'video';
}

const PAGE_SIZE = 20;

type TimelineCursor = { before: string; beforeId: string } | { ranked: string } | { offset: number };

/** Extracts the ranked-feed continuation (snapshot cursor or legacy offset) from a cursor. */
function rankedCursor(cursor: TimelineCursor | null): string | number | null {
	if (cursor === null) {
		return null;
	}
	if ('ranked' in cursor) {
		return cursor.ranked;
	}
	if ('offset' in cursor) {
		return cursor.offset;
	}

	return null;
}

type TimelineBatch = {
	posts: TimelineItem[];
	nextCursor?: TimelineCursor | null;
	hasMore?: boolean;
};

function sourceKey(source: TimelineSource): string {
	return `${source.kind}:${source.tag ?? ''}:${source.media ?? ''}`;
}

// The core bounds feed names to lowercase tokens; tag feeds carry the tag so
// each tag timeline keeps its own read position. Sources whose name cannot be
// expressed (non-ASCII tags) simply get no marker.
function feedNameFor(source: TimelineSource): string | null {
	const media = source.media === undefined ? '' : `:${source.media}`;
	switch (source.kind) {
		case 'home':
			return 'home';
		case 'for-you':
			return 'for-you';
		case 'trending':
			return 'trending';
		case 'public':
			return `public${media}`;
		case 'federated':
			return `federated${media}`;
		case 'followed':
			return 'followed';
		case 'tag': {
			const name = `tag:${(source.tag ?? '').toLowerCase()}`;
			return /^[a-z0-9][a-z0-9:._-]{0,62}$/.test(name) ? name : null;
		}
		default:
			return null;
	}
}

interface FeedAnchor {
	postId: string;
	at: string;
}

// A post counts as unread when it sorts before the stored anchor in timeline
// order: newer timestamp, or the same second with a later id.
function isNewerThanAnchor(post: TimelineItem, anchor: FeedAnchor): boolean {
	const published = Date.parse(post.published_at);
	const anchorAt = Date.parse(anchor.at);
	if (Number.isNaN(published) || Number.isNaN(anchorAt)) {
		return false;
	}

	return published > anchorAt
		|| (published === anchorAt && post.id > anchor.postId);
}

function matchesMediaKind(post: TimelineItem, kind: 'image' | 'video'): boolean {
	return (post.attachments ?? []).some((attachment) => kind === 'video'
		? attachment.media_type === 'video' || attachment.mime_type.startsWith('video/')
		: attachment.media_type === 'image' || attachment.media_type === 'gifv' || attachment.mime_type.startsWith('image/'));
}

function messageFor(error: unknown): string {
	if (error instanceof ApiError) {
		if (error.status === 401) {
			return 'Sign in to see this feed.';
		}
		if (error.status === 404) {
			return 'This feed is unavailable.';
		}
	}

	return loadErrorMessage(error, 'The feed could not be loaded.');
}

// Ranked feeds (for-you, trending) order by score, not time: a timestamp
// boundary cannot describe "what is new" there, so they never show the unread
// divider — the marker still advances so the position stays fresh.
const RANKED_KINDS: ReadonlySet<FeedKind> = new Set(['for-you', 'trending']);

// Feeds whose live-created posts can be buffered behind the "new posts" pill
// without a server round-trip: the client-side `include` check is exact for
// these. Everything else refreshes its first page (debounced) so server-side
// filtering decides membership.
const LIVE_BUFFER_KINDS: ReadonlySet<FeedKind> = new Set(['home', 'public', 'federated']);

const LIVE_RELOAD_DEBOUNCE_MS = 4_000;

function newestByTime(items: TimelineItem[]): TimelineItem | undefined {
	let best: TimelineItem | undefined;
	let bestTime = Number.NEGATIVE_INFINITY;
	for (const item of items) {
		const time = Date.parse(item.published_at);
		if (!Number.isNaN(time) && time > bestTime) {
			best = item;
			bestTime = time;
		}
	}

	return best;
}

export function useTimeline(
	source: () => TimelineSource,
	hooks?: { reload?: () => Promise<void> },
) {
	const posts = ref<TimelineItem[]>([]);
	const pendingNew = ref<TimelineItem[]>([]);
	const loading = ref(false);
	const loadingMore = ref(false);
	const error = ref('');
	const hasMore = ref(true);
	const loaded = ref(false);
	const interests = ref<FeedInterest[]>([]);
	const anchor = ref<FeedAnchor | null>(null);

	let cursor: TimelineCursor | null = null;
	let generation = 0;
	let reloadTimer = 0;

	const key = computed(() => sourceKey(source()));

	const include = (post: TimelineItem): boolean => {
		const current = source();
		if (current.kind === 'public') {
			if (post.visibility !== 'public' || post.is_remote === true) {
				return false;
			}

			return current.media === undefined || matchesMediaKind(post, current.media);
		}
		if (current.kind === 'federated') {
			if (post.is_remote !== true) {
				return false;
			}

			// Live events carry no media filter, so a media feed checks the
			// hydrated attachments itself before buffering the post.
			return current.media === undefined || matchesMediaKind(post, current.media);
		}
		if (current.kind === 'tag') {
			const tag = (current.tag ?? '').toLowerCase();
			const escapedTag = tag.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
			return tag !== '' && new RegExp(`(?:^|[^\\p{L}\\p{N}_])#${escapedTag}(?![\\p{L}\\p{N}_])`, 'u').test(post.content.toLowerCase());
		}

		return true;
	};

	const merge = (current: TimelineItem[], incoming: TimelineItem[]): TimelineItem[] => {
		const seen = new Set(current.map((post) => post.id));
		const merged = [...current];
		for (const post of incoming) {
			if (!seen.has(post.id)) {
				seen.add(post.id);
				merged.push(post);
			}
		}

		return merged;
	};

	async function fetchPage(
		before: TimelineCursor | null,
	): Promise<TimelineBatch> {
		const current = source();
		const api = getApi();
		const beforeTime = before !== null && 'before' in before ? before.before : null;
		const beforeId = before !== null && 'beforeId' in before ? before.beforeId : null;

		switch (current.kind) {
			case 'home': {
				// The settings toggles are display preferences, not authorization:
				// the core still applies blocks, mutes and visibility itself.
				// Grouped conversations collapse verified threads into one card
				// independently of whether replies show as individual rows.
				const hideBoosts = appState.preferences?.show_boosts === false;
				const showReplies = appState.preferences?.show_replies === true;
				const grouped = appState.preferences?.grouped_conversations === true;
				return api.homeTimelinePage(PAGE_SIZE, beforeTime, beforeId, hideBoosts, showReplies, grouped).then((page) => ({
					posts: page.posts,
					nextCursor: page.nextCursor,
					hasMore: page.hasMore,
				}));
			}
			case 'for-you':
				return api.forYou(PAGE_SIZE, rankedCursor(before)).then(async (data) => {
					const loaded = await api.posts(data.posts);
					const posts = data.posts
						.map((id) => loaded[id])
						.filter((post): post is TimelineItem => post !== undefined);
					if (data.interests.length > 0) {
						interests.value = data.interests;
					}
					return {
						posts,
						// A numeric `next` is a legacy offset and MUST be carried
						// forward: dropping it (nextCursor=null with hasMore=true)
						// refetched page 1 forever in an infinite sentinel loop.
						nextCursor: typeof data.next === 'string'
							? { ranked: data.next }
							: typeof data.next === 'number' ? { offset: data.next } : null,
						hasMore: data.next !== null,
					};
				});
			case 'trending':
				return api.trending(PAGE_SIZE, rankedCursor(before)).then(async (data) => {
					const loaded = await api.posts(data.posts);
					const posts = data.posts
						.map((id) => loaded[id])
						.filter((post): post is TimelineItem => post !== undefined);
					return {
						posts,
						nextCursor: typeof data.next === 'string'
							? { ranked: data.next }
							: typeof data.next === 'number' ? { offset: data.next } : null,
						hasMore: data.next !== null,
					};
				});
			case 'tag':
				return api.tagTimelinePage(current.tag ?? '', PAGE_SIZE, beforeTime, beforeId).then((page) => ({
					posts: page.posts,
					nextCursor: page.nextCursor,
					hasMore: page.hasMore,
				}));
			case 'federated':
				return api.federatedTimelinePage(PAGE_SIZE, beforeTime, beforeId, current.tag ?? '', current.media ?? '').then((page) => ({
					posts: page.posts,
					nextCursor: page.nextCursor,
					hasMore: page.hasMore,
				}));
			case 'followed':
				return api.followedTimelinePage(PAGE_SIZE, beforeTime, beforeId).then((page) => ({
					posts: page.posts,
					nextCursor: page.nextCursor,
					hasMore: page.hasMore,
				}));
			case 'public':
				return api.publicTimelinePage(PAGE_SIZE, beforeTime, beforeId, current.media ?? '').then((page) => ({
					posts: page.posts,
					nextCursor: page.nextCursor,
					hasMore: page.hasMore,
				}));
			default:
				return api.publicTimelinePage(PAGE_SIZE, beforeTime, beforeId).then((page) => ({
					posts: page.posts,
					nextCursor: page.nextCursor,
					hasMore: page.hasMore,
				}));
		}
	}

	async function load(reset: boolean): Promise<void> {
		const currentGeneration = ++generation;
		const before = reset ? null : cursor;

		if (reset) {
			loading.value = true;
			interests.value = [];
			// A reset fetches fresh first-page content, so posts buffered
			// for the "new posts" pill are either in it or no longer
			// relevant; keep the pill honest instead of double-showing.
			pendingNew.value = [];
		} else {
			loadingMore.value = true;
		}
		error.value = '';

		try {
			const page = await fetchPage(before);
			const batch = await hydrateTimelineBoosts(page.posts);
			primeAuthorNames(batch.flatMap((post) => [post.author_id, post.object_author_id ?? '']));
			if (currentGeneration !== generation) {
				return;
			}

			posts.value = reset ? merge([], batch) : merge(posts.value, batch);
			if (page.hasMore !== undefined) {
				cursor = page.nextCursor ?? null;
				hasMore.value = page.hasMore;
			} else {
				const last = batch.at(-1);
				cursor = last === undefined ? cursor : { before: last.published_at, beforeId: last.id };
				hasMore.value = batch.length >= PAGE_SIZE;
			}
			loaded.value = true;
		} catch (caught) {
			if (currentGeneration === generation) {
				error.value = messageFor(caught);
			}
		} finally {
			if (currentGeneration === generation) {
				loading.value = false;
				loadingMore.value = false;
			}
		}
	}

	function refresh(): Promise<void> {
		return load(true);
	}

	// Live events on feeds the client cannot filter locally (tag, followed,
	// ranked) ask the view to reload its first page; bursts collapse into one
	// fetch so a busy instance does not turn the poller into a reload loop.
	function scheduleReload(): void {
		if (reloadTimer !== 0) {
			return;
		}
		reloadTimer = window.setTimeout(() => {
			reloadTimer = 0;
			void hooks?.reload?.();
		}, LIVE_RELOAD_DEBOUNCE_MS);
	}

	// The unread boundary sits after the newest posts the reader has not seen:
	// the feed is newest-first, so the leading run of posts newer than the
	// stored anchor is exactly the unread prefix.
	const unreadCount = computed(() => {
		// Ranked feeds have no time-ordered boundary; their marker advances
		// silently on read instead of drawing a divider.
		if (RANKED_KINDS.has(source().kind)) {
			return 0;
		}

		const current = anchor.value;
		if (current === null) {
			return 0;
		}

		let count = 0;
		for (const post of posts.value) {
			if (!isNewerThanAnchor(post, current)) {
				break;
			}
			count += 1;
		}

		return count;
	});

	async function markRead(): Promise<void> {
		const feed = feedNameFor(source());
		const ranked = RANKED_KINDS.has(source().kind);
		// Ranked feeds are not time-ordered, so "newest" means newest by
		// timestamp rather than the first card.
		const newest = ranked ? newestByTime(posts.value) : posts.value[0];
		// Nothing to advance: either there is no stored anchor (the baseline
		// write already covered this visit) or nothing newer than it loaded.
		// Ranked feeds skip the unread check — they never show a boundary, but
		// their marker still has to advance to stay fresh.
		if (feed === null || newest === undefined || newest.published_at === '' || (!ranked && unreadCount.value === 0)) {
			return;
		}

		try {
			await getApi().advanceFeedMarker(feed, newest.id, newest.published_at);
			anchor.value = null;
		} catch {
			// The marker is best-effort: a signed-out or failing host simply
			// keeps showing the boundary until the next visit.
		}
	}

	function showNewPosts(): void {
		const fresh = pendingNew.value
			.filter((post) => !posts.value.some((item) => item.id === post.id))
			.sort((a, b) => b.published_at.localeCompare(a.published_at));
		pendingNew.value = [];
		if (fresh.length > 0) {
			posts.value = [...fresh, ...posts.value];
		}
	}

	// "Mark unread" walks the stored marker back to the epoch: the server
	// clears the position and the next load treats every loaded post as new,
	// so the unread divider lands above the whole first page.
	async function resetReadPosition(): Promise<void> {
		const feed = feedNameFor(source());
		if (feed === null) {
			return;
		}

		try {
			await getApi().resetFeedMarker(feed);
			anchor.value = { postId: '', at: '1970-01-01T00:00:00.000Z' };
		} catch {
			// Same best-effort contract as markRead.
		}
	}

	function loadMore(): void {
		if (!loading.value && !loadingMore.value && hasMore.value) {
			void load(false);
		}
	}

	const stopCreated = onPostCreated((post, live) => {
		if (posts.value.some((item) => item.id === post.id)
			|| pendingNew.value.some((item) => item.id === post.id)) {
			return;
		}

		const current = source();
		if (live) {
			// A polled post is already filtered by the server for this viewer.
			// Buffer it behind a "new posts" pill instead of prepending: an
			// insertion above the reader's scroll position would shove the
			// whole feed down while they are reading. Kinds whose membership
			// the client cannot decide exactly (tag, followed, ranked)
			// refresh their first page instead, debounced so a burst of
			// events costs one fetch.
			if (LIVE_BUFFER_KINDS.has(current.kind) && include(post)) {
				pendingNew.value = [...pendingNew.value, post];
			} else if (!LIVE_BUFFER_KINDS.has(current.kind) && hooks?.reload !== undefined) {
				scheduleReload();
			}

			return;
		}

		// The server decides whether a post belongs in a filtered, followed,
		// ranked or private timeline. Refresh the first page instead of guessing
		// from the post body and leaking it into the wrong feed.
		void load(true);
	});

	const stopUpdated = onPostUpdated((post) => {
		posts.value = posts.value.filter((item) => {
			if (item.id === post.id || item.object_id === post.id) {
				return include(post);
			}

			return true;
		}).map((item) => {
			if (item.id === post.id) {
				return { ...item, ...post, interaction: item.interaction ?? post.interaction };
			}
			if (item.object_id === post.id) {
				return {
					...item,
					...post,
					kind: 'boost',
					object_id: item.object_id,
					boosted_by: item.boosted_by,
					interaction: item.interaction ?? post.interaction,
				};
			}

			return item;
		});
	});

	const stopDeleted = onPostDeleted((postId, _live) => {
		posts.value = posts.value.filter((post) => post.id !== postId && post.object_id !== postId);
	});

	// A live counter refresh names the activity id; the same post is also
	// addressable by its object id (and as the original of a boost).
	const stopEngagement = onEngagement((update) => {
		posts.value = posts.value.map((item) => {
			const matches = item.id === update.id
				|| item.id === update.object_id
				|| item.object_id === update.object_id;
			if (!matches) {
				return item;
			}

			return {
				...item,
				likes_count: update.likes_count,
				boosts_count: update.boosts_count,
				replies_count: update.replies_count,
			};
		});
	});

	watch(key, () => {
		posts.value = [];
		pendingNew.value = [];
		cursor = null;
		hasMore.value = true;
		loaded.value = false;
		anchor.value = null;

		const feed = feedNameFor(source());
		const markerKey = key.value;
		void (async () => {
			let markerSeen = false;
			if (feed !== null) {
				try {
					const marker = await getApi().feedMarker(feed);
					markerSeen = true;
					// A fast tab switch must not paint the previous feed's anchor.
					if (key.value === markerKey && marker !== null) {
						anchor.value = { postId: marker.anchorPostId, at: marker.anchorAt };
					}
				} catch {
					// Signed-out visitors and hosts without the marker API have no
					// read position; the feed renders without a boundary.
				}
			}

			if (key.value !== markerKey) {
				return;
			}
			await load(true);

			// First visit (or an explicit reset): everything on screen counts as
			// read, so the next visit can show a real unread boundary.
			const newest = newestByTime(posts.value);
			if (markerSeen && anchor.value === null && feed !== null
				&& newest !== undefined && newest.published_at !== '') {
				void getApi().advanceFeedMarker(feed, newest.id, newest.published_at).catch(() => {});
			}
		})();
	}, { immediate: true });

	onUnmounted(() => {
		generation += 1;
		if (reloadTimer !== 0) {
			window.clearTimeout(reloadTimer);
			reloadTimer = 0;
		}
		stopCreated();
		stopUpdated();
		stopDeleted();
		stopEngagement();
	});

	return {
		posts,
		pendingNew,
		loading,
		loadingMore,
		error,
		hasMore,
		loaded,
		interests,
		unreadCount,
		markRead,
		resetReadPosition,
		refresh,
		loadMore,
		showNewPosts,
	};
}
