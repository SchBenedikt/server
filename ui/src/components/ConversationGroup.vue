<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, ref } from 'vue';
import AppIcon from './AppIcon.vue';
import RichText from './RichText.vue';
import { absoluteTime, handleLabel, postHref, relativeTime } from '../lib/format';
import { t } from '../lib/i18n';
import type { ConversationContext, ConversationGroup, TimelineItem } from '../lib/types';

const props = defineProps<{
	group: ConversationGroup;
	anchor: TimelineItem;
}>();

const expanded = ref(true);

const totalReplies = computed(() => props.group.replies.length + props.group.collapsed_count);

function itemHref(item: TimelineItem): string | null {
	return postHref(item) ?? (item.external_url?.trim() || null);
}

function contextHref(context: ConversationContext): string | null {
	if (context.kind === 'local') {
		return `#/p/${encodeURIComponent(context.ref)}`;
	}

	return context.ref.startsWith('https://') || context.ref.startsWith('http://')
		? context.ref
		: null;
}

function authorLabel(authorId: string, handle?: string | null, displayName?: string | null): string {
	const name = displayName?.trim() ?? '';
	if (name !== '') {
		return name;
	}

	const remote = handle?.trim() ?? '';
	if (remote !== '') {
		return remote;
	}

	return handleLabel(authorId);
}

const threadHref = computed(() => itemHref(props.anchor));
</script>

<template>
	<section class="a-conv" :aria-label="t('conversationGroup.title')">
		<button
			type="button"
			class="a-conv__toggle"
			:aria-expanded="expanded"
			@click="expanded = !expanded"
		>
			<AppIcon name="reply" :size="15" />
			<span>{{ t('conversationGroup.title') }}</span>
			<strong>{{ totalReplies }}</strong>
			<AppIcon name="more" :size="14" />
		</button>

		<div v-if="expanded" class="a-conv__body">
			<a
				v-if="group.root"
				class="a-conv__root"
				:href="contextHref(group.root) ?? undefined"
				:target="group.root.kind === 'remote' ? '_blank' : undefined"
				rel="noopener noreferrer"
			>
				<header class="a-conv__meta">
					<strong>{{ authorLabel(group.root.author_id) }}</strong>
					<time :datetime="group.root.published_at" :title="absoluteTime(group.root.published_at)">
						{{ relativeTime(group.root.published_at) }}
					</time>
				</header>
				<p v-if="group.root.content_warning" class="a-conv__warning">
					{{ t('scheduled.contentWarningLabel') }}: {{ group.root.content_warning }}
				</p>
				<RichText v-else class="a-conv__text" :text="group.root.content" />
			</a>

			<ul class="a-conv__replies">
				<li v-for="reply in group.replies" :key="reply.id" class="a-conv__reply">
					<header class="a-conv__meta">
						<a
							class="a-conv__author"
							:href="itemHref(reply) ?? undefined"
							:target="reply.is_remote === true ? '_blank' : undefined"
							rel="noopener noreferrer"
						>
							{{ authorLabel(reply.object_author_id ?? reply.author_id, reply.author_handle, reply.author_display_name) }}
						</a>
						<time :datetime="reply.published_at" :title="absoluteTime(reply.published_at)">
							{{ relativeTime(reply.published_at) }}
						</time>
					</header>
					<p v-if="reply.content_warning" class="a-conv__warning">
						{{ t('scheduled.contentWarningLabel') }}: {{ reply.content_warning }}
					</p>
					<RichText v-else class="a-conv__text" :text="reply.content" :allow-markup="reply.is_remote === true" />
				</li>
			</ul>

			<a
				v-if="group.collapsed_count > 0 && threadHref"
				class="a-conv__more"
				:href="threadHref"
			>
				{{ t('conversationGroup.more', { count: group.collapsed_count }) }}
			</a>
		</div>
	</section>
</template>

<style scoped>
.a-conv {
	margin-top: 10px;
	border: 1px solid var(--a-border);
	border-radius: var(--a-radius-md, 12px);
	background: var(--a-surface-raised, var(--a-bg-soft));
	overflow: hidden;
}

.a-conv__toggle {
	display: flex;
	align-items: center;
	gap: 7px;
	width: 100%;
	padding: 9px 12px;
	border: 0;
	background: transparent;
	color: var(--a-muted);
	font: inherit;
	font-size: 13px;
	font-weight: 650;
	cursor: pointer;
	text-align: left;
}

.a-conv__toggle:hover {
	background: var(--a-hover);
	color: var(--a-text);
}

.a-conv__toggle strong {
	color: var(--a-primary);
	font-variant-numeric: tabular-nums;
}

.a-conv__body {
	border-top: 1px solid var(--a-border);
}

.a-conv__root {
	display: block;
	padding: 10px 12px;
	border-bottom: 1px solid var(--a-border);
	color: var(--a-text);
	text-decoration: none;
}

.a-conv__root:hover {
	background: var(--a-hover);
}

.a-conv__replies {
	display: grid;
	margin: 0;
	padding: 0;
	list-style: none;
}

.a-conv__reply {
	padding: 10px 12px;
	border-bottom: 1px solid var(--a-border);
}

.a-conv__reply:last-child {
	border-bottom: 0;
}

.a-conv__meta {
	display: flex;
	align-items: baseline;
	gap: 8px;
	margin-bottom: 3px;
	font-size: 12.5px;
}

.a-conv__meta strong,
.a-conv__author {
	color: var(--a-text-strong, var(--a-text));
	font-weight: 650;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.a-conv__author {
	text-decoration: none;
}

.a-conv__author:hover {
	text-decoration: underline;
}

.a-conv__meta time {
	color: var(--a-faint);
	font-size: 11.5px;
	white-space: nowrap;
}

.a-conv__text {
	margin: 0;
	color: var(--a-text);
	font-size: 13.5px;
	line-height: 1.45;
	display: -webkit-box;
	-webkit-line-clamp: 4;
	-webkit-box-orient: -webkit-box;
	overflow: hidden;
}

.a-conv__warning {
	margin: 0;
	color: var(--a-amber, #8a601d);
	font-size: 12.5px;
}

.a-conv__more {
	display: block;
	padding: 9px 12px;
	color: var(--a-primary);
	font-size: 13px;
	font-weight: 600;
	text-decoration: none;
}

.a-conv__more:hover {
	background: var(--a-hover);
	text-decoration: underline;
}
</style>
