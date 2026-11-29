import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';
const MARKER_PATH = '/api/v1/markers/public';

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

async function createPost(page: Page, csrf: string, content: string): Promise<string> {
	const created = await page.request.post('/api/v1/posts', {
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: { content, visibility: 'public' },
	});
	expect(created.ok(), 'post created').toBeTruthy();
	return (await created.json()).post.id as string;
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

test.describe('feed read markers offline (#173)', () => {
	test('an offline window keeps the anchor and the feed recovers', async ({ page, browser }) => {
		const csrf = await signIn(page, 'bob');
		expect(csrf).not.toBe('');
		const origin = new URL(page.url()).origin;

		// Fixture posts come from admin: bob's create budget is shared across
		// the suite. The poster context stays online while bob's goes dark.
		const posterContext = await browser.newContext({ baseURL: origin });
		const poster = await posterContext.newPage();
		try {
			const posterCsrf = await signIn(poster, 'admin');
			expect(posterCsrf).not.toBe('');

			const first = `offline-a-${Date.now().toString(36)}`;
			await createPost(poster, posterCsrf, first);

			// Own the anchor regardless of what earlier journeys recorded.
			const reset = await page.request.fetch(MARKER_PATH, {
				method: 'PUT',
				headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
				data: { reset: true },
			});
			expect(reset.ok(), 'marker reset').toBeTruthy();

			// Baseline: visit the Local feed, leave, anchor = newest post.
			await page.goto('/app');
			await page.getByRole('tab', { name: 'Local' }).click();
			const feed = page.locator('.a-feed__list');
			await expect(feed.getByText(first)).toBeVisible({ timeout: 15_000 });
			await page.evaluate(() => { window.location.hash = '#/explore'; });
			await expect(page).toHaveURL(/#\/explore/);

			// Leaving the feed writes the anchor server-side; wait for it
			// (while still online) and for the clock to pass its timestamp
			// second so the post created during the outage is deterministically
			// newer — the unread check is a same-second id coin flip otherwise.
			let anchorAt = '';
			await expect
				.poll(async () => {
					const stored = (await (await page.request.get(MARKER_PATH)).json()).marker;
					anchorAt = typeof stored?.anchor_at === 'string' ? stored.anchor_at : '';
					return anchorAt !== '';
				}, { timeout: 10_000 })
				.toBe(true);
			await waitForSecondAfter(anchorAt);

			// Go dark: the offline banner appears and stays.
			await page.context().setOffline(true);
			await expect(page.locator('.a-offline')).toBeVisible({ timeout: 10_000 });

			// A post lands while the device is offline — another session's
			// write the reconnecting feed must surface above the anchor.
			const second = `offline-b-${Date.now().toString(36)}`;
			await createPost(poster, posterCsrf, second);

			// Reconnect: banner clears and the feed shows the new post with the
			// unread divider intact — the anchor survived the outage.
			await page.context().setOffline(false);
			await page.goto('/app');
			await page.getByRole('tab', { name: 'Local' }).click();
			await expect(feed.getByText(second)).toBeVisible({ timeout: 15_000 });
			const divider = page.locator('.a-feed__unread');
			await expect(divider).toBeVisible({ timeout: 10_000 });
			await expect(divider).toContainText('1 new post');
			await expect(page.locator('.a-offline')).toHaveCount(0);
		} finally {
			await page.context().setOffline(false);
			await posterContext.close();
		}
	});
});
