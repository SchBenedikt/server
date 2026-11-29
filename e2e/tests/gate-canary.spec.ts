import { expect, test, type Page } from '@playwright/test';

/**
 * Failure-detection canary (#198).
 *
 * This spec is skipped by default. The CI "Failure-detection canary" step
 * runs it alone with E2E_GATE_CANARY=1 and requires Playwright to exit
 * non-zero: it injects a 500 on post creation, then performs the same
 * assertion the release gate makes. If the gate ever stopped noticing API
 * errors, the canary would pass and the step would fail the build.
 */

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

test('an injected API error must fail the gate', async ({ page }) => {
	test.skip(
		process.env.E2E_GATE_CANARY !== '1',
		'canary only runs in the dedicated failure-detection step',
	);

	const csrf = await signIn(page, 'alice');
	expect(csrf).not.toBe('');

	// Intercept inside the page so the injected failure is indistinguishable
	// from a real server error to the code under test.
	await page.route('**/api/v1/posts', (route) => {
		if (route.request().method() === 'POST') {
			return route.fulfill({
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify({
					error: { code: 'gate_canary', message: 'Injected failure.', request_id: 'req_gate_canary' },
				}),
			});
		}
		return route.continue();
	});

	const status = await page.evaluate(async (token) => {
		const response = await fetch('/api/v1/posts', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
			body: JSON.stringify({ content: 'gate canary post', visibility: 'public' }),
		});
		return response.status;
	}, csrf);

	// The gate asserts creation succeeds; the injected 500 must break it.
	expect(status, 'post creation under injected API failure').toBe(201);
});
