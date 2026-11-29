import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';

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

test.describe('feed rapid tab switching (#169)', () => {
	test('a slow response from a previous tab cannot clobber the current feed', async ({ page }) => {
		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');

		const marker = `switch-${Date.now().toString(36)}`;
		// Followers-only: visible on the Following feed, never on Local.
		const followers = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: `${marker}-followers`, visibility: 'followers' },
		});
		expect(followers.ok(), 'followers post created').toBeTruthy();
		const local = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: `${marker}-local`, visibility: 'public' },
		});
		expect(local.ok(), 'local post created').toBeTruthy();

		// Hold every Following-feed response until the test releases it, so
		// the reader can switch tabs while the request is still in flight —
		// deterministic, unlike a fixed delay inside the route handler.
		let releaseFollowing: () => void = () => {};
		const followingGate = new Promise<void>((resolve) => {
			releaseFollowing = resolve;
		});
		let heldFollowing = 0;
		let homeResponses = 0;
		page.on('response', (response) => {
			if (response.url().includes('/api/v1/timelines/home')) {
				homeResponses += 1;
			}
		});
		await page.route('**/api/v1/timelines/home**', async (route) => {
			heldFollowing += 1;
			await followingGate;
			await route.continue();
		});

		await page.goto('/app');
		await page.getByRole('tab', { name: 'Following' }).click();
		// Switch away before the held Following response lands.
		await page.getByRole('tab', { name: 'Local' }).click();

		const feed = page.locator('.a-feed__list');
		await expect(feed.getByText(`${marker}-local`)).toBeVisible({ timeout: 15_000 });

		// The held Following response(s) resolve now; each must be discarded
		// instead of replacing the Local feed with Following content. Wait
		// until every held request has reached the page, then let the app's
		// render settle before asserting — no fixed delay.
		const held = heldFollowing;
		expect(held, 'a Following request was held in flight').toBeGreaterThan(0);
		const responsesBefore = homeResponses;
		releaseFollowing();
		await expect
			.poll(() => homeResponses - responsesBefore, { timeout: 15_000 })
			.toBe(held);
		await page.evaluate(
			() => new Promise<void>((resolve) => {
				requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
			}),
		);

		await expect(feed.getByText(`${marker}-local`)).toBeVisible();
		await expect(feed.getByText(`${marker}-followers`)).toHaveCount(0);
	});
});
