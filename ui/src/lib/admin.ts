/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { HostBridge, UiMethod } from '@alohasocial/ui';
import { notifySessionExpired } from '../bridge';
import { ApiError } from './api';
import { t } from './i18n';

type JsonRecord = Record<string, unknown>;

export type AdminSection =
	| 'overview'
	| 'users'
	| 'reports'
	| 'moderation'
	| 'federation'
	| 'communications'
	| 'queue'
	| 'settings'
	| 'announcements'
	| 'pages'
	| 'invitations'
	| 'audit';

export interface AdminSectionDefinition {
	id: AdminSection;
	label: string;
	icon: string;
	hint: string;
}

export const ADMIN_SECTIONS: AdminSectionDefinition[] = [
	{ id: 'overview', label: 'Overview', icon: 'activity', hint: 'Metrics, health and recent activity' },
	{ id: 'users', label: 'Accounts', icon: 'users', hint: 'Create accounts, manage roles and access' },
	{ id: 'reports', label: 'Reports', icon: 'flag', hint: 'Review reported posts and profiles' },
	{ id: 'moderation', label: 'Moderation', icon: 'shield', hint: 'Actor and domain actions, blocklist imports' },
	{ id: 'federation', label: 'Federation', icon: 'globe', hint: 'Peers, blocks and remote posts' },
	{ id: 'communications', label: 'Errors', icon: 'alert', hint: 'Delivery, federation and background failures' },
	{ id: 'queue', label: 'Queue', icon: 'server', hint: 'Jobs, retries and dead tasks' },
	{ id: 'settings', label: 'Instance', icon: 'settings', hint: 'Runtime, limits and configuration warnings' },
	{ id: 'announcements', label: 'Announcements', icon: 'bell', hint: 'Publish notices as a banner on the home page' },
	{ id: 'pages', label: 'Pages', icon: 'pen', hint: 'Rules, terms and other public pages readers can open' },
	{ id: 'invitations', label: 'Invitations', icon: 'mail', hint: 'Registration codes that bypass closed sign-up and approval' },
	{ id: 'audit', label: 'Audit log', icon: 'shield', hint: 'Every administrative change, fully traceable' },
];

const SECTION_IDS = new Set<string>(ADMIN_SECTIONS.map((section) => section.id));

export function isAdminSection(value: string): value is AdminSection {
	return SECTION_IDS.has(value);
}

export function adminSectionDefinition(section: AdminSection): AdminSectionDefinition {
	return ADMIN_SECTIONS.find((entry) => entry.id === section) ?? ADMIN_SECTIONS[0];
}

export type HealthStatus = 'ok' | 'warn' | 'error';

export interface HealthCheck {
	id: string;
	label: string;
	status: HealthStatus;
	detail: string;
}

export interface WorkerStatus {
	online: boolean;
	last_beat: string | null;
	updated_at: string | null;
	age_seconds: number | null;
}

/** A null count means the probe failed (unknown), never a silent zero. */
export type StatCount = number | null;

export interface QueueCounts {
	pending: StatCount;
	running: StatCount;
	dead: StatCount;
	total: StatCount;
	oldest_pending: string | null;
}

export interface ScheduledCounts {
	pending: StatCount;
	published: StatCount;
	failed: StatCount;
	cancelled: StatCount;
}

export interface AdminStats {
	accounts: {
		total: StatCount;
		active: StatCount;
		disabled: StatCount;
		admins: StatCount;
		admins_without_mfa: StatCount;
		new_7d: StatCount;
	};
	posts: {
		total: StatCount;
		public: StatCount;
		replies: StatCount;
		today: StatCount;
	};
	media: {
		attachments: StatCount;
		bytes: StatCount;
		blobs: number | null;
		blob_bytes: number | null;
		storage_driver: 'local' | 's3' | string;
	};
	federation: {
		remote_posts: StatCount;
		remote_actors: StatCount;
		followers: StatCount;
		following: StatCount;
		blocked_actors: StatCount;
		peer_domains: StatCount;
	};
	notifications: {
		total: StatCount;
		unread: StatCount;
	};
	queue: QueueCounts;
	reports: {
		open: StatCount;
		total: StatCount;
	};
	scheduled: ScheduledCounts;
	errors: {
		recent: StatCount;
		warnings: StatCount;
		failures: StatCount;
	};
}

