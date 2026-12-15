import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';
// The home view opens on the "Following" tab, which reads this endpoint.
const FEED_API = '**/api/v1/timelines/home*';

async function signIn(page: Page, handle = 'alice'): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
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

function jsonError(status: number): { status: number; contentType: string; body: string } {
	return {
		status,
		contentType: 'application/json',
		body: JSON.stringify({ error: { code: 'e2e_failure', message: 'Request failed.', request_id: 'req_e2e_matrix' } }),
	};
}

test.describe('error-state matrix (#197)', () => {
	test('search shows an inline error with retry', async ({ page }) => {
		await signIn(page);
		await page.route('**/api/mastodon/v1/search*', (route) => route.fulfill(jsonError(500)));

		await page.goto('/app#/search');
		await page.locator('.a-search input[type="search"]').fill('alice');
		await page.locator('.a-search button[type="submit"]').click();

		const alert = page.locator('.a-form-error[role="alert"]');
		await expect(alert).toBeVisible({ timeout: 15_000 });
		await expect(alert).toContainText('ref req_e2e_matrix');
	});

	test('profile shows an error panel when the account request fails', async ({ page }) => {
		await signIn(page);
		await page.route('**/api/v1/accounts/**', (route) => route.fulfill(jsonError(503)));

		await page.goto('/app#/u/bob');

		const panel = page.locator('.a-error-panel');
		await expect(panel).toBeVisible({ timeout: 15_000 });
	});

	test('settings shows an error panel when preferences fail to load', async ({ page }) => {
		await signIn(page);
		await page.route('**/api/v1/host/preferences*', (route) => route.fulfill(jsonError(500)));

		await page.goto('/app#/settings');

		const panel = page.locator('.a-error-panel');
		await expect(panel).toBeVisible({ timeout: 15_000 });
		await expect(panel).toContainText('ref req_e2e_matrix');
	});

	test('composer keeps the draft and shows an error when publishing fails', async ({ page }) => {
		await signIn(page);
		await page.route('**/api/v1/posts', (route) => {
			if (route.request().method() === 'POST') {
				return route.fulfill(jsonError(500));
			}
			return route.continue();
		});

		await page.locator('.a-sidebar__compose').click();
		const dialog = page.locator('dialog.a-composer');
		await expect(dialog).toBeVisible({ timeout: 10_000 });
		await dialog.locator('textarea').fill('e2e error matrix post');
		await dialog.locator('button[type="submit"]').click();

		const alert = dialog.locator('.a-form-error[role="alert"]');
		await expect(alert).toBeVisible({ timeout: 15_000 });
		// The composer stays open with the text intact for retry.
		await expect(dialog.locator('textarea')).toHaveValue('e2e error matrix post');
	});

	test('admin overview shows an inline error when its data fails', async ({ page }) => {
		await signIn(page, 'admin');
		await page.route('**/api/v1/host/admin/**', (route) => route.fulfill(jsonError(500)));

		await page.goto('/app#/admin/overview');

		const alert = page.locator('.a-form-error[role="alert"]');
		await expect(alert).toBeVisible({ timeout: 15_000 });
		await expect(alert).toContainText('ref req_e2e_matrix');
	});
});
