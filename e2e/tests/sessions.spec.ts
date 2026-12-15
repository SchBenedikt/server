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

async function feedStatus(page: Page): Promise<number> {
	const response = await page.request.get('/api/v1/timelines/home');
	return response.status();
}

test.describe('session management (#184)', () => {
	test('revoke-others ends the older session but keeps the current one', async ({ browser }) => {
		const first = await browser.newContext();
		const second = await browser.newContext();
		const firstPage = await first.newPage();
		const secondPage = await second.newPage();

		await signIn(firstPage);
		expect(await feedStatus(firstPage)).toBe(200);

		const csrf = await signIn(secondPage);
		expect(csrf).not.toBe('');

		// Both sessions are listed; exactly one is flagged current.
		const list = await secondPage.request.get('/api/v1/host/sessions');
		expect(list.ok()).toBeTruthy();
		const sessions = (await list.json()).sessions as Array<{ id: string; current: boolean }>;
		expect(sessions.length).toBeGreaterThanOrEqual(2);
		expect(sessions.filter((s) => s.current)).toHaveLength(1);

		const revoke = await secondPage.request.post('/api/v1/host/sessions/revoke-others', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: {},
		});
		expect(revoke.ok(), 'revoke-others succeeds').toBeTruthy();
		expect((await revoke.json()).revoked).toBeGreaterThanOrEqual(1);

		// The older session is dead server-side; the newer one still works.
		expect(await feedStatus(firstPage)).toBe(401);
		expect(await feedStatus(secondPage)).toBe(200);

		await first.close();
		await second.close();
	});

	test('revoking a single session by id ends only that session', async ({ browser }) => {
		const first = await browser.newContext();
		const second = await browser.newContext();
		const firstPage = await first.newPage();
		const secondPage = await second.newPage();

		await signIn(firstPage);
		// Capture this page's own session id while it is still the current
		// one. Picking "the first non-current entry" later is unreliable on
		// a shared instance: second-precision timestamps tie, and stale
		// sessions from earlier specs crowd the list.
		const beforeList = await firstPage.request.get('/api/v1/host/sessions');
		const beforeSessions = (await beforeList.json()).sessions as Array<{ id: string; current: boolean }>;
		const firstSession = beforeSessions.find((s) => s.current);
		expect(firstSession, 'first session is listed as current').toBeTruthy();

		const csrf = await signIn(secondPage);

		const list = await secondPage.request.get('/api/v1/host/sessions');
		const sessions = (await list.json()).sessions as Array<{ id: string; current: boolean }>;
		const other = sessions.find((s) => s.id === firstSession!.id);
		expect(other, 'the list exposes the other session id').toBeTruthy();

		const revoke = await secondPage.request.delete(`/api/v1/host/sessions/${other!.id}`, {
			headers: { 'X-CSRF-Token': csrf },
		});
		expect(revoke.ok(), 'single-session revoke succeeds').toBeTruthy();

		expect(await feedStatus(firstPage)).toBe(401);
		expect(await feedStatus(secondPage)).toBe(200);

		// A second revoke of the same id reports not-found rather than lying.
		const again = await secondPage.request.delete(`/api/v1/host/sessions/${other!.id}`, {
			headers: { 'X-CSRF-Token': csrf },
		});
		expect(again.status()).toBe(404);

		await first.close();
		await second.close();
	});
});