export interface AdminUser {
	id: string;
	handle: string;
	email: string;
	pending_email: string | null;
	email_verified_at: string | null;
	role: 'admin' | 'user' | string;
	display_name: string | null;
	created_at: string;
	disabled_at: string | null;
	disabled_reason: 'verification' | 'invite_verification' | 'approval' | 'admin' | string | null;
	posts: number;
	followers: number;
	following: number;
}

export interface AdminUserPage {
	users: AdminUser[];
	total: number;
	page: number;
	per_page: number;
	pages: number;
}

export interface AdminRecentPost {
	id: string;
	author: string;
	author_name: string;
	content: string;
	visibility: string;
	reply: boolean;
	published_at: string;
}

export interface AuditEntry {
	id: string;
	actor_id: string;
	action: string;
	target_type: string | null;
	target_id: string | null;
	details: Record<string, unknown>;
	created_at: string;
}

export interface ChecklistItem {
	id: string;
	label: string;
	status: 'done' | 'todo' | 'warn' | string;
	hint: string;
	href: string;
}

export interface AdminOverview {
	generated_at: string;
	diagnostics?: {
		complete: boolean;
		failed_probes: string[];
	};
	stats: AdminStats;
	health: HealthCheck[];
	checklist: ChecklistItem[];
	worker: WorkerStatus;
	recent_users: AdminUser[];
	recent_posts: AdminRecentPost[];
	audit: AuditEntry[];
}

export type ReportCategory = 'spam' | 'abuse' | 'harassment' | 'misinformation' | 'other';
export type ReportState = 'open' | 'resolved' | 'dismissed';

export interface ReportTarget {
	type: 'post' | 'account' | string;
	id: string;
	exists: boolean;
	scope: 'local' | 'remote' | 'unknown' | string;
	author?: string;
	author_name?: string;
	content?: string | null;
	published_at?: string | null;
	href?: string | null;
	disabled?: boolean;
}

export interface AdminReport {
	id: string;
	reporter_id: string;
	reporter_name: string;
	reporter_handle: string;
	target_type: 'post' | 'account' | string;
	target_id: string;
	target: ReportTarget;
	category: ReportCategory | string;
	comment: string | null;
	state: ReportState | string;
	resolution_note: string | null;
	created_at: string;
	updated_at: string;
	resolved_at: string | null;
	resolved_by: string | null;
	assigned_to: string | null;
	assigned_at: string | null;
	assignee_name: string | null;
	assignee_handle: string | null;
	appeal_count: number;
}

export interface ReportList {
	reports: AdminReport[];
	counts: Record<ReportState, number>;
	state: string;
}

/**
 * The reporter-facing view of their own report: outcome and timestamps only.
 * The resolution note and moderator identity never leave the admin surface.
 */
export interface MyReport {
	id: string;
	target_type: 'post' | 'account' | string;
	target_id: string;
	category: ReportCategory | string;
	comment: string | null;
	state: ReportState | string;
	appeal_count: number;
	created_at: string;
	updated_at: string;
	resolved_at: string | null;
}

export type ModerationKind = 'silence_actor' | 'suspend_actor' | 'block_domain' | string;

export interface ModerationAction {
	id: string;
	kind: ModerationKind;
	target: string;
	report_id: string | null;
	moderator_id: string;
	note: string | null;
	public_comment: string | null;
	created_at: string;
	reversed_at: string | null;
	reversed_by: string | null;
	reversal_note: string | null;
}

export interface ModerationActionList {
	actions: ModerationAction[];
	active: number;
}

export interface DomainBlock {
	domain: string;
	digest: string;
	severity: string;
	comment: string;
}

export interface DomainImportVerdict {
	input: string;
	status: 'new' | 'duplicate' | 'already_blocked' | 'invalid' | string;
	domain: string | null;
	comment?: string | null;
}

