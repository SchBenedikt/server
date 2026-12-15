import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';
const MARKER_PATH = '/api/v1/markers/public';

async function signIn(page: Page, handle: string): Promise<string> {
	await page.goto('/login');
	// Land straight on the Local feed: the default Following tab would
	// itself visit (and mark) the home feed before the test starts.
	await page.evaluate(() => localStorage.setItem('aloha.home-tab.v3', 'public'));
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
	return page.evaluate(() =>
		document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
	);
}

async function createPost(page: Page, csrf: string, content: string): Promise<string> {
	const created = await page.request.post('/api/v1/posts', {
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: { content, visibility: 'public' },
	});
	expect(created.ok(), 'post created').toBeTruthy();
	return (await created.json()).post.id as string;
}

async function openLocalFeed(page: Page): Promise<void> {
	await page.goto('/app');
	await page.getByRole('tab', { name: 'Local' }).click();
	await expect(page.locator('.a-feed__list .a-post').first()).toBeVisible({ timeout: 15_000 });
}

// Post timestamps have second precision and the unread check falls back to
// a same-second id coin flip, so the next post must land in a later second
// than the anchor's. Wait for the clock to pass the anchor's second —
// bounded and state-driven, unlike a fixed sleep.
async function waitForSecondAfter(anchorAt: string): Promise<void> {
	const anchorSecond = Math.floor(Date.parse(anchorAt) / 1000);
	await expect
		.poll(() => Math.floor(Date.now() / 1000) > anchorSecond, {
			timeout: 10_000,
			intervals: [50, 100, 250, 500],
		})
		.toBe(true);
}

test.describe('feed read markers across devices (#173)', () => {
	test('the anchor written on one session governs the other', async ({ page, browser }) => {
		const csrfA = await signIn(page, 'bob');
		expect(csrfA).not.toBe('');
		const origin = new URL(page.url()).origin;

		// Posts come from the admin account: alice's and bob's create budgets
		// are shared across the whole suite, admin's is not.
		const contextPosts = await browser.newContext({ baseURL: origin });
		const poster = await contextPosts.newPage();
		const contextB = await browser.newContext({ baseURL: origin });
		const pageB = await contextB.newPage();
		try {
			const posterCsrf = await signIn(poster, 'admin');
			expect(posterCsrf).not.toBe('');

			// Device B is a second browser context: separate cookies and storage,
			// same account — the two-devices case from the issue.
			const first = `sync-a-${Date.now().toString(36)}`;
			await createPost(poster, posterCsrf, first);

			// Device A visits the Local feed and leaves: the anchor advances
			// server-side to the newest post on screen.
			await openLocalFeed(page);
			await expect(page.locator('.a-feed__list').getByText(first)).toBeVisible({ timeout: 15_000 });
			await page.evaluate(() => { window.location.hash = '#/explore'; });
			await expect(page).toHaveURL(/#\/explore/);
			await expect
				.poll(async () => (await (await page.request.get(MARKER_PATH)).json()).marker?.anchor_post_id,
					{ timeout: 10_000 })
				.toBeTruthy();

			// Device B signs in fresh and opens the same feed: the synced anchor
			// means nothing shows as unread even though B never visited before.
			const csrfB = await signIn(pageB, 'bob');
			expect(csrfB).not.toBe('');
			const homeBaseline = (await (await pageB.request.get('/api/v1/markers/home')).json()).marker ?? null;
			await openLocalFeed(pageB);
			await expect(pageB.locator('.a-feed__list').getByText(first)).toBeVisible({ timeout: 15_000 });
			await expect(pageB.locator('.a-feed__unread')).toHaveCount(0);

			// A post landing afterwards is unread on BOTH devices — the anchor
			// is shared, not per-session. It must land in a later timestamp
			// second than the anchor or the unread check is a same-second id
			// coin flip; wait for the clock to pass the anchor's second.
			const stored = await (await page.request.get(MARKER_PATH)).json();
			expect(stored.marker?.anchor_at, 'shared anchor timestamp').toBeTruthy();
			await waitForSecondAfter(stored.marker.anchor_at);
			const second = `sync-b-${Date.now().toString(36)}`;
			await createPost(poster, posterCsrf, second);

			await pageB.reload();
			await expect(pageB.locator('.a-feed__list').getByText(second)).toBeVisible({ timeout: 15_000 });
			const dividerB = pageB.locator('.a-feed__unread');
			await expect(dividerB).toBeVisible({ timeout: 10_000 });
			await expect(dividerB).toContainText('1 new post');

			// Per-feed anchors stay independent: working on the public feed
			// must not disturb the home anchor. Earlier specs in the same
			// suite may already have written one (bob's home visits), so
			// compare against the value captured before this test ran its
			// public-feed visits instead of demanding null.
			const homeAfter = await (await pageB.request.get('/api/v1/markers/home')).json();
			expect(homeAfter.marker ?? null).toEqual(homeBaseline);
		} finally {
			await contextPosts.close();
			await contextB.close();
		}
	});
});
