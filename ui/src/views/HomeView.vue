<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, onMounted, ref } from 'vue';
import AnnouncementBanner from '../components/AnnouncementBanner.vue';
import AppIcon from '../components/AppIcon.vue';
import Avatar from '../components/Avatar.vue';
import EmptyState from '../components/EmptyState.vue';
import OnboardingCard from '../components/OnboardingCard.vue';
import PageHeader from '../components/PageHeader.vue';
import StoryBar from '../components/StoryBar.vue';
import TimelineFeed from '../components/TimelineFeed.vue';
import { getApi } from '../lib/api';
import { discover, loadDiscover } from '../lib/discover';
import { featuredPostIds } from '../lib/guest-feed';
import { formatCount, handleLabel, mediaUrl, relativeTime } from '../lib/format';
import { t } from '../lib/i18n';
import { appState, openComposer, setHomeTab } from '../lib/state';
import type { Attachment, TimelineItem } from '../lib/types';
import type { FeedKind } from '../lib/timelines';

const feed = ref<{ refresh: () => void } | null>(null);
const signedIn = computed(() => appState.session.user !== null);
const onboardingVisible = ref(false);
const workerStale = ref(false);

onMounted(async () => {
	if (!signedIn.value) {
		void loadDiscover();
	}

	try {
		const status = await getApi().hostStatus();
		workerStale.value = !status.worker.online;
	} catch {
		// A failed probe must not turn a healthy feed into a warning.
	}

	if (!signedIn.value) {
		return;
	}
	try {
		const preferences = await getApi().preferences();
		onboardingVisible.value = !preferences.onboarding_dismissed;
	} catch {
		// The guide is an enhancement; a failed lookup simply keeps it hidden.
	}
});
const currentTab = computed<FeedKind>(() => {
	if (!signedIn.value) {
		return 'public';
	}

	return appState.homeTab === 'tags' ? 'followed' : appState.homeTab;
});
const selfName = computed(() => (
	appState.session.user?.displayName
	|| appState.session.profile?.display_name
	|| (appState.session.user !== null ? handleLabel(appState.session.user.handle) : '')
));
const instance = computed(() => appState.instance);
const featuredPhotos = computed(() => discover.posts
	.filter((post) => post.visibility === 'public' && post.deleted_at == null)
	.filter((post) => post.attachments?.some(isImage) === true)
	.slice(0, 7));
const guestFeedExclusions = computed(() => (
	discover.posts.length > featuredPhotos.value.length
		? featuredPostIds(featuredPhotos.value)
		: []
));

function isImage(attachment: Attachment): boolean {
	return attachment.media_type === 'image'
		|| attachment.media_type === 'gifv'
		|| attachment.mime_type.startsWith('image/');
}

function photoFor(post: TimelineItem): Attachment {
	return post.attachments!.find(isImage)!;
}

function photoAuthor(post: TimelineItem): string {
	return post.author_display_name?.trim()
		|| handleLabel(post.author_handle || post.object_author_id || post.author_id);
}

function photoHref(post: TimelineItem): string {
	return `#/p/${encodeURIComponent(post.object_id ?? post.id)}`;
}

const tabs = computed(() => {
	if (!signedIn.value) {
		return [];
	}

	return [
		{ id: 'for-you' as const, labelKey: 'home.tab.forYou' },
		{ id: 'trending' as const, labelKey: 'home.tab.trending' },
		{ id: 'home' as const, labelKey: 'home.tab.following' },
		{ id: 'public' as const, labelKey: 'home.tab.local' },
		{ id: 'federated' as const, labelKey: 'home.tab.federated' },
		{ id: 'tags' as const, labelKey: 'home.tab.tags' },
	];
});

const subtitle = computed(() => {
	if (!signedIn.value) {
		return t('home.subtitleGuest');
	}

	switch (currentTab.value) {
		case 'for-you':
			return t('home.sub.forYou');
		case 'trending':
			return t('home.sub.trending');
		case 'home':
			return t('home.sub.following');
		case 'federated':
			return t('home.sub.federated');
		case 'followed':
			return t('home.sub.tags');
		default:
			return t('home.sub.local');
	}
});

