<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import AppIcon from './AppIcon.vue';
import Avatar from './Avatar.vue';
import { getApi, loadErrorMessage } from '../lib/api';
import { t } from '../lib/i18n';
import { handleLabel, relativeTime } from '../lib/format';
import { appState, showToast } from '../lib/state';
import type { MediaStory, Story, StoryGroup, StoryReaction, StoryReply, StoryViewer } from '../lib/types';
import { hostDisplayName, primeAuthorNames } from '../lib/account';

const STORY_DURATION = 8000;
const TICK = 80;
const QUICK_REACTIONS = ['❤️', '😂', '😮', '😢', '👏', '🔥'];

const backgrounds = [
	{ id: 'ocean', labelKey: 'story.tone.ocean' },
	{ id: 'sunset', labelKey: 'story.tone.sunset' },
	{ id: 'forest', labelKey: 'story.tone.forest' },
	{ id: 'berry', labelKey: 'story.tone.berry' },
	{ id: 'night', labelKey: 'story.tone.night' },
	{ id: 'sand', labelKey: 'story.tone.sand' },
];

interface ViewerStory {
	id: string;
	kind: 'text' | 'media';
	account_id: string;
	author_handle?: string;
	author_name?: string;
	seen?: boolean;
	content: string;
	background: string;
	media_url?: string;
	media_kind?: string;
	media_remote?: boolean;
	media_alt?: string;
	created_at: string;
	expires_at: string;
}

interface ViewerGroup {
	account_id: string;
	handle?: string;
	name?: string;
	unseen: boolean;
	stories: ViewerStory[];
}

const groups = ref<ViewerGroup[]>([]);
const loading = ref(true);
const loadFailed = ref(false);
const activeGroup = ref<number | null>(null);
const activeIndex = ref(0);
const composing = ref(false);
const draft = ref('');
const tone = ref('ocean');
const mediaFile = ref<File | null>(null);
const saving = ref(false);
const deleting = ref('');
const progress = ref(0);
const seenMedia = ref<Set<string>>(new Set());
const socialAvailable = ref(false);
const storyReactions = ref<StoryReaction[]>([]);
const storyReplies = ref<StoryReply[]>([]);
const storyViewers = ref<StoryViewer[]>([]);
const viewersOpen = ref(false);
const replyOpen = ref(false);
const replyDraft = ref('');
const sendingReply = ref(false);
const reactingEmoji = ref('');
let timer = 0;

const signedIn = computed(() => appState.session.user !== null);
const selfHandle = computed(() => appState.session.user?.handle ?? '');
const selfId = computed(() => appState.session.user?.id ?? '');
const visibleGroups = computed(() => groups.value.filter((group) => group.stories.length > 0));
const ownGroupIndex = computed(() => visibleGroups.value.findIndex((group) => group.account_id === selfId.value));
const activeStory = computed<ViewerStory | null>(() => {
	const groupIndex = activeGroup.value;
	if (groupIndex === null) {
		return null;
	}

	const group = visibleGroups.value[groupIndex];
	return group?.stories[activeIndex.value] ?? null;
});
const activeGroupStories = computed(() => {
	const groupIndex = activeGroup.value;
	if (groupIndex === null) {
		return [];
	}

	return visibleGroups.value[groupIndex]?.stories ?? [];
});
const activeAuthor = computed(() => activeStory.value?.account_id ?? '');
const canDeleteActive = computed(() => signedIn.value && activeAuthor.value === selfId.value);

const myReactions = computed(() => new Set(
	storyReactions.value.filter((reaction) => reaction.user_id === selfId.value).map((reaction) => reaction.emoji),
));

const reactionSummary = computed(() => {
	const counts = new Map<string, number>();
	for (const reaction of storyReactions.value) {
		counts.set(reaction.emoji, (counts.get(reaction.emoji) ?? 0) + 1);
	}

	return [...counts.entries()].map(([emoji, count]) => ({ emoji, count }));
});

function seenStorageKey(): string {
	return `aloha.storyseen.v1.${selfHandle.value || 'anon'}`;
}

function loadSeenMedia(): void {
	try {
		const raw = sessionStorage.getItem(seenStorageKey());
		seenMedia.value = new Set(raw === null ? [] : (JSON.parse(raw) as string[]));
	} catch {
		seenMedia.value = new Set();
	}
}

