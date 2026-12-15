/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { HostBridge, UiResponse } from '@alohasocial/ui';
import { ApiError, createApi, normalizeMastodonStatus } from './api';
import { markOnline, offline } from './connectivity';

describe('normalizeMastodonStatus', () => {
	it('decodes a doubly escaped remote status before turning it into text', () => {
		const status = normalizeMastodonStatus({
			id: 'https://remote.example/users/eve/statuses/1',
			created_at: '2026-11-26T22:49:29.000Z',
			content: '<p>&lt;p&gt;Remote &lt;script&gt;window.__remote_xss=1&lt;/script&gt; '
				+ '&lt;strong&gt;bold&lt;/strong&gt;&lt;/p&gt;</p>',
			account: {
				id: 'https://remote.example/users/eve',
				username: 'eve',
				acct: 'eve@remote.example',
			},
		});

		expect(status?.content).toBe('Remote window.__remote_xss=1 bold');
		expect(status?.content).not.toContain('<p>');
		expect(status?.content).not.toContain('&lt;');
	});
});

describe('request retry', () => {
	afterEach(() => {
		vi.useRealTimers();
	});

	function scriptedBridge(script: (UiResponse | Error)[]): { bridge: HostBridge; calls: () => number } {
		let calls = 0;
		const bridge = {
			apiBase: '/api/v1',
			currentUser: async () => null,
			request: async (): Promise<UiResponse> => {
				calls += 1;
				const next = script[Math.min(calls - 1, script.length - 1)];
				if (next instanceof Error) {
					throw next;
				}
				return next;
			},
			loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
			logout: async () => {},
			navigate: () => {},
			capabilities: () => ({ media: false, atproto: false }),
		} as unknown as HostBridge;

		return { bridge, calls: () => calls };
	}

	function json(status: number, body: unknown, headers: Record<string, string> = {}): UiResponse {
		return { status, headers, body: JSON.stringify(body) };
	}

	it('retries a rate-limited read and then succeeds', async () => {
		vi.useFakeTimers();
		const { bridge, calls } = scriptedBridge([
			json(429, { error: { code: 'rate_limited', message: 'slow down' } }, { 'retry-after': '1' }),
			json(200, { profiles: { alice: 'Alice' } }),
		]);
		const api = createApi(bridge, async () => {
			throw new Error('unused');
		});

		const pending = api.hostProfiles(['alice']);
		await vi.advanceTimersByTimeAsync(6_000);
		expect(await pending).toEqual({ alice: 'Alice' });
		expect(calls()).toBe(2);
	});

	it('gives up after three attempts on a persistent server error', async () => {
		vi.useFakeTimers();
		const { bridge, calls } = scriptedBridge([
			json(503, { error: { code: 'unavailable', message: 'down' } }),
		]);
		const api = createApi(bridge, async () => {
			throw new Error('unused');
		});

		const pending = api.hostProfiles(['alice']);
		const assertion = expect(pending).rejects.toMatchObject({ status: 503 });
		await vi.advanceTimersByTimeAsync(10_000);
		await assertion;
		expect(calls()).toBe(3);
	});

	it('retries a dropped connection for reads but not for mutations', async () => {
		vi.useFakeTimers();
		const dropped = scriptedBridge([new Error('network down'), json(200, { profiles: {} })]);
		const readApi = createApi(dropped.bridge, async () => {
			throw new Error('unused');
		});

		const pending = readApi.hostProfiles(['alice']);
		await vi.advanceTimersByTimeAsync(6_000);
		await pending;
		expect(dropped.calls()).toBe(2);

		const failing = scriptedBridge([json(500, { error: { code: 'error', message: 'boom' } })]);
		const writeApi = createApi(failing.bridge, async () => {
			throw new Error('unused');
		});
		const write = writeApi.likePost('post-1');
		const rejected = expect(write).rejects.toMatchObject({ status: 500 });
		await vi.advanceTimersByTimeAsync(6_000);
		await rejected;
		expect(failing.calls()).toBe(1);
	});

	it('carries the server request id and classifies the transport kind', async () => {
		const { bridge } = scriptedBridge([
			json(500, { error: { code: 'boom', message: 'nope', request_id: 'req_test123' } }),
		]);
		const api = createApi(bridge, async () => {
			throw new Error('unused');
		});

		const failure = await api.likePost('post-1').then(
			() => null,
			(error: unknown) => error,
		);
		expect(failure).toBeInstanceOf(ApiError);
		const error = failure as ApiError;
		expect(error.requestId).toBe('req_test123');
		expect(error.kind).toBe('http');
	});
});

