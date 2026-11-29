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

test.describe('live post edits (#169)', () => {
	// The live poller ticks every 15s, so the edit needs a full interval
	// plus hydration time on top of sign-in and feed load.
	test.describe.configure({ timeout: 60_000 });

	test('an open feed shows the edited body without a manual refresh', async ({ page }) => {
		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');

		const marker = `edit-${Date.now().toString(36)}`;
		const created = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: `${marker}-v1`, visibility: 'public' },
		});
		expect(created.ok(), 'post created').toBeTruthy();
		const postId = (await created.json()).post.id as string;

		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const feed = page.locator('.a-feed__list');
		await expect(feed.getByText(`${marker}-v1`)).toBeVisible({ timeout: 15_000 });

		// The live poller ticks every 15s; the edit must surface through the
		// cursor's `edited` list and repaint the open card on its own.
		const updated = await page.request.fetch(`/api/v1/posts/${encodeURIComponent(postId)}`, {
			method: 'PATCH',
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: {
				content: `${marker}-v2`,
				visibility: 'public',
				content_warning: null,
				attachment_ids: [],
			},
		});
		expect(updated.ok(), 'post edited').toBeTruthy();

		await expect(feed.getByText(`${marker}-v2`)).toBeVisible({ timeout: 30_000 });
		await expect(feed.getByText(`${marker}-v1`)).toHaveCount(0);
	});
});
