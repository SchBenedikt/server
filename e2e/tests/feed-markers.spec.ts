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

async function createPost(page: Page, csrf: string, content: string): Promise<string> {
	const created = await page.request.post('/api/v1/posts', {
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: { content, visibility: 'public' },
	});
	expect(created.ok(), 'post created').toBeTruthy();
	return (await created.json()).post.id as string;
}

test.describe('feed read markers (#173)', () => {
	test('a new post draws an unread boundary that marks the feed read', async ({ page }) => {
		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');

		// Seed one post so the Local feed is non-empty, then visit it: the
		// first view baselines the read marker to the newest post on screen.
		const first = `read-a-${Date.now().toString(36)}`;
		await createPost(page, csrf, first);

		const baselineWrite = page.waitForResponse(
			(response) => response.url().includes('/api/v1/markers/public')
				&& response.request().method() === 'PUT',
			{ timeout: 20_000 },
		);
		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const feed = page.locator('.a-feed__list');
		await expect(feed.getByText(first)).toBeVisible({ timeout: 15_000 });
		await baselineWrite;

		const markerPath = '/api/v1/markers/public';
		const before = await (await page.request.get(markerPath)).json();
		expect(before.marker?.anchor_post_id, 'baseline marker').toBeTruthy();

		// Post timestamps have second precision; keep the posts in different
		// seconds so the unread comparison is not a same-second id coin flip.
		await page.waitForTimeout(1100);

		// A second post lands at the top of the same feed.
		const second = `read-b-${Date.now().toString(36)}`;
		const postId = await createPost(page, csrf, second);

		await page.reload();
		await expect(feed.getByText(second)).toBeVisible({ timeout: 15_000 });

		// The unread divider appears between the new post and the read ones…
		const divider = page.locator('.a-feed__unread');
		await expect(divider).toBeVisible({ timeout: 10_000 });
		await expect(divider).toContainText('1 new post');

		// …and once it is on screen the anchor advances server-side, so the
		// boundary clears and a revisit shows nothing unread.
		await expect(divider).toHaveCount(0, { timeout: 15_000 });
		await expect
			.poll(async () => (await (await page.request.get(markerPath)).json()).marker?.anchor_post_id,
				{ timeout: 10_000 })
			.toBe(postId);

		await page.reload();
		await expect(feed.getByText(second)).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('.a-feed__unread')).toHaveCount(0);
	});
});