export interface DomainImportResult {
	applied: boolean;
	counts: Record<string, number>;
	entries: DomainImportVerdict[];
	applied_count: number;
}

export interface DomainAllow {
	domain: string;
	note: string | null;
	created_by: string;
	created_at: string;
}

export interface DomainAllowList {
	domains: DomainAllow[];
	restricted: boolean;
}

export interface MediaBlockList {
	domains: DomainAllow[];
}

export interface BulkModerationVerdict {
	target: string;
	status: 'new' | 'duplicate' | 'invalid' | string;
	action_id: string | null;
}

export interface BulkModerationResult {
	applied: boolean;
	kind: string;
	counts: Record<string, number>;
	applied_count: number;
	entries: BulkModerationVerdict[];
}

export interface AdminJob {
	id: string;
	type: string;
	state: 'pending' | 'running' | 'dead' | string;
	attempts: number;
	available_at: string;
	reserved_at: string | null;
	dead_at: string | null;
	last_error: string | null;
	retryable: boolean;
	payload: Record<string, unknown>;
}

export interface JobList {
	jobs: AdminJob[];
	counts: QueueCounts;
	state: string;
	error_classes: Record<string, number>;
}

export interface PeerDomain {
	domain: string;
	posts: number;
	actors: number;
}

export interface FederationBlock {
	id: string;
	local_user_id: string;
	actor: string;
	domain: string;
	blocked_at: string;
}

export interface RecentRemotePost {
	id: string;
	author: string;
	actor: string;
	domain: string;
	content: string;
	published_at: string;
}

export interface FederationData {
	counts: {
		remote_posts: number;
		remote_actors: number;
		followers: number;
		following: number;
		blocks: number;
		peers: number;
	};
	peers: PeerDomain[];
	recent: RecentRemotePost[];
	blocks: FederationBlock[];
}

export interface CommunicationError {
	id: string;
	level: 'warning' | 'error' | 'critical' | 'alert' | 'emergency' | string;
	source: string | null;
	message: string;
	context: Record<string, unknown>;
	created_at: string;
}

export interface CommunicationData {
	errors: CommunicationError[];
	counts: {
		last_24h: number;
		warnings: number;
		failures: number;
		dead_jobs: number;
	};
	dead_jobs: AdminJob[];
}

export interface AdminInstance {
	instance: {
		name: string;
		url: string;
		description: string;
		contact: string;
		actor_domain: string;
	};
	versions: {
		application: string;
		core_reference?: string | null;
		php: string;
		database: string;
		environment: string;
	};
	features: Record<string, string | number | boolean>;
	limits: Record<string, string | number | boolean>;
	paths: Record<string, string>;
	worker: WorkerStatus;
	checks: Record<string, boolean>;
	warnings: string[];
}

export interface AdminSettingsData {
	core: {
		installed: string;
		reference?: string | null;
		channel: string;
		version: string;
		env_file: string;
		apply_command: string;
	};
	registrations: { enabled: boolean; approval: boolean };
	atproto: {
		publish: boolean;
		pds_enabled: boolean;
		pds_url: string;
		handle_domain: string;
		plc_url: string;
	};
	instance: { name: string; description: string; contact_email: string };
	moderation: { publish_domain_blocks: boolean };
	jetstream: string;
	restart_required: boolean;
}

export interface AdminSettingsPayload {
	registrations?: boolean;
	registration_approval?: boolean;
	core_channel?: string;
	core_version?: string;
	atproto_publish?: boolean;
	atproto_pds?: boolean;
	atproto_pds_url?: string;
	atproto_pds_handle_domain?: string;
	atproto_plc_url?: string;
	instance_name?: string;
	instance_description?: string;
	contact_email?: string;
	atproto_jetstream?: string;
	publish_domain_blocks?: boolean;
}

export interface CreateUserPayload {
	handle: string;
	email: string;
	password: string;
	role: 'admin' | 'moderator' | 'user';
	display_name?: string;
}

export interface ReportPayload {
	target_type: 'post' | 'account';
	target_id: string;
	category: string;
	comment?: string;
}

