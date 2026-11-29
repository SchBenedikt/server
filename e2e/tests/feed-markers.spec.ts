import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';
const MARKER_PATH = '/api/v1/markers/public';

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

async function createPost(page: Page, csrf: string, content: string): Promise<string> {
	const created = await page.request.post('/api/v1/posts', {
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: { content, visibility: 'public' },
	});
	expect(created.ok(), 'post created').toBeTruthy();
	return (await created.json()).post.id as string;
}

async function putMarker(page: Page, csrf: string, body: Record<string, unknown>): Promise<void> {
	const response = await page.request.fetch(MARKER_PATH, {
		method: 'PUT',
		headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
		data: body,
	});
	expect(response.ok(), 'marker write').toBeTruthy();
}

// Post timestamps have second precision and the unread check falls back to
// a same-second id coin flip, so the next post must land in a later second
// than the anchor's. Wait for the clock to pass the anchor's second —
// bounded and state-driven, unlike a fixed sleep.
async function waitForSecondAfter(anchorAt: string): Promise<void> {
	const anchorSecond = Math.floor(Date.parse(anchorAt) / 1000);
	await expect
		.poll(() => Math.floor(Date.now() / 1000) > anchorSecond, {
			timeout: 10_000,
			intervals: [50, 100, 250, 500],
		})
		.toBe(true);
}

test.describe('feed read markers (#173)', () => {
	test('a new post draws an unread boundary that marks the feed read', async ({ page }) => {
		page.on('console', (message) => {
			if (message.type() === 'warning' || message.type() === 'error') {
				console.log('BROWSER', message.type(), message.text());
			}
		});
		const csrf = await signIn(page, 'bob');
		expect(csrf).not.toBe('');

		const first = `read-a-${Date.now().toString(36)}`;
		await createPost(page, csrf, first);

		// Reset the marker before the feed ever loads so this run owns the
		// baseline regardless of what earlier journeys on the shared instance
		// already recorded — and no stale anchor can trigger a mark-read write.
		await putMarker(page, csrf, { reset: true });
		const cleared = await (await page.request.get(MARKER_PATH)).json();
		expect(cleared.marker, 'marker reset').toBeNull();

		// With no anchor, the first visit treats everything on screen as read
		// and writes the baseline marker.
		const baselineWrite = page.waitForResponse(
			(response) => response.url().includes(MARKER_PATH)
				&& response.request().method() === 'PUT',
			{ timeout: 20_000 },
		);
		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const feed = page.locator('.a-feed__list');
		await expect(feed.getByText(first)).toBeVisible({ timeout: 15_000 });
		await baselineWrite;

		const before = await (await page.request.get(MARKER_PATH)).json();
		expect(before.marker?.anchor_post_id, 'baseline marker').toBeTruthy();

		// Post timestamps have second precision; keep the posts in different
		// seconds so the unread comparison is not a same-second id coin flip.
		expect(before.marker?.anchor_at, 'baseline marker timestamp').toBeTruthy();
		await waitForSecondAfter(before.marker.anchor_at);

		// A second post lands at the top of the same feed.
		const second = `read-b-${Date.now().toString(36)}`;
		const postId = await createPost(page, csrf, second);

		await page.reload();
		await expect(feed.getByText(second)).toBeVisible({ timeout: 15_000 });

		// The unread divider sits between the new post and the read ones and
		// stays put while the feed is open.
		const divider = page.locator('.a-feed__unread');
		await expect(divider).toBeVisible({ timeout: 10_000 });
		await expect(divider).toContainText('1 new post');

		// Leaving the feed advances the anchor server-side to the newest post
		// on screen, so the next visit — on any device — shows nothing unread.
		await page.evaluate(() => { window.location.hash = '#/explore'; });
		await expect(page).toHaveURL(/#\/explore/);
		await expect
			.poll(async () => (await (await page.request.get(MARKER_PATH)).json()).marker?.anchor_post_id,
				{ timeout: 10_000 })
			.toBe(postId);

		await page.goto('/app');
		await expect(feed.getByText(second)).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('.a-feed__unread')).toHaveCount(0);
	});

	test('the unread divider offers an explicit mark-all-as-read action', async ({ page }) => {
		const csrf = await signIn(page, 'bob');
		expect(csrf).not.toBe('');

		await createPost(page, csrf, `markread-a-${Date.now().toString(36)}`);
		await putMarker(page, csrf, { reset: true });

		await page.goto('/app');
		await page.getByRole('tab', { name: 'Local' }).click();
		const feed = page.locator('.a-feed__list');
		await expect(feed.locator('.a-post').first()).toBeVisible({ timeout: 15_000 });

		// The first visit writes the baseline marker; wait for it so the next
		// post can be placed in a later timestamp second (see waitForSecondAfter).
		let anchorAt = '';
		await expect
			.poll(async () => {
				const stored = (await (await page.request.get(MARKER_PATH)).json()).marker;
				anchorAt = typeof stored?.anchor_at === 'string' ? stored.anchor_at : '';
				return anchorAt !== '';
			}, { timeout: 10_000 })
			.toBe(true);
		await waitForSecondAfter(anchorAt);

		const marker = `markread-b-${Date.now().toString(36)}`;
		const postId = await createPost(page, csrf, marker);

		await page.reload();
		await expect(feed.getByText(marker)).toBeVisible({ timeout: 15_000 });

		const divider = page.locator('.a-feed__unread');
		await expect(divider).toBeVisible({ timeout: 10_000 });

		// The explicit action advances the anchor without leaving the feed.
		await divider.getByRole('button', { name: 'Mark all as read' }).click();
		await expect(page.locator('.a-feed__unread')).toHaveCount(0, { timeout: 10_000 });
		await expect
			.poll(async () => (await (await page.request.get(MARKER_PATH)).json()).marker?.anchor_post_id,
				{ timeout: 10_000 })
			.toBe(postId);
	});
});
