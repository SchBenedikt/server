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

test.describe('composer visibility preference', () => {
	test('a fresh post starts with the configured default visibility', async ({ page }) => {
		const csrf = await signIn(page, 'bob');
		expect(csrf).not.toBe('');

		const saved = await page.request.patch('/api/v1/host/preferences', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { default_visibility: 'unlisted' },
		});
		expect(saved.ok(), 'preference saved').toBeTruthy();

		// Preferences are snapshotted at bootstrap, so reload before composing.
		await page.reload();

		try {
			await page.getByRole('button', { name: 'New post' }).first().click();
			const dialog = page.locator('dialog.a-composer');
			await expect(dialog).toBeVisible({ timeout: 10_000 });

			const select = dialog.locator('.a-composer__visibility select').first();
			await expect(select).toHaveValue('unlisted');
		} finally {
			// The instance is shared across specs; leave bob's default alone.
			await page.request.patch('/api/v1/host/preferences', {
				headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
				data: { default_visibility: 'public' },
			});
		}
	});
});
