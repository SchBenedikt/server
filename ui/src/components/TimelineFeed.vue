<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import AppIcon from './AppIcon.vue';
import EmptyState from './EmptyState.vue';
import PostCard from './PostCard.vue';
import TimelineSkeleton from './TimelineSkeleton.vue';
import { t } from '../lib/i18n';
import { onFeedResync } from '../lib/events';
import { useFeedImpressions } from '../lib/feed-signals';
import { withoutFeaturedPosts } from '../lib/guest-feed';
import { useTimeline, type FeedKind } from '../lib/timelines';
import type { TimelineItem } from '../lib/types';

const props = withDefaults(defineProps<{
	kind: FeedKind;
	tag?: string;
	media?: 'image' | 'video';
	emptyIcon?: string;
	emptyTitle?: string;
	emptyText?: string;
	cards?: boolean;
	excludePostIds?: string[];
}>(), {
	tag: '',
	cards: false,
	excludePostIds: () => [],
	emptyIcon: 'sparkles',
	emptyTitle: 'Nothing here yet',
	emptyText: 'As soon as someone posts, it appears here.',
});

const timeline = useTimeline(
	() => ({ kind: props.kind, tag: props.tag, media: props.media }),
	{ reload: refreshWithAnchor },
);
const visiblePosts = computed(() => withoutFeaturedPosts(timeline.posts.value, props.excludePostIds));

const section = ref<HTMLElement | null>(null);
const sentinel = ref<HTMLElement | null>(null);

useFeedImpressions({
	container: section,
	postIds: computed(() => timeline.posts.value.map((post) => post.id)),
	enabled: computed(() => props.kind === 'for-you'),
});

// The unread divider is a row of its own between the last unread post and
// the first already-read one, so TransitionGroup children stay flat.
interface FeedRow {
	key: string;
	post?: TimelineItem;
	divider?: boolean;
}

const feedRows = computed<FeedRow[]>(() => {
	const rows: FeedRow[] = [];
	const unread = timeline.unreadCount.value;
	const posts = visiblePosts.value;
	// When every loaded post is unread the boundary sits above the whole
	// list; an inline index can never reach that position.
	if (unread > 0 && unread >= posts.length) {
		rows.push({ key: 'unread:top', divider: true });
	}
	posts.forEach((post, index) => {
		if (unread > 0 && index === unread) {
			rows.push({ key: `unread:${post.id}`, divider: true });
		}
		rows.push({ key: post.id, post });
	});

	return rows;
});

let sentinelObserver: IntersectionObserver | null = null;

function observeSentinel(element: HTMLElement | null): void {
	sentinelObserver?.disconnect();
	sentinelObserver = null;
	if (element === null || typeof IntersectionObserver === 'undefined') {
		return;
	}

	// Load the next page before the reader reaches the end, so scrolling never
	// stalls on a spinner at the bottom of the viewport.
	sentinelObserver = new IntersectionObserver((entries) => {
		if (entries.some((entry) => entry.isIntersecting)) {
			timeline.loadMore();
		}
	}, { rootMargin: '900px 0px' });
	sentinelObserver.observe(element);
}

watch(sentinel, (element) => observeSentinel(element));

onUnmounted(() => {
	sentinelObserver?.disconnect();
	sentinelObserver = null;
	stopResync();
	// Leaving the feed marks it read through the newest post on screen, so
	// the next visit — on any device — only flags what arrived since.
	void timeline.markRead();
});

// A refresh replaces the whole list, so the browser loses its scroll anchor
// and the reader lands somewhere else. Capture the first visible card before
// the reload and put it back at the same viewport offset afterwards; a card
// that disappeared (deleted, filtered out) leaves the scroll position alone.
interface ScrollAnchor {
	id: string;
	top: number;
	scrollY: number;
}

function captureScrollAnchor(): ScrollAnchor | null {
	const list = section.value?.querySelector('.a-feed__list');
	if (list === null || list === undefined) {
		return null;
	}

	for (const item of list.querySelectorAll<HTMLElement>('li[data-feed-post-id]')) {
		const rect = item.getBoundingClientRect();
		if (rect.bottom > 0 && item.dataset.feedPostId !== undefined && item.dataset.feedPostId !== '') {
			return {
				id: item.dataset.feedPostId,
				top: rect.top + window.scrollY,
				scrollY: window.scrollY,
			};
		}
	}

	return null;
}

function restoreScrollAnchor(anchor: ScrollAnchor | null): void {
	if (anchor === null) {
		return;
	}

	const element = section.value?.querySelector<HTMLElement>(
		`[data-feed-post-id="${CSS.escape(anchor.id)}"]`,
	);
	if (element === null || element === undefined) {
		return;
	}

	const top = element.getBoundingClientRect().top + window.scrollY;
	window.scrollTo({ top: top - (anchor.top - anchor.scrollY) });
}

async function refreshWithAnchor(): Promise<void> {
	const anchor = captureScrollAnchor();
	await timeline.refresh();
	await nextTick();
	restoreScrollAnchor(anchor);
}

// A clamped live cursor means posts were dropped silently; reload the first
// page so the feed converges instead of drifting forever.
const stopResync = onFeedResync(() => {
	void refreshWithAnchor();
});

