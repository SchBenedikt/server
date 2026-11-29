import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';

async function signIn(page: Page, handle: string, password = PASSWORD): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(password);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
}

test.describe('registration lifecycle (#194)', () => {
	test('signup lands on pending approval, admin approval unlocks sign-in', async ({ page }) => {
		// The e2e instance runs with registrations enabled and approval required.
		await page.goto('/signup');
		await expect(page.locator('#handle')).toBeVisible();

		// Unique handle: the local webServer is reused across runs, so a fixed
		// handle would collide with the account from a previous run.
		const handle = `carol${Date.now().toString(36)}`;

		await page.locator('#handle').fill(handle);
		await page.locator('#email').fill(`${handle}@example.test`);
		await page.locator('#display_name').fill('Carol');
		await page.locator('#password').fill('carol-e2e-password');
		await page.locator('button[type="submit"]').click();

		// Approval is required, so the new account waits for an admin.
		await page.waitForURL(/\/login\?pending=1/, { timeout: 15_000 });

		// Carol cannot sign in while pending.
		await page.locator('input[name="handle"]').fill(handle);
		await page.locator('input[name="password"]').fill('carol-e2e-password');
		await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
		await page.waitForTimeout(1500);
		expect(page.url()).not.toContain('/app');

		// Admin approves the account through the admin API (same session cookies
		// plus the CSRF token the SPA reads from its mount element).
		await signIn(page, 'admin');
		const csrf = await page.evaluate(() =>
			document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
		);
		expect(csrf, 'admin session exposes a CSRF token').not.toBe('');

		const users = await page.request.get(`/api/v1/host/admin/users?query=${handle}`);
		expect(users.ok()).toBeTruthy();
		const listing = await users.json() as { users?: Array<{ id: string; handle?: string }> };
		const carol = (listing.users ?? []).find((user) => user.handle === handle);
		expect(carol, 'admin user list contains the new account').toBeTruthy();

		const enable = await page.request.post(
			`/api/v1/host/admin/users/${encodeURIComponent(carol!.id)}/enable`,
			{ headers: { 'X-CSRF-Token': csrf } },
		);
		expect(enable.ok(), 'admin enable succeeds').toBeTruthy();

		// The new account can now sign in.
		await page.context().clearCookies();
		await signIn(page, handle, 'carol-e2e-password');
	});
});
