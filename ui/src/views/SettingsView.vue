<script setup lang="ts">
/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppIcon from '../components/AppIcon.vue';
import PageHeader from '../components/PageHeader.vue';
import { ApiError, getApi, type AccountMoveStatus, type AtprotoHandleVerification, type AtprotoIdentityData, type AtprotoSessionEntry, type EmailChangeStatus, type HostSession, type ImportJob, type ImportJobDetail, type ImportJobStatus, type ImportPreview, type ImportResult, type ImportSectionResult, type MfaEnrollment, type MfaStatus, loadErrorMessage } from '../lib/api';
import { absoluteTime, relativeTime } from '../lib/format';
import { applyDensity } from '../lib/density';
import { setLocale, t } from '../lib/i18n';
import { disablePush, enablePush, pushSupport, subscribed as pushSubscribed } from '../lib/push';
import { appState, setSession, showToast } from '../lib/state';
import type {
	AccountPreferences,
	BlueskyAccountStatus,
	BlueskyAppPasswordCreated,
	BlueskyAppPasswordList,
	BlueskyDiagnostics,
	BlueskyDiagnosticsCheck,
	BlueskyPdsSessionList,
	DomainHide,
	NotificationPolicy,
	NotificationPolicyAction,
	NotificationSenderCategory,
} from '../lib/types';

const signedIn = computed(() => appState.session.user !== null);
const loading = ref(false);
const saving = ref(false);
const exporting = ref(false);
const deleting = ref(false);
const importFile = ref<HTMLInputElement | null>(null);
const importBusy = ref(false);
const importPreview = ref<ImportPreview | null>(null);
const importDocument = ref<unknown>(null);
const importResult = ref<ImportResult | null>(null);
const importError = ref('');
const importJobs = ref<ImportJob[]>([]);
const importJobDetails = ref<Record<string, ImportJobDetail>>({});
const importJobOpen = ref('');
const importJobBusy = ref('');
let importJobsTimer: number | undefined;
const confirmDeletion = ref(false);
const error = ref('');
const preferences = ref<AccountPreferences | null>(null);
const notificationPolicy = ref<NotificationPolicy | null>(null);
const notificationPolicyBusy = ref(false);
const notificationPolicyError = ref('');
const newAccountDays = ref(7);
const hiddenDomains = ref<DomainHide[]>([]);
const newDomain = ref('');
const domainHideBusy = ref(false);
const domainHideError = ref('');

const bluesky = ref<BlueskyAccountStatus>({ connected: false });
const blueskyPublishEnabled = ref(true);
const blueskyHandle = ref('');
const blueskyBusy = ref(false);
const blueskyDiagnostics = ref<BlueskyDiagnostics | null>(null);
const blueskyCheckBusy = ref(false);
const blueskyConfirmDisconnect = ref(false);
const blueskyReconnecting = ref(false);
const blueskyAuthMethod = ref<'oauth' | 'app_password'>('oauth');
const blueskyAppPasswordInput = ref('');
const blueskyAppPasswords = ref<BlueskyAppPasswordList | null>(null);
const blueskySessions = ref<BlueskyPdsSessionList | null>(null);
const blueskyNewSecret = ref<BlueskyAppPasswordCreated | null>(null);
const blueskyAppPasswordName = ref('');
const blueskyCredentialBusy = ref(false);
const blueskyDetailsBusy = ref(false);

const blueskyCheckEntries = computed(() => {
	const checks = blueskyDiagnostics.value?.checks;
	if (checks === undefined) {
		return [];
	}

	return [
		{ kind: 'handle' as const, check: checks.handle },
		{ kind: 'pds' as const, check: checks.pds },
		{ kind: 'session' as const, check: checks.session },
		{ kind: 'pds_server' as const, check: checks.pds_server },
	].filter((entry) => entry.check !== undefined);
});

const blueskyCheckedAt = computed(() => blueskyDiagnostics.value?.checked_at ?? '');

const blueskyCheckOkKeys: Record<'handle' | 'pds' | 'session' | 'pds_server', string> = {
	handle: 'settings.bskyCheckHandleOk',
	pds: 'settings.bskyCheckPdsOk',
	session: 'settings.bskyCheckSessionOk',
	pds_server: 'settings.bskyCheckPdsServerOk',
};

function blueskyCheckLabel(kind: 'handle' | 'pds' | 'session' | 'pds_server', check: BlueskyDiagnosticsCheck | undefined): string {
	if (check === undefined) {
		return '';
	}
	if (check.ok) {
		return t(blueskyCheckOkKeys[kind]);
	}
	switch (check.code) {
		case 'bluesky_did_mismatch':
			return t('settings.bskyCheckDidMismatch');
		case 'bluesky_pds_changed':
			return t('settings.bskyCheckPdsChanged');
		case 'bluesky_handle_unknown':
			return t('settings.bskyCheckHandleUnknown');
		case 'bluesky_unreachable':
		case 'bluesky_identity_unavailable':
			return t('settings.bskyCheckUnreachable');
		case 'bluesky_session_inactive':
			return t('settings.bskyCheckSessionInactive');
		case 'bluesky_session_unreadable':
			return t('settings.bskyCheckSessionUnreadable');
		case 'bluesky_session_incomplete':
			return t('settings.bskyCheckSessionIncomplete');
		case 'bluesky_oauth_key_invalid':
			return t('settings.bskyCheckOauthKeyInvalid');
		case 'bluesky_pds_unreachable':
			return t('settings.bskyCheckPdsUnreachable');
		case 'bluesky_pds_response_invalid':
			return t('settings.bskyCheckPdsResponseInvalid');
		default:
			return check.detail ?? '';
	}
}
const atproto = ref<AtprotoIdentityData | null>(null);
const atprotoHandle = ref('');
const atprotoBusy = ref(false);
const atprotoSessions = ref<AtprotoSessionEntry[]>([]);
const atprotoSessionBusy = ref('');
const atprotoConfirmRotate = ref(false);
const handleVerification = ref<AtprotoHandleVerification | null>(null);
const handleVerifyBusy = ref(false);

