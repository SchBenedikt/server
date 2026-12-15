import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';

async function signIn(page: Page, handle = 'alice'): Promise<string> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
	return page.evaluate(() =>
		document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
	);
}

// Same settle contract as the a11y sweep: boot splash gone, no skeleton
// still showing, finite animations finished, fonts loaded — otherwise
// the screenshot captures a mid-render frame and flakes.
async function settle(page: Page): Promise<void> {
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
	await page.evaluate(async () => {
		await document.fonts.ready;
	});
}

// Everything that legitimately changes while the suite runs on one shared
// instance: timestamps, instance/profile/admin counters, and the settings
// selects (earlier specs change alice's preferences). Masking them keeps
// the baselines about layout, not about suite-accumulated state.
// Earlier specs in the same run rename alice (release-gate) and create
// throwaway accounts; restore the seeded name so the profile/settings
// baselines stay deterministic regardless of suite order.
async function resetAliceName(page: Page, csrf: string): Promise<void> {
	const res = await page.request.patch('/api/v1/host/profile', {
		headers: { 'X-CSRF-Token': csrf },
		data: { display_name: 'alice' },
	});
	expect(res.ok(), 'alice display name reset').toBeTruthy();
	// The shell session snapshot still carries the mutated name (sidebar
	// avatar) until the next full load.
	await page.reload();
}

async function timeMask(page: Page) {
	// The whole right rail is masked: its people/stat cards change size
	// with suite-created accounts, which would shift everything below.
	const selectors = ['time', '.a-rail', '.a-profile__stats', '.a-admin-stat__value', '.a-settings select'];
	const masks = [];
	for (const selector of selectors) {
		const locator = page.locator(selector);
		if ((await locator.count()) > 0) {
			masks.push(locator);
		}
	}
	return masks;
}

test.describe('visual baselines', () => {
	test('login page (desktop and phone width)', async ({ page }) => {
		await page.goto('/login');
		await expect(page.locator('input[name="handle"]')).toBeVisible();
		await page.evaluate(async () => {
			await document.fonts.ready;
		});

		await expect(page).toHaveScreenshot('login.png');

		await page.setViewportSize({ width: 390, height: 844 });
		await expect(page.locator('input[name="handle"]')).toBeVisible();
		await expect(page).toHaveScreenshot('login-mobile.png');
	});

	test('profile feed with a seeded post', async ({ page }) => {
		const csrf = await signIn(page);
		await resetAliceName(page, csrf);
		const created = await page.request.post('/api/v1/statuses', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { status: 'Visual baseline post' },
		});
		expect(created.status()).toBe(200);

		// The home surface is the recommendation feed (own posts are not
		// candidates there); the profile timeline is where the seeded
		// post deterministically renders as a feed card.
		await page.goto('/app#/u/alice');
		await settle(page);
		await expect(page.getByText('Visual baseline post')).toBeVisible();

		await expect(page).toHaveScreenshot('feed.png', { mask: await timeMask(page), clip: { x: 0, y: 0, width: 900, height: 720 } });
	});

	test('composer dialog', async ({ page }) => {
		await signIn(page);
		await page.locator('.a-sidebar__compose').click();

		const dialog = page.locator('dialog.a-composer');
		await expect(dialog).toBeVisible({ timeout: 10_000 });
		await dialog.locator('textarea').first().fill('Visual baseline draft');

		await expect(dialog).toHaveScreenshot('composer.png');
	});

	test('settings page', async ({ page }) => {
		const csrf = await signIn(page);
		await resetAliceName(page, csrf);
		await page.goto('/app#/settings');
		await settle(page);

		await expect(page).toHaveScreenshot('settings.png', { mask: await timeMask(page), clip: { x: 0, y: 0, width: 900, height: 720 } });
	});

	test('admin overview', async ({ page }) => {
		await signIn(page, 'admin');
		await page.goto('/app#/admin/overview');
		await settle(page);

		await expect(page).toHaveScreenshot('admin-overview.png', { mask: await timeMask(page) });
	});
});
