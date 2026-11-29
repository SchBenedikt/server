<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, onMounted, ref, watch } from 'vue';
import AppIcon from '../components/AppIcon.vue';
import EmptyState from '../components/EmptyState.vue';
import PageHeader from '../components/PageHeader.vue';
import { loadErrorMessage } from '../lib/api';
import { getAdminApi, reportCategoryLabel, reportStateLabel, type MyReport } from '../lib/admin';
import { absoluteTime, isRemoteId, relativeTime } from '../lib/format';
import { t } from '../lib/i18n';
import { appState, showToast } from '../lib/state';

type FilterState = 'open' | 'resolved' | 'dismissed' | 'all';

const signedIn = computed(() => appState.session.user !== null);
const reports = ref<MyReport[]>([]);
const state = ref<FilterState>('all');
const loading = ref(false);
const error = ref('');
const busy = ref('');

const appealOpen = ref('');
const appealNote = ref('');
const appealError = ref('');

const filters: { id: FilterState; labelKey: string }[] = [
	{ id: 'open', labelKey: 'reports.filter.open' },
	{ id: 'resolved', labelKey: 'reports.filter.resolved' },
	{ id: 'dismissed', labelKey: 'reports.filter.dismissed' },
	{ id: 'all', labelKey: 'reports.filter.all' },
];

const visible = computed(() => (
	state.value === 'all'
		? reports.value
		: reports.value.filter((report) => report.state === state.value)
));

onMounted(() => {
	if (signedIn.value) {
		void load();
	}
});

watch(signedIn, (value) => {
	if (value) {
		void load();
	} else {
		reports.value = [];
	}
});

async function load(): Promise<void> {
	loading.value = true;
	error.value = '';
	try {
		const data = await getAdminApi().myReports();
		reports.value = Array.isArray(data.reports) ? data.reports : [];
	} catch (caught) {
		error.value = loadErrorMessage(caught, t('reports.loadFailed'));
	} finally {
		loading.value = false;
	}
}

function targetHref(report: MyReport): string {
	if (isRemoteId(report.target_id)) {
		return report.target_id;
	}
	if (report.target_type === 'post') {
		return `#/p/${encodeURIComponent(report.target_id)}`;
	}
	if (report.target_type === 'account') {
		return `#/u/${encodeURIComponent(report.target_id)}`;
	}

	return '';
}

function targetLabel(report: MyReport): string {
	return t(report.target_type === 'post' ? 'reports.typePost' : 'reports.typeAccount');
}

function categoryTone(category: string): string {
	switch (category) {
		case 'spam':
			return 'amber';
		case 'abuse':
		case 'harassment':
			return 'danger';
		case 'misinformation':
			return 'violet';
		default:
			return 'muted';
	}
}

function stateTone(reportState: string): string {
	switch (reportState) {
		case 'open':
			return 'a-admin-badge--ok';
		case 'resolved':
			return 'a-admin-badge--mint';
		default:
			return 'a-admin-badge--muted';
	}
}

function canAppeal(report: MyReport): boolean {
	return report.state === 'resolved' || report.state === 'dismissed';
}

function openAppeal(report: MyReport): void {
	appealOpen.value = report.id;
	appealNote.value = '';
	appealError.value = '';
}

function closeAppeal(): void {
	if (busy.value !== '') {
		return;
	}

	appealOpen.value = '';
	appealNote.value = '';
	appealError.value = '';
}

async function submitAppeal(report: MyReport): Promise<void> {
	if (busy.value !== '') {
		return;
	}
	if (appealNote.value.length > 1000) {
		appealError.value = t('reports.appealTooLong');
		return;
	}

	busy.value = report.id;
	appealError.value = '';
	try {
		const updated = await getAdminApi().appealReport(
			report.id,
			appealNote.value.trim() === '' ? null : appealNote.value.trim(),
		);
		reports.value = reports.value.map((item) => (item.id === report.id ? updated : item));
		appealOpen.value = '';
		appealNote.value = '';
		showToast(t('reports.appealSent'), 'success');
	} catch (caught) {
		appealError.value = loadErrorMessage(caught, t('reports.appealFailed'));
	} finally {
		busy.value = '';
	}
}
</script>

