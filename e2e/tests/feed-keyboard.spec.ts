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

test.describe('feed keyboard navigation (#169)', () => {
	test('arrow keys move focus between post cards', async ({ page }) => {
		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');

		// Two fresh posts guarantee at least two cards regardless of fixture drift.
		for (const marker of ['kb-down-a', 'kb-down-b']) {
			const created = await page.request.post('/api/v1/posts', {
				headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
				data: { content: `keyboard-nav ${marker} ${Date.now()}`, visibility: 'public' },
			});
			expect(created.ok(), `post ${marker} created`).toBeTruthy();
		}

		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const cards = page.locator('.a-feed__list li[data-feed-post-id]');
		await expect(cards.first()).toBeVisible({ timeout: 15_000 });
		expect(await cards.count()).toBeGreaterThanOrEqual(2);

		// Focus a control inside the first card, then walk the list.
		const firstCardButton = cards.nth(0).locator('button').first();
		await firstCardButton.focus();
		await page.keyboard.press('ArrowDown');

		const secondCardArticle = cards.nth(1).locator('article.a-post');
		await expect(secondCardArticle).toBeFocused();

		await page.keyboard.press('ArrowUp');
		const firstCardArticle = cards.nth(0).locator('article.a-post');
		await expect(firstCardArticle).toBeFocused();
	});
});
