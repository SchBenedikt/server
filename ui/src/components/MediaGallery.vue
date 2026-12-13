<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed } from 'vue';
import AppIcon from './AppIcon.vue';
import { mediaUrl, postReplyTargetId } from '../lib/format';
import { navigate } from '../lib/router';
import { useTimeline } from '../lib/timelines';
import { t } from '../lib/i18n';
import type { Attachment, TimelineItem } from '../lib/types';

// Thumbnail grid for the Media view (#181). It reuses the same timeline
// source and server-side kind filter as the card list, then flattens each
// post's matching attachments into cells; a cell opens the post so the
// caption, content warning and comments stay one click away.
const props = defineProps<{
	kind: 'public' | 'federated';
	media: 'image' | 'video';
}>();

// Destructured so template expressions unwrap the refs (nested plain-object
// refs are not unwrapped: `timeline.error !== ''` compared a Ref object,
// always truthy, and the load-more button stayed disabled forever).
const {
	posts: timelinePosts,
	error: timelineError,
	loading,
	loadingMore,
	hasMore,
	loaded,
	loadMore,
} = useTimeline(() => ({ kind: props.kind, media: props.media }));

interface Cell {
	key: string;
	post: TimelineItem;
	attachment: Attachment;
	video: boolean;
}

function isVideo(attachment: Attachment): boolean {
	return attachment.media_type === 'video'
		|| attachment.mime_type.startsWith('video/');
}

function matches(attachment: Attachment): boolean {
	if (props.media === 'video') {
		return isVideo(attachment);
	}

	return !isVideo(attachment)
		&& (attachment.media_type === 'image'
			|| attachment.media_type === 'gifv'
			|| attachment.mime_type.startsWith('image/'));
}

const cells = computed<Cell[]>(() => {
	const out: Cell[] = [];
	for (const post of timelinePosts.value) {
		for (const attachment of post.attachments ?? []) {
			if (matches(attachment)) {
				out.push({ key: attachment.id, post, attachment, video: isVideo(attachment) });
			}
		}
	}

	return out;
});

function open(cell: Cell): void {
	const id = postReplyTargetId(cell.post) ?? cell.post.id;
	navigate(`/p/${encodeURIComponent(id)}`);
}

function thumb(cell: Cell): string {
	const attachment = cell.attachment;
	return mediaUrl(cell.video && attachment.thumbnail_url !== null
		? attachment.thumbnail_url
		: attachment.url);
}
</script>

<template>
	<div class="a-mediagrid">
		<ul v-if="cells.length > 0" class="a-mediagrid__list">
			<li v-for="cell in cells" :key="cell.key">
				<button
					type="button"
					class="a-mediagrid__cell"
					:aria-label="cell.post.content_warning !== null
						? `${t(cell.video ? 'mediagrid.openVideo' : 'mediagrid.openPhoto')} — ${t('mediagrid.cwBadge')}`
						: t(cell.video ? 'mediagrid.openVideo' : 'mediagrid.openPhoto')"
					@click="open(cell)"
				>
					<img
						:src="thumb(cell)"
						:alt="cell.attachment.alt_text ?? ''"
						loading="lazy"
					/>
					<span v-if="cell.video" class="a-mediagrid__badge" aria-hidden="true">
						<AppIcon name="play" />
					</span>
					<span v-if="cell.post.content_warning" class="a-mediagrid__cw" aria-hidden="true">
						<AppIcon name="info" :size="12" /> {{ t('mediagrid.cwBadge') }}
					</span>
				</button>
			</li>
		</ul>

		<p v-if="timelineError !== ''" class="a-mediagrid__error" role="alert">
			{{ timelineError }}
		</p>
		<p v-else-if="loaded && cells.length === 0" class="a-muted">
			{{ t('media.emptyGrid') }}
		</p>

		<div class="a-mediagrid__more">
			<button
				type="button"
				class="a-btn a-btn--ghost"
				:disabled="loading || loadingMore || !hasMore"
				@click="loadMore()"
			>
				{{ loadingMore ? t('common.loading') : t('media.loadMore') }}
			</button>
		</div>
	</div>
</template>