<template>
	<div class="a-page">
		<PageHeader :title="t('nav.myReports')" :subtitle="t('reports.subtitle')">
			<template #actions>
				<button type="button" class="a-icon-btn" :aria-label="t('common.reload')" :title="t('common.reload')" :disabled="loading" @click="load">
					<AppIcon name="refresh" :size="19" :class="{ 'a-spin': loading }" />
				</button>
			</template>
		</PageHeader>

		<div v-if="!signedIn" class="a-login-panel">
			<span class="a-login-panel__icon"><AppIcon name="flag" :size="26" /></span>
			<h2>{{ t('nav.myReports') }}</h2>
			<p>{{ t('reports.loginText') }}</p>
			<a class="a-btn a-btn--primary" href="/login">{{ t('common.signIn') }}</a>
		</div>

		<template v-else>
			<div class="a-admin-filterbar" role="tablist" :aria-label="t('reports.tabsAria')">
				<button
					v-for="filter in filters"
					:key="filter.id"
					type="button"
					role="tab"
					class="a-admin-filter"
					:class="{ 'a-admin-filter--active': state === filter.id }"
					:aria-selected="state === filter.id"
					@click="state = filter.id"
				>
					{{ t(filter.labelKey) }}
					<span class="a-admin-filter__count">{{ filter.id === 'all' ? reports.length : reports.filter((report) => report.state === filter.id).length }}</span>
				</button>
			</div>

			<p v-if="error !== ''" class="a-form-error" role="alert">{{ error }}</p>

			<div v-if="loading && reports.length === 0" class="a-management-skeleton" aria-hidden="true">
				<div v-for="index in 3" :key="index" class="a-skeleton a-management-skeleton__row" />
			</div>

			<EmptyState
				v-else-if="visible.length === 0"
				icon="flag"
				:title="t(reports.length === 0 ? 'reports.emptyTitle' : 'reports.emptyFilterTitle')"
				:text="t(reports.length === 0 ? 'reports.emptyText' : 'reports.emptyFilterText')"
			/>

			<div v-else class="a-admin-report-list">
				<article v-for="report in visible" :key="report.id" class="a-admin-report">
					<header class="a-admin-report__head">
						<span class="a-admin-badge" :class="`a-admin-badge--${categoryTone(report.category)}`">
							{{ reportCategoryLabel(report.category) }}
						</span>
						<span class="a-admin-badge" :class="stateTone(report.state)">
							{{ reportStateLabel(report.state) }}
						</span>
						<span class="a-admin-report__meta">
							{{ t('reports.filed', { time: relativeTime(report.created_at) }) }}
							<template v-if="report.resolved_at !== null">
								· {{ t('reports.decided', { time: relativeTime(report.resolved_at) }) }}
							</template>
							<template v-if="report.appeal_count > 0">
								· {{ t('reports.appeals', { count: report.appeal_count }) }}
							</template>
						</span>
					</header>

					<div class="a-admin-report__target">
						<span class="a-admin-report__type">
							<AppIcon :name="report.target_type === 'post' ? 'message' : 'user'" :size="15" />
							{{ targetLabel(report) }}
						</span>
						<div class="a-admin-report__target-body">
							<strong>{{ report.target_id }}</strong>
							<small>{{ absoluteTime(report.updated_at) }}</small>
						</div>
						<a
							v-if="targetHref(report) !== ''"
							class="a-admin-link"
							:href="targetHref(report)"
							:target="isRemoteId(report.target_id) ? '_blank' : undefined"
							:rel="isRemoteId(report.target_id) ? 'noopener noreferrer' : undefined"
						>{{ t('reports.open') }} <AppIcon name="external" :size="13" /></a>
					</div>

					<p v-if="report.comment" class="a-admin-report__comment">
						<AppIcon name="message" :size="14" />
						{{ report.comment }}
					</p>

					<div v-if="appealOpen === report.id" class="a-admin-report__appeal">
						<label class="a-profile-edit__label" for="`a-appeal-${report.id}`">
							{{ t('reports.appealNoteLabel') }} <span class="a-admin-muted">{{ t('reports.optional') }}</span>
						</label>
						<textarea
							:id="`a-appeal-${report.id}`"
							v-model="appealNote"
							class="a-admin-textarea"
							rows="3"
							:maxlength="1000"
							:disabled="busy === report.id"
						/>
						<p v-if="appealError !== ''" class="a-form-error" role="alert">{{ appealError }}</p>
						<div class="a-admin-report__actions">
							<button type="button" class="a-btn a-btn--ghost a-btn--small" :disabled="busy === report.id" @click="closeAppeal">
								{{ t('common.cancel') }}
							</button>
							<button type="button" class="a-btn a-btn--primary a-btn--small" :disabled="busy === report.id" @click="submitAppeal(report)">
								<AppIcon name="check" :size="15" />
								{{ busy === report.id ? t('reports.appealing') : t('reports.appealSend') }}
							</button>
						</div>
					</div>

					<footer v-else class="a-admin-report__actions">
						<button
							v-if="canAppeal(report)"
							type="button"
							class="a-btn a-btn--ghost a-btn--small"
							@click="openAppeal(report)"
						>
							<AppIcon name="refresh" :size="15" /> {{ t('reports.appeal') }}
						</button>
						<span class="a-admin-report__id">{{ t('reports.caseId', { id: report.id.slice(0, 8) }) }}</span>
					</footer>
				</article>
			</div>

			<p v-if="reports.length > 0" class="a-management-footnote">
				{{ t('reports.footnote') }}
			</p>
		</template>
	</div>
</template>
