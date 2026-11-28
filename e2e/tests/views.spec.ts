import { expect, test, type Page } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';

const PASSWORD = 'e2e-smoke-password';
const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

async function signIn(page: Page): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill('alice');
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
	await expect(page.locator('#app, [data-v-app], main').first()).toBeVisible({ timeout: 15_000 });
}

async function expectNoViolations(page: Page): Promise<void> {
	const results = await new AxeBuilder({ page }).withTags(WCAG_TAGS).analyze();
	expect(results.violations).toEqual([]);
}

async function gotoHash(page: Page, hash: string): Promise<void> {
	await page.evaluate((value) => {
		window.location.hash = value;
	}, hash);
	// Let the router swap the view and any lazy data fetch settle.
	await page.waitForTimeout(800);
}

test.describe('view matrix', () => {
	test('primary views render and pass axe', async ({ page }) => {
		await signIn(page);

		for (const hash of [
			'#/explore',
			'#/notifications',
			'#/search',
			'#/bookmarks',
			'#/messages',
			'#/lists',
			'#/scheduled',
			'#/drafts',
			'#/settings',
		]) {
			await gotoHash(page, hash);
			await expectNoViolations(page);
		}
	});

	test('dark theme passes axe on the home feed', async ({ page }) => {
		await page.addInitScript(() => {
			window.localStorage.setItem('aloha.theme', 'dark');
		});
		await signIn(page);
		await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
		await expectNoViolations(page);
	});

	test('phone-width app shell has no horizontal overflow', async ({ page }) => {
		await page.setViewportSize({ width: 320, height: 640 });
		await signIn(page);
		const overflow = await page.evaluate(
			() => document.documentElement.scrollWidth - document.documentElement.clientWidth,
		);
		expect(overflow).toBeLessThanOrEqual(1);
	});
});
