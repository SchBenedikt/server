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

async function api(page: Page, csrf: string, method: string, path: string, data?: unknown) {
	const response = await page.request.fetch(path, {
		method,
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: data === undefined ? undefined : JSON.stringify(data),
	});
	expect(response.ok(), `${method} ${path}`).toBeTruthy();
	return response.json();
}

test.describe('grouped conversations (#173)', () => {
	test('a reply chain collapses into one expandable card on the Following feed', async ({ page }) => {
		const aliceCsrf = await signIn(page, 'alice');
		const origin = new URL(page.url()).origin;

		const bobContext = await page.context().browser()!.newContext({ baseURL: origin });
		const bob = await bobContext.newPage();
		let bobCsrf = '';
		try {
			bobCsrf = await signIn(bob, 'bob');
			expect(bobCsrf).not.toBe('');

			// bob follows alice so her posts land on his Following feed. The
			// follow is idempotent: a previous spec run may already have it.
			await api(bob, bobCsrf, 'POST', '/api/v1/accounts/alice/follow', {});

			// Grouped conversations are their own opt-in now; replies must
			// also be visible for the member rows inside the card.
			await api(bob, bobCsrf, 'PATCH', '/api/v1/host/preferences', { show_replies: true, grouped_conversations: true });
			const preferences = await api(bob, bobCsrf, 'GET', '/api/v1/host/preferences');
			expect(preferences.preferences.grouped_conversations).toBe(true);

			const stamp = Date.now().toString(36);
			const root = await api(page, aliceCsrf, 'POST', '/api/v1/posts', {
				content: `conv-root-${stamp}`,
				visibility: 'public',
			});
			const rootId = root.post.id as string;

			const bobReply = await api(bob, bobCsrf, 'POST', '/api/v1/posts', {
				content: `conv-bob-${stamp}`,
				visibility: 'public',
				in_reply_to_id: rootId,
			});
			const bobReplyId = bobReply.post.id as string;

			await api(page, aliceCsrf, 'POST', '/api/v1/posts', {
				content: `conv-alice-${stamp}`,
				visibility: 'public',
				in_reply_to_id: bobReplyId,
			});

			// The API contract: the newest reply anchors the group and carries
			// the verified parent context plus the other member reply.
			const home = await api(bob, bobCsrf, 'GET', '/api/v1/timelines/home?limit=20&grouped=true');
			const grouped = (home.posts ?? []).find(
				(post: { conversation?: { root?: { content?: string } | null } | null }) =>
					post.conversation?.root?.content?.includes(`conv-root-${stamp}`) === true,
			);
			expect(grouped, 'a grouped conversation on the home feed').toBeTruthy();
			// The anchor is one of the two replies; the other travels inside the
			// group payload as a member row.
			const member = grouped.conversation.replies.find(
				(reply: { content?: string }) =>
					typeof reply.content === 'string'
					&& (reply.content.includes(`conv-bob-${stamp}`) || reply.content.includes(`conv-alice-${stamp}`)),
			);
			expect(member, 'the non-anchor reply inside the group').toBeTruthy();

			// UI: the Following tab renders the collapsible group card. The
			// anchor post carries the group, so locate the card by either reply
			// text of this run.
			const homeTimelineRequests: string[] = [];
			bob.on('request', (request) => {
				const url = new URL(request.url());
				if (url.pathname === '/api/v1/timelines/home') {
					homeTimelineRequests.push(url.href);
				}
			});
			await bob.goto('/app');
			await bob.getByRole('tab', { name: 'Following' }).click();
			expect(
				homeTimelineRequests.some((url) => new URL(url).searchParams.get('grouped') === 'true'),
				'the first home-feed request carries the saved conversation grouping preference',
			).toBe(true);
			const stampRe = new RegExp(`conv-(bob|alice)-${stamp}`);
			const card = bob.locator('.a-feed__list .a-post', { hasText: stampRe }).first();
			await expect(card).toBeVisible({ timeout: 15_000 });

			const conv = card.locator('.a-conv');
			await expect(conv).toBeVisible();
			await expect(conv.getByText('conv-root-' + stamp)).toBeVisible();
			const memberText = conv.locator('.a-conv__reply', { hasText: stampRe });
			await expect(memberText).toHaveCount(1);

			const toggle = conv.locator('.a-conv__toggle');
			await expect(toggle).toHaveAttribute('aria-expanded', 'true');
			await toggle.click();
			await expect(toggle).toHaveAttribute('aria-expanded', 'false');
			await expect(memberText).toHaveCount(0);
			await toggle.click();
			await expect(memberText).toHaveCount(1);
		} finally {
			// Visiting the Following feed writes bob's `home` read marker and the
			// preference patch persists — restore both so later marker specs on
			// the shared instance still see a clean baseline.
			await bob.request.fetch('/api/v1/markers/home', {
				method: 'PUT',
				headers: { 'X-CSRF-Token': bobCsrf, 'Content-Type': 'application/json' },
				data: JSON.stringify({ reset: true }),
			}).catch(() => undefined);
			await bob.request.fetch('/api/v1/host/preferences', {
				method: 'PATCH',
				headers: { 'X-CSRF-Token': bobCsrf, 'Content-Type': 'application/json' },
				data: JSON.stringify({ show_replies: false, grouped_conversations: false }),
			}).catch(() => undefined);
			await bobContext.close();
		}
	});
});
