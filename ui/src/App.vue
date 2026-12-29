<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, watch } from 'vue';
import { useHostBridge } from '@alohasocial/ui';
import type { AlohaHostBridge } from './bridge';
import { adminSession, clearBridgeSession, moderatorSession, SESSION_EXPIRED_EVENT } from './bridge';
import AppIcon from './components/AppIcon.vue';
import Avatar from './components/Avatar.vue';
import ComposerModal from './components/ComposerModal.vue';
import Lightbox from './components/Lightbox.vue';
import MobileNav from './components/MobileNav.vue';
import RightRail from './components/RightRail.vue';
import SidebarNav from './components/SidebarNav.vue';
import ToastHost from './components/ToastHost.vue';
import AboutView from './views/AboutView.vue';
// Admin and settings are rare destinations: keep them (and the admin
// sections they pull in) out of the initial bundle every visitor downloads.
const AdminView = defineAsyncComponent(() => import('./views/AdminView.vue'));
import BlocksView from './views/BlocksView.vue';
import BookmarksView from './views/BookmarksView.vue';
import ConversationView from './views/ConversationView.vue';
import ExploreView from './views/ExploreView.vue';
import FiltersView from './views/FiltersView.vue';
import FollowRequestsView from './views/FollowRequestsView.vue';
import HomeView from './views/HomeView.vue';
import KokuaView from './views/KokuaView.vue';
import ListView from './views/ListView.vue';
import ListsView from './views/ListsView.vue';
import MutesView from './views/MutesView.vue';
import MemoriesView from './views/MemoriesView.vue';
import MediaView from './views/MediaView.vue';
import MessagesView from './views/MessagesView.vue';
import ArchivedView from './views/ArchivedView.vue';
import CollectionView from './views/CollectionView.vue';
import CollectionsView from './views/CollectionsView.vue';
import StarterPacksView from './views/StarterPacksView.vue';
import DraftsView from './views/DraftsView.vue';
import NotFoundView from './views/NotFoundView.vue';
import NotificationsView from './views/NotificationsView.vue';
import PageView from './views/PageView.vue';
import PostView from './views/PostView.vue';
import ProfileView from './views/ProfileView.vue';
import ScheduledView from './views/ScheduledView.vue';
import ReportsView from './views/ReportsView.vue';
import SearchView from './views/SearchView.vue';
const SettingsView = defineAsyncComponent(() => import('./views/SettingsView.vue'));
import TagView from './views/TagView.vue';
import { setAccount } from './lib/account';
import { configureApi, createApi, getApi } from './lib/api';
import { configureAdminApi, createAdminApi } from './lib/admin';
import { offline } from './lib/connectivity';
import { applyDensity } from './lib/density';
import { useLiveUpdates } from './lib/live';
import { initRouter, navigate, route, routeTitle } from './lib/router';
import { t } from './lib/i18n';
import { appState, initTheme, setInstance, setSession, setUnread, toggleTheme } from './lib/state';
import type { Account } from './lib/types';

const bridge = useHostBridge() as AlohaHostBridge;
configureApi(createApi(bridge, (file, altText) => bridge.uploadMedia(file, altText)));
configureAdminApi(createAdminApi(bridge));
initTheme();

let stopRouter: (() => void) | null = null;
let unreadTimer = 0;
const topbarHandle = computed(() => appState.session.user?.handle ?? '');
const topbarName = computed(() => (
	appState.session.user?.displayName
	|| appState.session.profile?.display_name
	|| topbarHandle.value
));

// Live updates run for the whole shell so every route sees new posts and
// deletions, not only the home timeline.
useLiveUpdates(computed(() => appState.session.user !== null));

