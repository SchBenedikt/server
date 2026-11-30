import { expect, test, type Page } from '@playwright/test';

/**
 * TLS-terminating proxy leg (#198). e2e/scripts/tls-serve.mjs boots the
 * disposable instance behind a self-signed TLS proxy and publishes
 * ALOHASOCIAL_E2E_TLS_URL; CI runs this spec with
 * ALOHASOCIAL_E2E_BASE_URL pointed at that https origin. Without the env
 * var the spec skips so the plain `npm test` run stays green.
 *
 * The point is the deployment shape: users reach the app over HTTPS and a
 * proxy forwards plain HTTP, so cookies, CSRF and same-origin API calls
 * must all survive the scheme change.
 */

const PASSWORD = 'e2e-smoke-password';

const tlsEnabled = Boolean(process.env.ALOHASOCIAL_E2E_TLS_URL);

interface Json {
	[key: string]: unknown;
}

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

async function api(
	page: Page,
	csrf: string,
	method: string,
	path: string,
	data?: unknown,
): Promise<{ status: number; body: Json }> {
	const response = await page.request.fetch(path, {
		method,
		headers: {
			'X-CSRF-Token': csrf,
			...(data === undefined ? {} : { 'Content-Type': 'application/json' }),
		},
		data: data === undefined ? undefined : JSON.stringify(data),
	});
	let body: Json = {};
	try {
		body = (await response.json()) as Json;
	} catch {
		// 204s and empty bodies carry no JSON.
	}
	return { status: response.status(), body };
}

test.describe('TLS-terminating proxy journeys (#198)', () => {
	test.skip(!tlsEnabled, 'ALOHASOCIAL_E2E_TLS_URL is not set; the TLS harness is not running');

	test('login page and readiness probe answer over https', async ({ page }) => {
		await page.goto('/login');
		expect(new URL(page.url()).protocol).toBe('https:');
		await expect(page.locator('input[name="handle"]')).toBeVisible();

		const ready = await page.request.get('/readyz');
		expect(ready.ok(), 'readyz answers through the TLS proxy').toBeTruthy();
	});

	test('sign-in, post, like and logout survive TLS termination', async ({ page }) => {
		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');
		expect(new URL(page.url()).protocol).toBe('https:');

		const marker = `tls-${Date.now().toString(36)}`;
		const created = await api(page, csrf, 'POST', '/api/v1/posts', {
			content: marker,
			visibility: 'public',
		});
		expect(created.status, 'post created over TLS').toBe(201);
		const postId = String((created.body.post as Json | undefined)?.id ?? '');
		expect(postId).not.toBe('');

		const read = await api(page, csrf, 'GET', `/api/v1/posts/${encodeURIComponent(postId)}`);
		expect(read.status, 'post readable over TLS').toBe(200);

		const like = await api(page, csrf, 'POST', `/api/v1/posts/${encodeURIComponent(postId)}/like`, {});
		expect(like.status, 'like accepted over TLS').toBeLessThan(300);

		const logout = await page.request.post('/logout', {
			headers: { 'X-CSRF-Token': csrf },
		});
		expect(logout.ok(), 'logout succeeds over TLS').toBeTruthy();
		const afterLogout = await page.request.get('/api/v1/timelines/home');
		expect([401, 403]).toContain(afterLogout.status());
	});
});
