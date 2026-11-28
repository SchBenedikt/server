import { expect, test, type Page } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';

const PASSWORD = 'e2e-smoke-password';
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

async function signIn(page: Page, handle = 'alice'): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
}

async function expectNoViolations(page: Page, label: string): Promise<void> {
	// Let the view finish its first render before scanning.
	await page.waitForTimeout(800);
	const results = await new AxeBuilder({ page }).withTags(AXE_TAGS).analyze();
	expect(
		results.violations.map((v) => `${label}: ${v.id} (${v.impact}) ${v.help} — ${v.nodes.length} node(s)`),
	).toEqual([]);
}

test.describe('accessibility sweep (#199)', () => {
	test('signed-in views pass axe', async ({ page }) => {
		test.setTimeout(120_000);
		await signIn(page);

		await expect(page.locator('main, [role="main"], #app').first()).toBeVisible({ timeout: 15_000 });
		await expectNoViolations(page, 'feed');

		for (const route of [
			'explore', 'notifications', 'messages', 'settings',
			'u/alice', 'bookmarks', 'drafts', 'archived', 'scheduled',
			'collections', 'starter-packs', 'memories', 'lists',
			'filters', 'muted', 'blocked', 'follow-requests', 'search', 'about',
		]) {
			await page.goto(`/app#/${route}`);
			await expectNoViolations(page, route);
		}

		// Dialog state: profile connections modal.
		await page.goto('/app#/u/alice');
		const statButton = page.locator('.a-profile__stat-hit').nth(1);
		await expect(statButton).toBeVisible({ timeout: 15_000 });
		await statButton.click();
		await expect(page.locator('[role="dialog"]')).toBeVisible({ timeout: 10_000 });
		await expectNoViolations(page, 'connections-dialog');
		// Keyboard dismissal: Escape must close the dialog.
		await page.keyboard.press('Escape');
		await expect(page.locator('[role="dialog"]')).toBeHidden({ timeout: 10_000 });

		// Dialog state: composer modal.
		await page.locator('.a-sidebar__compose').click();
		await expect(page.locator('dialog.a-composer')).toBeVisible({ timeout: 10_000 });
		await expectNoViolations(page, 'composer-dialog');
		await page.keyboard.press('Escape');
	});

	test('dark theme and narrow viewport stay clean', async ({ page }) => {
		test.setTimeout(60_000);
		await signIn(page);

		await page.evaluate(() => localStorage.setItem('aloha.theme', 'dark'));
		await page.goto('/app#/explore');
		await expectNoViolations(page, 'explore-dark');
		await page.goto('/app#/settings');
		await expectNoViolations(page, 'settings-dark');

		await page.setViewportSize({ width: 320, height: 720 });
		await page.goto('/app#/');
		await page.waitForTimeout(800);
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
		expect(overflow, 'app shell must not scroll horizontally at 320px').toBeLessThanOrEqual(1);
	});

	test('admin sections pass axe', async ({ page }) => {
		test.setTimeout(120_000);
		await signIn(page, 'admin');

		for (const section of [
			'overview', 'users', 'reports', 'moderation', 'federation',
			'communications', 'queue', 'settings', 'announcements',
			'pages', 'invitations', 'audit',
		]) {
			await page.goto(`/app#/admin/${section}`);
			await expectNoViolations(page, `admin-${section}`);
		}
	});
});
