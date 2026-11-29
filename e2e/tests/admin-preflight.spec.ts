import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';

async function signIn(page: Page, handle = 'admin'): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
}

test.describe('admin federation preflight (#190)', () => {
	test('settings runs the preflight and shows every check group', async ({ page }) => {
		test.setTimeout(90_000);
		await signIn(page);
		await page.goto('/app#/admin/settings');

		await page.locator('button', { hasText: /run checks|checks erneut|prüfen/i }).first().click();

		// The report renders one row per check with a summary, detail and state.
		const items = page.locator('.a-admin-health__item');
		await expect(items.first()).toBeVisible({ timeout: 30_000 });
		expect(await items.count()).toBeGreaterThanOrEqual(8);

		// Local checks: instance URL, database, schema, worker, mail, storage.
		for (const summary of [
			'Instance',
			'Database reachable',
			'Schema',
			'Worker',
			'Mail',
			'Blob storage',
		]) {
			await expect(page.locator('.a-admin-health__item', { hasText: summary }).first()).toBeVisible();
		}

		// External checks reach the configured origin, NodeInfo and WebFinger.
		for (const summary of ['origin', 'NodeInfo', 'WebFinger']) {
			await expect(page.locator('.a-admin-health__item', { hasText: new RegExp(summary, 'i') }).first()).toBeVisible();
		}

		// The summary pill reports ok/warn/fail/skip counts after the run.
		await expect(page.locator('.a-admin-pill').first()).toBeVisible();

		// The sanitized report can be copied for a support ticket (#190).
		const copyButton = page.locator('button', { hasText: /copy report|bericht kopieren/i });
		await expect(copyButton).toBeEnabled();
	});
});
