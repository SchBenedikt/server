import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';

const PASSWORD = 'e2e-smoke-password';
const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];
const CLIP = readFileSync(join(dirname(fileURLToPath(import.meta.url)), '..', 'fixtures', 'clip.mp4'));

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

test.describe('shorts (#181)', () => {
	test('the Shorts view renders a muted vertical video card that opens the post', async ({ page }) => {
		const csrf = await signIn(page, 'bob');
		expect(csrf).not.toBe('');

		const upload = await page.request.post('/api/v1/media', {
			headers: { 'X-CSRF-Token': csrf },
			multipart: {
				file: { name: 'clip.mp4', mimeType: 'video/mp4', buffer: CLIP },
				alt_text: 'A one-second test clip',
			},
		});
		expect(upload.ok(), 'video upload succeeds').toBeTruthy();
		const { attachment } = await upload.json() as { attachment?: { id: string } };
		expect(attachment?.id).toBeTruthy();

		const marker = `shorts-${Date.now().toString(36)}`;
		const created = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: {
				content: marker,
				visibility: 'public',
				attachment_ids: [attachment!.id],
			},
		});
		expect(created.ok(), 'post with video is created').toBeTruthy();

		await page.goto('/app#/media/videos');
		await expect(page.getByRole('tab', { name: 'Local' })).toHaveAttribute('aria-selected', 'true');
		await page.getByRole('tab', { name: 'Federated' }).click();
		await expect(page.getByRole('heading', { name: 'No videos yet' })).toBeVisible({ timeout: 15_000 });
		await page.getByRole('tab', { name: 'Local' }).click();
		await page.getByRole('tab', { name: 'Shorts' }).click();

		const region = page.getByRole('region', { name: 'Shorts feed' });
		await expect(region).toBeVisible({ timeout: 15_000 });
		const card = region.locator('.a-shorts__card').first();
		await expect(card).toBeVisible({ timeout: 15_000 });
		await expect(card.locator('.a-shorts__caption')).toContainText(marker);
		await expect(card.locator('.a-shorts__author')).toContainText('bob');

		// Autoplay is muted-only: Vue binds `muted` as a DOM property.
		const video = card.locator('video');
		await expect(video).toHaveJSProperty('muted', true);

		const shortsResults = await new AxeBuilder({ page }).withTags(AXE_TAGS).analyze();
		expect(
			shortsResults.violations.map((v) => `shorts: ${v.id} (${v.impact}) ${v.help} — ${v.nodes.length} node(s)`),
		).toEqual([]);

		// The open-post action navigates to the post page.
		await card.getByRole('button', { name: 'Open post' }).click();
		await expect(page.locator('.a-post', { hasText: marker }).first()).toBeVisible({ timeout: 15_000 });
	});
});
