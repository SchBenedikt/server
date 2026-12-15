<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, ref } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import TimelineFeed from '../components/TimelineFeed.vue';
import MediaGallery from '../components/MediaGallery.vue';
import ShortsFeed from '../components/ShortsFeed.vue';
import { route } from '../lib/router';
import { t } from '../lib/i18n';

// Media-first discovery (#181): both sources filter server-side by
// attachment kind, so pagination stays correct instead of paging a text
// feed and hiding the non-media cards after the fact. Federated covers
// posts received from other servers; Local covers this instance's own
// public posts through the core public timeline's media filter.
const videos = computed(() => route.value.name === 'media' && route.value.media === 'videos');
const media = computed(() => (videos.value ? 'video' as const : 'image' as const));
// Local is the landing scope: on a small or fresh instance the
// federated media feed is usually empty, which reads as broken.
// Federated stays one click away.
const local = ref(true);
const kind = computed(() => (local.value ? 'public' as const : 'federated' as const));
// Shorts is a vertical video surface, so it only exists on the Videos tab;
// a persisted 'shorts' choice falls back to list on Photos.
const requested = ref<'list' | 'grid' | 'shorts'>(
	typeof localStorage !== 'undefined' && ['list', 'grid', 'shorts'].includes(localStorage.getItem('media.view') ?? '')
		? localStorage.getItem('media.view') as 'list' | 'grid' | 'shorts'
		: 'list',
);
const view = computed(() => (videos.value ? requested.value : requested.value === 'grid' ? 'grid' : 'list'));
function setView(next: 'list' | 'grid' | 'shorts'): void {
	requested.value = next;
	try {
		localStorage.setItem('media.view', next);
	} catch {
		// Storage can be unavailable (private mode); the toggle still works.
	}
}
</script>

<template>
	<div class="a-page">
		<PageHeader
			:title="t('media.title')"
			:subtitle="t('media.subtitle')"
			back-href="#/"
			:back-label="t('common.backHome')"
		/>

		<div class="a-tabs" role="tablist" :aria-label="t('media.choose')">
			<a
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': !videos }"
				role="tab"
				:aria-selected="!videos"
				href="#/media/photos"
			>
				{{ t('media.photos') }}
			</a>
			<a
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': videos }"
				role="tab"
				:aria-selected="videos"
				href="#/media/videos"
			>
				{{ t('media.videos') }}
			</a>
		</div>

		<div class="a-tabs" role="tablist" :aria-label="t('media.chooseSource')">
			<button
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': !local }"
				type="button"
				role="tab"
				:aria-selected="!local"
				@click="local = false"
			>
				{{ t('media.sourceFederated') }}
			</button>
			<button
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': local }"
				type="button"
				role="tab"
				:aria-selected="local"
				@click="local = true"
			>
				{{ t('media.sourceLocal') }}
			</button>
		</div>

		<div class="a-tabs" role="tablist" :aria-label="t('media.chooseView')">
			<button
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': view === 'list' }"
				type="button"
				role="tab"
				:aria-selected="view === 'list'"
				@click="setView('list')"
			>
				{{ t('media.viewList') }}
			</button>
			<button
				v-if="videos"
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': view === 'shorts' }"
				type="button"
				role="tab"
				:aria-selected="view === 'shorts'"
				@click="setView('shorts')"
			>
				{{ t('media.viewShorts') }}
			</button>
			<button
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': view === 'grid' }"
				type="button"
				role="tab"
				:aria-selected="view === 'grid'"
				@click="setView('grid')"
			>
				{{ t('media.viewGrid') }}
			</button>
		</div>

		<ShortsFeed
			v-if="view === 'shorts'"
			:key="`shorts:${kind}`"
			:kind="kind"
		/>
		<MediaGallery
			v-if="view === 'grid'"
			:key="`${kind}:${media}`"
			:kind="kind"
			:media="media"
		/>
		<TimelineFeed
			v-else-if="view === 'list'"
			:kind="kind"
			:media="media"
			empty-icon="image"
			:empty-title="t(videos ? 'media.emptyVideosTitle' : 'media.emptyPhotosTitle')"
			:empty-text="t(videos ? 'media.emptyVideosText' : 'media.emptyPhotosText')"
		/>
	</div>
</template>