const currentView = computed(() => {
	switch (route.value.name) {
		case 'explore':
			return ExploreView;
		case 'media':
			return MediaView;
		case 'notifications':
			return NotificationsView;
		case 'about':
			return AboutView;
		case 'page':
			return PageView;
		case 'profile':
			return ProfileView;
		case 'post':
			return PostView;
		case 'tag':
			return TagView;
		case 'bookmarks':
			return BookmarksView;
		case 'search':
			return SearchView;
		case 'kokua':
			return KokuaView;
		case 'lists':
			return ListsView;
		case 'list':
			return ListView;
		case 'muted':
			return MutesView;
		case 'blocked':
			return BlocksView;
		case 'filters':
			return FiltersView;
		case 'scheduled':
			return ScheduledView;
		case 'messages':
			return MessagesView;
		case 'conversation':
			return ConversationView;
		case 'memories':
			return MemoriesView;
		case 'collections':
			return CollectionsView;
		case 'collection':
			return CollectionView;
		case 'starter-packs':
		case 'starter-pack':
			return StarterPacksView;
		case 'drafts':
			return DraftsView;
		case 'archived':
			return ArchivedView;
		case 'settings':
			return SettingsView;
		case 'reports':
			return ReportsView;
		case 'follow-requests':
			return FollowRequestsView;
		case 'admin':
			return AdminView;
		case 'home':
			return HomeView;
		default:
			return NotFoundView;
	}
});

const isAdminRoute = computed(() => route.value.name === 'admin');

const viewKey = computed(() => {
	const current = route.value;
	switch (current.name) {
		case 'profile':
			return `profile:${current.handle}`;
		case 'post':
			return `post:${current.id}`;
		case 'tag':
			return `tag:${current.tag}`;
		case 'media':
			return `media:${current.media ?? 'photos'}`;
		case 'page':
			return `page:${current.slug}`;
		case 'list':
			return `list:${current.id}`;
		case 'conversation':
			return `conversation:${current.id}`;
		case 'collection':
			return `collection:${current.id}`;
		case 'starter-pack':
			return `starter-pack:${current.id}`;
		case 'admin':
			return `admin:${current.section}`;
		default:
			return current.name;
	}
});

async function refreshUnread(): Promise<void> {
	if (appState.session.user === null) {
		setUnread(0);
		return;
	}

	try {
		setUnread(await getApi().unreadCount());
	} catch {
		// The badge is a convenience; a failed poll must not disturb the page.
	}
}

async function bootstrap(): Promise<void> {
	try {
		const instance = await getApi().instance();
		setInstance(instance);
	} catch {
		setInstance(null);
	}

	try {
		const user = await bridge.currentUser();
		if (user === null) {
			setSession(null);
			return;
		}

		let profile: Account | null = null;
		try {
			profile = await getApi().account(user.handle);
			setAccount(profile);
		} catch {
			// The host data is enough to show the signed-in identity.
		}

		try {
			const preferences = await getApi().preferences();
			appState.preferences = preferences;
			applyDensity(preferences.ui_density);
		} catch {
			// Feed preferences and density keep their defaults if lookup fails.
		}
		// The feed mounts as soon as the session is ready; hydrate preferences
		// first so its initial request honors persisted timeline choices.
		setSession(user, profile, adminSession, moderatorSession);
		await refreshUnread();
	} catch {
		setSession(null);
	}
}

function onVisibilityChange(): void {
	if (document.visibilityState === 'visible') {
		void refreshUnread();
	}
}

function onSessionExpired(): void {
	// The server rejected our session cookie (expired, revoked in another
	// tab/device, or role changed server-side). Drop the local identity so
	// the shell renders signed-out instead of offering dead actions; views
	// keyed on appState.session.user re-render their signed-out panels.
	if (appState.session.user === null) {
		return;
	}
	clearBridgeSession();
	setSession(null);
	setUnread(0);
	navigate('/');
}

onMounted(async () => {
	stopRouter = initRouter();
	await bootstrap();
	unreadTimer = window.setInterval(() => {
		void refreshUnread();
	}, 60_000);
	document.addEventListener('visibilitychange', onVisibilityChange);
	window.addEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
});

