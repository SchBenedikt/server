import { expect, test, type Page } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';

const PASSWORD = 'e2e-smoke-password';
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

async function signIn(page: Page, handle = 'alice'): Promise<string> {
	await expect.poll(async () => {
		const response = await page.request.get('/readyz');
		if (!response.ok()) {
			return false;
		}
		const readiness = await response.json() as { ready?: boolean };
		return readiness.ready === true;
	}, { timeout: 30_000, message: 'E2E server must be ready before sign-in' }).toBe(true);
	await page.goto('/login');
	await expect(page.locator('input[name="handle"]')).toBeVisible({ timeout: 15_000 });
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
	return page.evaluate(() =>
		document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
	);
}

// First render is done once the boot splash is gone, no view is still
// showing a loading skeleton, and every finite animation has finished —
// every data-loading state in the app renders a skeleton, and the view and
// post-card opacity transitions must complete before axe reads contrast
// (it misreports colors mid-fade). Bounded so a stuck fetch fails loudly
// instead of scanning a half-rendered view; infinite animations (spinners,
// skeleton shimmer) are excluded from the check.
async function waitForViewSettled(page: Page): Promise<void> {
	await expect(page.locator('.a-boot')).toHaveCount(0, { timeout: 15_000 });
	await expect(page.locator('.a-skeleton, .a-admin-skeleton')).toHaveCount(0, { timeout: 15_000 });
	await page.waitForFunction(
		() => document.getAnimations().every((animation) => {
			const timing = animation.effect?.getComputedTiming();
			return animation.playState !== 'running' || timing?.iterations === Infinity;
		}),
		undefined,
		{ timeout: 15_000 },
	);
}

async function expectNoViolations(page: Page, label: string): Promise<void> {
	// Let the view finish its first render before scanning.
	await waitForViewSettled(page);
	// axe reads contrast from computed styles, and the app's opacity
	// transitions (view swap, post insert, popovers) make colors unreadable
	// mid-fade — including content that mounts while analyze() runs. Freeze
	// animations for the scan so the result reflects final styles; the
	// assertions themselves are unchanged.
	await page.addStyleTag({
		content: '*, *::before, *::after { transition: none !important; animation: none !important; }',
	});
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
			'explore', 'media', 'media/videos', 'notifications', 'messages', 'settings',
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
		await waitForViewSettled(page);
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
		expect(overflow, 'app shell must not scroll horizontally at 320px').toBeLessThanOrEqual(1);
	});

	test('German locale keeps views clean and within the viewport', async ({ page }) => {
		test.setTimeout(90_000);
		const csrf = await signIn(page);
		expect(csrf).not.toBe('');

		// Longer German strings are the layout risk #199 calls out; switch the
		// account locale through the real preferences API.
		const patched = await page.request.patch('/api/v1/host/preferences', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { ui_locale: 'de' },
		});
		expect(patched.ok(), 'ui_locale preference is saved').toBeTruthy();

		try {
			await page.goto('/app');
			await expect(page.locator('#aloha-social')).toHaveAttribute('data-locale', 'de');
			await expect(page.locator('body')).toContainText('Lokal', { timeout: 15_000 });
			await expectNoViolations(page, 'feed-de');

			for (const route of ['explore', 'notifications', 'settings', 'u/alice']) {
				await page.goto(`/app#/${route}`);
				await expectNoViolations(page, `${route}-de`);
			}

			// German labels are longer; the shell must still not scroll
			// horizontally at phone width on any scanned view.
			await page.setViewportSize({ width: 320, height: 720 });
			for (const route of ['', 'explore', 'notifications', 'settings', 'u/alice']) {
				await page.goto(`/app#/${route}`);
				await waitForViewSettled(page);
				const overflow = await page.evaluate(
					() => document.documentElement.scrollWidth - document.documentElement.clientWidth,
				);
				expect(overflow, `${route || 'feed'} must not scroll horizontally at 320px in German`).toBeLessThanOrEqual(1);
			}
		} finally {
			await page.request.patch('/api/v1/host/preferences', {
				headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
				data: { ui_locale: '' },
			});
		}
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