function normalizeBlueskyHandle(value: string): string {
	return value
		.trim()
		.replace(/^https?:\/\/(?:www\.)?bsky\.app\/profile\//i, '')
		.replace(/^@+/, '')
		.split(/[/?#]/)[0]
		.trim()
		.toLowerCase();
}

function normalizeNativeHandle(value: string): string {
	const cleaned = value.trim().replace(/^@+/, '').split(/[/?#]/)[0].trim().toLowerCase();
	if (cleaned === '' || cleaned.includes('.') || atproto.value === null || atproto.value.handle_domain === '') {
		return cleaned;
	}
	return `${cleaned}.${atproto.value.handle_domain}`;
}

const atprotoHandlePreview = computed(() => {
	if (atproto.value === null) {
		return '';
	}
	const normalized = normalizeNativeHandle(atprotoHandle.value);
	return normalized !== '' ? normalized : `name.${atproto.value.handle_domain}`;
});

const blueskyProfileUrl = (handle: string): string => `https://bsky.app/profile/${encodeURIComponent(handle)}`;

const AT_PROTO_ERROR_KEYS: Record<string, string> = {
	atproto_publish_disabled: 'settings.error.atproto_publish_disabled',
	atproto_not_configured: 'settings.error.atproto_not_configured',
	atproto_account_not_connected: 'settings.error.atproto_account_not_connected',
	bluesky_handle_invalid: 'settings.error.bluesky_handle_invalid',
	bluesky_handle_unknown: 'settings.error.bluesky_handle_unknown',
	bluesky_unreachable: 'settings.error.bluesky_unreachable',
	bluesky_identity_mismatch: 'settings.error.bluesky_identity_mismatch',
	bluesky_did_mismatch: 'settings.error.bluesky_identity_mismatch',
	bluesky_oauth_state_invalid: 'settings.error.bluesky_oauth_state_invalid',
	bluesky_oauth_denied: 'settings.error.bluesky_oauth_denied',
	bluesky_oauth_unreachable: 'settings.error.bluesky_oauth_unreachable',
	bluesky_oauth_invalid_response: 'settings.error.bluesky_oauth_invalid_response',
	bluesky_oauth_unsupported: 'settings.error.bluesky_oauth_unsupported',
	bluesky_oauth_not_configured: 'settings.error.bluesky_oauth_not_configured',
	bluesky_oauth_refused: 'settings.error.bluesky_oauth_refused',
	bluesky_oauth_issuer_mismatch: 'settings.error.bluesky_oauth_invalid_response',
	pds_disabled: 'settings.error.pds_disabled',
};

/**
 * Readiness issues carry a stable backend code; the member UI translates
 * by code so a German interface never shows the English backend sentence.
 * Unknown codes fall back to the (already redacted) backend message.
 */
function readinessMessage(issue: { code: string; message: string }): string {
	const key = `settings.readiness.${issue.code}`;
	const translated = t(key);
	return translated !== key ? translated : issue.message;
}

function atprotoError(caught: unknown, fallback: string): string {
	if (caught instanceof ApiError && AT_PROTO_ERROR_KEYS[caught.code] !== undefined) {
		return t(AT_PROTO_ERROR_KEYS[caught.code]);
	}
	return loadErrorMessage(caught, fallback);
}

async function loadAtprotoState(): Promise<void> {
	try {
		atproto.value = await getApi().atprotoIdentity();
		atprotoSessions.value = atproto.value.identity === null
			? []
			: await getApi().atprotoSessions().catch(() => []);
	} catch {
		atproto.value = null;
		atprotoSessions.value = [];
	}
}

async function copyHandleVerification(field: 'dns_name' | 'dns_value'): Promise<void> {
	const verification = atproto.value?.identity?.verification ?? null;
	if (verification === null) {
		return;
	}

	try {
		await navigator.clipboard.writeText(verification[field]);
		showToast(t('common.copiedToClipboard'), 'success');
	} catch {
		showToast(verification[field], 'info');
	}
}
const interactionAccounts = computed(() => {
	const options: { did: string; label: string }[] = [];
	if (atproto.value?.publish && atproto.value.identity !== null && atproto.value.identity.did !== '') {
		options.push({ did: atproto.value.identity.did, label: `@${atproto.value.identity.handle} ${t('settings.hosted')}` });
	}
	if (atproto.value?.publish && atproto.value.external.connected && atproto.value.external.did) {
		options.push({ did: atproto.value.external.did, label: `@${atproto.value.external.handle} ${t('settings.connected')}` });
	}
	return options;
});
const accountMove = ref<AccountMoveStatus | null>(null);
const moveTarget = ref('');
const moveBusy = ref(false);
const confirmMove = ref(false);
const sessions = ref<HostSession[]>([]);
const sessionsBusy = ref(false);
const confirmRevokeOthers = ref(false);
const mfa = ref<MfaStatus>({ enabled: false, pending: false });
const pushState = ref<'loading' | 'unsupported' | 'denied' | 'off' | 'on'>('loading');
const pushBusy = ref(false);
const mfaEnrollment = ref<MfaEnrollment | null>(null);
const mfaRecoveryCodes = ref<string[]>([]);
const mfaCode = ref('');
const mfaBusy = ref(false);
const emailChange = ref<EmailChangeStatus | null>(null);
const emailBusy = ref(false);
const emailError = ref('');
const newEmail = ref('');
const emailPassword = ref('');
const confirmCancelEmail = ref(false);

const visibilityOptions = [
	{ value: 'public', labelKey: 'settings.vis.public', hintKey: 'settings.vis.publicHint' },
	{ value: 'unlisted', labelKey: 'settings.vis.unlisted', hintKey: 'settings.vis.unlistedHint' },
	{ value: 'followers', labelKey: 'settings.vis.followers', hintKey: 'settings.vis.followersHint' },
];

const quoteOptions = [
	{ value: 'public', labelKey: 'settings.policy.public' },
	{ value: 'followers', labelKey: 'settings.policy.followersOnly' },
	{ value: 'nobody', labelKey: 'settings.policy.nobody' },
];

const dmOptions = [
	{ value: 'everyone', labelKey: 'settings.policy.everyone' },
	{ value: 'followers', labelKey: 'settings.policy.followersOnly' },
	{ value: 'nobody', labelKey: 'settings.policy.nobody' },
];

const notificationOptions: { key: keyof AccountPreferences; labelKey: string; hintKey: string }[] = [
	{ key: 'notify_follows', labelKey: 'settings.notify.follows', hintKey: 'settings.notify.followsHint' },
	{ key: 'notify_favourites', labelKey: 'settings.notify.favourites', hintKey: 'settings.notify.favouritesHint' },
	{ key: 'notify_boosts', labelKey: 'settings.notify.boosts', hintKey: 'settings.notify.boostsHint' },
	{ key: 'notify_mentions', labelKey: 'settings.notify.mentions', hintKey: 'settings.notify.mentionsHint' },
];

const senderCategories: { key: NotificationSenderCategory; labelKey: string }[] = [
	{ key: 'mutual', labelKey: 'settings.sender.mutual' },
	{ key: 'following', labelKey: 'settings.sender.following' },
	{ key: 'follower', labelKey: 'settings.sender.follower' },
	{ key: 'new', labelKey: 'settings.sender.new' },
	{ key: 'stranger', labelKey: 'settings.sender.stranger' },
];

async function load(): Promise<void> {
	if (!signedIn.value) {
		return;
	}

	loading.value = true;
	error.value = '';
	try {
		preferences.value = await getApi().preferences();
		try {
			const data = await getApi().blueskyAccount();
			bluesky.value = data.account;
			blueskyDiagnostics.value = null;
			blueskyConfirmDisconnect.value = false;
			blueskyReconnecting.value = false;
			blueskyNewSecret.value = null;
			blueskyAppPasswordInput.value = '';
			blueskyPublishEnabled.value = data.publish_enabled;
			if (data.account.connected) {
				void loadBlueskyDetails();
			} else {
				blueskyAppPasswords.value = null;
				blueskySessions.value = null;
			}
		} catch {
			bluesky.value = { connected: false };
			blueskyAppPasswords.value = null;
			blueskySessions.value = null;
		}
		await loadAtprotoState();
		try {
			hiddenDomains.value = await getApi().domainHides();
			domainHideError.value = '';
		} catch {
			hiddenDomains.value = [];
		}
		try {
			accountMove.value = await getApi().accountMove();
			moveTarget.value = accountMove.value?.target_actor_id ?? '';
		} catch {
			accountMove.value = null;
		}
		try {
			sessions.value = await getApi().sessions();
		} catch {
			sessions.value = [];
		}
		await refreshImportJobs();
		try {
			mfa.value = await getApi().mfaStatus();
		} catch {
			mfa.value = { enabled: false, pending: false };
		}
		try {
			emailChange.value = await getApi().emailChangeStatus();
		} catch {
			emailChange.value = null;
		}
		pushState.value = await resolvePushState();
		try {
			notificationPolicy.value = await getApi().notificationPolicy();
			newAccountDays.value = notificationPolicy.value.new_account_days;
			notificationPolicyError.value = '';
		} catch (caught) {
			notificationPolicy.value = null;
			notificationPolicyError.value = loadErrorMessage(caught, t('settings.senderPolicyFailed'));
		}
	} catch (caught) {
		error.value = loadErrorMessage(caught, t('settings.loadFailed'));
	} finally {
		loading.value = false;
	}
}

async function setNotificationAction(category: NotificationSenderCategory, event: Event): Promise<void> {
	const value = (event.target as HTMLSelectElement).value as NotificationPolicyAction;
	if (notificationPolicyBusy.value || notificationPolicy.value === null) {
		return;
	}

	notificationPolicyBusy.value = true;
	try {
		notificationPolicy.value = await getApi().updateNotificationPolicy({ actions: { [category]: value } });
		showToast(t('settings.senderPolicySaved'), 'success');
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.senderPolicySaveFailed')), 'error');
	} finally {
		notificationPolicyBusy.value = false;
	}
}

async function saveNewAccountDays(): Promise<void> {
	if (notificationPolicyBusy.value || notificationPolicy.value === null) {
		return;
	}

	notificationPolicyBusy.value = true;
	try {
		notificationPolicy.value = await getApi().updateNotificationPolicy({ new_account_days: newAccountDays.value });
		showToast(t('settings.newAccountDaysSaved'), 'success');
	} catch (caught) {
		newAccountDays.value = notificationPolicy.value.new_account_days;
		showToast(loadErrorMessage(caught, t('settings.newAccountDaysFailed')), 'error');
	} finally {
		notificationPolicyBusy.value = false;
	}
}

async function createIdentity(): Promise<void> {
	if (atprotoBusy.value) {
		return;
	}

	atprotoBusy.value = true;
	try {
		const handle = normalizeNativeHandle(atprotoHandle.value);
		await getApi().createAtprotoIdentity(handle);
		atprotoHandle.value = '';
		atprotoConfirmRotate.value = false;
		handleVerification.value = null;
		await loadAtprotoState();
		showToast(t('settings.identityCreated'), 'success');
	} catch (caught) {
		showToast(atprotoError(caught, t('settings.identityCreateFailed')), 'error');
	} finally {
		atprotoBusy.value = false;
	}
}

async function rotateIdentityKeys(): Promise<void> {
	if (atprotoBusy.value) {
		return;
	}
	if (!atprotoConfirmRotate.value) {
		atprotoConfirmRotate.value = true;
		return;
	}

	atprotoBusy.value = true;
	atprotoConfirmRotate.value = false;
	try {
		await getApi().rotateAtprotoKeys();
		await loadAtprotoState();
		showToast(t('settings.keysRotated'), 'success');
	} catch (caught) {
		showToast(atprotoError(caught, t('settings.keysRotateFailed')), 'error');
	} finally {
		atprotoBusy.value = false;
	}
}

async function revokeAtprotoSession(id: string): Promise<void> {
	if (atprotoSessionBusy.value !== '') {
		return;
	}

	atprotoSessionBusy.value = id;
	try {
		const removed = await getApi().revokeAtprotoSession(id);
		if (removed) {
			atprotoSessions.value = atprotoSessions.value.filter((session) => session.id !== id);
			showToast(t('settings.appSignedOut'), 'success');
		} else {
			showToast(t('settings.appAlreadyGone'), 'error');
		}
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.appRevokeFailed')), 'error');
	} finally {
		atprotoSessionBusy.value = '';
	}
}

async function verifyHandle(): Promise<void> {
	if (handleVerifyBusy.value) {
		return;
	}

	handleVerifyBusy.value = true;
	try {
		handleVerification.value = await getApi().verifyAtprotoHandle();
	} catch (caught) {
		handleVerification.value = null;
		showToast(loadErrorMessage(caught, t('settings.verifyFailed')), 'error');
	} finally {
		handleVerifyBusy.value = false;
	}
}

async function loadBlueskyDetails(): Promise<void> {
	blueskyDetailsBusy.value = true;
	try {
		const [passwords, sessions] = await Promise.all([
			getApi().blueskyAppPasswords().catch(() => null),
			getApi().blueskySessions().catch(() => null),
		]);
		blueskyAppPasswords.value = passwords;
		blueskySessions.value = sessions;
	} finally {
		blueskyDetailsBusy.value = false;
	}
}

async function startBlueskyOAuth(): Promise<void> {
	if (blueskyBusy.value) {
		return;
	}

	blueskyBusy.value = true;
	try {
		const handle = normalizeBlueskyHandle(blueskyHandle.value);
		if (handle !== '') {
			blueskyHandle.value = handle;
		}
		const url = await getApi().startBlueskyOAuth(handle);
		window.location.assign(url);
	} catch (caught) {
		showToast(atprotoError(caught, t('settings.bskyConnectFailed')), 'error');
	} finally {
		blueskyBusy.value = false;
	}
}

async function submitBlueskyConnect(): Promise<void> {
	if (blueskyCredentialBusy.value) {
		return;
	}

	if (blueskyAuthMethod.value === 'oauth') {
		await startBlueskyOAuth();
		return;
	}

	blueskyCredentialBusy.value = true;
	try {
		const handle = normalizeBlueskyHandle(blueskyHandle.value);
		const account = await getApi().connectBluesky(handle, blueskyAppPasswordInput.value);
		bluesky.value = account;
		blueskyHandle.value = account.handle ?? handle;
		blueskyDiagnostics.value = null;
		blueskyAppPasswordInput.value = '';
		blueskyReconnecting.value = false;
		blueskyConfirmDisconnect.value = false;
		if (atproto.value !== null) {
			atproto.value.external = account;
		}
		showToast(t('settings.bskyConnected'), 'success');
		void loadBlueskyDetails();
	} catch (caught) {
		showToast(atprotoError(caught, t('settings.bskyConnectFailed')), 'error');
	} finally {
		blueskyCredentialBusy.value = false;
	}
}

async function createBlueskyAppPassword(): Promise<void> {
	if (blueskyCredentialBusy.value || blueskyAppPasswordName.value.trim() === '') {
		return;
	}

	blueskyCredentialBusy.value = true;
	try {
		blueskyNewSecret.value = await getApi().createBlueskyAppPassword(blueskyAppPasswordName.value.trim());
		blueskyAppPasswordName.value = '';
		blueskyAppPasswords.value = await getApi().blueskyAppPasswords().catch(() => blueskyAppPasswords.value);
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.bskyAppPasswordCreateFailed')), 'error');
	} finally {
		blueskyCredentialBusy.value = false;
	}
}

async function revokeBlueskyAppPassword(name: string): Promise<void> {
	if (blueskyCredentialBusy.value) {
		return;
	}

	blueskyCredentialBusy.value = true;
	try {
		blueskyAppPasswords.value = await getApi().revokeBlueskyAppPassword(name);
		showToast(t('settings.appSignedOut'), 'success');
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.bskyAppPasswordRevokeFailed')), 'error');
	} finally {
		blueskyCredentialBusy.value = false;
	}
}

async function copyBlueskySecret(): Promise<void> {
	const secret = blueskyNewSecret.value?.password ?? '';
	if (secret === '') {
		return;
	}

	try {
		await navigator.clipboard.writeText(secret);
		showToast(t('common.copiedToClipboard'), 'success');
	} catch {
		showToast(secret, 'info');
	}
}

async function checkBluesky(): Promise<void> {
	if (blueskyCheckBusy.value) {
		return;
	}

	blueskyCheckBusy.value = true;
	try {
		blueskyDiagnostics.value = await getApi().blueskyDiagnostics();
	} catch (caught) {
		blueskyDiagnostics.value = null;
		showToast(loadErrorMessage(caught, t('settings.bskyCheckFailed')), 'error');
	} finally {
		blueskyCheckBusy.value = false;
	}
}

async function disconnectBluesky(): Promise<void> {
	if (blueskyBusy.value) {
		return;
	}
	if (!blueskyConfirmDisconnect.value) {
		blueskyConfirmDisconnect.value = true;
		return;
	}

	blueskyBusy.value = true;
	try {
		await getApi().disconnectBluesky();
		bluesky.value = { connected: false };
		if (atproto.value !== null) {
			atproto.value.external = { connected: false };
		}
		blueskyDiagnostics.value = null;
		blueskyConfirmDisconnect.value = false;
		blueskyReconnecting.value = false;
		blueskyNewSecret.value = null;
		blueskyAppPasswordInput.value = '';
		blueskyAppPasswords.value = null;
		blueskySessions.value = null;
		showToast(t('settings.bskyDisconnected'), 'success');
	} catch (caught) {
		blueskyConfirmDisconnect.value = false;
		showToast(loadErrorMessage(caught, t('settings.bskyDisconnectFailed')), 'error');
	} finally {
		blueskyBusy.value = false;
	}
}

async function save(): Promise<void> {
	if (preferences.value === null || saving.value) {
		return;
	}

	saving.value = true;
	try {
		const current = preferences.value;
		preferences.value = await getApi().updatePreferences({
			default_visibility: current.default_visibility,
			default_quote_policy: current.default_quote_policy,
			dm_policy: current.dm_policy,
			show_boosts: current.show_boosts,
			show_replies: current.show_replies,
			grouped_conversations: current.grouped_conversations,
			discoverable: current.discoverable,
			locked: current.locked,
			notify_follows: current.notify_follows,
			notify_favourites: current.notify_favourites,
			notify_boosts: current.notify_boosts,
			notify_mentions: current.notify_mentions,
			mirror_likes_to_atproto: current.mirror_likes_to_atproto,
			mirror_boosts_to_atproto: current.mirror_boosts_to_atproto,
			mirror_atproto_account_did: current.mirror_atproto_account_did,
			recommendations_opt_out: current.recommendations_opt_out,
			ui_locale: current.ui_locale,
			ui_density: current.ui_density,
		});
		setLocale(preferences.value.ui_locale);
		applyDensity(preferences.value.ui_density);
		appState.preferences = preferences.value;
		showToast(t('settings.saved'), 'success');
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.saveFailed')), 'error');
	} finally {
		saving.value = false;
	}
}

function setInteractionAccount(event: Event): void {
	if (preferences.value !== null) {
		const did = (event.target as HTMLSelectElement).value;
		preferences.value.mirror_atproto_account_did = did === '' ? null : did;
	}
}

function setVisibility(value: string): void {
	if (preferences.value !== null) {
		preferences.value.default_visibility = value;
	}
}

function setQuotePolicy(value: string): void {
	if (preferences.value !== null) {
		preferences.value.default_quote_policy = value;
	}
}

function setDmPolicy(value: string): void {
	if (preferences.value !== null) {
		preferences.value.dm_policy = value;
	}
}

function setUiLocale(event: Event): void {
	if (preferences.value !== null) {
		const value = (event.target as HTMLSelectElement).value;
		preferences.value.ui_locale = value === '' ? null : value;
	}
}

function setUiDensity(event: Event): void {
	if (preferences.value !== null) {
		const value = (event.target as HTMLSelectElement).value;
		preferences.value.ui_density = value === 'compact' ? 'compact' : value === 'comfortable' ? 'comfortable' : null;
		applyDensity(preferences.value.ui_density);
	}
}

function toggleFlag(key: keyof AccountPreferences): void {
	if (preferences.value === null) {
		return;
	}

	const value = preferences.value[key];
	if (typeof value === 'boolean') {
		(preferences.value as unknown as Record<string, boolean>)[key] = !value;
	}
}

async function addDomainHide(): Promise<void> {
	const domain = newDomain.value.trim().toLowerCase();
	if (domain === '' || domainHideBusy.value) {
		return;
	}

	domainHideBusy.value = true;
	domainHideError.value = '';
	try {
		await getApi().hideDomain(domain);
		newDomain.value = '';
		hiddenDomains.value = await getApi().domainHides();
	} catch (caught) {
		domainHideError.value = loadErrorMessage(caught, t('settings.hiddenServersFailed'));
	} finally {
		domainHideBusy.value = false;
	}
}

async function removeDomainHide(domain: string): Promise<void> {
	if (domainHideBusy.value) {
		return;
	}

	domainHideBusy.value = true;
	domainHideError.value = '';
	try {
		await getApi().unhideDomain(domain);
		hiddenDomains.value = hiddenDomains.value.filter((hide) => hide.domain !== domain);
	} catch (caught) {
		domainHideError.value = loadErrorMessage(caught, t('settings.hiddenServersFailed'));
	} finally {
		domainHideBusy.value = false;
	}
}

async function exportAccount(): Promise<void> {
	if (exporting.value) {
		return;
	}

	exporting.value = true;
	try {
		const blob = await getApi().exportAccount();
		const url = URL.createObjectURL(blob);
		const link = document.createElement('a');
		link.href = url;
		link.download = `aloha-export-${new Date().toISOString().slice(0, 10)}.json`;
		document.body.appendChild(link);
		link.click();
		link.remove();
		URL.revokeObjectURL(url);
		showToast(t('settings.exportDownloaded'), 'success');
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.exportFailed')), 'error');
	} finally {
		exporting.value = false;
	}
}

async function pickImportFile(event: Event): Promise<void> {
	const input = event.target as HTMLInputElement;
	const file = input.files?.[0];
	input.value = '';
	if (file === undefined || importBusy.value) {
		return;
	}

	importBusy.value = true;
	importError.value = '';
	importPreview.value = null;
	importResult.value = null;
	importDocument.value = null;
	try {
		const document = JSON.parse(await file.text()) as unknown;
		importDocument.value = document;
		importPreview.value = await getApi().importPreview(document);
	} catch (caught) {
		importError.value = loadErrorMessage(caught, t('settings.importFileFailed'));
	} finally {
		importBusy.value = false;
	}
}

async function applyImport(): Promise<void> {
	if (importDocument.value === null || importBusy.value) {
		return;
	}

	importBusy.value = true;
	importError.value = '';
	try {
		importResult.value = await getApi().importApply(importDocument.value);
		const applied = importResult.value.results.filter((result) => result.status === 'applied');
		const failed = importResult.value.results.filter((result) => result.status === 'failed');
		if (failed.length > 0) {
			showToast(t('settings.importFinishedFailed', { count: failed.length }), 'error');
		} else {
			showToast(t('settings.importApplied', { count: applied.length }), 'success');
		}
	} catch (caught) {
		importError.value = loadErrorMessage(caught, t('settings.importApplyFailed'));
	} finally {
		importBusy.value = false;
	}
}

function importSourceLabel(preview: ImportPreview): string {
	const parts = [preview.source.instance_name ?? preview.source.instance_url, preview.source.handle]
		.filter((part): part is string => typeof part === 'string' && part !== '');
	return parts.length > 0 ? parts.join(' · ') : t('settings.import.unknownSource');
}

function importJobStatusLabel(status: ImportJobStatus): string {
	return t(`settings.importJobs.status.${status}`);
}

function importJobResults(job: ImportJob): ImportSectionResult[] {
	const detail = importJobDetails.value[job.id];
	return detail === undefined ? [] : Object.values(detail.results);
}

async function refreshImportJobs(): Promise<void> {
	if (!signedIn.value) {
		return;
	}

	try {
		importJobs.value = await getApi().importJobs();
	} catch {
		importJobs.value = [];
	}

	if (importJobOpen.value !== '') {
		await refreshImportJobDetail(importJobOpen.value);
	}
}

async function refreshImportJobDetail(id: string): Promise<void> {
	try {
		const detail = await getApi().importJob(id);
		importJobDetails.value = { ...importJobDetails.value, [id]: detail };
	} catch {
		// Keep the last known detail while the job keeps running.
	}
}

async function toggleImportJobDetail(job: ImportJob): Promise<void> {
	if (importJobOpen.value === job.id) {
		importJobOpen.value = '';
		return;
	}

	importJobOpen.value = job.id;
	if (importJobDetails.value[job.id] === undefined) {
		await refreshImportJobDetail(job.id);
	}
}

async function cancelImportJob(job: ImportJob): Promise<void> {
	if (importJobBusy.value !== '') {
		return;
	}

	importJobBusy.value = job.id;
	try {
		const updated = await getApi().importJobCancel(job.id);
		importJobs.value = importJobs.value.map((entry) => (entry.id === job.id ? updated : entry));
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.importJobs.cancelFailed')), 'error');
	} finally {
		importJobBusy.value = '';
	}
}

async function resumeImportJob(job: ImportJob): Promise<void> {
	if (importJobBusy.value !== '') {
		return;
	}

	importJobBusy.value = job.id;
	try {
		const updated = await getApi().importJobResume(job.id);
		importJobs.value = importJobs.value.map((entry) => (entry.id === job.id ? updated : entry));
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.importJobs.resumeFailed')), 'error');
	} finally {
		importJobBusy.value = '';
	}
}

async function startImportJob(): Promise<void> {
	if (importDocument.value === null || importBusy.value || importJobBusy.value !== '') {
		return;
	}

	importJobBusy.value = 'new';
	importError.value = '';
	try {
		await getApi().importJobCreate(importDocument.value);
		importDocument.value = null;
		importPreview.value = null;
		await refreshImportJobs();
		showToast(t('settings.importJobs.queuedToast'), 'success');
	} catch (caught) {
		importError.value = loadErrorMessage(caught, t('settings.importJobs.createFailed'));
	} finally {
		importJobBusy.value = '';
	}
}

async function deleteAccount(): Promise<void> {
	if (deleting.value) {
		return;
	}
	if (!confirmDeletion.value) {
		confirmDeletion.value = true;
		return;
	}

	deleting.value = true;
	try {
		await getApi().deleteAccount();
		setSession(null);
		window.location.assign('/login');
	} catch (caught) {
		confirmDeletion.value = false;
		showToast(loadErrorMessage(caught, t('settings.emailDeleteFailed')), 'error');
	} finally {
		deleting.value = false;
	}
}

async function startAccountMove(): Promise<void> {
	if (moveBusy.value || accountMove.value !== null) {
		return;
	}
	if (!confirmMove.value) {
		confirmMove.value = true;
		return;
	}

	moveBusy.value = true;
	try {
		accountMove.value = await getApi().startAccountMove(moveTarget.value.trim());
		confirmMove.value = false;
		showToast(t('settings.moveAnnouncedToast'), 'success');
	} catch (caught) {
		confirmMove.value = false;
		showToast(loadErrorMessage(caught, t('settings.moveFailed')), 'error');
	} finally {
		moveBusy.value = false;
	}
}

function sessionLabel(session: HostSession): string {
	const agent = session.user_agent ?? '';
	if (/Mobile|Android|iPhone/i.test(agent)) {
		return t('settings.device.mobile');
	}
	if (/Firefox/i.test(agent)) {
		return 'Firefox';
	}
	if (/Edg\//i.test(agent)) {
		return 'Edge';
	}
	if (/Chrome|Chromium/i.test(agent)) {
		return 'Chrome';
	}
	if (/Safari/i.test(agent)) {
		return 'Safari';
	}
	if (/curl|Wget|Python|Go-http/i.test(agent)) {
		return t('settings.device.script');
	}
	return agent === '' ? t('settings.device.unknown') : agent.slice(0, 60);
}

function sessionDate(value: string): string {
	const date = new Date(value.replace(' ', 'T') + 'Z');
	return Number.isNaN(date.getTime()) ? value : absoluteTime(date.toISOString());
}

async function revokeSession(session: HostSession): Promise<void> {
	if (sessionsBusy.value) {
		return;
	}
	sessionsBusy.value = true;
	try {
		await getApi().revokeSession(session.id);
		sessions.value = sessions.value.filter((entry) => entry.id !== session.id);
		showToast(t('settings.sessionSignedOut'), 'success');
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.sessionRevokeFailed')), 'error');
	} finally {
		sessionsBusy.value = false;
	}
}

async function beginMfa(): Promise<void> {
	if (mfaBusy.value) {
		return;
	}
	mfaBusy.value = true;
	try {
		mfaEnrollment.value = await getApi().mfaBegin();
		mfaRecoveryCodes.value = [];
		mfaCode.value = '';
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.mfaStartFailed')), 'error');
	} finally {
		mfaBusy.value = false;
	}
}

async function confirmMfa(): Promise<void> {
	if (mfaBusy.value || mfaCode.value.trim() === '') {
		return;
	}
	mfaBusy.value = true;
	try {
		const result = await getApi().mfaConfirm(mfaCode.value.trim());
		mfa.value = { enabled: true, pending: false };
		mfaEnrollment.value = null;
		mfaRecoveryCodes.value = result.recovery_codes;
		mfaCode.value = '';
		showToast(t('settings.mfaEnabledToast'), 'success');
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.mfaCodeWrong')), 'error');
	} finally {
		mfaBusy.value = false;
	}
}

async function disableMfa(): Promise<void> {
	if (mfaBusy.value || mfaCode.value.trim() === '') {
		return;
	}
	mfaBusy.value = true;
	try {
		await getApi().mfaDisable(mfaCode.value.trim());
		mfa.value = { enabled: false, pending: false };
		mfaEnrollment.value = null;
		mfaRecoveryCodes.value = [];
		mfaCode.value = '';
		showToast(t('settings.mfaDisabledToast'), 'success');
	} catch (caught) {
		showToast(loadErrorMessage(caught, t('settings.mfaDisableFailed')), 'error');
	} finally {
		mfaBusy.value = false;
	}
}

async function submitEmailChange(): Promise<void> {
	if (emailBusy.value || newEmail.value.trim() === '' || emailPassword.value === '') {
		return;
	}

	emailBusy.value = true;
	emailError.value = '';
	try {
		const result = await getApi().requestEmailChange(newEmail.value.trim(), emailPassword.value);
		newEmail.value = '';
		emailPassword.value = '';
		emailChange.value = await getApi().emailChangeStatus();
		confirmCancelEmail.value = false;
		showToast(t('settings.emailChangeSent', { email: result.pending_email }), 'success');
	} catch (caught) {
		emailError.value = loadErrorMessage(caught, t('settings.emailChangeFailed'));
	} finally {
		emailBusy.value = false;
	}
}

async function cancelPendingEmail(): Promise<void> {
	if (emailBusy.value) {
		return;
	}

	if (!confirmCancelEmail.value) {
		confirmCancelEmail.value = true;
		return;
	}

	emailBusy.value = true;
	emailError.value = '';
	try {
		await getApi().cancelEmailChange();
		emailChange.value = await getApi().emailChangeStatus();
		confirmCancelEmail.value = false;
		showToast(t('settings.pendingCancelled'), 'success');
	} catch (caught) {
		emailError.value = loadErrorMessage(caught, t('settings.cancelFailed'));
	} finally {
		emailBusy.value = false;
	}
}

async function resolvePushState(): Promise<'unsupported' | 'denied' | 'off' | 'on'> {
	const support = pushSupport();
	if (support === 'unsupported' || support === 'denied') {
		return support;
	}

	try {
		return (await pushSubscribed(getApi())) ? 'on' : 'off';
	} catch {
		return 'off';
	}
}

async function togglePush(): Promise<void> {
	if (pushBusy.value || pushState.value === 'unsupported' || pushState.value === 'denied' || pushState.value === 'loading') {
		return;
	}

	pushBusy.value = true;
	try {
		if (pushState.value === 'on') {
			await disablePush(getApi());
			pushState.value = 'off';
			showToast(t('settings.pushOffToast'), 'success');
		} else {
			await enablePush(getApi());
			pushState.value = 'on';
			showToast(t('settings.pushOnToast'), 'success');
		}
	} catch (caught) {
		pushState.value = await resolvePushState();
		showToast(loadErrorMessage(caught, t('settings.pushFailed')), 'error');
	} finally {
		pushBusy.value = false;
	}
}

async function revokeOtherSessions(): Promise<void> {
	if (sessionsBusy.value) {
		return;
	}
	if (!confirmRevokeOthers.value) {
		confirmRevokeOthers.value = true;
		return;
	}

	sessionsBusy.value = true;
	try {
		await getApi().revokeOtherSessions();
		confirmRevokeOthers.value = false;
		sessions.value = (await getApi().sessions()).filter((session) => session.current);
		showToast(t('settings.othersSignedOut'), 'success');
	} catch (caught) {
		confirmRevokeOthers.value = false;
		showToast(loadErrorMessage(caught, t('settings.othersRevokeFailed')), 'error');
	} finally {
		sessionsBusy.value = false;
	}
}

onMounted(() => {
	const params = new URLSearchParams(window.location.search);
	const callback = params.get('atproto');
	if (callback === 'connected' || callback === 'error') {
		if (callback === 'connected') {
			showToast(t('settings.bskyConnected'), 'success');
		} else {
			const reason = params.get('atproto_error') ?? '';
			const reasonKey = `settings.oauthError.${reason}`;
			const translated = t(reasonKey);
			showToast(translated === reasonKey ? t('settings.bskyAuthFailed') : translated, 'error');
		}
		window.history.replaceState({}, '', window.location.pathname + window.location.hash);
	}
	load();
	importJobsTimer = window.setInterval(() => void refreshImportJobs(), 10_000);
});

onBeforeUnmount(() => {
	window.clearInterval(importJobsTimer);
});
watch(signedIn, (value) => {
	if (value) {
		void load();
	} else {
		preferences.value = null;
		notificationPolicy.value = null;
		accountMove.value = null;
		moveTarget.value = '';
		importJobs.value = [];
		importJobDetails.value = {};
		importJobOpen.value = '';
	}
});
</script>

<template>
	<div class="a-page">
		<PageHeader
			:title="t('settings.title')"
			:subtitle="t('settings.subtitle')"
			back-href="#/"
			:back-label="t('settings.backHome')"
		>
			<template #actions>
				<button
					v-if="signedIn && preferences !== null"
					type="button"
					class="a-btn a-btn--primary a-btn--small"
					:disabled="saving"
					@click="save"
				>
					<AppIcon :name="saving ? 'refresh' : 'check'" :size="15" :class="{ 'a-spin': saving }" />
					{{ saving ? t('common.saving') : t('common.save') }}
				</button>
			</template>
		</PageHeader>

		<div v-if="!signedIn" class="a-error-panel">
			<AppIcon name="lock" :size="22" />
			<div>
				<strong>{{ t('settings.signInRequired') }}</strong>
				<p>{{ t('settings.signInRequiredHint') }}</p>
			</div>
			<a class="a-btn a-btn--primary a-btn--small" href="/login">{{ t('common.signIn') }}</a>
		</div>

		<p v-else-if="error !== ''" class="a-error-panel">
			<AppIcon name="alert" :size="20" />
			<span>{{ error }}</span>
			<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="load">{{ t('common.tryAgain') }}</button>
		</p>

		<div v-else-if="loading && preferences === null" class="a-management-skeleton" aria-hidden="true">
			<div v-for="index in 4" :key="index" class="a-skeleton a-management-skeleton__row" />
		</div>

		<div v-else-if="preferences !== null" class="a-settings">
			<section class="a-settings__section">
				<h2>{{ t('settings.language.label') }}</h2>
				<p class="a-settings__hint">{{ t('settings.language.hint') }}</p>
				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.language.label') }}</strong>
					</span>
					<select :value="preferences.ui_locale ?? ''" @change="setUiLocale">
						<option value="">{{ t('settings.language.browser') }}</option>
						<option value="en">{{ t('settings.language.english') }}</option>
						<option value="de">{{ t('settings.language.german') }}</option>
					</select>
				</label>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.display.label') }}</h2>
				<p class="a-settings__hint">{{ t('settings.display.hint') }}</p>
				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.display.label') }}</strong>
					</span>
					<select :value="preferences.ui_density ?? 'comfortable'" @change="setUiDensity">
						<option value="comfortable">{{ t('settings.display.comfortable') }}</option>
						<option value="compact">{{ t('settings.display.compact') }}</option>
					</select>
				</label>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.newPosts') }}</h2>
				<p class="a-settings__hint">{{ t('settings.newPostsHint') }}</p>

				<fieldset class="a-settings__fieldset">
					<legend>{{ t('settings.visibility') }}</legend>
					<label v-for="option in visibilityOptions" :key="option.value" class="a-settings__choice">
						<input
							type="radio"
							name="visibility"
							:value="option.value"
							:checked="preferences.default_visibility === option.value"
							@change="setVisibility(option.value)"
						>
						<span>
							<strong>{{ t(option.labelKey) }}</strong>
							<small>{{ t(option.hintKey) }}</small>
						</span>
					</label>
				</fieldset>

				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.showBoosts') }}</strong>
						<small>{{ t('settings.showBoostsHint') }}</small>
					</span>
					<input
						type="checkbox"
						:checked="preferences.show_boosts"
						@change="toggleFlag('show_boosts')"
					>
				</label>

				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.showReplies') }}</strong>
						<small>{{ t('settings.showRepliesHint') }}</small>
					</span>
					<input
						type="checkbox"
						:checked="preferences.show_replies"
						@change="toggleFlag('show_replies')"
					>
				</label>

				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.groupedConversations') }}</strong>
						<small>{{ t('settings.groupedConversationsHint') }}</small>
					</span>
					<input
						type="checkbox"
						:checked="preferences.grouped_conversations"
						@change="toggleFlag('grouped_conversations')"
					>
				</label>

				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.recommendations') }}</strong>
						<small>{{ t('settings.recommendationsHint') }}</small>
					</span>
					<input
						type="checkbox"
						:checked="!preferences.recommendations_opt_out"
						@change="toggleFlag('recommendations_opt_out')"
					>
				</label>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.privacy') }}</h2>
				<p class="a-settings__hint">{{ t('settings.privacyHint') }}</p>

				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.protectedProfile') }}</strong>
						<small>{{ t('settings.protectedProfileHint') }}</small>
					</span>
					<input
						type="checkbox"
						:checked="preferences.locked"
						@change="toggleFlag('locked')"
					>
				</label>

				<div v-if="preferences.locked" class="a-settings__follow-requests">
					<span>{{ t('settings.followRequestsPending') }}</span>
					<a class="a-btn a-btn--ghost a-btn--small" href="#/follow-requests">
						<AppIcon name="lock" :size="15" />
						{{ t('settings.viewFollowRequests') }}
					</a>
				</div>

				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.discoverable') }}</strong>
						<small>{{ t('settings.discoverableHint') }}</small>
					</span>
					<input
						type="checkbox"
						:checked="preferences.discoverable"
						@change="toggleFlag('discoverable')"
					>
				</label>

				<fieldset class="a-settings__fieldset">
					<legend>{{ t('settings.allowDm') }}</legend>
					<label v-for="option in dmOptions" :key="option.value" class="a-settings__choice a-settings__choice--inline">
						<input
							type="radio"
							name="dm"
							:value="option.value"
							:checked="preferences.dm_policy === option.value"
							@change="setDmPolicy(option.value)"
						>
						<span>{{ t(option.labelKey) }}</span>
					</label>
				</fieldset>

				<fieldset class="a-settings__fieldset">
					<legend>{{ t('settings.allowQuotes') }}</legend>
					<label v-for="option in quoteOptions" :key="option.value" class="a-settings__choice a-settings__choice--inline">
						<input
							type="radio"
							name="quote"
							:value="option.value"
							:checked="preferences.default_quote_policy === option.value"
							@change="setQuotePolicy(option.value)"
						>
						<span>{{ t(option.labelKey) }}</span>
					</label>
				</fieldset>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.hiddenServers') }}</h2>
				<p class="a-settings__hint">{{ t('settings.hiddenServersHint') }}</p>

				<form class="a-settings__domain-form" @submit.prevent="addDomainHide">
					<input
						v-model="newDomain"
						type="text"
						inputmode="url"
						:aria-label="t('settings.hiddenServersLabel')"
						:placeholder="t('settings.hiddenServersPlaceholder')"
						:disabled="domainHideBusy"
						required
					>
					<button
						type="submit"
						class="a-btn a-btn--primary a-btn--small"
						:disabled="domainHideBusy || newDomain.trim() === ''"
					>
						{{ t('settings.hiddenServersAdd') }}
					</button>
				</form>
				<p v-if="domainHideError !== ''" class="a-form-error" role="alert">{{ domainHideError }}</p>

				<ul v-if="hiddenDomains.length > 0" class="a-settings__domain-list">
					<li v-for="hide in hiddenDomains" :key="hide.domain">
						<span class="a-settings__domain-name">{{ hide.domain }}</span>
						<button
							type="button"
							class="a-btn a-btn--ghost a-btn--small"
							:disabled="domainHideBusy"
							@click="removeDomainHide(hide.domain)"
						>
							{{ t('common.remove') }}
						</button>
					</li>
				</ul>
				<p v-else class="a-settings__hint">{{ t('settings.hiddenServersEmpty') }}</p>
			</section>

			<section v-if="blueskyPublishEnabled" class="a-settings__section">
				<h2>{{ t('settings.bskyMirror') }}</h2>
				<p class="a-settings__hint">{{ t('settings.bskyMirrorHint') }}</p>
				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.mirrorLikes') }}</strong>
						<small>{{ t('settings.mirrorLikesHint') }}</small>
					</span>
					<input type="checkbox" :checked="preferences.mirror_likes_to_atproto" @change="toggleFlag('mirror_likes_to_atproto')">
				</label>
				<label class="a-settings__row">
					<span>
						<strong>{{ t('settings.mirrorBoosts') }}</strong>
						<small>{{ t('settings.mirrorBoostsHint') }}</small>
					</span>
					<input type="checkbox" :checked="preferences.mirror_boosts_to_atproto" @change="toggleFlag('mirror_boosts_to_atproto')">
				</label>
				<label v-if="interactionAccounts.length > 0" class="a-settings__row">
					<span>
						<strong>{{ t('settings.publishFrom') }}</strong>
						<small>{{ t('settings.publishFromHint') }}</small>
					</span>
					<select :value="preferences.mirror_atproto_account_did ?? ''" @change="setInteractionAccount">
						<option value="">{{ t('settings.defaultIdentity') }}</option>
						<option v-for="account in interactionAccounts" :key="account.did" :value="account.did">{{ account.label }}</option>
					</select>
				</label>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.notifications') }}</h2>
				<p class="a-settings__hint">{{ t('settings.notificationsHint') }}</p>
				<label v-for="option in notificationOptions" :key="option.key" class="a-settings__row">
					<span>
						<strong>{{ t(option.labelKey) }}</strong>
						<small>{{ t(option.hintKey) }}</small>
					</span>
					<input
						type="checkbox"
						:checked="preferences[option.key] === true"
						@change="toggleFlag(option.key)"
					>
				</label>
				<div class="a-settings__sender-policy">
					<h3>{{ t('settings.senderPolicy') }}</h3>
					<p class="a-settings__hint">{{ t('settings.senderPolicyHint') }}</p>
					<p v-if="notificationPolicyError !== ''" class="a-form-error" role="alert">{{ notificationPolicyError }}</p>
					<label v-for="category in senderCategories" :key="category.key" class="a-settings__row">
						<span><strong>{{ t(category.labelKey) }}</strong></span>
						<select
							:value="notificationPolicy?.actions[category.key] ?? 'allow'"
							:disabled="notificationPolicy === null || notificationPolicyBusy"
							@change="setNotificationAction(category.key, $event)"
						>
							<option value="allow">{{ t('settings.action.allow') }}</option>
							<option value="hold">{{ t('settings.action.hold') }}</option>
							<option value="drop">{{ t('settings.action.drop') }}</option>
						</select>
					</label>
					<label class="a-settings__row">
						<span>
							<strong>{{ t('settings.newAccountDays') }}</strong>
							<small>{{ t('settings.newAccountDaysHint') }}</small>
						</span>
						<span class="a-settings__inline-field">
							<input v-model.number="newAccountDays" type="number" min="0" max="3650" :disabled="notificationPolicy === null || notificationPolicyBusy">
							<button type="button" class="a-btn a-btn--ghost a-btn--small" :disabled="notificationPolicy === null || notificationPolicyBusy" @click="saveNewAccountDays">{{ t('common.save') }}</button>
						</span>
					</label>
				</div>
			</section>

			<section v-if="atproto !== null || bluesky.connected || blueskyPublishEnabled" class="a-settings__section a-atproto">
				<header class="a-atproto__head">
					<div>
						<h2>{{ t('settings.atprotoTitle') }}</h2>
						<p class="a-settings__hint">{{ t('settings.atprotoHint') }}</p>
					</div>
					<span v-if="atproto" class="a-atproto__state" :class="atproto.publish ? 'a-atproto__state--ok' : 'a-atproto__state--off'">
						<AppIcon :name="atproto.publish ? 'check' : 'alert'" :size="13" />
						{{ t(atproto.publish ? 'settings.atprotoStateOn' : 'settings.atprotoStateOff') }}
					</span>
				</header>

				<div v-if="atproto && !atproto.publish" class="a-atproto__notice" role="status">
					<AppIcon name="alert" :size="17" />
					<span>
						<strong>{{ t('settings.publishDisabledTitle') }}</strong>
						{{ t('settings.publishDisabledHint') }}
					</span>
				</div>

				<div v-if="atproto && (atproto.identity || atproto.enabled)" class="a-atproto__card">
					<div class="a-atproto__card-head">
						<span class="a-atproto__icon" aria-hidden="true"><AppIcon name="server" :size="18" /></span>
						<div>
							<h3>{{ t('settings.nativeTitle') }}</h3>
							<p class="a-settings__hint">{{ t('settings.nativeHint', { domain: atproto.handle_domain }) }}</p>
						</div>
					</div>
					<div v-if="atproto.readiness && atproto.readiness.issues.length > 0" class="a-atproto__warn" role="status">
						<strong>{{ t('settings.atprotoReadinessIssues', { count: atproto.readiness.issues.length }) }}</strong>
						<ul class="a-settings__diagnostics">
							<li v-for="issue in atproto.readiness.issues" :key="issue.code" :class="{ 'a-settings__diagnostics--failed': issue.severity === 'error' }">
								<AppIcon :name="issue.severity === 'error' ? 'alert' : 'info'" :size="14" />
								<span>{{ readinessMessage(issue) }}</span>
							</li>
						</ul>
					</div>

					<template v-if="atproto.identity">
						<div class="a-atproto__identity">
							<div class="a-atproto__identity-main">
								<span class="a-atproto__avatar" aria-hidden="true"><AppIcon name="server" :size="17" /></span>
								<div class="a-atproto__identity-copy">
									<strong>@{{ atproto.identity.handle }}</strong>
									<small>{{ t('settings.bskyKindNative') }}</small>
								</div>
								<a class="a-btn a-btn--ghost a-btn--small a-atproto__profile-link" :href="blueskyProfileUrl(atproto.identity.handle)" target="_blank" rel="noopener noreferrer">
									<AppIcon name="external" :size="14" />
									{{ t('settings.openInBluesky') }}
								</a>
							</div>
							<dl class="a-atproto__meta">
								<div>
									<dt>{{ t('settings.didLabel') }}</dt>
									<dd><code>{{ atproto.identity.did }}</code></dd>
								</div>
								<div>
									<dt>{{ t('settings.repositoryLabel') }}</dt>
									<dd><a :href="atproto.identity.pds_url" target="_blank" rel="noopener noreferrer">{{ atproto.identity.pds_url }}</a></dd>
								</div>
							</dl>
						</div>

						<div v-if="atproto.identity.verification" class="a-atproto__verify">
							<div class="a-atproto__verify-head">
								<strong>{{ t('settings.verifyHandle') }}</strong>
								<span v-if="handleVerification" class="a-atproto__tag" :class="handleVerification.verified ? 'a-atproto__tag--ok' : 'a-atproto__tag--warn'">
									{{ handleVerification.verified ? t('settings.verifyStateOk') : t('settings.verifyStatePending') }}
								</span>
							</div>
							<p class="a-settings__hint">
								{{ t('settings.verifyHandleHint', { handle: atproto.identity.handle }) }}
							</p>
							<div class="a-atproto__record">
								<div class="a-atproto__record-text">
									<small>{{ t('settings.dnsName') }}</small>
									<code>{{ atproto.identity.verification.dns_name }}</code>
								</div>
								<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="copyHandleVerification('dns_name')">
									{{ t('settings.copyName') }}
								</button>
							</div>
							<div class="a-atproto__record">
								<div class="a-atproto__record-text">
									<small>{{ t('settings.dnsValue') }}</small>
									<code>{{ atproto.identity.verification.dns_value }}</code>
								</div>
								<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="copyHandleVerification('dns_value')">
									{{ t('settings.copyValue') }}
								</button>
							</div>
							<p class="a-settings__hint">
								{{ t('settings.alternative') }}
								<a :href="atproto.identity.verification.well_known_url" target="_blank" rel="noopener noreferrer">{{ atproto.identity.verification.well_known_url }}</a>
							</p>
							<div class="a-atproto__verify-actions">
								<button type="button" class="a-btn a-btn--ghost a-btn--small" :disabled="handleVerifyBusy" @click="verifyHandle">
									<AppIcon name="refresh" :size="15" :class="{ 'a-spin': handleVerifyBusy }" />
									{{ handleVerifyBusy ? t('settings.verifyChecking') : t('settings.verifyNow') }}
								</button>
							</div>
							<div v-if="handleVerification" class="a-atproto__verify-result" :class="handleVerification.verified ? 'a-atproto__verify-result--ok' : 'a-atproto__verify-result--warn'">
								<strong>{{ handleVerification.verified ? t('settings.verifyOk') : t('settings.verifyNotOk') }}</strong>
								<ul>
									<li v-for="check in handleVerification.checks" :key="check.method" :class="{ 'is-failed': !check.ok }">
										<AppIcon :name="check.ok ? 'check' : 'x'" :size="14" />
										<span>{{ check.method === 'dns_txt' ? t('settings.verifyDns') : t('settings.verifyWellKnown') }}</span>
										<small>{{ check.detail }}</small>
									</li>
								</ul>
							</div>
						</div>

						<details class="a-atproto__details">
							<summary>
								<AppIcon name="key" :size="16" />
								<span>{{ t('settings.nativeAdvanced') }}</span>
								<AppIcon name="chevronDown" :size="15" class="a-atproto__chevron" />
							</summary>
							<div class="a-atproto__details-body">
								<div class="a-atproto__panel a-atproto__panel--stack">
									<div>
										<strong>{{ t('settings.rotateKeys') }}</strong>
										<p class="a-settings__hint">{{ t('settings.rotateKeysHint') }}</p>
									</div>
									<div>
										<button type="button" class="a-btn a-btn--ghost a-btn--small" :class="{ 'a-btn--danger': atprotoConfirmRotate }" :disabled="atprotoBusy" @click="rotateIdentityKeys">
											<AppIcon name="refresh" :size="15" :class="{ 'a-spin': atprotoBusy }" />
											{{ atprotoConfirmRotate ? t('settings.rotateKeysConfirm') : t('settings.rotateKeys') }}
										</button>
									</div>
									<p v-if="atprotoConfirmRotate" class="a-atproto__warn" role="alert">{{ t('settings.rotateKeysConfirmHint') }}</p>
								</div>
								<div class="a-atproto__panel a-atproto__panel--stack">
									<strong>{{ t('settings.connectedApps') }} <span class="a-atproto__count">{{ atprotoSessions.length }}</span></strong>
									<p class="a-settings__hint">{{ t('settings.connectedAppsHint') }}</p>
									<p v-if="atprotoSessions.length === 0" class="a-settings__hint">{{ t('settings.connectedAppsEmpty') }}</p>
									<ul v-else class="a-settings__session-list">
										<li v-for="session in atprotoSessions" :key="session.id" class="a-settings__session">
											<span class="a-settings__session-id"><code>{{ session.id }}…</code></span>
											<span class="a-settings__hint">
												{{ t('settings.sessionSignedIn', { created: relativeTime(session.created_at), until: relativeTime(session.refresh_expires_at) }) }}
											</span>
											<button
												type="button"
												class="a-btn a-btn--ghost a-btn--small"
												:disabled="atprotoSessionBusy !== ''"
												@click="revokeAtprotoSession(session.id)"
											>
												{{ atprotoSessionBusy === session.id ? t('settings.revoking') : t('settings.revoke') }}
											</button>
										</li>
									</ul>
								</div>
							</div>
						</details>
					</template>

					<form v-else-if="atproto.enabled && atproto.publish" class="a-atproto__form" @submit.prevent="createIdentity">
						<p class="a-settings__hint">{{ t('settings.nativeCreateHint') }}</p>
						<label class="a-settings__field">
							<span>{{ t('settings.handle') }} <small>{{ t('settings.handleOptional') }}</small></span>
							<input v-model="atprotoHandle" type="text" :placeholder="`yourname.${atproto.handle_domain}`" maxlength="253" autocomplete="off" spellcheck="false">
							<small>{{ t('settings.handleHint', { domain: atproto.handle_domain }) }}</small>
						</label>
						<p v-if="atprotoHandle.trim() !== ''" class="a-atproto__handle-preview">
							{{ t('settings.handlePreview') }} <code>@{{ atprotoHandlePreview }}</code>
						</p>
						<button type="submit" class="a-btn a-btn--primary a-btn--small" :disabled="atprotoBusy">
							<AppIcon :name="atprotoBusy ? 'refresh' : 'plus'" :size="15" :class="{ 'a-spin': atprotoBusy }" />
							{{ atprotoBusy ? t('common.working') : t('settings.createDid') }}
						</button>
					</form>
				</div>

				<div class="a-atproto__card">
					<div class="a-atproto__card-head">
						<span class="a-atproto__icon a-atproto__icon--bsky" aria-hidden="true"><AppIcon name="globe" :size="18" /></span>
						<div>
							<h3>{{ t('settings.blueskyTitle') }}</h3>
							<p class="a-settings__hint">{{ t('settings.bskyHint') }}</p>
						</div>
					</div>

					<template v-if="bluesky.connected">
						<div class="a-atproto__identity">
							<div class="a-atproto__identity-main">
								<span class="a-atproto__avatar a-atproto__avatar--ok" aria-hidden="true"><AppIcon name="check" :size="17" /></span>
								<div class="a-atproto__identity-copy">
									<strong>@{{ bluesky.handle }}</strong>
									<small>
										{{ t('settings.connectedTo', { url: bluesky.pds_url ?? '' }) }}<template v-if="bluesky.auth_method"> · {{ t(bluesky.auth_method === 'oauth' ? 'settings.bskyViaOAuth' : 'settings.bskyViaAppPassword') }}</template> · {{ t('settings.bskyKindLinked') }}
									</small>
								</div>
								<a v-if="bluesky.handle" class="a-btn a-btn--ghost a-btn--small a-atproto__profile-link" :href="blueskyProfileUrl(bluesky.handle)" target="_blank" rel="noopener noreferrer">
									<AppIcon name="external" :size="14" />
									{{ t('settings.openInBluesky') }}
								</a>
							</div>
							<dl class="a-atproto__meta">
								<div v-if="bluesky.did">
									<dt>{{ t('settings.didLabel') }}</dt>
									<dd><code>{{ bluesky.did }}</code></dd>
								</div>
								<div v-if="bluesky.scopes && bluesky.scopes.length > 0">
									<dt>{{ t('settings.bskyScopes') }}</dt>
									<dd>{{ bluesky.scopes.join(' ') }}</dd>
								</div>
							</dl>
						</div>
						<p v-if="blueskyPublishEnabled" class="a-settings__hint">
							{{ t('settings.bskyMirrorNote') }}
						</p>
						<div class="a-settings__actions">
							<button type="button" class="a-btn a-btn--ghost a-btn--small" :disabled="blueskyCheckBusy" @click="checkBluesky">
								<AppIcon :name="blueskyCheckBusy ? 'refresh' : 'check'" :size="15" :class="{ 'a-spin': blueskyCheckBusy }" />
								{{ t('settings.bskyCheck') }}
							</button>
							<button
								type="button"
								class="a-btn a-btn--ghost a-btn--small"
								:disabled="blueskyBusy"
								@click="blueskyReconnecting = !blueskyReconnecting"
							>
								<AppIcon name="refresh" :size="15" />
								{{ t('settings.bskyReconnect') }}
							</button>
							<button
								type="button"
								class="a-btn a-btn--ghost a-btn--small"
								:class="{ 'a-btn--danger': blueskyConfirmDisconnect }"
								:disabled="blueskyBusy"
								@click="disconnectBluesky"
							>
								<AppIcon :name="blueskyBusy ? 'refresh' : 'x'" :size="15" :class="{ 'a-spin': blueskyBusy }" />
								{{ blueskyConfirmDisconnect ? t('settings.confirmDisconnect') : t('settings.disconnect') }}
							</button>
						</div>
						<ul v-if="blueskyDiagnostics?.checks" class="a-settings__diagnostics">
							<li
								v-for="entry in blueskyCheckEntries"
								:key="entry.check?.code ?? entry.check?.detail ?? entry.kind"
								:class="{ 'a-settings__diagnostics--failed': entry.check?.ok === false }"
							>
								<AppIcon :name="entry.check?.ok ? 'check' : 'alert'" :size="14" />
								<span>{{ blueskyCheckLabel(entry.kind, entry.check) }}</span>
							</li>
							<li v-if="blueskyDiagnostics.handle_verified === true">
								<AppIcon name="check" :size="14" />
								<span>{{ t('settings.bskyHandleVerified') }}</span>
							</li>
						</ul>
						<p v-if="blueskyCheckedAt !== ''" class="a-settings__hint">
							{{ t('settings.bskyCheckedAt', { time: relativeTime(blueskyCheckedAt) }) }}
						</p>

						<div v-if="blueskyNewSecret !== null" class="a-atproto__panel a-atproto__panel--stack">
							<h3>{{ t('settings.bskyAppPasswordCreatedTitle') }}</h3>
							<p class="a-settings__hint">{{ t('settings.bskyAppPasswordCreatedHint') }}</p>
							<p class="a-settings__verify-record">
								<code>{{ blueskyNewSecret.password }}</code>
								<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="copyBlueskySecret">
									{{ t('settings.bskyAppPasswordCopy') }}
								</button>
							</p>
							<button type="button" class="a-btn a-btn--ghost a-btn--small" @click="blueskyNewSecret = null">
								{{ t('settings.bskyAppPasswordDismiss') }}
							</button>
						</div>

						<details class="a-atproto__details">
							<summary>
								<AppIcon name="key" :size="16" />
								<span>{{ t('settings.bskyAdvanced') }}</span>
								<AppIcon name="chevronDown" :size="15" class="a-atproto__chevron" />
							</summary>
							<div class="a-atproto__details-body">
								<div class="a-atproto__panel a-atproto__panel--stack">
									<strong>{{ t('settings.bskyAppPasswordsTitle') }}</strong>
									<p class="a-settings__hint">{{ t('settings.bskyAppPasswordsHint') }}</p>
									<p v-if="blueskyAppPasswords === null" class="a-settings__hint">{{ blueskyDetailsBusy ? t('settings.bskyAppPasswordsLoading') : t('settings.bskyAppPasswordsFailed') }}</p>
									<p v-else-if="!blueskyAppPasswords.supported" class="a-settings__hint">{{ t('settings.bskyAppPasswordsUnsupported') }}</p>
									<template v-else>
										<ul v-if="blueskyAppPasswords.passwords.length > 0" class="a-settings__session-list">
											<li v-for="password in blueskyAppPasswords.passwords" :key="password.name" class="a-settings__session">
												<span class="a-settings__session-id">
													<strong>{{ password.name }}</strong>
													<small v-if="password.created_at !== ''"> · {{ t('settings.bskySessionSignedIn', { created: relativeTime(password.created_at) }) }}</small>
												</span>
												<button
													type="button"
													class="a-btn a-btn--ghost a-btn--small"
													:disabled="blueskyCredentialBusy"
													@click="revokeBlueskyAppPassword(password.name)"
												>
													{{ blueskyCredentialBusy ? t('settings.bskyAppPasswordRevoking') : t('settings.bskyAppPasswordRevoke') }}
												</button>
											</li>
										</ul>
										<p v-else class="a-settings__hint">{{ t('settings.bskyAppPasswordEmpty') }}</p>
										<form class="a-atproto__inline-form" @submit.prevent="createBlueskyAppPassword">
											<label class="a-settings__field">
												<span>{{ t('settings.bskyAppPasswordName') }}</span>
												<input v-model="blueskyAppPasswordName" type="text" maxlength="64" required>
											</label>
											<button type="submit" class="a-btn a-btn--ghost a-btn--small" :disabled="blueskyCredentialBusy || blueskyAppPasswordName.trim() === ''">
												{{ t('settings.bskyAppPasswordCreate') }}
											</button>
										</form>
									</template>
								</div>

								<div class="a-atproto__panel a-atproto__panel--stack">
									<strong>{{ t('settings.bskySessionsTitle') }}</strong>
									<p class="a-settings__hint">{{ t('settings.bskySessionsHint') }}</p>
									<p v-if="blueskySessions === null" class="a-settings__hint">{{ blueskyDetailsBusy ? t('settings.bskySessionsLoading') : t('settings.bskySessionsFailed') }}</p>
									<p v-else-if="!blueskySessions.supported" class="a-settings__hint">{{ t('settings.bskySessionsUnsupported') }}</p>
									<ul v-else-if="blueskySessions.sessions.length > 0" class="a-settings__session-list">
										<li v-for="(session, index) in blueskySessions.sessions" :key="session.did ?? session.handle ?? index" class="a-settings__session">
											<span class="a-settings__session-id">
												<strong>{{ session.handle ?? session.did }}</strong>
												<small v-if="session.current"> · {{ t('settings.bskySessionCurrent') }}</small>
												<small v-else-if="!session.active"> · {{ t('settings.bskySessionThisDevice') }}</small>
											</span>
											<span class="a-settings__hint">
												{{ session.created_at !== null ? t('settings.bskySessionSignedIn', { created: relativeTime(session.created_at) }) : '' }}
												<template v-if="session.expires_at !== null"> · {{ t('settings.bskySessionExpires', { until: relativeTime(session.expires_at) }) }}</template>
												<template v-if="session.last_seen_at !== null"> · {{ t('settings.bskySessionLastSeen', { seen: relativeTime(session.last_seen_at) }) }}</template>
											</span>
										</li>
									</ul>
									<p v-else class="a-settings__hint">{{ t('settings.bskySessionsEmpty') }}</p>
								</div>
							</div>
						</details>
					</template>

					<form v-if="(!bluesky.connected || blueskyReconnecting) && blueskyPublishEnabled" class="a-atproto__form" @submit.prevent="submitBlueskyConnect">
						<p v-if="blueskyReconnecting" class="a-settings__hint">{{ t('settings.bskyReconnectHint') }}</p>
						<fieldset class="a-settings__fieldset">
							<legend>{{ t('settings.bskyMethodLegend') }}</legend>
							<label class="a-atproto__method" :class="{ 'a-atproto__method--active': blueskyAuthMethod === 'oauth' }">
								<input v-model="blueskyAuthMethod" type="radio" name="bsky-method" value="oauth">
								<span>
									<strong>{{ t('settings.bskyMethodOAuth') }}</strong>
									<small>{{ t('settings.bskyMethodOAuthHint') }}</small>
								</span>
							</label>
							<label class="a-atproto__method" :class="{ 'a-atproto__method--active': blueskyAuthMethod === 'app_password' }">
								<input v-model="blueskyAuthMethod" type="radio" name="bsky-method" value="app_password">
								<span>
									<strong>{{ t('settings.bskyMethodAppPassword') }}</strong>
									<small>{{ t('settings.bskyMethodAppPasswordHint') }}</small>
								</span>
							</label>
						</fieldset>
						<label class="a-settings__field">
							<span>{{ t('settings.handle') }}</span>
							<input
								v-model="blueskyHandle"
								type="text"
								inputmode="url"
								autocomplete="username"
								placeholder="name.bsky.social"
								required
								spellcheck="false"
							>
							<small>{{ t('settings.blueskyHandleHint') }}</small>
						</label>
						<label v-if="blueskyAuthMethod === 'app_password'" class="a-settings__field">
							<span>{{ t('settings.bskyAppPassword') }}</span>
							<input
								v-model="blueskyAppPasswordInput"
								type="password"
								autocomplete="off"
								required
							>
							<small>{{ t('settings.bskyAppPasswordHint') }}</small>
						</label>
						<button
							type="submit"
							class="a-btn a-btn--primary a-btn--small"
							:disabled="blueskyBusy || blueskyCredentialBusy || (blueskyAuthMethod === 'app_password' && blueskyAppPasswordInput === '')"
						>
							<AppIcon :name="blueskyBusy || blueskyCredentialBusy ? 'refresh' : 'plus'" :size="15" :class="{ 'a-spin': blueskyBusy || blueskyCredentialBusy }" />
							{{ blueskyBusy || blueskyCredentialBusy
								? (blueskyAuthMethod === 'app_password' ? t('common.working') : t('settings.openingBsky'))
								: (blueskyReconnecting ? t('settings.bskyReconnect') : (blueskyAuthMethod === 'app_password' ? t('settings.bskyConnectAction') : t('settings.continueBsky'))) }}
						</button>
					</form>
					<p v-else-if="!bluesky.connected && !blueskyPublishEnabled" class="a-settings__hint">
						{{ t('settings.publishDisabledHint') }}
					</p>
				</div>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.moveTitle') }}</h2>
				<p class="a-settings__hint">
					{{ t('settings.moveHint') }}
				</p>
				<div v-if="accountMove" class="a-settings__bluesky">
					<strong>{{ t('settings.moveAnnounced') }}</strong>
					<a :href="accountMove.target_actor_id" target="_blank" rel="noopener noreferrer">{{ accountMove.target_actor_id }}</a>
					<small>{{ t('settings.moveProcessed', { count: accountMove.processed_followers }) }}</small>
				</div>
				<form v-else class="a-settings__bluesky" @submit.prevent="startAccountMove">
					<label class="a-settings__field">
						<span>{{ t('settings.moveTarget') }}</span>
						<input v-model="moveTarget" type="url" placeholder="https://social.example/@you" required :disabled="moveBusy">
						<small>{{ t('settings.moveTargetHint') }}</small>
					</label>
					<p v-if="confirmMove" class="a-settings__hint" role="alert">
						{{ t('settings.moveConfirmWarning') }}
					</p>
					<button type="submit" class="a-btn a-btn--danger a-btn--small" :disabled="moveBusy">
						<AppIcon :name="moveBusy ? 'refresh' : 'arrowRight'" :size="15" :class="{ 'a-spin': moveBusy }" />
						{{ moveBusy ? t('settings.announcing') : confirmMove ? t('settings.confirmMove') : t('settings.moveAccount') }}
					</button>
				</form>
			</section>

			<section v-if="emailChange !== null" class="a-settings__section">
				<h2>{{ t('settings.emailTitle') }}</h2>
				<p class="a-settings__hint">
					{{ t('settings.emailHint') }}
				</p>
				<p v-if="emailChange.email !== ''" class="a-settings__hint">
					{{ t('settings.currentAddress') }} <strong>{{ emailChange.email }}</strong>
				</p>

				<div v-if="emailChange.pending !== null" class="a-settings__sender-policy">
					<p>
						{{ t('settings.emailPendingPrefix') }} <strong>{{ emailChange.pending.email }}</strong>.
						{{ t('settings.emailPendingSuffix') }}
						<template v-if="emailChange.pending.expires_at !== ''">{{ t('settings.expiresOn', { date: emailChange.pending.expires_at }) }}</template>
						<template v-else>{{ t('settings.expiresIn24') }}</template>.
					</p>
					<button
						type="button"
						class="a-btn a-btn--ghost a-btn--small"
						:disabled="emailBusy"
						@click="cancelPendingEmail"
					>
						{{ emailBusy ? t('common.working') : confirmCancelEmail ? t('settings.confirmCancel') : t('settings.cancelChange') }}
					</button>
				</div>

				<form class="a-settings__sender-policy" @submit.prevent="submitEmailChange">
					<label>
						<span>{{ t('settings.newEmail') }}</span>
						<input v-model="newEmail" class="a-input" type="email" maxlength="254" autocomplete="email" />
					</label>
					<label>
						<span>{{ t('settings.confirmPassword') }}</span>
						<input v-model="emailPassword" class="a-input" type="password" autocomplete="current-password" />
					</label>
					<p v-if="emailError !== ''" class="a-form-error" role="alert">{{ emailError }}</p>
					<button type="submit" class="a-btn a-btn--ghost a-btn--small" :disabled="emailBusy">
						{{ emailBusy ? t('settings.sending') : t('settings.requestEmailChange') }}
					</button>
				</form>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.mfaTitle') }}</h2>
				<p class="a-settings__hint">
					{{ t('settings.mfaHint') }}
				</p>

				<div v-if="mfaRecoveryCodes.length > 0" class="a-settings__sender-policy">
					<h3>{{ t('settings.recoveryCodes') }}</h3>
					<p class="a-settings__hint">
						{{ t('settings.recoveryCodesHint') }}
					</p>
					<ul>
						<li v-for="code in mfaRecoveryCodes" :key="code"><code>{{ code }}</code></li>
					</ul>
				</div>

				<template v-else-if="mfa.enabled">
					<p class="a-settings__hint"><strong>{{ t('settings.mfaEnabledNote') }}</strong> {{ t('settings.mfaEnabledHint') }}</p>
					<label class="a-settings__row">
						<span>
							<strong>{{ t('settings.disableMfa') }}</strong>
							<small>{{ t('settings.disableMfaHint') }}</small>
						</span>
						<span class="a-settings__inline-field">
							<input v-model="mfaCode" type="text" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" :disabled="mfaBusy">
							<button type="button" class="a-btn a-btn--danger a-btn--small" :disabled="mfaBusy || mfaCode.trim() === ''" @click="disableMfa">{{ t('settings.disable') }}</button>
						</span>
					</label>
				</template>

				<template v-else-if="mfaEnrollment !== null">
					<div class="a-settings__sender-policy">
						<h3>{{ t('settings.setupAuthenticator') }}</h3>
						<p class="a-settings__hint">{{ t('settings.setupAuthenticatorHint') }}</p>
						<p><code class="a-settings__secret">{{ mfaEnrollment.secret }}</code></p>
						<p class="a-settings__hint">{{ t('settings.setupLink') }} <code>{{ mfaEnrollment.otpauth_uri }}</code></p>
						<label class="a-settings__row">
							<span>
								<strong>{{ t('settings.verificationCode') }}</strong>
								<small>{{ t('settings.verificationCodeHint') }}</small>
							</span>
							<span class="a-settings__inline-field">
								<input v-model="mfaCode" type="text" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" :disabled="mfaBusy">
								<button type="button" class="a-btn a-btn--primary a-btn--small" :disabled="mfaBusy || mfaCode.trim() === ''" @click="confirmMfa">{{ t('settings.verifyEnable') }}</button>
							</span>
						</label>
					</div>
				</template>

				<template v-else>
					<p v-if="mfa.pending" class="a-settings__hint">{{ t('settings.mfaPendingHint') }}</p>
					<button type="button" class="a-btn a-btn--ghost a-btn--small" :disabled="mfaBusy" @click="beginMfa">
						<AppIcon :name="mfaBusy ? 'refresh' : 'lock'" :size="15" :class="{ 'a-spin': mfaBusy }" />
						{{ mfaBusy ? t('settings.starting') : mfa.pending ? t('settings.resumeSetup') : t('settings.enableMfa') }}
					</button>
				</template>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.pushTitle') }}</h2>
				<p class="a-settings__hint">
					{{ t('settings.pushHint') }}
				</p>
				<template v-if="pushState === 'unsupported'">
					<p class="a-settings__hint">{{ t('settings.pushUnsupported') }}</p>
				</template>
				<template v-else-if="pushState === 'denied'">
					<p class="a-settings__hint">
						{{ t('settings.pushDenied') }}
					</p>
				</template>
				<template v-else>
					<label class="a-settings__row">
						<span>
							<strong>{{ pushState === 'on' ? t('settings.pushOn') : t('settings.pushOff') }}</strong>
							<small v-if="pushState === 'on'">{{ t('settings.pushOnHint') }}</small>
							<small v-else>{{ t('settings.pushOffHint') }}</small>
						</span>
						<button
							type="button"
							class="a-btn a-btn--ghost a-btn--small"
							:disabled="pushBusy || pushState === 'loading'"
							@click="togglePush"
						>
							<AppIcon :name="pushBusy ? 'refresh' : 'bell'" :size="15" :class="{ 'a-spin': pushBusy }" />
							{{ pushBusy ? t('common.working') : pushState === 'on' ? t('settings.turnOff') : t('settings.turnOn') }}
						</button>
					</label>
				</template>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.sessionsTitle') }}</h2>
				<p class="a-settings__hint">
					{{ t('settings.sessionsHint') }}
				</p>
				<div v-if="sessions.length === 0" class="a-settings__hint">{{ t('settings.noSessions') }}</div>
				<label v-for="session in sessions" :key="session.id" class="a-settings__row">
					<span>
						<strong>{{ sessionLabel(session) }}<template v-if="session.current"> {{ t('settings.thisDevice') }}</template></strong>
						<small>
							{{ t('settings.signedInAt', { date: sessionDate(session.created_at) }) }}
							<template v-if="session.ip !== null"> · {{ t('settings.network', { ip: session.ip }) }}</template>
						</small>
					</span>
					<button
						v-if="!session.current"
						type="button"
						class="a-btn a-btn--ghost a-btn--small"
						:disabled="sessionsBusy"
						@click="revokeSession(session)"
					>
						{{ t('common.signOut') }}
					</button>
				</label>
				<button
					v-if="sessions.length > 1"
					type="button"
					class="a-btn a-btn--ghost a-btn--small"
					:disabled="sessionsBusy"
					@click="revokeOtherSessions"
				>
					{{ sessionsBusy ? t('settings.signingOut') : confirmRevokeOthers ? t('settings.confirmRevokeOthers') : t('settings.signOutOthers') }}
				</button>
			</section>

			<section class="a-settings__section">
				<h2>{{ t('settings.dataTitle') }}</h2>
				<p class="a-settings__hint">
					{{ t('settings.exportHint') }}
				</p>
				<button type="button" class="a-btn a-btn--ghost a-btn--small" :disabled="exporting" @click="exportAccount">
					<AppIcon :name="exporting ? 'refresh' : 'share'" :size="15" :class="{ 'a-spin': exporting }" />
					{{ exporting ? t('settings.creating') : t('settings.dataExport') }}
				</button>
				<p class="a-settings__hint">
					{{ t('settings.importHint') }}
				</p>
				<input
					ref="importFile"
					type="file"
					accept="application/json,.json"
					class="a-visually-hidden"
					:aria-label="t('settings.importData')"
					@change="pickImportFile"
				/>
				<button
					type="button"
					class="a-btn a-btn--ghost a-btn--small"
					:disabled="importBusy"
					@click="importFile?.click()"
				>
					<AppIcon :name="importBusy ? 'refresh' : 'archive'" :size="15" :class="{ 'a-spin': importBusy }" />
					{{ importBusy ? t('common.working') : t('settings.importData') }}
				</button>
				<p v-if="importError !== ''" class="a-form-error" role="alert">{{ importError }}</p>
				<div v-if="importPreview !== null" class="a-import">
					<p class="a-settings__hint">
						{{ t('settings.importPreviewLine', { source: importSourceLabel(importPreview), applied: importPreview.totals.local_rows, total: importPreview.totals.rows }) }}
					</p>
					<ul class="a-import__sections">
						<li v-for="section in importPreview.sections" :key="section.name" class="a-import__section">
							<span class="a-import__name">{{ section.name }}</span>
							<span class="a-import__rows">{{ section.rows }} {{ section.rows === 1 ? t('settings.import.row') : t('settings.import.rows') }}</span>
							<span class="a-import__badge" :class="`a-import__badge--${section.disposition}`">
								{{ section.disposition }}
							</span>
							<span v-if="section.reason !== null" class="a-import__reason">{{ section.reason }}</span>
						</li>
					</ul>
					<div class="a-import__buttons">
						<button
							type="button"
							class="a-btn a-btn--small"
							:disabled="importBusy || !importPreview.apply.available"
							@click="applyImport"
						>
							{{ importBusy ? t('settings.importing') : t('settings.applyImport') }}
						</button>
						<button
							type="button"
							class="a-btn a-btn--ghost a-btn--small"
							:disabled="importBusy || importJobBusy !== '' || !importPreview.apply.available"
							@click="startImportJob"
						>
							<AppIcon name="clock" :size="15" />
							{{ importJobBusy === 'new' ? t('common.working') : t('settings.importJobStart') }}
						</button>
					</div>
				</div>
				<div v-if="importResult !== null" class="a-import">
					<ul class="a-import__sections">
						<li v-for="result in importResult.results" :key="result.name" class="a-import__section">
							<span class="a-import__name">{{ result.name }}</span>
							<span class="a-import__badge" :class="`a-import__badge--${result.status}`">{{ result.status }}</span>
							<span v-if="result.status === 'applied'" class="a-import__rows">
								{{ t('settings.import.appliedCount', { count: result.rows ?? 0 }) }}<template v-if="(result.skipped_rows ?? 0) > 0">, {{ t('settings.import.skippedCount', { count: result.skipped_rows ?? 0 }) }}</template>
							</span>
							<span v-else-if="result.reason !== undefined" class="a-import__reason">{{ result.reason }}</span>
						</li>
					</ul>
				</div>
				<div v-if="importJobs.length > 0" class="a-import">
					<p class="a-settings__hint">
						{{ t('settings.importJobs.hint') }}
					</p>
					<ul class="a-import__jobs">
						<li v-for="job in importJobs" :key="job.id" class="a-import__job">
							<div class="a-import__job-head">
								<span class="a-import__badge" :class="`a-import__badge--job-${job.status}`">
									{{ importJobStatusLabel(job.status) }}
								</span>
								<span class="a-import__rows">
									{{ t('settings.importJobs.progress', { done: job.progress.done, total: job.progress.total }) }}
								</span>
								<span class="a-import__reason">{{ sessionDate(job.created_at) }}</span>
							</div>
							<p v-if="job.error !== null" class="a-form-error" role="alert">{{ job.error }}</p>
							<div class="a-import__job-actions">
								<button
									v-if="job.status === 'queued' || job.status === 'running'"
									type="button"
									class="a-btn a-btn--ghost a-btn--small"
									:disabled="importJobBusy !== ''"
									@click="cancelImportJob(job)"
								>
									{{ importJobBusy === job.id ? t('common.working') : t('settings.importJobs.cancel') }}
								</button>
								<button
									v-else-if="job.status === 'failed' || job.status === 'cancelled'"
									type="button"
									class="a-btn a-btn--ghost a-btn--small"
									:disabled="importJobBusy !== ''"
									@click="resumeImportJob(job)"
								>
									{{ importJobBusy === job.id ? t('common.working') : t('settings.importJobs.resume') }}
								</button>
								<button
									type="button"
									class="a-btn a-btn--ghost a-btn--small"
									@click="toggleImportJobDetail(job)"
								>
									{{ importJobOpen === job.id ? t('settings.importJobs.hideDetails') : t('settings.importJobs.details') }}
								</button>
							</div>
							<ul v-if="importJobOpen === job.id && importJobDetails[job.id] !== undefined" class="a-import__sections">
								<li
									v-for="result in importJobResults(job)"
									:key="result.name"
									class="a-import__section"
								>
									<span class="a-import__name">{{ result.name }}</span>
									<span class="a-import__badge" :class="`a-import__badge--${result.status}`">{{ result.status }}</span>
									<span v-if="result.status === 'applied'" class="a-import__rows">
										{{ t('settings.import.appliedCount', { count: result.rows ?? 0 }) }}<template v-if="(result.skipped_rows ?? 0) > 0">, {{ t('settings.import.skippedCount', { count: result.skipped_rows ?? 0 }) }}</template>
									</span>
									<span v-else-if="result.reason !== undefined" class="a-import__reason">{{ result.reason }}</span>
								</li>
							</ul>
						</li>
					</ul>
				</div>
				<p class="a-settings__hint">
					{{ t('settings.deleteAccountHint') }}
				</p>
				<button
					type="button"
					class="a-btn a-btn--danger a-btn--small"
					:disabled="deleting"
					@click="deleteAccount"
				>
					<AppIcon :name="deleting ? 'refresh' : 'trash'" :size="15" :class="{ 'a-spin': deleting }" />
					{{ deleting ? t('settings.deleting') : confirmDeletion ? t('settings.confirmDelete') : t('settings.deleteAccount') }}
				</button>
			</section>
		</div>
	</div>
</template>
