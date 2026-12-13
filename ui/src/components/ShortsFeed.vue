<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppIcon from './AppIcon.vue';
import { mediaUrl } from '../lib/format';
import { navigate } from '../lib/router';
import { useTimeline } from '../lib/timelines';
import { t } from '../lib/i18n';
import type { Attachment, TimelineItem } from '../lib/types';

// Shorts-style surface (#181): the video-filtered timeline rendered as a
// vertical snap-scrolling stack. Videos autoplay muted while their card
// fills the viewport — never with sound — and a tap toggles playback.
const props = defineProps<{
	kind: 'public' | 'federated';
}>();

interface Short {
	key: string;
	post: TimelineItem;
	attachment: Attachment;
}

// Destructured for template ref unwrapping (see MediaGallery).
const {
	posts: timelinePosts,
	error: timelineError,
	loadingMore,
	loaded,
	loadMore,
} = useTimeline(() => ({ kind: props.kind, media: 'video' as const }));

function isVideo(attachment: Attachment): boolean {
	return attachment.media_type === 'video'
		|| attachment.media_type === 'gifv'
		|| attachment.mime_type.startsWith('video/');
}

const shorts = computed<Short[]>(() => {
	const out: Short[] = [];
	for (const post of timelinePosts.value) {
		const attachment = (post.attachments ?? []).find(isVideo);
		if (attachment !== undefined) {
			out.push({ key: `${post.id}:${attachment.id}`, post, attachment });
		}
	}

	return out;
});

const root = ref<HTMLElement | null>(null);
const videos = new Map<string, HTMLVideoElement>();
const muted = ref<Record<string, boolean>>({});

let observer: IntersectionObserver | null = null;
let sentinelObserver: IntersectionObserver | null = null;

function setSentinel(el: unknown): void {
	if (el instanceof HTMLElement && sentinelObserver !== null) {
		sentinelObserver.observe(el);
	}
}

function setVideo(short: Short, el: unknown): void {
	if (el instanceof HTMLVideoElement) {
		videos.set(short.key, el);
		el.dataset.visible = 'false';
		observer?.observe(el);
	} else {
		videos.delete(short.key);
	}
}

function syncPlayback(): void {
	for (const video of videos.values()) {
		const shouldPlay = video.dataset.visible === 'true';
		if (shouldPlay && video.paused && video.muted) {
			void video.play().catch(() => {});
		} else if (!shouldPlay && !video.paused) {
			video.pause();
		}
	}
}

function toggle(short: Short): void {
	const video = videos.get(short.key);
	if (video === undefined) {
		return;
	}

	if (video.paused) {
		video.muted = muted.value[short.key] !== false;
		void video.play().catch(() => {});
	} else {
		video.pause();
	}
}

function toggleMute(short: Short): void {
	muted.value = { ...muted.value, [short.key]: muted.value[short.key] === false };
	const video = videos.get(short.key);
	if (video !== undefined) {
		video.muted = muted.value[short.key] !== false;
	}
}

function isMuted(short: Short): boolean {
	return muted.value[short.key] !== false;
}

function open(short: Short): void {
	navigate(`/p/${encodeURIComponent(short.post.id)}`);
}

function onKeydown(event: KeyboardEvent): void {
	if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
		return;
	}

	const el = root.value;
	if (el === null) {
		return;
	}

	event.preventDefault();
	el.scrollBy({ top: event.key === 'ArrowDown' ? el.clientHeight : -el.clientHeight, behavior: 'smooth' });
}

onMounted(() => {
	observer = new IntersectionObserver((entries) => {
		for (const entry of entries) {
			const el = entry.target as HTMLElement;
			el.dataset.visible = entry.intersectionRatio >= 0.6 ? 'true' : 'false';
		}

		syncPlayback();
	}, { threshold: [0, 0.6, 1] });

	sentinelObserver = new IntersectionObserver((entries) => {
		if (entries.some((entry) => entry.isIntersecting)) {
			loadMore();
		}
	});

	// Ref callbacks run before this hook, so elements mounted earlier were
	// stored but not yet observed.
	for (const video of videos.values()) {
		observer.observe(video);
	}
});

onBeforeUnmount(() => {
	observer?.disconnect();
	sentinelObserver?.disconnect();
});
</script>

<template>
	<div
		ref="root"
		class="a-shorts"
		role="region"
		:aria-label="t('shorts.aria')"
		tabindex="0"
		@keydown="onKeydown"
	>
		<p v-if="timelineError !== ''" class="a-shorts__error" role="alert">
			{{ timelineError }}
		</p>
		<p v-else-if="loaded && shorts.length === 0" class="a-shorts__empty">
			<strong>{{ t('shorts.emptyTitle') }}</strong>
			{{ t('shorts.emptyText') }}
		</p>

		<section
			v-for="short in shorts"
			:key="short.key"
			class="a-shorts__card"
		>
			<video
				:ref="(el) => setVideo(short, el)"
				:src="mediaUrl(short.attachment.url)"
				:poster="short.attachment.thumbnail_url !== null ? mediaUrl(short.attachment.thumbnail_url) : undefined"
				class="a-shorts__video"
				muted
				loop
				playsinline
				preload="metadata"
				@click="toggle(short)"
			/>
			<div class="a-shorts__overlay">
				<strong class="a-shorts__author">@{{ short.post.author_handle ?? short.post.author_id }}</strong>
				<p v-if="short.post.content !== ''" class="a-shorts__caption">{{ short.post.content }}</p>
				<div class="a-shorts__actions">
					<button
						type="button"
						class="a-shorts__btn"
						:aria-label="t(isMuted(short) ? 'shorts.unmute' : 'shorts.mute')"
						@click.stop="toggleMute(short)"
					>
						<AppIcon :name="isMuted(short) ? 'mute' : 'volume'" :size="18" />
					</button>
					<button
						type="button"
						class="a-shorts__btn"
						:aria-label="t('shorts.openPost')"
						@click.stop="open(short)"
					>
						<AppIcon name="share" :size="18" />
					</button>
				</div>
			</div>
		</section>

		<div
			v-if="shorts.length > 0"
			:ref="setSentinel"
			class="a-shorts__sentinel"
			aria-hidden="true"
		/>
		<p v-if="loadingMore" class="a-shorts__more">{{ t('common.loading') }}</p>
	</div>
</template>
