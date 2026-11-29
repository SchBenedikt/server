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

async function domainHides(page: Page): Promise<string[]> {
	const response = await page.request.get('/api/v1/domain_hides');
	expect(response.ok(), 'domain hides list').toBeTruthy();
	const data = await response.json();
	return (data.hides ?? []).map((hide: { domain: string }) => hide.domain);
}

test.describe('hidden servers (#185)', () => {
	test('settings can hide and unhide a domain', async ({ page }) => {
		const csrf = await signIn(page, 'bob');
		expect(csrf).not.toBe('');

		// Start from a clean slate regardless of shared-instance state.
		for (const domain of await domainHides(page)) {
			const removed = await page.request.delete(`/api/v1/domain_hides/${encodeURIComponent(domain)}`, {
				headers: { 'X-CSRF-Token': csrf },
			});
			expect(removed.ok(), `unhide ${domain}`).toBeTruthy();
		}

		await page.goto('/app#/settings');
		await expect(page.getByRole('heading', { name: 'Hidden servers' })).toBeVisible();
		await expect(page.getByText('No hidden servers.')).toBeVisible();

		const domain = `hidden-${Date.now().toString(36)}.example`;
		await page.getByPlaceholder('example.org').fill(domain);
		await page.getByRole('button', { name: 'Hide domain' }).click();

		const row = page.locator('.a-settings__domain-list li', { hasText: domain });
		await expect(row).toBeVisible();
		expect(await domainHides(page)).toContain(domain);

		await row.getByRole('button', { name: 'Remove' }).click();
		await expect(row).toHaveCount(0);
		expect(await domainHides(page)).not.toContain(domain);
	});
});
