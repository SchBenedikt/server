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
	const response = await page.request.fetch(path, {
		method,
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: data === undefined ? undefined : JSON.stringify(data),
	});
	return response;
}

test.describe('core social journey (#198)', () => {
	test('follow, like, boost and reply propagate to author notifications and counts', async ({ browser }) => {
		const aliceCtx = await browser.newContext();
		const bobCtx = await browser.newContext();
		const alice = await aliceCtx.newPage();
		const bob = await bobCtx.newPage();

		const aliceCsrf = await signIn(alice, 'alice');
		const bobCsrf = await signIn(bob, 'bob');
		const marker = `journey-${Date.now().toString(36)}`;

		// Alice publishes.
		const created = await api(alice, aliceCsrf, 'POST', '/api/v1/posts', {
			content: marker,
			visibility: 'public',
		});
		expect(created.ok(), 'alice post created').toBeTruthy();
		const { post } = (await created.json()) as { post?: Json };
		const postId = post?.id as string;
		expect(postId).toBeTruthy();

		// Bob follows alice, then likes, boosts and replies to the post.
		const follow = await api(bob, bobCsrf, 'POST', '/api/v1/accounts/alice/follow', {});
		expect(follow.ok(), 'bob follows alice').toBeTruthy();

		const like = await api(bob, bobCsrf, 'POST', `/api/v1/posts/${encodeURIComponent(postId)}/like`, {});
		expect(like.ok(), 'bob likes the post').toBeTruthy();

		const boost = await api(bob, bobCsrf, 'POST', `/api/v1/posts/${encodeURIComponent(postId)}/boost`, {});
		expect(boost.ok(), 'bob boosts the post').toBeTruthy();

		const reply = await api(bob, bobCsrf, 'POST', '/api/v1/posts', {
			content: `${marker}-reply`,
			visibility: 'public',
			in_reply_to_id: postId,
		});
		expect(reply.ok(), 'bob replies').toBeTruthy();

		// Alice's notification feed reports the interactions.
		const notifications = await api(alice, aliceCsrf, 'GET', '/api/v1/notifications?limit=50');
		expect(notifications.ok()).toBeTruthy();
		const types = ((await notifications.json()).notifications as Array<{ type: string }>)
			.map((n) => n.type);
		for (const expected of ['follow', 'favourite', 'reblog']) {
			expect(types, `alice sees a ${expected} notification`).toContain(expected);
		}

		// The interaction endpoint reports the new counts to any reader.
		const interactions = await api(
			alice, aliceCsrf, 'GET',
			`/api/v1/host/interactions?ids=${encodeURIComponent(postId)}`,
		);
		expect(interactions.ok()).toBeTruthy();
		const state = ((await interactions.json()).interactions as Record<string, Json>)[postId];
		expect(state, 'interaction state for the post').toBeTruthy();
		expect(state!.favourites_count).toBe(1);
		expect(state!.reblogs_count).toBe(1);
		expect(state!.replies_count).toBe(1);

		// The unlike/unboost round-trip must return the counts to zero.
		const unlike = await api(bob, bobCsrf, 'DELETE', `/api/v1/posts/${encodeURIComponent(postId)}/like`, {});
		expect(unlike.ok(), 'bob unlikes').toBeTruthy();
		const unboost = await api(bob, bobCsrf, 'DELETE', `/api/v1/posts/${encodeURIComponent(postId)}/boost`, {});
		expect(unboost.ok(), 'bob unboosts').toBeTruthy();

		const after = await api(
			alice, aliceCsrf, 'GET',
			`/api/v1/host/interactions?ids=${encodeURIComponent(postId)}`,
		);
		const stateAfter = ((await after.json()).interactions as Record<string, Json>)[postId];
		expect(stateAfter!.favourites_count).toBe(0);
		expect(stateAfter!.reblogs_count).toBe(0);

		await aliceCtx.close();
		await bobCtx.close();
	});
});
