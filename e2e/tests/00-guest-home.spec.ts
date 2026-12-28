import { expect, test } from '@playwright/test';

test('guest desktop landing uses the branded empty-state composition', async ({ page }) => {
	await page.setViewportSize({ width: 1440, height: 900 });
	await page.goto('/app');
	await expect(page.locator('.a-boot')).toHaveCount(0, { timeout: 15_000 });
	await expect(page.locator('.a-skeleton, .a-admin-skeleton')).toHaveCount(0, { timeout: 15_000 });
	await page.evaluate(async () => {
		await document.fonts.ready;
	});

	await expect(page.locator('.a-shell--guest')).toBeVisible();
	await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
	await expect(page.locator('.a-welcome__visual--empty')).toBeVisible();
	await expect(page.locator('.a-guest-stats > div')).toHaveCount(3, { timeout: 15_000 });
	const layout = await page.evaluate(() => {
		const shell = document.querySelector('.a-shell--guest');
		const hero = document.querySelector('.a-welcome');
		return {
			documentWidth: document.documentElement.scrollWidth,
			heroRadius: hero === null ? '' : getComputedStyle(hero).borderRadius,
			shellWidth: shell?.getBoundingClientRect().width ?? 0,
			viewportWidth: window.innerWidth,
		};
	});
	expect(layout.documentWidth).toBeLessThanOrEqual(layout.viewportWidth);
	expect(layout.heroRadius).toBe('20px');
	expect(layout.shellWidth).toBeGreaterThan(1200);
	await expect(page).toHaveScreenshot('guest-home-desktop.png', {
		clip: { x: 0, y: 0, width: 1440, height: 720 },
	});

	await page.setViewportSize({ width: 1024, height: 768 });
	const laptopWidth = await page.evaluate(() => document.documentElement.scrollWidth);
	expect(laptopWidth).toBeLessThanOrEqual(1024);

	await page.setViewportSize({ width: 390, height: 844 });
	const phoneWidth = await page.evaluate(() => document.documentElement.scrollWidth);
	expect(phoneWidth).toBeLessThanOrEqual(390);
});