describe('homeTimelinePage boost preference', () => {
	function captureBridge(): { bridge: HostBridge; queries: Record<string, string>[] } {
		const queries: Record<string, string>[] = [];
		const bridge = {
			apiBase: '/api/v1',
			currentUser: async () => null,
			request: async (req: { query?: Record<string, string> }): Promise<UiResponse> => {
				queries.push(req.query ?? {});
				return { status: 200, headers: {}, body: JSON.stringify({ posts: [], has_more: false }) };
			},
			loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
			logout: async () => {},
			navigate: () => {},
			capabilities: () => ({ media: false, atproto: false }),
		} as unknown as HostBridge;

		return { bridge, queries };
	}

	it('sends hide_boosts and hide_replies only when the account changed them', async () => {
		const { bridge, queries } = captureBridge();
		const api = createApi(bridge, async () => {
			throw new Error('unused');
		});

		await api.homeTimelinePage(20, null, null, false);
		expect(queries[0]).not.toHaveProperty('hide_boosts');
		expect(queries[0]).not.toHaveProperty('hide_replies');

		await api.homeTimelinePage(20, null, null, true);
		expect(queries[1]?.hide_boosts).toBe('true');

		await api.homeTimelinePage(20, null, null, false, true);
		expect(queries[2]?.hide_replies).toBe('false');
	});
});

describe('scheduled posts', () => {
	function scheduledBridge(captured: { body?: unknown }) {
		const bridge = {
			apiBase: '/api/v1',
			currentUser: async () => null,
			request: async (input: { method: string; path: string; body?: unknown }): Promise<UiResponse> => {
				captured.body = input.body;
				return {
					status: 200,
					headers: {},
					body: JSON.stringify({
						scheduled_post: {
							id: 'sp-1',
							author_id: 'acct-alice',
							content: 'Hello poll',
							content_warning: null,
							visibility: 'public',
							attachment_ids: [],
							recipient_ids: [],
							in_reply_to_id: null,
							scheduled_at: '2026-12-01T10:00:00Z',
							language: null,
							poll: {
								options: ['Yes', 'No'],
								multiple: false,
								hide_totals: true,
								expires_in: 86400,
								expires_at: null,
							},
							created_at: '2026-11-28T10:00:00Z',
							state: 'scheduled',
							published_at: null,
							failure_reason: null,
						},
					}),
				};
			},
			loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
			logout: async () => {},
			navigate: () => {},
			capabilities: () => ({ media: false, atproto: false }),
		} as unknown as HostBridge;

		return bridge;
	}

	it('sends the full edit patch and normalizes the poll', async () => {
		const captured: { body?: unknown } = {};
		const api = createApi(scheduledBridge(captured), async () => {
			throw new Error('unused');
		});

		const updated = await api.updateScheduledPost('sp-1', {
			content: 'Hello poll',
			content_warning: 'nsfw',
			scheduled_at: '2026-12-01T10:00:00Z',
			poll: {
				options: ['Yes', 'No'],
				multiple: false,
				hide_totals: true,
				expires_in: 86400,
				expires_at: null,
			},
		});

		expect(captured.body).toEqual({
			content: 'Hello poll',
			content_warning: 'nsfw',
			scheduled_at: '2026-12-01T10:00:00Z',
			poll: {
				options: ['Yes', 'No'],
				multiple: false,
				hide_totals: true,
				expires_in: 86400,
				expires_at: null,
			},
		});
		expect(updated.poll).toEqual({
			options: ['Yes', 'No'],
			multiple: false,
			hide_totals: true,
			expires_in: 86400,
			expires_at: null,
		});
	});
});

