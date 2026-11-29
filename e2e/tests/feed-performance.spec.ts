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

test.describe('feed performance (#169)', () => {
	test('the Local feed renders its first page quickly on the fixture instance', async ({ page }) => {
		await signIn(page, 'alice');

		// A couple of posts so the feed is not measuring an empty state.
		const csrf = await page.evaluate(() =>
			document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
		);
		await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: `perf-${Date.now()}`, visibility: 'public' },
		});

		const started = Date.now();
		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const firstCard = page.locator('.a-feed__list li[data-feed-post-id]').first();
		await expect(firstCard).toBeVisible({ timeout: 15_000 });
		const firstCardMs = Date.now() - started;

		// Scroll the whole loaded feed and count long tasks as a coarse
		// responsiveness signal; the budget is deliberately generous so the
		// spec measures and guards regressions rather than benchmarking CI.
		const longTasks = await page.evaluate(async () => {
			const observer = new PerformanceObserver((list) => {
				(window as unknown as { __longTasks: number }).__longTasks =
					((window as unknown as { __longTasks?: number }).__longTasks ?? 0) + list.getEntries().length;
			});
			observer.observe({ entryTypes: ['longtask'] });
			(window as unknown as { __longTasks: number }).__longTasks = 0;

			for (let step = 0; step < 10; step += 1) {
				window.scrollBy(0, window.innerHeight);
				// Wait for the next painted frames so observers, lazy
				// rendering and layout run between steps — the condition a
				// fixed delay was approximating, without arbitrary timing.
				await new Promise<void>((resolve) => {
					requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
				});
			}
			observer.disconnect();
			return (window as unknown as { __longTasks: number }).__longTasks;
		});

		console.log(`feed first card: ${firstCardMs}ms, long tasks during scroll: ${longTasks}`);
		expect(firstCardMs).toBeLessThan(10_000);
		expect(longTasks).toBeLessThan(30);
	});
});