// Arrow keys walk the list card to card so keyboard readers can skim a feed
// without tabbing through every action on every card. Editable fields keep
// their arrows (a reply draft must still move its caret).
function onListKeydown(event: KeyboardEvent): void {
	if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
		return;
	}
	const target = event.target;
	if (!(target instanceof HTMLElement)) {
		return;
	}
	if (target.closest('input, textarea, select, [contenteditable="true"]') !== null) {
		return;
	}

	const list = section.value?.querySelector('.a-feed__list');
	if (list === null || list === undefined) {
		return;
	}
	const items = Array.from(list.querySelectorAll<HTMLElement>('li[data-feed-post-id]'));
	const current = target.closest('li[data-feed-post-id]');
	const index = current === null ? -1 : items.indexOf(current as HTMLElement);
	const next = event.key === 'ArrowDown' ? index + 1 : index - 1;
	if (next < 0 || next >= items.length) {
		return;
	}

	event.preventDefault();
	const item = items[next];
	const article = item.querySelector<HTMLElement>('article.a-post');
	(article ?? item).focus();
	item.scrollIntoView({ block: 'nearest' });
}

defineExpose({
	refresh: refreshWithAnchor,
});
</script>

<template>
	<section ref="section" class="a-feed" :class="{ 'a-feed--cards': cards }" aria-live="polite">
		<div v-if="kind === 'for-you' && timeline.interests.value.length > 0" class="a-feed__interests">
			<span class="a-feed__interests-label">{{ t('feed.interests') }}</span>
			<span v-for="interest in timeline.interests.value" :key="interest.key" class="a-feed__interest">
				#{{ interest.key }}
			</span>
		</div>

		<button
			v-if="timeline.pendingNew.value.length > 0"
			type="button"
			class="a-feed__new"
			@click="timeline.showNewPosts"
		>
			<AppIcon name="arrowUp" :size="14" />
			{{ t(timeline.pendingNew.value.length === 1 ? 'feed.newPostOne' : 'feed.newPosts', { count: timeline.pendingNew.value.length }) }}
		</button>

		<TimelineSkeleton v-if="timeline.loading.value && timeline.posts.value.length === 0" />

		<div v-else-if="timeline.error.value !== '' && timeline.posts.value.length === 0" class="a-error-panel">
			<AppIcon name="info" :size="22" />
			<div>
				<strong>{{ t('feed.unavailable') }}</strong>
				<p>{{ timeline.error.value }}</p>
			</div>
			<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="timeline.refresh">
				{{ t('common.tryAgain') }}
			</button>
		</div>

		<TransitionGroup
			v-else-if="visiblePosts.length > 0"
			name="a-post-in"
			tag="ol"
			class="a-feed__list"
			@keydown="onListKeydown"
		>
			<li
				v-for="row in feedRows"
				:key="row.key"
				:data-feed-post-id="row.post?.id"
			>
				<div v-if="row.divider === true" class="a-feed__unread">
					<span class="a-feed__unread-line" aria-hidden="true" />
					<span class="a-feed__unread-label">
						{{ t(timeline.unreadCount.value === 1 ? 'feed.newPostOne' : 'feed.newPosts', { count: timeline.unreadCount.value }) }}
					</span>
					<button
						type="button"
						class="a-feed__unread-mark"
						@click="timeline.markRead"
					>
						{{ t('feed.markRead') }}
					</button>
					<button
						type="button"
						class="a-feed__unread-mark"
						@click="timeline.resetReadPosition"
					>
						{{ t('feed.markUnread') }}
					</button>
					<span class="a-feed__unread-line" aria-hidden="true" />
				</div>
				<PostCard v-else-if="row.post !== undefined" :post="row.post" :for-you="kind === 'for-you'" />
			</li>
		</TransitionGroup>

		<slot v-else name="empty" :has-more="timeline.hasMore.value">
			<EmptyState
				v-if="timeline.hasMore.value"
				icon="filter"
				:title="t('feed.moreTitle')"
				:text="t('feed.moreText')"
			/>
			<EmptyState v-else :icon="emptyIcon" :title="emptyTitle" :text="emptyText" />
		</slot>

		<p v-if="timeline.error.value !== '' && timeline.posts.value.length > 0" class="a-feed__inline-error" role="alert">
			{{ timeline.error.value }}
			<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="timeline.loadMore">
				{{ t('feed.loadMoreRetry') }}
			</button>
		</p>

		<div
			v-if="timeline.hasMore.value && timeline.loaded.value && timeline.error.value === ''"
			ref="sentinel"
			class="a-feed__sentinel"
			aria-hidden="true"
		/>

		<button
			v-if="timeline.hasMore.value && timeline.loaded.value && timeline.error.value === ''"
			type="button"
			class="a-btn a-btn--ghost a-feed__more"
			:disabled="timeline.loadingMore.value"
			@click="timeline.loadMore"
		>
			<AppIcon v-if="timeline.loadingMore.value" name="refresh" :size="16" class="a-spin" />
			{{ timeline.loadingMore.value ? t('common.loading') : t(visiblePosts.length === 0 ? 'feed.continue' : 'feed.more') }}
		</button>

		<p
			v-else-if="timeline.loaded.value && visiblePosts.length > 0 && !timeline.hasMore.value"
			class="a-feed__end"
		>
			{{ t('feed.caughtUp') }}
		</p>
	</section>
</template>
