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

test.describe('live post deletes (#169)', () => {
	// The live poller ticks every 15s, so the delete needs a full interval
	// plus hydration time on top of sign-in and feed load.
	test.describe.configure({ timeout: 60_000 });

	test('an open feed drops the card after the author deletes the post', async ({ page }) => {
		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');

		const marker = `delete-${Date.now().toString(36)}`;
		const created = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: marker, visibility: 'public' },
		});
		expect(created.ok(), 'post created').toBeTruthy();
		const postId = (await created.json()).post.id as string;

		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const feed = page.locator('.a-feed__list');
		await expect(feed.getByText(marker)).toBeVisible({ timeout: 15_000 });

		const removed = await page.request.delete(`/api/v1/posts/${encodeURIComponent(postId)}`, {
			headers: { 'X-CSRF-Token': csrf },
		});
		expect(removed.ok(), 'post deleted').toBeTruthy();

		await expect(feed.getByText(marker)).toHaveCount(0, { timeout: 30_000 });
	});
});
