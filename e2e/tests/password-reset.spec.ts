import { expect, test, type Page } from '@playwright/test';
import { readdirSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const PASSWORD = 'e2e-smoke-password';
const MAIL_DIR = join(tmpdir(), `aloha-e2e-mail-${process.env.ALOHASOCIAL_E2E_PORT ?? 4173}`);

async function signIn(page: Page, handle: string, password = PASSWORD): Promise<string> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(password);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
	return page.evaluate(() =>
		document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
	);
}

async function resetLinks(email: string, minCount = 1): Promise<string[]> {
	const port = process.env.ALOHASOCIAL_E2E_PORT ?? 4173;
	const deadline = Date.now() + 20_000;
	while (Date.now() < deadline) {
		const links = new Set<string>();
		let files: string[] = [];
		try {
			files = readdirSync(MAIL_DIR).filter((name) => name.endsWith('.eml'));
		} catch {
			// The mail directory only exists once the first message is written.
		}
		for (const file of files) {
			const message = readFileSync(join(MAIL_DIR, file), 'utf8');
			if (!message.includes(`To: ${email}`)) {
				continue;
			}
			const match = message.match(/reset-password\?token=([A-Za-z0-9_-]+)/);
			if (match !== null) {
				links.add(`http://127.0.0.1:${port}/reset-password?token=${match[1]}`);
			}
		}
		if (links.size >= minCount) {
			return [...links];
		}
		await new Promise((resolve) => setTimeout(resolve, 500));
	}
	throw new Error(`Expected ${minCount} reset mail(s) for ${email} in ${MAIL_DIR}`);
}

test.describe('password reset (#194)', () => {
	test('the emailed link changes the password and the old one stops working', async ({ page }) => {
		const adminCsrf = await signIn(page, 'admin');
		expect(adminCsrf).not.toBe('');

		const handle = `reset-${Date.now().toString(36)}`;
		const email = `${handle}@example.test`;
		const created = await page.request.post('/api/v1/host/admin/users', {
			headers: { 'X-CSRF-Token': adminCsrf, 'Content-Type': 'application/json' },
			data: { handle, email, password: PASSWORD },
		});
		expect(created.status(), 'admin creates the account').toBe(201);

		await page.context().clearCookies();

		// The forgot form answers generically; only the mailbox learns
		// whether the address exists.
		await page.goto('/forgot-password');
		await page.locator('input[name="identifier"]').fill(email);
		await page.locator('button[type="submit"]').first().click();
		await page.waitForTimeout(1500);

		const [link] = await resetLinks(email);
		await page.goto(link);

		const next = `reset-${Date.now().toString(36)}-pw`;
		await page.locator('input[name="password"]').fill(next);
		await page.locator('input[name="password_confirm"]').fill(next);
		await page.locator('button[type="submit"]').first().click();
		await page.waitForURL(/\/login/, { timeout: 15_000 });

		// The new password signs in; the old one must not.
		await signIn(page, handle, next);
		await page.context().clearCookies();

		await page.goto('/login');
		await page.locator('input[name="handle"]').fill(handle);
		await page.locator('input[name="password"]').fill(PASSWORD);
		await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
		await page.waitForTimeout(1500);
		expect(page.url()).not.toContain('/app');
	});
});