export interface PreflightCheck {
	id: string;
	group: 'local' | 'external';
	status: 'ok' | 'warn' | 'fail' | 'skip';
	summary: string;
	detail: string | null;
	remediation: string | null;
}

export interface PreflightReport {
	checks: PreflightCheck[];
	summary: { ok: number; warn: number; fail: number; skip: number };
}

export interface AdminInstancePage {
	slug: string;
	title: string;
	body: string;
	published: boolean;
	created_at: string;
	updated_at: string;
	updated_by: string;
}

export type InvitationState = 'active' | 'revoked' | 'expired' | 'exhausted' | string;

export interface AdminInvitation {
	id: string;
	code_prefix: string;
	max_uses: number;
	uses: number;
	expires_at: string | null;
	note: string | null;
	created_at: string;
	created_by: string;
	created_by_handle: string | null;
	revoked_at: string | null;
	state: InvitationState;
}

export interface CreateInvitationResult {
	invitation: AdminInvitation;
	code: string;
}

export interface AdminApi {
	overview(): Promise<AdminOverview>;
	preflight(external?: boolean): Promise<PreflightReport>;
	users(query?: string, page?: number, perPage?: number): Promise<AdminUserPage>;
	createUser(payload: CreateUserPayload): Promise<AdminUser>;
	updateUser(id: string, payload: { display_name?: string; role?: 'admin' | 'moderator' | 'user' }): Promise<AdminUser>;
	setUserDisabled(id: string, disabled: boolean): Promise<AdminUser>;
	resetPassword(id: string, password: string): Promise<number>;
	revokeSessions(id: string): Promise<number>;
	reports(state?: 'open' | 'resolved' | 'dismissed' | 'all'): Promise<ReportList>;
	resolveReport(id: string, state: 'resolved' | 'dismissed', note?: string): Promise<AdminReport>;
	assignReport(id: string, assignedTo: string | null): Promise<AdminReport>;
	reopenReport(id: string): Promise<AdminReport>;
	moderation(limit?: number): Promise<ModerationActionList>;
	applyModeration(payload: {
		kind: ModerationKind;
		target: string;
		note?: string | null;
		public_comment?: string | null;
	}): Promise<ModerationAction>;
	bulkModeration(payload: {
		kind: ModerationKind;
		targets: string[];
		note?: string | null;
		public_comment?: string | null;
		apply?: boolean;
	}): Promise<BulkModerationResult>;
	reverseModeration(id: string, note?: string | null): Promise<ModerationAction>;
	domainBlocks(): Promise<DomainBlock[]>;
	domainAllows(): Promise<DomainAllowList>;
	addDomainAllow(domain: string, note?: string | null): Promise<DomainAllow>;
	removeDomainAllow(domain: string): Promise<void>;
	mediaBlocks(): Promise<MediaBlockList>;
	addMediaBlock(domain: string, note?: string | null): Promise<DomainAllow>;
	removeMediaBlock(domain: string): Promise<void>;
	importDomainBlocks(
		entries: (string | { domain: string; comment?: string | null })[],
		apply?: boolean,
	): Promise<DomainImportResult>;
	importDomainBlockFile(
		content: string,
		format: 'lines' | 'csv' | 'json',
		apply?: boolean,
	): Promise<DomainImportResult>;
	deletePost(id: string): Promise<void>;
	jobs(state?: 'all' | 'pending' | 'running' | 'dead'): Promise<JobList>;
	retryJob(id: string): Promise<AdminJob>;
	deleteJob(id: string): Promise<void>;
	retryDeadJobs(): Promise<number>;
	purgeDeadJobs(): Promise<number>;
	runQueue(): Promise<number>;
	federation(): Promise<FederationData>;
	communications(limit?: number): Promise<CommunicationData>;
	instance(): Promise<AdminInstance>;
	settings(): Promise<AdminSettingsData>;
	updateSettings(payload: AdminSettingsPayload): Promise<AdminSettingsData>;
	instancePages(): Promise<AdminInstancePage[]>;
	saveInstancePage(slug: string, payload: { title: string; body: string; published: boolean }): Promise<AdminInstancePage>;
	deleteInstancePage(slug: string): Promise<void>;
	invitations(): Promise<AdminInvitation[]>;
	createInvitation(payload: { max_uses?: number; expires_in_days?: number | null; note?: string | null }): Promise<CreateInvitationResult>;
	revokeInvitation(id: string): Promise<void>;
	audit(limit?: number): Promise<AuditEntry[]>;
	createReport(payload: ReportPayload): Promise<AdminReport>;
	reportCategories(): Promise<{ categories: string[] }>;
	myReports(): Promise<{ reports: MyReport[] }>;
	appealReport(id: string, note?: string | null): Promise<MyReport>;
}