describe('postDelivery', () => {
	function deliveryBridge(body: unknown) {
		return {
			apiBase: '/api/v1',
			currentUser: async () => null,
			request: async (): Promise<UiResponse> => ({
				status: 200,
				headers: {},
				body: JSON.stringify(body),
			}),
			loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
			logout: async () => {},
			navigate: () => {},
			capabilities: () => ({ media: false, atproto: false }),
		} as unknown as HostBridge;
	}

	it('normalizes counts and per-instance rows', async () => {
		const api = createApi(deliveryBridge({
			delivery: {
				delivered: 3,
				sending: 1,
				waiting: 2,
				failing: 0,
				abandoned: 1,
				total: 7,
				instances: [
					{ host: 'peer.example', state: 'failing', tries: 4, last: '2026-11-28 10:00:00' },
					{ host: 'broken', state: 42 },
				],
			},
		}), async () => {
			throw new Error('unused');
		});

		const delivery = await api.postDelivery('post-1');
		expect(delivery).not.toBeNull();
		expect(delivery?.delivered).toBe(3);
		expect(delivery?.total).toBe(7);
		expect(delivery?.instances).toEqual([
			{ host: 'peer.example', state: 'failing', tries: 4, last: '2026-11-28 10:00:00' },
		]);
	});

	it('returns null when the payload has no delivery object', async () => {
		const api = createApi(deliveryBridge({ ok: true }), async () => {
			throw new Error('unused');
		});

		expect(await api.postDelivery('post-1')).toBeNull();
	});
});

describe('network failures', () => {
	it('reports a dropped connection as a friendly error and flags offline', async () => {
		const { bridge } = (() => {
			const script: (UiResponse | Error)[] = [new Error('network down')];
			let calls = 0;
			const b = {
				apiBase: '/api/v1',
				currentUser: async () => null,
				request: async (): Promise<UiResponse> => {
					calls += 1;
					const next = script[Math.min(calls - 1, script.length - 1)];
					if (next instanceof Error) {
						throw next;
					}
					return next;
				},
				loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
				logout: async () => {},
				navigate: () => {},
				capabilities: () => ({ media: false, atproto: false }),
			} as unknown as HostBridge;
			return { bridge: b };
		})();
		const api = createApi(bridge, async () => {
			throw new Error('unused');
		});

		await expect(api.likePost('post-1')).rejects.toMatchObject({
			status: 0,
			code: 'network_error',
		});
		expect(offline.value).toBe(true);
		markOnline();
	});
});

describe('blueskyAccount', () => {
	function blueskyBridge(account: unknown): HostBridge {
		return {
			apiBase: '/api/v1',
			currentUser: async () => null,
			request: async (): Promise<UiResponse> => ({
				status: 200,
				headers: {},
				body: JSON.stringify({ account, publish_enabled: true }),
			}),
			loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
			logout: async () => {},
			navigate: () => {},
			capabilities: () => ({ media: false, atproto: false }),
		} as unknown as HostBridge;
	}

	it('preserves the auth method so the UI can distinguish app passwords from OAuth', async () => {
		const api = createApi(blueskyBridge({
			connected: true,
			handle: 'alice.bsky.social',
			auth_method: 'app_password',
		}), async () => {
			throw new Error('unused');
		});

		const data = await api.blueskyAccount();
		expect(data.account.auth_method).toBe('app_password');
	});

	it('drops an unrecognized auth method instead of passing it through', async () => {
		const api = createApi(blueskyBridge({
			connected: true,
			handle: 'alice.bsky.social',
			auth_method: 'carrier_pigeon',
		}), async () => {
			throw new Error('unused');
		});

		const data = await api.blueskyAccount();
		expect(data.account.auth_method).toBeUndefined();
	});
});

