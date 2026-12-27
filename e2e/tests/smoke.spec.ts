import { expect, test } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';

const PASSWORD = 'e2e-smoke-password';

test.describe('release gate journeys', () => {
	test('login page renders its form and passes axe', async ({ page }) => {
		await page.goto('/login');
		await expect(page.locator('input[name="handle"]')).toBeVisible();
		await expect(page.locator('input[name="password"]')).toBeVisible();
		await expect(page.locator('input[name="_csrf"]')).toHaveCount(1);

		const results = await new AxeBuilder({ page })
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(results.violations).toEqual([]);
	});

	test('sign in reaches the app shell and the feed loads', async ({ page }) => {
		await page.goto('/login');
		await page.locator('input[name="handle"]').fill('alice');
		await page.locator('input[name="password"]').fill(PASSWORD);
		await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();

		await page.waitForURL(/\/app/, { timeout: 15_000 });
		// The Vue shell mounts and at least one landmark is present.
		await expect(page.locator('#app, [data-v-app], main').first()).toBeVisible({ timeout: 15_000 });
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
		// Axe reads opacity transitions as faded text; scan the settled theme colors.
		await page.addStyleTag({
			content: '*, *::before, *::after { transition: none !important; animation: none !important; }',
		});

		const results = await new AxeBuilder({ page })
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(results.violations).toEqual([]);
	});

	test('no horizontal overflow at phone width', async ({ page }) => {
		await page.setViewportSize({ width: 320, height: 640 });
		await page.goto('/login');
		const overflow = await page.evaluate(
			() => document.documentElement.scrollWidth - document.documentElement.clientWidth,
		);
		expect(overflow).toBeLessThanOrEqual(1);
	});

	test('anonymous API reads are refused', async ({ request }) => {
		const response = await request.get('/api/v1/timelines/home');
		expect([401, 403]).toContain(response.status());
	});
});
