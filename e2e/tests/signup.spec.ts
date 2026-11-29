import { expect, test, type Page } from '@playwright/test';
import { readdirSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const PASSWORD = 'e2e-smoke-password';
const MAIL_DIR = join(tmpdir(), `aloha-e2e-mail-${process.env.ALOHASOCIAL_E2E_PORT ?? 4173}`);

async function signIn(page: Page, handle: string, password = PASSWORD): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(password);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
}

async function signUp(page: Page, fields: { handle: string; email: string; password: string; invite?: string }): Promise<void> {
	await page.goto('/signup');
	await expect(page.locator('#handle')).toBeVisible();
	await page.locator('#handle').fill(fields.handle);
	await page.locator('#email').fill(fields.email);
	await page.locator('#display_name').fill('E2E User');
	if (fields.invite !== undefined) {
		await page.locator('#invite').fill(fields.invite);
	}
	await page.locator('#password').fill(fields.password);
	await page.locator('button[type="submit"]').click();
}

async function attemptSignIn(page: Page, handle: string, password: string): Promise<void> {
	await page.goto('/login');
	await page.locator('input[name="handle"]').fill(handle);
	await page.locator('input[name="password"]').fill(password);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForTimeout(1500);
}

/**
 * The log mail transport writes one .eml per message; the worker delivers
 * the outbox every tick, so poll briefly for the messages addressed to the
 * fresh account and return their verification links.
 */
async function verificationLinks(email: string, minCount = 1): Promise<string[]> {
	const port = process.env.ALOHASOCIAL_E2E_PORT ?? 4173;
	const deadline = Date.now() + 15_000;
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
			const match = message.match(/verify-email\?token=([A-Za-z0-9_-]+)/);
			if (match !== null) {
				links.add(`http://127.0.0.1:${port}/verify-email?token=${match[1]}`);
			}
		}
		if (links.size >= minCount) {
			return [...links];
		}
		await new Promise((resolve) => setTimeout(resolve, 500));
	}
	throw new Error(`Expected ${minCount} verification mail(s) for ${email} in ${MAIL_DIR}`);
}

async function adminCsrf(page: Page): Promise<string> {
	await signIn(page, 'admin');
	const csrf = await page.evaluate(() =>
		document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
	);
	expect(csrf, 'admin session exposes a CSRF token').not.toBe('');
	return csrf;
}

test.describe('registration lifecycle (#194)', () => {
	test('signup verifies email, waits for approval, admin approval unlocks sign-in', async ({ page }) => {
		// Unique handle: the local webServer is reused across runs, so a fixed
		// handle would collide with the account from a previous run.
		const handle = `carol${Date.now().toString(36)}`;
		const email = `${handle}@example.test`;
		const password = 'carol-e2e-password';

		// The e2e instance runs with registrations, email verification and
		// admin approval all enabled.
		await signUp(page, { handle, email, password });
		await page.waitForURL(/\/login\?verify=1/, { timeout: 15_000 });

		// The account cannot sign in before the mailed link is consumed.
		await attemptSignIn(page, handle, password);
		expect(page.url()).not.toContain('/app');

		const [staleLink] = await verificationLinks(email);

		// Requesting a fresh link retires the outstanding token.
		await page.goto('/verify-email');
		await page.locator('#identifier').fill(email);
		await page.locator('button[type="submit"]').click();
		await expect(page.locator('body')).toContainText('Verification email sent');

		const links = await verificationLinks(email, 2);
		const link = links.find((candidate) => candidate !== staleLink);
		expect(link, 'resend issued a fresh verification link').toBeTruthy();

		await page.goto(staleLink!);
		await expect(page.locator('body')).toContainText('Verification failed');

		await page.goto(link!);
		await expect(page.locator('body')).toContainText('Email verified');

		// Verification links are single-use.
		await page.goto(link!);
		await expect(page.locator('body')).toContainText('Verification failed');

		// Mailbox proof moves the account to the approval stage: still no
		// sign-in until an administrator enables it.
		await attemptSignIn(page, handle, password);
		expect(page.url()).not.toContain('/app');

		const csrf = await adminCsrf(page);
		const users = await page.request.get(`/api/v1/host/admin/users?query=${handle}`);
		expect(users.ok()).toBeTruthy();
		const listing = await users.json() as { users?: Array<{ id: string; handle?: string }> };
		const account = (listing.users ?? []).find((user) => user.handle === handle);
		expect(account, 'admin user list contains the new account').toBeTruthy();

		const enable = await page.request.post(
			`/api/v1/host/admin/users/${encodeURIComponent(account!.id)}/enable`,
			{ headers: { 'X-CSRF-Token': csrf } },
		);
		expect(enable.ok(), 'admin enable succeeds').toBeTruthy();

		await page.context().clearCookies();
		await signIn(page, handle, password);
	});

	test('closed registration still honours invitations: verification alone unlocks sign-in', async ({ page }) => {
		const csrf = await adminCsrf(page);
		const adminHeaders = { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' };

		try {
			const created = await page.request.post('/api/v1/host/admin/invitations', {
				headers: adminHeaders,
				data: { max_uses: 1 },
			});
			expect(created.ok(), 'admin creates an invitation').toBeTruthy();
			const { code } = await created.json() as { code: string };
			expect(code).toMatch(/^inv_/);

			// Close public registration through the same settings write the
			// admin console performs; the env file reload applies immediately.
			const closed = await page.request.post('/api/v1/host/admin/settings', {
				headers: adminHeaders,
				data: { registrations: false },
			});
			expect(closed.ok(), 'admin disables registrations').toBeTruthy();

			await page.context().clearCookies();
			await page.goto('/signup');
			// The form stays reachable while registration is closed — the
			// invitation field is the administrator's way back in.
			await expect(page.locator('body')).toContainText('Registration is closed');
			await expect(page.locator('#invite')).toBeVisible();
			await expect(page.locator('#handle')).toBeVisible();

			const handle = `dave${Date.now().toString(36)}`;
			const email = `${handle}@example.test`;
			const password = 'dave-e2e-password';

			// An invitation bypasses the closed registration and still counts
			// as the administrator's pre-approval.
			await signUp(page, { handle, email, password, invite: code });
			await page.waitForURL(/\/login\?verify=1/, { timeout: 15_000 });

			const [link] = await verificationLinks(email);
			await page.goto(link);
			await expect(page.locator('body')).toContainText('Email verified');

			// No admin step stands between the verified mailbox and a
			// working session.
			await page.context().clearCookies();
			await signIn(page, handle, password);
		} finally {
			// Leave the shared instance open for the remaining journeys.
			await page.context().clearCookies();
			await signIn(page, 'admin');
			const reopen = await page.request.post('/api/v1/host/admin/settings', {
				headers: {
					'X-CSRF-Token': await page.evaluate(() =>
						document.getElementById('aloha-social')?.getAttribute('data-csrf') ?? '',
					),
					'Content-Type': 'application/json',
				},
				data: { registrations: true },
			});
			expect(reopen.ok(), 'registrations re-enabled for other tests').toBeTruthy();
		}
	});
});