describe('bluesky diagnostics and publication retry', () => {
	it('normalizes the session and PDS server checks with their summary', async () => {
		let seenPath = '';
		const bridge = {
			apiBase: '/api/v1',
			currentUser: async () => null,
			request: async (input: { path: string }): Promise<UiResponse> => {
				seenPath = input.path;
				return {
					status: 200,
					headers: {},
					body: JSON.stringify({
						diagnostics: {
							connected: true,
							did: 'did:plc:alice123',
							handle: 'alice.bsky.social',
							auth_method: 'oauth',
							checked_at: '2026-12-15T18:00:00Z',
							access_expires_at: '2026-12-15T19:00:00Z',
							healthy: false,
							checks: {
								handle: { ok: true, detail: 'ok' },
								pds: { ok: true, detail: 'ok' },
								session: { ok: true, detail: 'expired but refreshable', auth_method: 'oauth', refreshable: true },
								pds_server: { ok: false, code: 'bluesky_pds_unreachable', detail: 'HTTP 503', server_did: null },
							},
							summary: { ok: 3, failed: 1, total: 4, failed_checks: ['pds_server'] },
						},
					}),
				};
			},
			loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
			logout: async () => {},
			navigate: () => {},
			capabilities: () => ({ media: false, atproto: false }),
		} as unknown as HostBridge;
		const api = createApi(bridge, async () => {
			throw new Error('unused');
		});

		const diagnostics = await api.blueskyDiagnostics();
		expect(seenPath).toBe('/api/v1/host/bluesky/diagnostics');
		expect(diagnostics.checked_at).toBe('2026-12-15T18:00:00Z');
		expect(diagnostics.checks?.session?.refreshable).toBe(true);
		expect(diagnostics.checks?.pds_server?.code).toBe('bluesky_pds_unreachable');
		expect(diagnostics.summary?.failed_checks).toEqual(['pds_server']);
	});

	it('posts the retry request and keeps the job details', async () => {
		let seenMethod = '';
		let seenPath = '';
		let seenBody: unknown = null;
		const bridge = {
			apiBase: '/api/v1',
			currentUser: async () => null,
			request: async (input: { method?: string; path: string; body?: unknown }): Promise<UiResponse> => {
				seenMethod = input.method ?? '';
				seenPath = input.path;
				seenBody = input.body ?? null;
				return {
					status: 200,
					headers: {},
					body: JSON.stringify({
						state: 'pending',
						publication: null,
						attempts: 0,
						retryable: false,
						job_id: 'job-1',
						last_error: 'Rate limited by PDS',
						next_attempt_at: '2026-12-15T18:05:00Z',
						dead_at: null,
					}),
				};
			},
			loginUrl: (returnTo: string) => `/login?next=${encodeURIComponent(returnTo)}`,
			logout: async () => {},
			navigate: () => {},
			capabilities: () => ({ media: false, atproto: false }),
		} as unknown as HostBridge;
		const api = createApi(bridge, async () => {
			throw new Error('unused');
		});

		const delivery = await api.retryAtprotoPublication('post-1', 'did:plc:alice123');
		expect(seenMethod).toBe('POST');
		expect(seenPath).toBe('/api/v1/host/bluesky/publication-status/retry');
		expect(seenBody).toEqual({ post_id: 'post-1', account_did: 'did:plc:alice123' });
		expect(delivery.state).toBe('pending');
		expect(delivery.job_id).toBe('job-1');
		expect(delivery.last_error).toBe('Rate limited by PDS');
		expect(delivery.next_attempt_at).toBe('2026-12-15T18:05:00Z');
		expect(delivery.dead_at).toBeNull();
	});
});

describe('loadErrorMessage', () => {
	it('gives network failures offline-specific copy', async () => {
		const { loadErrorMessage } = await import('./api');
		const error = new ApiError(0, 'network_error', 'Failed to fetch');
		expect(loadErrorMessage(error, 'fallback')).toBe('No connection — check your network and try again.');
	});

	it('appends the request id to server errors', async () => {
		const { loadErrorMessage } = await import('./api');
		const error = new ApiError(500, 'http_error', 'Server error', {}, 'req_abc123');
		expect(loadErrorMessage(error, 'fallback')).toBe('Server error (ref req_abc123)');
	});

	it('uses the fallback for non-error throws', async () => {
		const { loadErrorMessage } = await import('./api');
		expect(loadErrorMessage('boom', 'fallback')).toBe('fallback');
		expect(loadErrorMessage(new Error(''), 'fallback')).toBe('fallback');
	});
});
