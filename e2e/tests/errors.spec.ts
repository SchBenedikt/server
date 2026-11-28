import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';
// The home view opens on the "For you" tab, which reads this endpoint.
const FEED_API = '**/api/v1/host/for-you*';

async function signIn(page: Page): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill('alice');
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
}

test.describe('feed error states (#197)', () => {
	test('a failing timeline shows an error panel and recovers on retry', async ({ page }) => {
		await page.route(FEED_API, (route) => route.fulfill({
			status: 500,
			contentType: 'application/json',
			body: JSON.stringify({ error: { code: 'timeline_boom', message: 'Timeline failed.', request_id: 'req_e2e_test' } }),
		}));

		await signIn(page);

		const panel = page.locator('.a-error-panel');
		await expect(panel).toBeVisible({ timeout: 20_000 });
		// Server errors carry the request id so a report matches the logs.
		await expect(panel).toContainText('Timeline failed.');
		await expect(panel).toContainText('ref req_e2e_test');

		await page.unroute(FEED_API);
		await panel.getByRole('button', { name: /try again/i }).click();

		await expect(panel).toHaveCount(0, { timeout: 20_000 });
	});

	test('a dropped connection shows offline copy instead of a server error', async ({ page }) => {
		await page.route(FEED_API, (route) => route.abort());

		await signIn(page);

		const panel = page.locator('.a-error-panel');
		await expect(panel).toBeVisible({ timeout: 20_000 });
		await expect(panel).toContainText('No connection');
	});
});