onBeforeUnmount(() => {
	stopRouter?.();
	window.clearInterval(unreadTimer);
	document.removeEventListener('visibilitychange', onVisibilityChange);
	window.removeEventListener(SESSION_EXPIRED_EVENT, onSessionExpired);
});

watch(route, () => {
	window.scrollTo({ top: 0, behavior: 'auto' });
	document.title = `${routeTitle(route.value)} · ${appState.instance?.name ?? 'Aloha Social'}`;
}, { deep: true, immediate: true });

watch(() => appState.instance?.name, (name) => {
	document.title = `${routeTitle(route.value)} · ${name ?? 'Aloha Social'}`;
});
</script>

<template>
	<a class="a-skip-link" href="#a-main">{{ t('chrome.skipToContent') }}</a>

	<div v-if="!appState.session.ready" class="a-boot" role="status" aria-live="polite">
		<div class="a-boot__mark" aria-hidden="true">
			<img :src="'/ui/brand/aloha-mark.svg'" alt="" />
		</div>
		<p>{{ t('chrome.opening') }}</p>
		<span class="a-boot__spinner" />
	</div>

	<div v-else class="a-app" :class="{ 'a-app--guest': appState.session.user === null }">
		<div v-if="offline" class="a-offline" role="status">
			{{ t('chrome.offline') }}
		</div>
		<div class="a-shell" :class="{ 'a-shell--guest': appState.session.user === null, 'a-shell--admin': isAdminRoute }">
			<div class="a-shell__ambient" aria-hidden="true">
			<span class="a-shell__glow a-shell__glow--one" />
			<span class="a-shell__glow a-shell__glow--two" />
		</div>

		<header class="a-mobile-head">
			<a class="a-brand" href="#/">
				<span class="a-brand__mark" aria-hidden="true"><img :src="'/ui/brand/aloha-mark.svg'" alt="" /></span>
				<span class="a-brand__copy">
					<strong>{{ appState.instance?.name ?? 'Aloha Social' }}</strong>
					<small>{{ t(appState.instance?.federation ? 'common.openAndFederated' : 'common.independentInstance') }}</small>
				</span>
			</a>
			<div class="a-mobile-head__actions">
				<a v-if="appState.session.user === null" class="a-guest-nav-link" href="#/explore">
					<AppIcon name="globe" :size="17" />
					<span>{{ t('nav.explore') }}</span>
				</a>
				<a v-else class="a-icon-btn" href="#/search" :aria-label="t('nav.search')" :title="t('nav.search')">
					<AppIcon name="search" :size="19" />
				</a>
				<button type="button" class="a-icon-btn" :aria-label="t('common.toggleTheme')" :title="t('common.toggleTheme')" @click="toggleTheme">
					<AppIcon :name="appState.theme === 'dark' ? 'sun' : 'moon'" :size="19" />
				</button>
				<a v-if="appState.session.user !== null" :href="`#/u/${encodeURIComponent(topbarHandle)}`" class="a-topbar__me" :title="topbarName" :aria-label="t('card.profileOf', { name: topbarName })">
					<Avatar :id="topbarHandle" :name="topbarName" :size="30" />
				</a>
				<a v-else class="a-btn a-btn--primary a-btn--small" href="/login">{{ t('common.signIn') }}</a>
			</div>
		</header>

		<SidebarNav />

		<main id="a-main" class="a-main" tabindex="-1">
			<div class="a-main__inner">
				<Transition name="a-page" mode="out-in">
					<component :is="currentView" :key="viewKey" />
				</Transition>
			</div>
		</main>

			<RightRail v-if="!isAdminRoute" />
		</div>
	</div>

	<MobileNav v-if="appState.session.ready && appState.session.user !== null" />
	<ComposerModal />
	<Lightbox />
	<ToastHost />
</template>
