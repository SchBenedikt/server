import { expect, test, type Page } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';

const PASSWORD = 'e2e-smoke-password';
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

// Smallest valid PNG; the media service verifies the real mime type.
const PIXEL_PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
	'base64',
);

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

test.describe('media and transient states (#199)', () => {
	test('a media post opens an accessible lightbox and actions raise toasts', async ({ page }) => {
		const csrf = await signIn(page);
		expect(csrf).not.toBe('');

		const upload = await page.request.post('/api/v1/media', {
			headers: { 'X-CSRF-Token': csrf },
			multipart: {
				file: { name: 'pixel.png', mimeType: 'image/png', buffer: PIXEL_PNG },
				alt_text: 'A single red pixel',
			},
		});
		expect(upload.ok(), 'media upload succeeds').toBeTruthy();
		const { attachment } = await upload.json() as { attachment?: { id: string } };
		expect(attachment?.id).toBeTruthy();

		const created = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: {
				content: `Lightbox fixture ${Date.now().toString(36)}`,
				visibility: 'public',
				attachment_ids: [attachment!.id],
			},
		});
		expect(created.ok(), 'post with attachment is created').toBeTruthy();

		// A lone account's for-you feed stays empty; the profile lists its
		// own posts.
		await page.goto('/app#/u/alice');
		const mediaButton = page.locator('button.a-media__item').first();
		await expect(mediaButton).toBeVisible({ timeout: 15_000 });
		await mediaButton.click();

		const lightbox = page.locator('dialog.a-lightbox');
		await expect(lightbox).toBeVisible({ timeout: 10_000 });
		const lightboxResults = await new AxeBuilder({ page }).withTags(AXE_TAGS).analyze();
		expect(
			lightboxResults.violations.map((v) => `lightbox: ${v.id} (${v.impact}) ${v.help} — ${v.nodes.length} node(s)`),
		).toEqual([]);

		// Native dialog: Escape dismisses the lightbox.
		await page.keyboard.press('Escape');
		await expect(lightbox).toBeHidden({ timeout: 10_000 });

		// A successful action raises a transient toast; scan it while visible.
		const post = page.locator('.a-post', { hasText: 'Lightbox fixture' }).first();
		await post.locator('button[aria-label="Bookmark post"]').click();
		const toast = page.locator('.a-toast').first();
		await expect(toast).toBeVisible({ timeout: 10_000 });
		const toastResults = await new AxeBuilder({ page }).withTags(AXE_TAGS).analyze();
		expect(
			toastResults.violations.map((v) => `toast: ${v.id} (${v.impact}) ${v.help} — ${v.nodes.length} node(s)`),
		).toEqual([]);
	});

	test('the Media view lists local photo posts under the Local source', async ({ page }) => {
		const csrf = await signIn(page);
		expect(csrf).not.toBe('');
		const marker = `local-media-${Date.now().toString(36)}`;

		const upload = await page.request.post('/api/v1/media', {
			headers: { 'X-CSRF-Token': csrf },
			multipart: {
				file: { name: 'pixel.png', mimeType: 'image/png', buffer: PIXEL_PNG },
				alt_text: `${marker} image`,
			},
		});
		expect(upload.ok(), 'media upload succeeds').toBeTruthy();
		const { attachment } = await upload.json() as { attachment?: { id: string } };

		const created = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: {
				content: marker,
				visibility: 'public',
				content_warning: 'Fixture warning',
				attachment_ids: [attachment!.id],
			},
		});
		expect(created.ok(), 'post with attachment is created').toBeTruthy();

		await page.goto('/app#/media/photos');
		const feed = page.locator('.a-feed__list');
		// Federated only carries remote posts; select it explicitly (the
		// default scope is Local now). Wait for the Local page to settle
		// so the app is hydrated before the tab switch below.
		await expect(page.getByRole('tab', { name: 'Local' })).toHaveAttribute('aria-selected', 'true');
		await page.getByRole('tab', { name: 'Federated' }).click();
		await expect(page.getByRole('heading', { name: 'No photos yet' })).toBeVisible({ timeout: 15_000 });
		await expect(feed.getByText(marker)).toHaveCount(0);

		await page.getByRole('tab', { name: 'Local' }).click();
		// The post sits behind its content warning, so the card's body text
		// stays collapsed; assert the warning surface instead of raw text.
		await expect(
			feed.locator('.a-post', { hasText: marker }).locator('.a-post__cw'),
		).toBeVisible({ timeout: 15_000 });

		// The grid flattens the same filtered page into thumbnail cells that
		// open the post; a post behind a content warning carries a visible
		// chip and an accessible label so the warning is not silently dropped.
		await page.getByRole('tab', { name: 'Grid view' }).click();
		const cell = page.locator('.a-mediagrid__cell').first();
		await expect(cell).toBeVisible({ timeout: 15_000 });
		const cwCell = page.locator('.a-mediagrid__cell').filter({
			has: page.getByAltText(`${marker} image`),
		});
		await expect(cwCell).toHaveCount(1);
		await expect(cwCell).toHaveAttribute('aria-label', /Content warning/);
		await expect(cwCell).toBeVisible({ timeout: 15_000 });
		await expect(cwCell.locator('.a-mediagrid__cw')).toBeVisible();
		const gridResults = await new AxeBuilder({ page }).withTags(AXE_TAGS).analyze();
		expect(
			gridResults.violations.map((v) => `grid: ${v.id} (${v.impact}) ${v.help} — ${v.nodes.length} node(s)`),
		).toEqual([]);
		await cell.click();
		await expect(
			page.locator('.a-post', { hasText: marker }).first().locator('.a-post__cw'),
		).toBeVisible({ timeout: 15_000 });
	});
});