const emptyTitle = computed(() => {
	if (currentTab.value === 'followed') {
		return t('home.empty.tagsTitle');
	}
	if (currentTab.value === 'for-you') {
		return t('home.empty.forYouTitle');
	}
	if (currentTab.value === 'trending') {
		return t('home.empty.trendingTitle');
	}
	if (currentTab.value === 'home') {
		return t('home.empty.followingTitle');
	}
	if (currentTab.value === 'federated') {
		return t('home.empty.federatedTitle');
	}

	return t('home.empty.localTitle');
});

const emptyText = computed(() => {
	if (currentTab.value === 'followed') {
		return t('home.empty.tagsText');
	}
	if (currentTab.value === 'for-you') {
		return t('home.empty.forYouText');
	}
	if (currentTab.value === 'trending') {
		return t('home.empty.trendingText');
	}
	if (currentTab.value === 'home') {
		return t('home.empty.followingText');
	}
	if (currentTab.value === 'federated') {
		return t('home.empty.federatedText');
	}

	return t('home.empty.localText');
});

function switchTab(tab: 'home' | 'for-you' | 'trending' | 'public' | 'federated' | 'tags'): void {
	setHomeTab(tab);
}

function compose(): void {
	if (!signedIn.value) {
		window.location.assign('/login');
		return;
	}

	openComposer();
}

async function recheck(): Promise<void> {
	try {
		const status = await getApi().hostStatus();
		workerStale.value = !status.worker.online;
	} catch {
		// Keep the last known state when the probe itself fails.
	}
	refresh();
}

function refresh(): void {
	feed.value?.refresh();
}
</script>