function persistSeenMedia(): void {
	try {
		sessionStorage.setItem(seenStorageKey(), JSON.stringify([...seenMedia.value]));
	} catch {
		// Storage may be unavailable; the in-memory set still dedupes views.
	}
}

function remoteAuthorLabel(ownerId: string): string {
	try {
		const url = new URL(ownerId);
		const segments = url.pathname.split('/').filter((part) => part !== '');
		const name = segments.length > 0 ? segments[segments.length - 1].replace(/^@/, '') : url.hostname;
		return `${name}@${url.hostname}`;
	} catch {
		return ownerId;
	}
}

function textToViewer(story: Story): ViewerStory {
	return {
		id: story.id,
		kind: 'text',
		account_id: story.account_id,
		author_handle: story.author_handle,
		author_name: story.author_name,
		seen: story.seen,
		content: story.content,
		background: story.background,
		created_at: story.created_at,
		expires_at: story.expires_at,
	};
}

function mediaToViewer(story: MediaStory): ViewerStory | null {
	if (story.media === null) {
		return null;
	}

	const authorKey = story.owner_id;
	const isLocalOwner = !authorKey.includes('://');
	// Remote stories carry only a URL: sniff the container extension when
	// the payload has no kind or MIME hint.
	const remoteKind = story.media.kind
		?? (story.media.mime_type?.startsWith('video/') === true || /\.(mp4|webm|mov)(\?|#|$)/i.test(story.media.url) ? 'video' : 'image');

	return {
		id: story.id,
		kind: 'media',
		account_id: authorKey,
		author_handle: isLocalOwner ? authorKey : undefined,
		seen: seenMedia.value.has(story.id),
		content: story.caption,
		background: 'night',
		media_url: story.media.url,
		media_kind: remoteKind,
		media_remote: story.media.remote === true,
		media_alt: story.media.alt_text ?? undefined,
		created_at: story.published_at,
		expires_at: story.expires_at,
	};
}

function authorName(story: ViewerStory): string {
	if (story.account_id === selfId.value) {
		return appState.session.user?.displayName || handleLabel(selfHandle.value);
	}

	if (story.author_name !== undefined && story.author_name.trim() !== '') {
		return story.author_name;
	}

	if (story.author_handle !== undefined && story.author_handle !== '') {
		return handleLabel(story.author_handle);
	}

	if (story.account_id.includes('://')) {
		return remoteAuthorLabel(story.account_id);
	}

	return handleLabel(story.account_id);
}

function groupAuthorName(group: ViewerGroup): string {
	if (group.account_id === selfId.value) {
		return appState.session.user?.displayName || handleLabel(selfHandle.value);
	}

	if (group.name !== undefined && group.name.trim() !== '') {
		return group.name;
	}

	if (group.handle !== undefined && group.handle !== '') {
		return handleLabel(group.handle);
	}

	if (group.account_id.includes('://')) {
		return remoteAuthorLabel(group.account_id);
	}

	return handleLabel(group.account_id);
}

function buildGroups(textGroups: StoryGroup[], mediaStories: MediaStory[]): ViewerGroup[] {
	const map = new Map<string, ViewerGroup>();

	for (const group of textGroups) {
		const stories = group.stories.map(textToViewer);
		if (stories.length === 0) {
			continue;
		}
		map.set(group.account_id, {
			account_id: group.account_id,
			handle: group.handle,
			name: group.name,
			unseen: group.unseen === true || stories.some((story) => story.seen !== true),
			stories,
		});
	}

	for (const media of mediaStories) {
		const story = mediaToViewer(media);
		if (story === null) {
			continue;
		}

		const existing = map.get(story.account_id);
		if (existing === undefined) {
			map.set(story.account_id, {
				account_id: story.account_id,
				handle: story.author_handle,
				unseen: story.seen !== true,
				stories: [story],
			});
			continue;
		}

		existing.stories.push(story);
		if (story.seen !== true) {
			existing.unseen = true;
		}
	}

	const result = [...map.values()];
	for (const group of result) {
		group.stories.sort((a, b) => Date.parse(b.created_at) - Date.parse(a.created_at));
	}
	result.sort((a, b) => Date.parse(b.stories[0]?.created_at ?? '') - Date.parse(a.stories[0]?.created_at ?? ''));

	// The reader's own ring stays first, like every story UI.
	const ownIndex = result.findIndex((group) => group.account_id === selfId.value);
	if (ownIndex > 0) {
		const [own] = result.splice(ownIndex, 1);
		result.unshift(own);
	}

	return result;
}

async function load(): Promise<void> {
	loading.value = true;
	loadFailed.value = false;
	try {
		const [textData, mediaStories] = await Promise.all([
			getApi().stories(),
			// A host without the media-story capability answers 503; text
			// stories must still render.
			getApi().mediaStories().catch(() => [] as MediaStory[]),
		]);
		groups.value = buildGroups(textData.groups, mediaStories);
	} catch {
		groups.value = [];
		loadFailed.value = true;
	} finally {
		loading.value = false;
	}
}

async function markSeen(story: ViewerStory): Promise<void> {
	if (story.id === '') {
		return;
	}

	try {
		if (story.kind === 'media') {
			await getApi().recordStoryView(story.id);
			seenMedia.value = new Set([...seenMedia.value, story.id]);
			persistSeenMedia();
		} else {
			await getApi().markStoriesSeen([story.id]);
		}
	} catch {
		// A failed marker is cosmetic; the viewer still works.
		return;
	}

	groups.value = groups.value.map((group) => {
		const stories = group.stories.map((item) => (
			item.id === story.id ? { ...item, seen: true } : item
		));

		return { ...group, stories, unseen: stories.some((item) => item.seen !== true) };
	});
}

async function loadSocial(story: ViewerStory): Promise<void> {
	socialAvailable.value = false;
	storyReactions.value = [];
	storyReplies.value = [];
	storyViewers.value = [];
	viewersOpen.value = false;
	replyOpen.value = false;
	replyDraft.value = '';

	if (!signedIn.value) {
		return;
	}

	const own = story.account_id === selfId.value;
	try {
		const [reactions, replies, viewers] = await Promise.all([
			getApi().storyReactions(story.id),
			getApi().storyReplies(story.id),
			// The viewers list is owner-only; asking for it on someone
			// else's story just answers 404 and stays empty.
			own ? getApi().storyViewers(story.id) : Promise.resolve([] as StoryViewer[]),
		]);
		// The viewer may have advanced while the request was in flight.
		if (activeStory.value?.id !== story.id) {
			return;
		}

		storyReactions.value = reactions;
		storyReplies.value = replies;
		storyViewers.value = viewers;
		socialAvailable.value = true;
		void primeAuthorNames([
			...replies.map((reply) => reply.author_id),
			...viewers.map((viewer) => viewer.viewer_id),
		]);
	} catch {
		// Hosts without the reaction/reply surface (or stories the reader may
		// not see) simply hide the social row.
	}
}

async function toggleReaction(emoji: string): Promise<void> {
	const story = activeStory.value;
	if (story === null || reactingEmoji.value !== '' || !signedIn.value) {
		return;
	}

	reactingEmoji.value = emoji;
	const had = myReactions.value.has(emoji);
	try {
		if (had) {
			await getApi().unreactFromStory(story.id, emoji);
			storyReactions.value = storyReactions.value.filter(
				(reaction) => !(reaction.user_id === selfId.value && reaction.emoji === emoji),
			);
		} else {
			const reaction = await getApi().reactToStory(story.id, emoji);
			storyReactions.value = [...storyReactions.value, reaction];
		}
	} catch (error) {
		showToast(loadErrorMessage(error, t('story.reactFailed')), 'error');
	} finally {
		reactingEmoji.value = '';
	}
}

function replyAuthorName(authorId: string): string {
	if (authorId === selfId.value) {
		return appState.session.user?.displayName || handleLabel(selfHandle.value);
	}

	return hostDisplayName(authorId) || handleLabel(authorId);
}

async function sendReply(): Promise<void> {
	const story = activeStory.value;
	const content = replyDraft.value.trim();
	if (story === null || content === '' || sendingReply.value) {
		return;
	}

	sendingReply.value = true;
	try {
		const reply = await getApi().replyToStory(story.id, content);
		if (activeStory.value?.id === story.id) {
			storyReplies.value = [...storyReplies.value, reply];
		}
		replyDraft.value = '';
	} catch (error) {
		showToast(loadErrorMessage(error, t('story.replyFailed')), 'error');
	} finally {
		sendingReply.value = false;
	}
}

function open(groupIndex: number): void {
	activeGroup.value = groupIndex;
	activeIndex.value = 0;
}

function close(): void {
	stopTimer();
	activeGroup.value = null;
	activeIndex.value = 0;
	progress.value = 0;
}

function step(delta: number): void {
	const groupIndex = activeGroup.value;
	if (groupIndex === null) {
		return;
	}

	const group = visibleGroups.value[groupIndex];
	if (group === undefined) {
		close();
		return;
	}

	const next = activeIndex.value + delta;
	if (next >= 0 && next < group.stories.length) {
		activeIndex.value = next;
		return;
	}

	const nextGroup = groupIndex + delta;
	if (nextGroup >= 0 && nextGroup < visibleGroups.value.length) {
		activeGroup.value = nextGroup;
		activeIndex.value = delta > 0 ? 0 : Math.max(0, visibleGroups.value[nextGroup].stories.length - 1);
		return;
	}

	close();
}

function startTimer(): void {
	stopTimer();
	progress.value = 0;
	timer = window.setInterval(() => {
		progress.value = Math.min(1, progress.value + TICK / STORY_DURATION);
		const story = activeStory.value;
		// A story can outlive its own expiry while the viewer sits open;
		// advance instead of showing content the server would refuse.
		if (story !== null && Date.parse(story.expires_at) <= Date.now()) {
			step(1);
			return;
		}
		if (progress.value >= 1) {
			step(1);
		}
	}, TICK);
}

function stopTimer(): void {
	if (timer !== 0) {
		window.clearInterval(timer);
		timer = 0;
	}
}

function onKeydown(event: KeyboardEvent): void {
	if (activeStory.value === null) {
		return;
	}

	if (event.key === 'Escape') {
		event.preventDefault();
		close();
	} else if (event.key === 'ArrowLeft') {
		event.preventDefault();
		step(-1);
	} else if (event.key === 'ArrowRight') {
		event.preventDefault();
		step(1);
	}
}

function onFileChange(event: Event): void {
	const input = event.target as HTMLInputElement;
	mediaFile.value = input.files?.[0] ?? null;
}

async function submit(): Promise<void> {
	if (saving.value) {
		return;
	}

	const content = draft.value.trim();
	const file = mediaFile.value;
	if (file === null && content === '') {
		return;
	}

	saving.value = true;
	try {
		if (file !== null) {
			const attachment = await getApi().uploadMedia(file, '');
			await getApi().createMediaStory(attachment.id, content);
		} else {
			await getApi().createStory(content, tone.value);
		}

		draft.value = '';
		mediaFile.value = null;
		composing.value = false;
		await load();
		showToast(t('story.saved'), 'success');
	} catch (error) {
		showToast(loadErrorMessage(error, t('story.saveFailed')), 'error');
	} finally {
		saving.value = false;
	}
}

async function removeActive(): Promise<void> {
	const story = activeStory.value;
	if (story === null || deleting.value !== '') {
		return;
	}

	deleting.value = story.id;
	try {
		if (story.kind === 'media') {
			await getApi().deleteMediaStory(story.id);
		} else {
			await getApi().deleteStory(story.id);
		}
		step(1);
		await load();
		showToast(t('story.deleted'), 'success');
	} catch (error) {
		showToast(loadErrorMessage(error, t('story.deleteFailed')), 'error');
	} finally {
		deleting.value = '';
	}
}

// Keyed by id, not object identity: a timeline refresh rebuilds the groups
// and would otherwise retrigger the whole viewer lifecycle (timer reset,
// seen marker, social reload) on every poll.
const activeStoryKey = computed(() => {
	const story = activeStory.value;
	return story === null ? null : `${story.kind}:${story.id}`;
});

watch(activeStoryKey, () => {
	const story = activeStory.value;
	if (story === null) {
		stopTimer();
		document.body.style.removeProperty('overflow');
	} else {
		startTimer();
		document.body.style.overflow = 'hidden';
		void markSeen(story);
		void loadSocial(story);
	}
});

watch(activeIndex, () => {
	if (activeStory.value !== null) {
		startTimer();
	}
});

onMounted(() => {
	loadSeenMedia();
	void load();
	window.addEventListener('keydown', onKeydown);
});

onUnmounted(() => {
	stopTimer();
	window.removeEventListener('keydown', onKeydown);
	document.body.style.removeProperty('overflow');
});
</script>

<template>
	<section
		v-if="loading || visibleGroups.length > 0 || signedIn"
		class="a-stories"
		:class="{ 'a-stories--empty': visibleGroups.length === 0 }"
		:aria-label="t('story.aria')"
	>
		<header v-if="visibleGroups.length > 0" class="a-stories__head">
			<h2>{{ t('story.title') }}</h2>
			<button
				v-if="signedIn"
				type="button"
				class="a-btn a-btn--ghost a-btn--small"
				@click="composing = !composing"
			>
				<AppIcon name="plus" :size="15" />
				{{ t('story.share') }}
			</button>
		</header>

		<p v-if="loadFailed" class="a-form-error" role="alert">
			{{ t('story.loadFailed') }}
			<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="load">{{ t('common.tryAgain') }}</button>
		</p>

		<div class="a-stories__row">
			<button
				v-if="signedIn"
				type="button"
				class="a-story a-story--add"
				:aria-label="(ownGroupIndex >= 0 ? t('story.addToYours') : t('story.yours')) + ' — ' + t('story.writeNew')"
				@click="composing = true"
			>
				<span class="a-story__add">
					<AppIcon name="plus" :size="20" />
				</span>
				<small>{{ ownGroupIndex >= 0 ? t('story.addToYours') : t('story.yours') }}</small>
			</button>

			<button
				v-for="(group, index) in visibleGroups"
				:key="group.account_id"
				type="button"
				class="a-story"
				:class="{ 'a-story--own': group.account_id === selfId, 'a-story--seen': group.unseen === false }"
				:aria-label="t('story.viewBy', { name: groupAuthorName(group) })"
				@click="open(index)"
			>
				<span class="a-story__ring">
					<Avatar :id="group.handle ?? group.account_id" :name="groupAuthorName(group)" :size="54" />
				</span>
				<small>{{ group.account_id === selfId ? t('story.you') : groupAuthorName(group) }}</small>
			</button>
		</div>

		<form v-if="composing" class="a-story-compose" @submit.prevent="submit">
			<label>
				<span>{{ t('story.textLabel') }}</span>
				<textarea
					v-model="draft"
					:maxlength="mediaFile === null ? 500 : 2000"
					rows="3"
					:placeholder="mediaFile === null ? t('story.placeholder') : t('story.mediaPlaceholder')"
				/>
			</label>
			<label class="a-story-compose__file">
				<span>{{ t('story.mediaLabel') }}</span>
				<input type="file" accept="image/*,video/*" @change="onFileChange" />
				<small v-if="mediaFile !== null">{{ mediaFile.name }}</small>
			</label>
			<div v-if="mediaFile === null" class="a-story-compose__tones" role="group" :aria-label="t('story.background')">
				<button
					v-for="background in backgrounds"
					:key="background.id"
					type="button"
					class="a-story-tone"
					:class="[`a-story-tone--${background.id}`, { 'a-story-tone--active': tone === background.id }]"
					:aria-label="t(background.labelKey)"
					:aria-pressed="tone === background.id"
					@click="tone = background.id"
				/>
			</div>
			<div class="a-story-compose__actions">
				<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="composing = false">{{ t('common.cancel') }}</button>
				<button type="submit" class="a-btn a-btn--primary a-btn--small" :disabled="saving || (mediaFile === null && draft.trim() === '')">
					{{ saving ? t('story.sharing') : t('story.shareSubmit') }}
				</button>
			</div>
		</form>

		<div v-if="activeStory" class="a-story-viewer" role="dialog" aria-modal="true" :aria-label="t('story.viewerAria')">
			<div class="a-story-viewer__backdrop" @click="close" />
			<article class="a-story-viewer__card" :class="activeStory.kind === 'media' ? 'a-story-viewer__card--media' : `a-story-tone--${activeStory.background}`">
				<header class="a-story-viewer__head">
					<Avatar :id="activeStory.author_handle ?? activeStory.account_id" :name="authorName(activeStory)" :size="36" />
					<div>
						<strong>{{ authorName(activeStory) }}</strong>
						<small>{{ relativeTime(activeStory.created_at) }} · {{ t('story.expires', { time: relativeTime(activeStory.expires_at) }) }}</small>
					</div>
					<button type="button" class="a-icon-btn" :aria-label="t('story.close')" @click="close">
						<AppIcon name="x" :size="20" />
					</button>
				</header>

				<div class="a-story-viewer__progress" aria-hidden="true">
					<span
						v-for="(_, index) in activeGroupStories"
						:key="index"
						class="a-story-viewer__segment"
						:class="{ 'a-story-viewer__segment--done': index < activeIndex }"
					>
						<span
							v-if="index === activeIndex"
							class="a-story-viewer__segment-fill"
							:style="{ width: `${Math.round(progress * 100)}%` }"
						/>
					</span>
				</div>

				<div v-if="activeStory.kind === 'media'" class="a-story-viewer__stage">
					<img
						v-if="activeStory.media_kind === 'image' && activeStory.media_url"
						class="a-story-viewer__media"
						:src="activeStory.media_url"
						:alt="activeStory.media_alt ?? activeStory.content"
					/>
					<video
						v-else-if="activeStory.media_url"
						class="a-story-viewer__media"
						:src="activeStory.media_url"
						controls
						playsinline
					/>
					<p v-if="activeStory.content !== ''" class="a-story-viewer__text a-story-viewer__text--media">{{ activeStory.content }}</p>
				</div>
				<p v-else-if="activeStory.content !== ''" class="a-story-viewer__text">{{ activeStory.content }}</p>

				<div v-if="socialAvailable" class="a-story-viewer__social">
					<div class="a-story-viewer__reactions" role="group" :aria-label="t('story.reactions')">
						<button
							v-for="emoji in QUICK_REACTIONS"
							:key="emoji"
							type="button"
							class="a-story-reaction"
							:class="{ 'a-story-reaction--active': myReactions.has(emoji) }"
							:disabled="reactingEmoji !== ''"
							@click="toggleReaction(emoji)"
						>
							{{ emoji }}
						</button>
						<span
							v-for="entry in reactionSummary"
							:key="entry.emoji"
							class="a-story-reaction-chip"
							:class="{ 'a-story-reaction-chip--active': myReactions.has(entry.emoji) }"
						>
							{{ entry.emoji }} {{ entry.count }}
						</span>
					</div>

					<button type="button" class="a-story-reply-toggle" :aria-expanded="replyOpen" @click="replyOpen = !replyOpen">
						<AppIcon name="message" :size="16" />
						{{ t('story.reply') }}
						<span v-if="storyReplies.length > 0" class="a-story-reply-count">{{ storyReplies.length }}</span>
					</button>

					<button v-if="activeStory.account_id === selfId" type="button" class="a-story-reply-toggle" :aria-expanded="viewersOpen" @click="viewersOpen = !viewersOpen">
						<AppIcon name="eye" :size="16" />
						{{ t('story.viewers', { count: storyViewers.length }) }}
					</button>

					<div v-if="replyOpen" class="a-story-viewer__replies">
						<p v-if="storyReplies.length === 0" class="a-story-viewer__replies-empty">{{ t('story.noReplies') }}</p>
						<ul v-else class="a-story-viewer__reply-list">
							<li v-for="reply in storyReplies" :key="reply.id">
								<strong>{{ replyAuthorName(reply.author_id) }}</strong>
								<span>{{ reply.content }}</span>
								<small>{{ relativeTime(reply.created_at) }}</small>
							</li>
						</ul>
						<form class="a-story-reply-form" @submit.prevent="sendReply">
							<input
								v-model="replyDraft"
								type="text"
								maxlength="2000"
								:aria-label="t('story.replyPlaceholder')"
								:placeholder="t('story.replyPlaceholder')"
							/>
							<button type="submit" class="a-btn a-btn--primary a-btn--small" :disabled="sendingReply || replyDraft.trim() === ''">
								{{ t('story.replySend') }}
							</button>
						</form>
					</div>

					<div v-if="viewersOpen" class="a-story-viewer__replies a-story-viewer__viewers">
						<p v-if="storyViewers.length === 0" class="a-story-viewer__replies-empty">{{ t('story.noViewers') }}</p>
						<ul v-else class="a-story-viewer__reply-list">
							<li v-for="viewer in storyViewers" :key="viewer.viewer_id">
								<strong>{{ replyAuthorName(viewer.viewer_id) }}</strong>
								<small>{{ relativeTime(viewer.viewed_at) }}</small>
							</li>
						</ul>
					</div>
				</div>

				<footer class="a-story-viewer__actions">
					<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="step(-1)">{{ t('common.back') }}</button>
					<button v-if="canDeleteActive" type="button" class="a-btn a-btn--ghost a-btn--small" :disabled="deleting !== ''" @click="removeActive">
						<AppIcon name="trash" :size="15" />
						{{ t('story.delete') }}
					</button>
					<button type="button" class="a-btn a-btn--primary a-btn--small" @click="step(1)">{{ t('common.next') }}</button>
				</footer>
			</article>
		</div>
	</section>
</template>
