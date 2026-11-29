import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';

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

async function api(page: Page, csrf: string, method: string, path: string, data?: unknown) {
	return page.request.fetch(path, {
		method,
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: data === undefined ? undefined : JSON.stringify(data),
	});
}

async function directContents(page: Page, csrf: string): Promise<string[]> {
	const response = await api(page, csrf, 'GET', '/api/v1/timelines/direct?limit=20');
	expect(response.ok(), 'direct timeline loads').toBeTruthy();
	const body = (await response.json()) as { posts?: Array<Json> };
	return (body.posts ?? []).map((p) => String(p.content ?? ''));
}

test.describe('direct messages (#198)', () => {
	test('a direct post reaches only the recipient and replies round-trip', async ({ browser }) => {
		const aliceCtx = await browser.newContext();
		const bobCtx = await browser.newContext();
		const alice = await aliceCtx.newPage();
		const bob = await bobCtx.newPage();

		const aliceCsrf = await signIn(alice, 'alice');
		const bobCsrf = await signIn(bob, 'bob');
		const marker = `dm-${Date.now().toString(36)}`;

		const sent = await api(alice, aliceCsrf, 'POST', '/api/v1/posts', {
			content: marker,
			visibility: 'direct',
			recipient_ids: ['bob'],
		});
		expect(sent.ok(), 'alice sends the direct post').toBeTruthy();
		const { post } = (await sent.json()) as { post?: Json };
		expect(post?.id).toBeTruthy();

		// Bob's direct timeline shows it; the marker never leaks to timelines.
		await expect.poll(() => directContents(bob, bobCsrf), { timeout: 10_000 })
			.toContain(marker);

		const home = await api(bob, bobCsrf, 'GET', '/api/v1/timelines/home?limit=50');
		const homeBody = (await home.json()) as { posts?: Array<Json> };
		const leaked = (homeBody.posts ?? []).some((p) => String(p.content ?? '') === marker);
		expect(leaked, 'direct post stays out of the home timeline').toBe(false);

		// Bob replies inside the conversation; alice sees the reply.
		const reply = await api(bob, bobCsrf, 'POST', '/api/v1/posts', {
			content: `${marker}-reply`,
			visibility: 'direct',
			in_reply_to_id: post!.id,
		});
		expect(reply.ok(), 'bob replies in the conversation').toBeTruthy();

		await expect.poll(() => directContents(alice, aliceCsrf), { timeout: 10_000 })
			.toContain(`${marker}-reply`);

		await aliceCtx.close();
		await bobCtx.close();
	});
});
