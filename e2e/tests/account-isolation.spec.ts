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

test.describe('account isolation on a shared browser (#172)', () => {
	test('a second account never sees the first account\'s feed or session', async ({ page }) => {
		const marker = `private-${Date.now().toString(36)}`;

		const bobCsrf = await signIn(page, 'bob');
		const unfollow = await page.request.delete('/api/v1/accounts/alice/follow', {
			headers: { 'X-CSRF-Token': bobCsrf },
		});
		expect(unfollow.status(), 'the privacy check starts with a non-follower').toBe(200);
		await page.context().clearCookies();

		const csrf = await signIn(page, 'alice');
		expect(csrf).not.toBe('');

		// A followers-only post: public content legitimately reaches bob's
		// for-you feed, but this marker must never leave alice's audience.
		const created = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: marker, visibility: 'followers' },
		});
		expect(created.ok(), 'alice publishes her post').toBeTruthy();

		// Positive control: alice really can see the marker on her profile.
		await page.goto('/app#/u/alice');
		await expect(page.locator('body')).toContainText(marker, { timeout: 15_000 });

		// Signing out must end the session server-side, not just in the UI.
		// /app serves the shell to anyone; the proof is that account APIs
		// now refuse the old cookie.
		const logout = await page.request.post('/logout', {
			headers: { 'X-CSRF-Token': csrf },
			form: { _csrf: csrf },
		});
		expect(logout.ok(), 'logout succeeds').toBeTruthy();
		const anonymous = await page.request.get('/api/v1/timelines/home');
		expect(anonymous.status(), 'feed API refuses the signed-out cookie').toBe(401);

		// Bob signs in on the same browser profile.
		await signIn(page, 'bob');
		const aliceRelationship = await page.request.get('/api/v1/accounts/alice');
		const relationshipBody = await aliceRelationship.json() as { account?: { relationship?: { following?: boolean } } };
		expect(relationshipBody.account?.relationship?.following).toBe(false);
		const feedLoaded = page.waitForResponse(
			(response) => response.url().includes('/api/v1/timelines/home') && response.ok(),
			{ timeout: 15_000 },
		);
		await page.goto('/app');
		await feedLoaded;
		await expect(page.locator('body')).not.toContainText(marker);

		// The author's own profile is the other place the post legitimately
		// lives; a non-follower must not see it there either.
		const statusesLoaded = page.waitForResponse(
			(response) => response.url().includes('/api/v1/accounts/alice/statuses') && response.ok(),
			{ timeout: 15_000 },
		);
		await page.goto('/app#/u/alice');
		await statusesLoaded;
		await expect(page.locator('body')).not.toContainText(marker);
		await page.goto('/app');

		// Account-scoped client state: nothing keyed to alice may be readable
		// as bob. Drafts are namespaced per handle, so bob's storage view must
		// not contain alice's draft slot contents.
		const draftLeak = await page.evaluate(() => {
			const keys = Object.keys(localStorage).filter((key) => key.startsWith('aloha.draft.v1.alice'));
			return keys.map((key) => localStorage.getItem(key));
		});
		// A draft alice never wrote cannot exist; if one does it must not hold
		// her post marker.
		for (const draft of draftLeak) {
			expect(draft ?? '').not.toContain(marker);
		}
	});
});
