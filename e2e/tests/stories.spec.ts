import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';
const PIXEL_PNG = Buffer.from(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
	'base64',
);

async function signIn(page: Page, handle: string): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
}

test.describe('stories (#181)', () => {
	test('a shared story shows its expiry and can be deleted', async ({ page }) => {
		await signIn(page, 'alice');
		await page.goto('/app');

		const marker = `story-${Date.now().toString(36)}`;
		await page.getByRole('button', { name: 'Share a story' }).click();
		await page.locator('.a-story-compose textarea').fill(marker);
		await page.getByRole('button', { name: 'Share story' }).click();

		// The story lands in the row; opening it shows the expiry line.
		const ownStory = page.locator('.a-story--own').last();
		await expect(ownStory).toBeVisible({ timeout: 15_000 });
		await ownStory.click();

		const viewer = page.locator('.a-story-viewer');
		await expect(viewer).toBeVisible();
		await expect(viewer.getByText(marker)).toBeVisible();
		await expect(viewer.locator('.a-story-viewer__head small')).toContainText('Expires');

		// Own stories can be removed from the viewer.
		await viewer.getByRole('button', { name: 'Delete' }).click();
		await expect(viewer).toHaveCount(0, { timeout: 10_000 });
	});

	test('a media story supports reactions, replies and viewer counts', async ({ page }) => {
		await signIn(page, 'alice');
		await page.goto('/app');

		const marker = `media-${Date.now().toString(36)}`;
		await page.getByRole('button', { name: 'Share a story' }).click();
		await page.locator('.a-story-compose__file input[type="file"]').setInputFiles({
			name: 'pixel.png',
			mimeType: 'image/png',
			buffer: PIXEL_PNG,
		});
		await page.locator('.a-story-compose textarea').fill(marker);
		await page.getByRole('button', { name: 'Share story' }).click();

		const ownStory = page.locator('.a-story--own').last();
		await expect(ownStory).toBeVisible({ timeout: 15_000 });
		await ownStory.click();

		const viewer = page.locator('.a-story-viewer');
		await expect(viewer).toBeVisible();
		await expect(viewer.locator('.a-story-viewer__media')).toBeVisible({ timeout: 10_000 });
		await expect(viewer.getByText(marker)).toBeVisible();

		// Private reactions aggregate and toggle off again.
		const heart = viewer.locator('.a-story-reaction', { hasText: '❤️' });
		await heart.click();
		await expect(viewer.locator('.a-story-reaction-chip', { hasText: '❤️' })).toBeVisible();
		await heart.click();
		await expect(viewer.locator('.a-story-reaction-chip', { hasText: '❤️' })).toHaveCount(0);

		// Private replies stay inside the story audience.
		await viewer.getByRole('button', { name: 'Reply' }).click();
		await viewer.locator('.a-story-reply-form input').fill('Nice pixels');
		await viewer.getByRole('button', { name: 'Send' }).click();
		await expect(viewer.getByText('Nice pixels')).toBeVisible();

		// The owner sees the viewer list for their own story.
		await viewer.getByRole('button', { name: /Seen by/ }).click();
		await expect(viewer.locator('.a-story-viewer__viewers')).toBeVisible();

		await viewer.getByRole('button', { name: 'Delete' }).click();
		await expect(viewer).toHaveCount(0, { timeout: 10_000 });
	});
});
