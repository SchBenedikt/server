import { expect, test, type Page } from '@playwright/test';

/**
 * Release-gate journey (#198): the essential signed-in user journeys run as
 * one deterministic pass against the disposable instance that
 * bin/e2e-serve.php boots. Every wait polls real server state (API reads,
 * notification rows, queue counters) — never a fixed sleep.
 *
 * Post authorship is split across fixture accounts on purpose: the core
 * rate-limits post creation per account, and the whole suite shares these
 * three logins, so the journey keeps alice at zero posts and lets admin
 * author while bob engages.
 *
 * Cross-instance remote Like/Reply/Boost against a second local host is
 * covered by bin/federation-smoke.php (composer smoke:federation); the
 * pinned real-Mastodon-peer leg is documented as a gap in
 * docs/release-gate.md.
 */

const PASSWORD = 'e2e-smoke-password';

// Smallest valid PNG; the media service verifies the real mime type.
const PIXEL_PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
	'base64',
);

interface Json {
	[key: string]: unknown;
}

async function signIn(page: Page, handle: string): Promise<string> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
	return page.evaluate(() =>
		document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
	);
}

async function api(
	page: Page,
	csrf: string,
	method: string,
	path: string,
	data?: unknown,
): Promise<{ status: number; body: Json }> {
	const response = await page.request.fetch(path, {
		method,
		headers: {
			'X-CSRF-Token': csrf,
			...(data === undefined ? {} : { 'Content-Type': 'application/json' }),
		},
		data: data === undefined ? undefined : JSON.stringify(data),
	});
	let body: Json = {};
	try {
		body = (await response.json()) as Json;
	} catch {
		// 204s and empty bodies carry no JSON.
	}
	return { status: response.status(), body };
}

/** Poll an API read until the picker returns truthy — bounded, state-driven. */
async function waitForState<T>(
	read: () => Promise<T | null | false | undefined>,
	timeoutMs = 30_000,
): Promise<T> {
	let last: unknown;
	await expect
		.poll(async () => {
			last = await read();
			return last;
		}, { timeout: timeoutMs, intervals: [250, 500, 1_000, 2_000] })
		.toBeTruthy();
	return last as T;
}