<template>
	<div class="a-page a-home" :class="{ 'a-home--guest': !signedIn }">
		<PageHeader v-if="signedIn" :title="t('nav.home')" :subtitle="subtitle">
			<template #actions>
				<button type="button" class="a-icon-btn" :aria-label="t('home.refresh')" :title="t('common.refresh')" @click="refresh">
					<AppIcon name="refresh" :size="19" />
				</button>
			</template>
		</PageHeader>

		<AnnouncementBanner />

		<StoryBar v-if="signedIn" />

		<OnboardingCard v-if="onboardingVisible" @dismissed="onboardingVisible = false" />

		<section v-if="!signedIn" class="a-welcome">
			<div class="a-welcome__copy">
				<p class="a-welcome__eyebrow">
					<AppIcon name="globe" :size="15" />
					{{ t('home.welcomeEyebrow') }}
				</p>
				<h1>{{ t('home.welcomeTitle') }}</h1>
				<p class="a-welcome__description">{{ instance?.description?.trim() || t('home.welcomeText') }}</p>
				<div class="a-welcome__actions">
					<a class="a-btn a-btn--primary" :href="instance?.registrations || instance?.invites_enabled ? '/signup' : '/login'">
						{{ instance?.registrations || instance?.invites_enabled ? t('home.join') : t('common.signIn') }}
					</a>
					<a class="a-btn a-btn--ghost" href="#/explore">{{ t('home.lookAround') }}</a>
				</div>
			</div>
			<div class="a-welcome__visual" :class="{ 'a-welcome__visual--empty': featuredPhotos.length === 0 }">
				<a
					v-if="featuredPhotos.length > 0"
					class="a-welcome__featured"
					:class="{ 'a-welcome__featured--solo': featuredPhotos.length === 1 }"
					:href="photoHref(featuredPhotos[0])"
					:aria-label="t('home.guestPhotoAria', { name: photoAuthor(featuredPhotos[0]) })"
				>
					<img
						:src="mediaUrl(photoFor(featuredPhotos[0]).thumbnail_url ?? photoFor(featuredPhotos[0]).url)"
						:alt="photoFor(featuredPhotos[0]).alt_text || t('mediagrid.imgAltFallback', { author: handleLabel(featuredPhotos[0].author_handle || featuredPhotos[0].object_author_id || featuredPhotos[0].author_id) })"
						fetchpriority="high"
						decoding="async"
					/>
					<span class="a-welcome__featured-meta">
						<strong>{{ photoAuthor(featuredPhotos[0]) }}</strong>
						<time :datetime="featuredPhotos[0].published_at">{{ relativeTime(featuredPhotos[0].published_at) }}</time>
					</span>
				</a>
				<a
					v-for="(post, index) in featuredPhotos.slice(1, 3)"
					:key="post.id"
					class="a-welcome__side-photo"
					:class="{ 'a-welcome__side-photo--solo': featuredPhotos.length === 2 }"
					:href="photoHref(post)"
					:aria-label="t('home.guestPhotoAria', { name: photoAuthor(post) })"
				>
					<img
						:src="mediaUrl(photoFor(post).thumbnail_url ?? photoFor(post).url)"
						:alt="photoFor(post).alt_text || t('mediagrid.imgAltFallback', { author: handleLabel(post.author_handle || post.object_author_id || post.author_id) })"
						:loading="index === 0 ? 'eager' : 'lazy'"
						decoding="async"
					/>
				</a>
				<div v-if="featuredPhotos.length === 0" class="a-welcome__art" aria-hidden="true">
					<img v-if="instance?.thumbnail" :src="mediaUrl(instance.thumbnail)" alt="" />
					<img v-else :src="'/ui/brand/aloha-mark.svg'" alt="" />
				</div>
			</div>
		</section>

		<dl v-if="!signedIn && instance" class="a-guest-stats" :aria-label="t('home.guestStats')">
			<div><dt>{{ t('rail.people') }}</dt><dd>{{ formatCount(instance.stats.user_count) }}</dd></div>
			<div><dt>{{ t('rail.posts') }}</dt><dd>{{ formatCount(instance.stats.status_count) }}</dd></div>
			<div v-if="instance.federation"><dt>{{ t('home.connected') }}</dt><dd>{{ t('home.servers', { count: formatCount(instance.stats.domain_count) }) }}</dd></div>
		</dl>

		<section v-if="!signedIn && featuredPhotos.length > 3" class="a-guest-gallery" aria-labelledby="a-guest-gallery-title">
			<header class="a-guest-gallery__head">
				<div>
					<h2 id="a-guest-gallery-title">{{ t('home.guestGalleryTitle') }}</h2>
					<p>{{ t('home.guestGalleryText') }}</p>
				</div>
				<a class="a-text-link" href="#/explore">{{ t('home.lookAround') }} <AppIcon name="arrowRight" :size="15" /></a>
			</header>
			<div class="a-guest-gallery__grid">
				<a
					v-for="post in featuredPhotos.slice(3)"
					:key="post.id"
					class="a-guest-gallery__tile"
					:href="photoHref(post)"
					:aria-label="t('home.guestPhotoAria', { name: photoAuthor(post) })"
				>
					<img
						:src="mediaUrl(photoFor(post).thumbnail_url ?? photoFor(post).url)"
						:alt="photoFor(post).alt_text || t('mediagrid.imgAltFallback', { author: handleLabel(post.author_handle || post.object_author_id || post.author_id) })"
						loading="lazy"
						decoding="async"
					/>
					<span class="a-guest-gallery__meta">
						<strong>{{ photoAuthor(post) }}</strong>
						<time :datetime="post.published_at">{{ relativeTime(post.published_at) }}</time>
					</span>
				</a>
			</div>
		</section>

		<section v-if="!signedIn" class="a-guest-values" aria-labelledby="a-guest-values-title">
			<header class="a-guest-values__intro">
				<p class="a-welcome__eyebrow">{{ t('home.guestValuesEyebrow') }}</p>
				<h2 id="a-guest-values-title">{{ t('home.guestValuesTitle') }}</h2>
			</header>
			<div class="a-guest-values__list">
				<article>
					<span class="a-guest-values__index">01</span>
					<h3>{{ t('home.guestValueCommunityTitle') }}</h3>
					<p>{{ t('home.guestValueCommunityText') }}</p>
				</article>
				<article>
					<span class="a-guest-values__index">02</span>
					<h3>{{ t('home.guestValueFeedTitle') }}</h3>
					<p>{{ t('home.guestValueFeedText') }}</p>
				</article>
				<article>
					<span class="a-guest-values__index">03</span>
					<h3>{{ t(instance?.federation ? 'home.guestValueFederatedTitle' : 'home.guestValueIndependentTitle') }}</h3>
					<p>{{ t(instance?.federation ? 'home.guestValueFederatedText' : 'home.guestValueIndependentText') }}</p>
				</article>
			</div>
		</section>

		<button v-if="signedIn" type="button" class="a-inline-compose" @click="compose">
			<Avatar
				:id="appState.session.user?.handle ?? 'aloha'"
				:name="selfName"
				:size="42"
			/>
			<span class="a-inline-compose__placeholder">{{ t('home.composePlaceholder', { name: selfName.split(' ')[0] }) }}</span>
			<span class="a-inline-compose__tools" aria-hidden="true">
				<AppIcon name="image" :size="19" />
				<AppIcon name="info" :size="19" />
				<span class="a-btn a-btn--primary a-btn--small">{{ t('rail.post') }}</span>
			</span>
		</button>

		<div v-if="tabs.length > 0" class="a-tabs" role="tablist" :aria-label="t('home.chooseFeed')">
			<button
				v-for="tab in tabs"
				:key="tab.id"
				type="button"
				class="a-tabs__item"
				:class="{ 'a-tabs__item--active': currentTab === (tab.id === 'tags' ? 'followed' : tab.id) }"
				role="tab"
				:aria-selected="currentTab === (tab.id === 'tags' ? 'followed' : tab.id)"
				@click="switchTab(tab.id)"
			>
				{{ t(tab.labelKey) }}
			</button>
		</div>

		<header v-if="!signedIn" class="a-guest-feed-heading">
			<h2>{{ t('home.guestFeedTitle') }}</h2>
			<p>{{ subtitle }}</p>
		</header>

		<TimelineFeed
			ref="feed"
			:kind="currentTab"
			:cards="true"
			:exclude-post-ids="guestFeedExclusions"
			:empty-title="emptyTitle"
			:empty-text="emptyText"
			:empty-icon="currentTab === 'followed' ? 'hash' : 'sparkles'"
		>
			<template #empty="{ hasMore }">
				<EmptyState
					v-if="workerStale && !hasMore"
					icon="refresh"
					:title="t('home.syncTitle')"
					:text="t('home.syncText')"
				>
					<button type="button" class="a-btn a-btn--primary a-btn--small" @click="recheck">
						{{ t('home.checkAgain') }}
					</button>
				</EmptyState>
				<EmptyState
					v-else-if="hasMore"
					icon="filter"
					:title="t('home.pageEmptyTitle')"
					:text="t('home.pageEmptyText')"
				/>
				<EmptyState v-else :icon="currentTab === 'followed' ? 'hash' : 'sparkles'" :title="emptyTitle" :text="emptyText">
					<a v-if="currentTab === 'followed'" class="a-btn a-btn--primary a-btn--small" href="#/explore">{{ t('home.discoverTags') }}</a>
					<template v-else-if="signedIn">
						<button type="button" class="a-btn a-btn--primary a-btn--small" @click="compose">
							{{ t('home.writeFirst') }}
						</button>
						<a
							v-if="currentTab === 'home' || currentTab === 'for-you'"
							class="a-btn a-btn--ghost a-btn--small"
							href="#/explore"
						>{{ t('home.discoverPeople') }}</a>
					</template>
					<a v-else class="a-btn a-btn--primary a-btn--small" href="/login">{{ t('home.join') }}</a>
				</EmptyState>
			</template>
		</TimelineFeed>
	</div>
</template>
