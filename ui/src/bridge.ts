/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Attachment, HostBridge, UiRequest, UiResponse, UiUser } from '@alohasocial/ui';

// Guarded so unit tests (Node, no DOM) can import modules that reference
// the bridge (api.ts/admin.ts) without crashing at collect time.
const mount = typeof document === 'undefined' ? null : document.getElementById('aloha-social');

const handle = mount?.dataset.user ?? '';
const displayName = mount?.dataset.displayName ?? '';
const csrf = mount?.dataset.csrf ?? '';
const instance = mount?.dataset.instance ?? 'Aloha Social';
const isAdmin = mount?.dataset.isAdmin === '1';
const isModerator = mount?.dataset.isModerator === '1';
const atproto = mount?.dataset.atproto === '1';
const media = mount?.dataset.media === '1';
const locale = mount?.dataset.locale ?? '';

/**
 * Mutable session snapshot. The data attributes are read once at load, but
 * the session can expire or be revoked afterwards; API clients clear this
 * via {@see clearBridgeSession} when the server answers 401, instead of
 * the shell continuing to render (and offer mutations) as signed-in.
 */
let sessionSignedIn = handle !== '';
let sessionAdmin = isAdmin;
let sessionModerator = isModerator;

export const SESSION_EXPIRED_EVENT = 'aloha:session-expired';

/** Broadcasts that the server rejected the session cookie (401). */
export function notifySessionExpired(): void {
	if (typeof window !== 'undefined' && sessionSignedIn) {
		window.dispatchEvent(new CustomEvent(SESSION_EXPIRED_EVENT));
	}
}

/** Drops the snapshot identity after a confirmed 401. */
export function clearBridgeSession(): void {
	sessionSignedIn = false;
	sessionAdmin = false;
	sessionModerator = false;
}

function apiUrl(path: string, query?: Record<string, string>): string {
	const url = new URL(path, window.location.origin);

	for (const [key, value] of Object.entries(query ?? {})) {
		url.searchParams.set(key, value);
	}

	return url.toString();
}

/**
 * The standalone host owns its session cookie and its CSRF header. The shared
 * components only ever see core paths and the raw response.
 */
export interface AlohaHostBridge extends HostBridge {
	uploadMedia(file: File, altText: string): Promise<Attachment>;
}

export const bridge: AlohaHostBridge = {
	// The shared UI validates this field; the host's `request()` already
	// receives absolute core paths, so the value only declares the prefix.
	apiBase: '/api/v1',

	async currentUser(): Promise<UiUser | null> {
		if (!sessionSignedIn) {
			return null;
		}

		return {
			id: handle,
			handle,
			displayName: displayName === '' ? undefined : displayName,
		};
	},

	async request({ method, path, query, body }: UiRequest): Promise<UiResponse> {
		const headers: Record<string, string> = { Accept: 'application/json' };

		if (body !== undefined) {
			headers['Content-Type'] = 'application/json';
		}

		if (csrf !== '') {
			headers['X-CSRF-Token'] = csrf;
		}

		const response = await fetch(apiUrl(path, query), {
			method,
			headers,
			credentials: 'same-origin',
			body: body === undefined ? undefined : JSON.stringify(body),
		});

		return {
			status: response.status,
			headers: Object.fromEntries(response.headers.entries()),
			body: await response.text(),
		};
	},

	loginUrl(returnTo: string): string {
		return `/login?return_to=${encodeURIComponent(returnTo)}`;
	},

	async logout(): Promise<void> {
		try {
			await fetch('/logout', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/x-www-form-urlencoded',
					'X-CSRF-Token': csrf,
				},
				credentials: 'same-origin',
				body: new URLSearchParams({ _csrf: csrf }).toString(),
			});
		} finally {
			// Always leave the signed-in shell, even when the logout request
			// itself failed (offline/server error): staying put kept offering
			// a session the server may already have dropped.
			clearBridgeSession();
			window.location.assign('/login');
		}
	},

	navigate(path: string): void {
		window.location.assign(path);
	},

	capabilities() {
		return { media: sessionSignedIn && media, atproto: sessionSignedIn && atproto };
	},

	async uploadMedia(file: File, altText: string): Promise<Attachment> {
		const body = new FormData();
		body.append('file', file);
		if (altText !== '') {
			body.append('alt_text', altText);
		}

		const headers: Record<string, string> = { Accept: 'application/json' };
		if (csrf !== '') {
			headers['X-CSRF-Token'] = csrf;
		}

		const response = await fetch('/api/v1/media', {
			method: 'POST',
			headers,
			credentials: 'same-origin',
			body,
		});

		const text = await response.text();
		const payload = text.trim() === '' ? null : JSON.parse(text) as { attachment?: Attachment; error?: { message?: string } };

		if (!response.ok || payload?.attachment === undefined) {
			throw new Error(payload?.error?.message ?? 'The file could not be uploaded.');
		}

		return payload.attachment;
	},
};

export const instanceName = instance;
export const currentHandle = handle;
export const signedIn = handle !== '';
export const adminSession = isAdmin;
export const moderatorSession = isModerator;
export const initialLocale = locale;
