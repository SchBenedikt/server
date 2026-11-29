import { expect, test, type Page } from '@playwright/test';

/**
 * Phone-viewport journeys (#198). The `mobile` Playwright project runs only
 * this spec at 390×844; the full suite — including the axe sweeps — stays on
 * the desktop `chromium` project. The topbar exposes an axe
 * label-content-name-mismatch at this width that is tracked as a UI gap in
 * docs/release-gate.md rather than silently widening the desktop baseline.
 */

const PASSWORD = 'e2e-smoke-password';

async function signIn(page: Page, handle = 'alice'): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
}

test.describe('mobile viewport journeys', () => {
	test('login renders and sign-in reaches the app shell', async ({ page }) => {
		await page.goto('/login');
		await expect(page.locator('input[name="handle"]')).toBeVisible();
		await expect(page.locator('input[name="password"]')).toBeVisible();

		await signIn(page);
		await expect(page.locator('#app, [data-v-app], main').first()).toBeVisible({ timeout: 15_000 });
	});

	test('no horizontal overflow on login or the app shell', async ({ page }) => {
		const overflow = () =>
			page.evaluate(
				() => document.documentElement.scrollWidth - document.documentElement.clientWidth,
			);

		await page.goto('/login');
		expect(await overflow()).toBeLessThanOrEqual(1);

		await signIn(page);
		await expect(page.locator('main, [data-v-app]').first()).toBeVisible({ timeout: 15_000 });
		expect(await overflow()).toBeLessThanOrEqual(1);
	});
});
