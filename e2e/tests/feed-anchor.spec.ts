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

interface Anchor {
	id: string;
	top: number;
}

// The first card intersecting the viewport, mirroring the anchor the feed
// captures before a refresh.
async function readAnchor(page: Page): Promise<Anchor | null> {
	return page.evaluate(() => {
		for (const item of document.querySelectorAll<HTMLElement>('.a-feed__list li[data-feed-post-id]')) {
			const rect = item.getBoundingClientRect();
			if (rect.bottom > 0 && item.dataset.feedPostId !== undefined && item.dataset.feedPostId !== '') {
				return { id: item.dataset.feedPostId, top: rect.top };
			}
		}
		return null;
	});
}

test.describe('feed scroll anchor (#169)', () => {
	test('a manual refresh keeps the same card at the same viewport offset', async ({ page }) => {
		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');

		// Enough local posts that the feed actually scrolls.
		const marker = `anchor-${Date.now().toString(36)}`;
		for (let index = 0; index < 14; index += 1) {
			const created = await page.request.post('/api/v1/posts', {
				headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
				data: { content: `${marker}-${index}`, visibility: 'public' },
			});
			expect(created.ok(), `post ${index} created`).toBeTruthy();
		}

		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const items = page.locator('.a-feed__list li[data-feed-post-id]');
		await expect(items.first()).toBeVisible({ timeout: 15_000 });

		// Scroll into the middle of the list, then record which card sits at
		// the top of the viewport.
		await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight * 0.45));
		const before = await readAnchor(page);
		expect(before, 'a card is visible after scrolling').not.toBeNull();

		// A new post lands on top of the list, so the whole feed shifts down
		// by one card: without anchor restoration the card at this pixel
		// offset would be a different post.
		const fresh = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: `${marker}-fresh`, visibility: 'public' },
		});
		expect(fresh.ok(), 'fresh post created').toBeTruthy();

		const reloaded = page.waitForResponse(
			(response) => response.url().includes('/api/v1/timelines/public') && response.ok(),
			{ timeout: 15_000 },
		);
		await page.getByRole('button', { name: 'Feed refresh' }).click();
		await reloaded;

		// The refreshed list must contain the new post before the anchor
		// restore runs; restoreScrollAnchor executes in the same render
		// pass, so once the fresh card is in the DOM the scroll position
		// is final. Poll the anchor card's viewport offset until the
		// restore lands — bounded, no fixed delay.
		await expect(page.locator('.a-feed__list')).toContainText(`${marker}-fresh`);
		await expect
			.poll(async () => {
				const anchor = await readAnchor(page);
				return anchor !== null
					&& anchor.id === before!.id
					&& Math.abs(anchor.top - before!.top) < 24;
			}, { timeout: 10_000, intervals: [100, 250, 500] })
			.toBe(true);

		const after = await readAnchor(page);
		expect(after, 'a card is visible after refresh').not.toBeNull();
		expect(after!.id, 'the same card anchors the refreshed feed').toBe(before!.id);
		expect(
			Math.abs(after!.top - before!.top),
			'the anchor card keeps its viewport offset',
		).toBeLessThan(24);
	});
});
