<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, ref } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import TimelineFeed from '../components/TimelineFeed.vue';
import { route } from '../lib/router';
import { t } from '../lib/i18n';

// Media-first discovery (#181): both sources filter server-side by
// attachment kind, so pagination stays correct instead of paging a text
// feed and hiding the non-media cards after the fact. Federated covers
// posts received from other servers; Local covers this instance's own
// public posts through the core public timeline's media filter.
const videos = computed(() => route.value.name === 'media' && route.value.media === 'videos');
const media = computed(() => (videos.value ? 'video' as const : 'image' as const));
const local = ref(false);
const kind = computed(() => (local.value ? 'public' as const : 'federated' as const));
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

		<TimelineFeed
			:kind="kind"
			:media="media"
			empty-icon="image"
			:empty-title="t(videos ? 'media.emptyVideosTitle' : 'media.emptyPhotosTitle')"
			:empty-text="t(videos ? 'media.emptyVideosText' : 'media.emptyPhotosText')"
		/>
	</div>
</template>
