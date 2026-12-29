import { expect, test, type Page, type Request } from '@playwright/test';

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
		await page.reload();
		const feed = page.locator('.a-feed__list');
		await page.getByRole('tab', { name: 'Local' }).click();
		await expect(feed.getByText(`${marker}-local`)).toBeVisible({ timeout: 15_000 });

		// Hold the first Following-feed response until the reader switches tabs;
		// later pagination requests must not replace the response under test.
		let releaseFollowing: () => void = () => {};
		const followingGate = new Promise<void>((resolve) => {
			releaseFollowing = resolve;
		});
		let followingRequest: Request | null = null;
		await page.route('**/api/v1/timelines/home**', async (route) => {
			if (followingRequest === null) {
				followingRequest = route.request();
				await followingGate;
			}
			await route.continue();
		});

		await page.getByRole('tab', { name: 'Following' }).click();
		await expect.poll(() => followingRequest !== null, { timeout: 15_000 }).toBe(true);
		// Switch away only after the Following request is actually held.
		await page.getByRole('tab', { name: 'Local' }).click();

		await expect(feed.getByText(`${marker}-local`)).toBeVisible({ timeout: 15_000 });

		const followingResponse = page.waitForResponse(
			(response) => followingRequest !== null && response.request() === followingRequest,
			{ timeout: 15_000 },
		);
		releaseFollowing();
		await followingResponse;
		await page.evaluate(
			() => new Promise<void>((resolve) => {
				requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
			}),
		);

		await expect(feed.getByText(`${marker}-local`)).toBeVisible();
		await expect(feed.getByText(`${marker}-followers`)).toHaveCount(0);
	});
});
