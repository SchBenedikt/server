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

test.describe('onboarding card (#196)', () => {
	test('steps reflect real account progress and dismissal persists', async ({ page }) => {
		// A brand-new account created by the administrator: no bio, no
		// follows, no starter pack, no posts — every step starts undone.
		const adminCsrf = await signIn(page, 'admin');
		expect(adminCsrf).not.toBe('');

		const handle = `newbie-${Date.now().toString(36)}`;
		const created = await page.request.post('/api/v1/host/admin/users', {
			headers: { 'X-CSRF-Token': adminCsrf, 'Content-Type': 'application/json' },
			data: {
				handle,
				email: `${handle}@example.test`,
				password: PASSWORD,
			},
		});
		expect(created.status(), 'admin creates the account').toBe(201);

		await page.context().clearCookies();
		const csrf = await signIn(page, handle);
		expect(csrf).not.toBe('');

		await page.goto('/app');
		const card = page.locator('.a-onboarding');
		await expect(card).toBeVisible({ timeout: 15_000 });
		await expect(card).toContainText('0 of 4 done');

		// The first post flips exactly the "Write your first post" step.
		const post = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: `Hello from ${handle}`, visibility: 'public' },
		});
		expect(post.ok(), 'first post created').toBeTruthy();

		await page.reload();
		await expect(card).toContainText('1 of 4 done', { timeout: 15_000 });

		// Dismissal is a server-side preference: the card must stay gone
		// after a reload, not just until the next navigation.
		await card.getByRole('button', { name: 'Dismiss' }).click();
		await expect(card).toHaveCount(0);
		await page.reload();
		await expect(page.locator('.a-onboarding')).toHaveCount(0);
	});
});
