import { expect, test, type Page } from '@playwright/test';

/**
 * Phone-viewport release journeys (#198). The `mobile` Playwright project
 * runs this spec at 390×844 next to mobile.spec.ts; the desktop `chromium`
 * project keeps the full suite. Every wait polls real state — no fixed
 * sleeps — and the graph setup uses the same API helpers as the desktop
 * journey specs so the mobile leg exercises the UI shell, not a second
 * backend path.
 */

const PASSWORD = 'e2e-smoke-password';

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

test.describe('mobile viewport journeys (#198)', () => {
	test('login, mobile nav, compose, engage, notifications, settings and logout', async ({ browser }) => {
		// Manual contexts do not inherit the project's `use` options, so the
		// phone viewport is set explicitly on both.
		const mobile = {
			viewport: { width: 390, height: 844 },
			isMobile: true,
			hasTouch: true,
		};
		const aliceCtx = await browser.newContext(mobile);
		const bobCtx = await browser.newContext(mobile);
		const alice = await aliceCtx.newPage();
		const bob = await bobCtx.newPage();
		const marker = `mobile-${Date.now().toString(36)}`;

		try {
			const aliceCsrf = await signIn(alice, 'alice');
			const bobCsrf = await signIn(bob, 'bob');
			expect(aliceCsrf).not.toBe('');
			expect(bobCsrf).not.toBe('');

			// --- Phone shell: bottom nav and compact head replace the sidebar. ---
			await expect(alice.locator('.a-mobile-nav')).toBeVisible({ timeout: 15_000 });
			await expect(alice.locator('.a-mobile-head')).toBeVisible();
			const overflow = () =>
				alice.evaluate(
					() => document.documentElement.scrollWidth - document.documentElement.clientWidth,
				);
			expect(await overflow(), 'no horizontal overflow on the app shell').toBeLessThanOrEqual(1);

			// --- Bottom-nav routing: Explore and Notifications are one tap away. ---
			await alice.locator('.a-mobile-nav a[href="#/explore"]').click();
			await expect(alice).toHaveURL(/#\/explore/, { timeout: 10_000 });
			await alice.locator('.a-mobile-nav a[href="#/notifications"]').click();
			await expect(alice).toHaveURL(/#\/notifications/, { timeout: 10_000 });

			// --- Compose through the floating action button, not the sidebar. ---
			await alice.locator('.a-mobile-fab').click();
			const composer = alice.locator('dialog.a-composer');
			await expect(composer).toBeVisible({ timeout: 10_000 });
			await composer.locator('textarea').fill(`${marker} mobile composer post`);
			await composer.locator('button[type="submit"]').click();
			await expect(composer).toBeHidden({ timeout: 15_000 });

			const posts = await api(alice, aliceCsrf, 'GET', '/api/v1/accounts/alice/statuses?limit=10');
			expect(posts.status).toBe(200);
			const own = ((posts.body.posts ?? []) as Json[]).find((p) =>
				String(p.content ?? '').includes(marker),
			);
			expect(own, 'composer post is listed on the profile').toBeTruthy();
			const postId = String(own!.id ?? own!.uri ?? '');
			expect(postId).not.toBe('');

			// --- Bob follows alice and engages the post; alice sees the fan-out. ---
			const follow = await api(bob, bobCsrf, 'POST', '/api/v1/accounts/alice/follow', {});
			expect(follow.status, 'follow accepted').toBeLessThan(300);
			const like = await api(bob, bobCsrf, 'POST', `/api/v1/posts/${encodeURIComponent(postId)}/like`, {});
			expect(like.status, 'like accepted').toBeLessThan(300);

			const notificationTypes = async (): Promise<string[]> => {
				const res = await api(alice, aliceCsrf, 'GET', '/api/v1/notifications?limit=50');
				if (res.status !== 200) {
					return [];
				}
				return ((res.body.notifications ?? []) as Json[]).map((n) => String(n.type));
			};
			await waitForState(async () => {
				const types = await notificationTypes();
				return types.includes('follow') && types.includes('favourite') ? types : null;
			});

			// The notifications screen renders on the phone viewport.
			await alice.locator('.a-mobile-nav a[href="#/notifications"]').click();
			await expect(alice).toHaveURL(/#\/notifications/, { timeout: 10_000 });
			await expect(alice.locator('main').first()).toBeVisible({ timeout: 15_000 });

			// --- Settings and sign-out live in the "More" sheet on mobile. ---
			await alice.locator('.a-mobile-nav button[aria-controls="a-mobile-sheet"]').click();
			const sheet = alice.locator('#a-mobile-sheet');
			await expect(sheet).toBeVisible({ timeout: 10_000 });
			await sheet.locator('a[href="#/settings"]').click();
			await expect(alice).toHaveURL(/#\/settings/, { timeout: 10_000 });
			await expect(alice.locator('main').first()).toBeVisible({ timeout: 15_000 });

			await alice.locator('.a-mobile-nav button[aria-controls="a-mobile-sheet"]').click();
			await expect(sheet).toBeVisible({ timeout: 10_000 });
			await sheet.locator('button:has-text("Sign out"), button:has-text("Abmelden")').first().click();
			await alice.waitForURL(/\/login/, { timeout: 15_000 });
			const afterLogout = await alice.request.get('/api/v1/timelines/home');
			expect([401, 403]).toContain(afterLogout.status());
		} finally {
			await aliceCtx.close();
			await bobCtx.close();
		}
	});
});
