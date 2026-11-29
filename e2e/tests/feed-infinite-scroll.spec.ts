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

test.describe('feed infinite scroll (#169)', () => {
	test('continuation pages merge without duplicate or lost cards', async ({ page }) => {
		// Bob carries this spec: post creation is limited to 30/15min per
		// account and alice's budget is shared with the other feed specs.
		const csrf = await signIn(page, 'bob');
		expect(csrf).not.toBe('');

		// More than one page of posts, created back to back so several share
		// the same second-precision timestamp.
		const marker = `scroll-${Date.now().toString(36)}`;
		for (let i = 0; i < 22; i += 1) {
			const created = await page.request.post('/api/v1/posts', {
				headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
				data: { content: `${marker}-${i}`, visibility: 'public' },
			});
			expect(created.ok(), `post ${i} created`).toBeTruthy();
		}

		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const cards = page.locator('.a-feed__list li[data-feed-post-id]');
		await expect(cards.first()).toBeVisible({ timeout: 15_000 });

		const firstPageCount = await cards.count();
		expect(firstPageCount).toBeGreaterThanOrEqual(20);

		// Scroll to the bottom so the sentinel pulls the next page.
		await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
		await expect
			.poll(async () => cards.count(), { timeout: 15_000 })
			.toBeGreaterThan(firstPageCount);

		const ids = await cards.evaluateAll((items) =>
			items.map((item) => item.getAttribute('data-feed-post-id') ?? ''),
		);
		expect(new Set(ids).size, 'no card id may appear twice').toBe(ids.length);

		const markerCards = page.locator('.a-feed__list .a-post', { hasText: marker });
		await expect(markerCards).toHaveCount(22);
	});
});