test.describe('release gate: essential journeys (#198)', () => {
	test('member journey: login, profile, post, media, follow, discover, engage, delete, settings, logout', async ({ browser }) => {
		const adminCtx = await browser.newContext();
		const aliceCtx = await browser.newContext();
		const bobCtx = await browser.newContext();
		const admin = await adminCtx.newPage();
		const alice = await aliceCtx.newPage();
		const bob = await bobCtx.newPage();
		const marker = `gate-${Date.now().toString(36)}`;

		try {
			// --- Login through the real form, then the app shell mounts. ---
			const adminCsrf = await signIn(admin, 'admin');
			expect(adminCsrf).not.toBe('');
			const aliceCsrf = await signIn(alice, 'alice');
			expect(aliceCsrf).not.toBe('');
			const bobCsrf = await signIn(bob, 'bob');
			expect(bobCsrf).not.toBe('');

			// --- Profile edit persists and reads back (alice's own profile). ---
			const displayName = `Alice Gate ${marker}`;
			const profile = await api(alice, aliceCsrf, 'PATCH', '/api/v1/host/profile', {
				display_name: displayName,
			});
			expect(profile.status, 'profile update accepted').toBe(200);
			// Display names are served by the host profiles index, not the
			// minimal core account document.
			const names = await api(alice, aliceCsrf, 'GET', '/api/v1/host/profiles?ids=alice');
			expect(names.status).toBe(200);
			expect(JSON.stringify(names.body)).toContain(displayName);

			// --- Local post published through the composer UI (as admin). ---
			await admin.locator('.a-sidebar__compose').click();
			const composer = admin.locator('dialog.a-composer');
			await expect(composer).toBeVisible({ timeout: 10_000 });
			await composer.locator('textarea').fill(`${marker} composer post`);
			await composer.locator('button[type="submit"]').click();
			await expect(composer).toBeHidden({ timeout: 15_000 });

			const posts = await api(admin, adminCsrf, 'GET', '/api/v1/accounts/admin/statuses?limit=10');
			expect(posts.status).toBe(200);
			const composerPost = ((posts.body.posts ?? []) as Json[]).find((p) =>
				String(p.content ?? '').includes(marker),
			);
			expect(composerPost, 'composer post is listed on the profile').toBeTruthy();
			const composerPostId = String(composerPost!.id ?? composerPost!.uri ?? '');
			expect(composerPostId).not.toBe('');

			// --- Media upload attached to a second post (as admin). ---
			const upload = await admin.request.post('/api/v1/media', {
				headers: { 'X-CSRF-Token': adminCsrf },
				multipart: {
					file: { name: 'pixel.png', mimeType: 'image/png', buffer: PIXEL_PNG },
					alt_text: 'Gate fixture pixel',
				},
			});
			expect(upload.ok(), 'media upload succeeds').toBeTruthy();
			const { attachment } = (await upload.json()) as { attachment?: { id: string } };
			expect(attachment?.id).toBeTruthy();

			const mediaPost = await api(admin, adminCsrf, 'POST', '/api/v1/posts', {
				content: `${marker} media post`,
				visibility: 'public',
				attachment_ids: [attachment!.id],
			});
			expect(mediaPost.status, 'post with attachment created').toBe(201);
			const mediaPostId = String((mediaPost.body.post as Json | undefined)?.id ?? '');
			expect(mediaPostId).not.toBe('');

			// Encoded URI path: the id round-trips through percent-encoding.
			const encodedRead = await api(
				admin, adminCsrf, 'GET',
				`/api/v1/posts/${encodeURIComponent(mediaPostId)}`,
			);
			expect(encodedRead.status, 'post readable via encoded id').toBe(200);

			// --- Bob follows alice; alice's notification row appears. ---
			const follow = await api(bob, bobCsrf, 'POST', '/api/v1/accounts/alice/follow', {});
			expect(follow.status, 'follow accepted').toBeLessThan(300);

			const notificationTypes = async (page: Page, csrf: string): Promise<string[]> => {
				const res = await api(page, csrf, 'GET', '/api/v1/notifications?limit=50');
				if (res.status !== 200) {
					return [];
				}
				return ((res.body.notifications ?? []) as Json[]).map((n) => String(n.type));
			};
			await waitForState(async () => {
				const types = await notificationTypes(alice, aliceCsrf);
				return types.includes('follow') ? types : null;
			});

			// --- Bob engages the composer post: like, boost, reply. ---
			const like = await api(bob, bobCsrf, 'POST', `/api/v1/posts/${encodeURIComponent(composerPostId)}/like`, {});
			expect(like.status, 'like accepted').toBeLessThan(300);
			const boost = await api(bob, bobCsrf, 'POST', `/api/v1/posts/${encodeURIComponent(composerPostId)}/boost`, {});
			expect(boost.status, 'boost accepted').toBeLessThan(300);
			const reply = await api(bob, bobCsrf, 'POST', '/api/v1/posts', {
				content: `${marker} reply`,
				visibility: 'public',
				in_reply_to_id: composerPostId,
			});
			expect(reply.status, 'reply created').toBe(201);

			// Notifications are the visible peer state: poll the author's feed
			// until the local fan-out has recorded every interaction type.
			await waitForState(async () => {
				const types = await notificationTypes(admin, adminCsrf);
				const needed = ['favourite', 'reblog', 'mention'];
				return needed.every((t) => types.includes(t)) ? types : null;
			});

			// --- Discovery: local search finds the account and the post. ---
			const accountSearch = await api(alice, aliceCsrf, 'GET', '/api/v1/search?q=admin&type=accounts');
			expect(accountSearch.status, 'account search answers').toBe(200);
			expect(JSON.stringify(accountSearch.body)).toContain('admin');
			const postSearch = await api(
				alice, aliceCsrf, 'GET',
				`/api/v1/search?q=${encodeURIComponent(marker)}&type=statuses`,
			);
			expect(postSearch.status, 'post search answers').toBe(200);
			expect(JSON.stringify(postSearch.body)).toContain(marker);

			// --- Settings: a preference write persists across reads. ---
			const prefsWrite = await api(alice, aliceCsrf, 'PATCH', '/api/v1/host/preferences', {
				show_replies: true,
			});
			expect(prefsWrite.status, 'preferences update accepted').toBe(200);
			const prefsRead = await api(alice, aliceCsrf, 'GET', '/api/v1/host/preferences');
			expect(prefsRead.status).toBe(200);
			expect((prefsRead.body.preferences as Json | undefined)?.show_replies).toBe(true);

			// --- Delete: both posts leave the author's profile. ---
			for (const id of [composerPostId, mediaPostId]) {
				const del = await api(admin, adminCsrf, 'DELETE', `/api/v1/posts/${encodeURIComponent(id)}`);
				expect([200, 204], `post ${id} deleted`).toContain(del.status);
			}
			const afterDelete = await api(admin, adminCsrf, 'GET', '/api/v1/accounts/admin/statuses?limit=50');
			const remaining = JSON.stringify(afterDelete.body);
			expect(remaining).not.toContain(`${marker} composer post`);
			expect(remaining).not.toContain(`${marker} media post`);

			// --- Logout: alice's session dies and API access is refused. ---
			const logout = await alice.request.post('/logout', {
				headers: { 'X-CSRF-Token': aliceCsrf },
			});
			expect(logout.ok(), 'logout succeeds').toBeTruthy();
			const afterLogout = await alice.request.get('/api/v1/timelines/home');
			expect([401, 403]).toContain(afterLogout.status());
		} finally {
			await adminCtx.close();
			await aliceCtx.close();
			await bobCtx.close();
		}
	});

	test('readiness probe reports a drained queue with no dead jobs', async ({ page }) => {
		// The disposable instance runs a real worker next to the web server;
		// poll the public readiness probe until the queue counters reflect
		// it instead of sleeping a fixed interval.
		const queue = await waitForState(async () => {
			const res = await page.request.get('/readyz');
			if (!res.ok()) {
				return null;
			}
			const report = (await res.json()) as Json;
			const checks = report.checks as Json | undefined;
			const q = checks?.queue as Json | undefined;
			if (q === undefined) {
				return null;
			}
			return Number(q.pending) === 0 && Number(q.dead) === 0 ? q : null;
		}, 60_000);

		expect(Number((queue as Json).dead)).toBe(0);
	});
});