function isRecord(value: unknown): value is JsonRecord {
	return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function errorMessage(body: string, status: number): { code: string; message: string; fields: Record<string, string>; requestId: string | null } {
	try {
		const parsed: unknown = JSON.parse(body);
		if (isRecord(parsed) && isRecord(parsed.error)) {
			const fields: Record<string, string> = {};
			if (isRecord(parsed.error.fields)) {
				for (const [key, value] of Object.entries(parsed.error.fields)) {
					if (typeof value === 'string') {
						fields[key] = value;
					}
				}
			}

			return {
				code: typeof parsed.error.code === 'string' ? parsed.error.code : 'http_error',
				message: typeof parsed.error.message === 'string' && parsed.error.message !== ''
					? parsed.error.message
					: `The request failed (HTTP ${status}).`,
				fields,
				requestId: typeof parsed.error.request_id === 'string' && parsed.error.request_id !== ''
					? parsed.error.request_id
					: null,
			};
		}
	} catch {
		// The response is not JSON; the generic message below is enough.
	}

	return {
		code: 'http_error',
		message: `The request failed (HTTP ${status}).`,
		fields: {},
		requestId: null,
	};
}

/**
 * Client for the host-owned administration API.
 *
 * The admin surface is deliberately separate from the social client: these
 * routes need a session with the admin role, and mixing them into the timeline
 * client would make every page depend on privileges it does not have.
 */
export function createAdminApi(bridge: HostBridge): AdminApi {
	async function request<T>(
		method: UiMethod | 'PATCH' | 'PUT',
		path: string,
		query?: Record<string, string>,
		body?: unknown,
	): Promise<T> {
		const response = await bridge.request({ method: method as UiMethod, path, query, body });
		let parsed: unknown = undefined;

		if (response.body.trim() !== '') {
			try {
				parsed = JSON.parse(response.body);
			} catch {
				parsed = response.body;
			}
		}

		if (response.status < 200 || response.status >= 300) {
			if (response.status === 401) {
				notifySessionExpired();
			}
			const error = errorMessage(response.body, response.status);
			throw new ApiError(response.status, error.code, error.message, error.fields, error.requestId);
		}

		return parsed as T;
	}

	return {
		async overview(): Promise<AdminOverview> {
			return request<AdminOverview>('GET', '/api/v1/host/admin/overview');
		},

		async preflight(external = true): Promise<PreflightReport> {
			return request<PreflightReport>('GET', '/api/v1/host/admin/preflight', external ? undefined : { external: '0' });
		},

		async users(query = '', page = 1, perPage = 20): Promise<AdminUserPage> {
			return request<AdminUserPage>('GET', '/api/v1/host/admin/users', {
				query,
				page: String(page),
				per_page: String(perPage),
			});
		},

		async createUser(payload: CreateUserPayload): Promise<AdminUser> {
			const data = await request<{ user: AdminUser }>('POST', '/api/v1/host/admin/users', undefined, payload);

			return data.user;
		},

		async updateUser(id, payload): Promise<AdminUser> {
			const data = await request<{ user: AdminUser }>(
				'PATCH',
				`/api/v1/host/admin/users/${encodeURIComponent(id)}`,
				undefined,
				payload,
			);

			return data.user;
		},

		async setUserDisabled(id, disabled): Promise<AdminUser> {
			const data = await request<{ user: AdminUser }>(
				'POST',
				`/api/v1/host/admin/users/${encodeURIComponent(id)}/${disabled ? 'disable' : 'enable'}`,
			);

			return data.user;
		},

		async resetPassword(id, password): Promise<number> {
			const data = await request<{ revoked_sessions: number }>(
				'POST',
				`/api/v1/host/admin/users/${encodeURIComponent(id)}/password`,
				undefined,
				{ password },
			);

			return data.revoked_sessions;
		},

		async revokeSessions(id): Promise<number> {
			const data = await request<{ revoked_sessions: number }>(
				'POST',
				`/api/v1/host/admin/users/${encodeURIComponent(id)}/sessions`,
			);

			return data.revoked_sessions;
		},

		async reports(state = 'open'): Promise<ReportList> {
			return request<ReportList>('GET', '/api/v1/host/admin/reports', { state });
		},

		async resolveReport(id, state, note): Promise<AdminReport> {
			const data = await request<{ report: AdminReport }>(
				'POST',
				`/api/v1/host/admin/reports/${encodeURIComponent(id)}/resolve`,
				undefined,
				{ state, note: note ?? '' },
			);

			return data.report;
		},

		async assignReport(id, assignedTo): Promise<AdminReport> {
			const data = await request<{ report: AdminReport }>(
				'POST',
				`/api/v1/host/admin/reports/${encodeURIComponent(id)}/assign`,
				undefined,
				{ assigned_to: assignedTo },
			);

			return data.report;
		},

		async reopenReport(id): Promise<AdminReport> {
			const data = await request<{ report: AdminReport }>(
				'POST',
				`/api/v1/host/admin/reports/${encodeURIComponent(id)}/reopen`,
			);

			return data.report;
		},

		async moderation(limit = 100): Promise<ModerationActionList> {
			return request<ModerationActionList>('GET', '/api/v1/host/admin/moderation', {
				limit: String(limit),
			});
		},

		async applyModeration(payload): Promise<ModerationAction> {
			const data = await request<{ action: ModerationAction }>(
				'POST',
				'/api/v1/host/admin/moderation',
				undefined,
				payload,
			);

			return data.action;
		},

		async bulkModeration(payload): Promise<BulkModerationResult> {
			return request<BulkModerationResult>(
				'POST',
				'/api/v1/host/admin/moderation/bulk',
				undefined,
				payload,
			);
		},

		async reverseModeration(id, note = null): Promise<ModerationAction> {
			const data = await request<{ action: ModerationAction }>(
				'POST',
				`/api/v1/host/admin/moderation/${encodeURIComponent(id)}/reverse`,
				undefined,
				note === null ? {} : { note },
			);

			return data.action;
		},

		async domainBlocks(): Promise<DomainBlock[]> {
			const data = await request<{ blocks?: DomainBlock[] }>('GET', '/api/v1/host/admin/domain-blocks');

			return Array.isArray(data.blocks) ? data.blocks : [];
		},

		async domainAllows(): Promise<DomainAllowList> {
			const data = await request<DomainAllowList>('GET', '/api/v1/host/admin/domain-allows');

			return { domains: Array.isArray(data.domains) ? data.domains : [], restricted: data.restricted === true };
		},

		async addDomainAllow(domain, note = null): Promise<DomainAllow> {
			const data = await request<{ domain: DomainAllow }>(
				'POST',
				'/api/v1/host/admin/domain-allows',
				undefined,
				{ domain, note },
			);

			return data.domain;
		},

		async removeDomainAllow(domain): Promise<void> {
			await request<unknown>('DELETE', `/api/v1/host/admin/domain-allows/${encodeURIComponent(domain)}`);
		},

		async mediaBlocks(): Promise<MediaBlockList> {
			const data = await request<MediaBlockList>('GET', '/api/v1/host/admin/media-blocks');

			return { domains: Array.isArray(data.domains) ? data.domains : [] };
		},

		async addMediaBlock(domain, note = null): Promise<DomainAllow> {
			const data = await request<{ domain: DomainAllow }>(
				'POST',
				'/api/v1/host/admin/media-blocks',
				undefined,
				{ domain, note },
			);

			return data.domain;
		},

		async removeMediaBlock(domain): Promise<void> {
			await request<unknown>('DELETE', `/api/v1/host/admin/media-blocks/${encodeURIComponent(domain)}`);
		},

		async importDomainBlocks(entries, apply = false): Promise<DomainImportResult> {
			return request<DomainImportResult>(
				'POST',
				'/api/v1/host/admin/domain-blocks/import',
				undefined,
				{ entries, apply },
			);
		},

		async importDomainBlockFile(content, format, apply = false): Promise<DomainImportResult> {
			return request<DomainImportResult>(
				'POST',
				'/api/v1/host/admin/domain-blocks/import',
				undefined,
				{ content, format, apply },
			);
		},

		async deletePost(id): Promise<void> {
			await request<unknown>('DELETE', `/api/v1/host/admin/posts/${encodeURIComponent(id)}`);
		},

		async jobs(state = 'all'): Promise<JobList> {
			return request<JobList>('GET', '/api/v1/host/admin/jobs', { state });
		},

		async retryJob(id): Promise<AdminJob> {
			const data = await request<{ job: AdminJob }>(
				'POST',
				`/api/v1/host/admin/jobs/${encodeURIComponent(id)}/retry`,
			);

			return data.job;
		},

		async deleteJob(id): Promise<void> {
			await request<unknown>('DELETE', `/api/v1/host/admin/jobs/${encodeURIComponent(id)}`);
		},

		async retryDeadJobs(): Promise<number> {
			const data = await request<{ retried: number }>('POST', '/api/v1/host/admin/jobs/retry-dead');

			return data.retried;
		},

		async purgeDeadJobs(): Promise<number> {
			const data = await request<{ purged: number }>('POST', '/api/v1/host/admin/jobs/purge');

			return data.purged;
		},

		async runQueue(): Promise<number> {
			const data = await request<{ handled: number }>('POST', '/api/v1/host/admin/queue/run');

			return data.handled;
		},

		async federation(): Promise<FederationData> {
			return request<FederationData>('GET', '/api/v1/host/admin/federation');
		},

		async communications(limit = 100): Promise<CommunicationData> {
			return request<CommunicationData>('GET', '/api/v1/host/admin/communications', {
				limit: String(limit),
			});
		},

		async instance(): Promise<AdminInstance> {
			return request<AdminInstance>('GET', '/api/v1/host/admin/instance');
		},

		async settings(): Promise<AdminSettingsData> {
			return request<AdminSettingsData>('GET', '/api/v1/host/admin/settings');
		},

		async updateSettings(payload: AdminSettingsPayload): Promise<AdminSettingsData> {
			return request<AdminSettingsData>('POST', '/api/v1/host/admin/settings', undefined, payload);
		},

		async instancePages(): Promise<AdminInstancePage[]> {
			const data = await request<{ pages?: AdminInstancePage[] }>('GET', '/api/v1/host/admin/pages');

			return Array.isArray(data.pages) ? data.pages : [];
		},

		async saveInstancePage(slug, payload): Promise<AdminInstancePage> {
			const data = await request<{ page: AdminInstancePage }>(
				'PUT',
				`/api/v1/host/admin/pages/${encodeURIComponent(slug)}`,
				undefined,
				payload,
			);

			return data.page;
		},

		async deleteInstancePage(slug): Promise<void> {
			await request<unknown>('DELETE', `/api/v1/host/admin/pages/${encodeURIComponent(slug)}`);
		},

		async invitations(): Promise<AdminInvitation[]> {
			const data = await request<{ invitations?: AdminInvitation[] }>('GET', '/api/v1/host/admin/invitations');

			return Array.isArray(data.invitations) ? data.invitations : [];
		},

		async createInvitation(payload): Promise<CreateInvitationResult> {
			return request<CreateInvitationResult>(
				'POST',
				'/api/v1/host/admin/invitations',
				undefined,
				payload,
			);
		},

		async revokeInvitation(id): Promise<void> {
			await request<unknown>(
				'POST',
				`/api/v1/host/admin/invitations/${encodeURIComponent(id)}/revoke`,
			);
		},

		async audit(limit = 100): Promise<AuditEntry[]> {
			const data = await request<{ entries: AuditEntry[] }>('GET', '/api/v1/host/admin/audit', {
				limit: String(limit),
			});

			return Array.isArray(data.entries) ? data.entries : [];
		},

		async createReport(payload): Promise<AdminReport> {
			const data = await request<{ report: AdminReport }>('POST', '/api/v1/host/reports', undefined, payload);

			return data.report;
		},

		async reportCategories(): Promise<{ categories: string[] }> {
			return request<{ categories: string[] }>('GET', '/api/v1/host/reports/categories');
		},

		async myReports(): Promise<{ reports: MyReport[] }> {
			return request<{ reports: MyReport[] }>('GET', '/api/v1/host/reports/mine');
		},

		async appealReport(id, note = null): Promise<MyReport> {
			const data = await request<{ report: MyReport }>(
				'POST',
				`/api/v1/host/reports/${encodeURIComponent(id)}/appeal`,
				undefined,
				note === null ? {} : { note },
			);

			return data.report;
		},
	};
}

let currentAdminApi: AdminApi | null = null;

export function configureAdminApi(api: AdminApi): void {
	currentAdminApi = api;
}

export function getAdminApi(): AdminApi {
	if (currentAdminApi === null) {
		throw new Error('The Aloha administration API has not been configured yet.');
	}

	return currentAdminApi;
}

export const REPORT_CATEGORIES: { id: ReportCategory; label: string; hint: string }[] = [
	{ id: 'spam', label: 'Spam or advertising', hint: 'Unsolicited advertising, repetition or bots.' },
	{ id: 'abuse', label: 'Abuse', hint: 'Insults, threats or discriminatory content.' },
	{ id: 'harassment', label: 'Harassment', hint: 'Targeted stalking, public shaming or intimidation.' },
	{ id: 'misinformation', label: 'Misinformation', hint: 'Demonstrably false or misleading claims.' },
	{ id: 'other', label: 'Other', hint: 'Another reason you describe below.' },
];

export function adminSectionLabel(section: AdminSection): string {
	const key = `adminsec.${section}.label`;
	const translated = t(key);
	return translated === key
		? (adminSectionDefinition(section).label ?? section)
		: translated;
}

export function adminSectionHint(section: AdminSection): string {
	const key = `adminsec.${section}.hint`;
	const translated = t(key);
	return translated === key
		? (adminSectionDefinition(section).hint ?? '')
		: translated;
}

export function reportCategoryLabel(category: string): string {
	const key = `report.cat.${category}.label`;
	const translated = t(key);
	if (translated !== key) {
		return translated;
	}
	const known = REPORT_CATEGORIES.find((entry) => entry.id === category);
	if (known !== undefined) {
		return known.label;
	}

	// Operator-configured categories have no translation; show a readable slug.
	return category.replace(/[-_]+/g, ' ').replace(/\b\w/g, (char) => char.toUpperCase());
}

export function reportCategoryHint(category: string): string {
	const key = `report.cat.${category}.hint`;
	const translated = t(key);
	if (translated !== key) {
		return translated;
	}

	return REPORT_CATEGORIES.find((entry) => entry.id === category)?.hint ?? '';
}

export function reportStateLabel(state: string): string {
	const key = `report.state.${state}`;
	const translated = t(key);
	return translated === key ? state : translated;
}

export function bytesLabel(bytes: number): string {
	if (bytes < 1024) {
		return `${bytes} B`;
	}
	if (bytes < 1024 * 1024) {
		return `${(bytes / 1024).toFixed(1)} KiB`;
	}
	if (bytes < 1024 * 1024 * 1024) {
		return `${(bytes / (1024 * 1024)).toFixed(1)} MiB`;
	}

	return `${(bytes / (1024 * 1024 * 1024)).toFixed(2)} GiB`;
}
