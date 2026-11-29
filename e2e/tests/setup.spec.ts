import { expect, test } from '@playwright/test';
import { spawn, type ChildProcess } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

/**
 * Fresh-instance web setup (#190): the main e2e server already has fixture
 * accounts, so this spec boots a second, unseeded instance on its own port,
 * issues the one-time setup token and drives the /setup wizard end to end.
 */

const SETUP_PORT = Number(process.env.ALOHASOCIAL_E2E_SETUP_PORT ?? 4273);
const SETUP_BASE = `http://127.0.0.1:${SETUP_PORT}`;
const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PASSWORD = 'setup-e2e-password-1';

let server: ChildProcess | undefined;
let setupUrl = '';

function bootFreshInstance(): Promise<string> {
	return new Promise((resolve, reject) => {
		// The setup instance must stay isolated: inheriting the suite's
		// ALOHASOCIAL_E2E_DB_DSN would point it at the main instance's
		// database, which already has accounts and would refuse setup.
		const { ALOHASOCIAL_E2E_DB_DSN: _unusedDsn, ...env } = process.env;
		server = spawn('php', ['bin/e2e-serve.php', String(SETUP_PORT)], {
			cwd: ROOT,
			// Own process group so teardown can kill the php -S workers too;
			// terminating only the wrapper orphans them holding the port.
			detached: true,
			env: {
				...env,
				ALOHASOCIAL_E2E_PORT: String(SETUP_PORT),
				ALOHASOCIAL_E2E_NO_SEED: '1',
				ALOHASOCIAL_E2E_SETUP_TOKEN: '1',
			},
			stdio: ['ignore', 'pipe', 'pipe'],
		});

		let buffer = '';
		const timer = setTimeout(() => reject(new Error(`Setup instance did not print a token. Output:\n${buffer}`)), 90_000);
		server.stdout?.on('data', (chunk: Buffer) => {
			buffer += chunk.toString();
			const match = buffer.match(/SETUP_URL=(\S+)/);
			if (match !== null) {
				clearTimeout(timer);
				resolve(match[1]);
			}
		});
		server.stderr?.on('data', (chunk: Buffer) => {
			buffer += chunk.toString();
		});
		server.on('exit', (code) => {
			if (setupUrl === '') {
				clearTimeout(timer);
				reject(new Error(`Setup instance exited with ${code}. Output:\n${buffer}`));
			}
		});
	});
}

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);

test.beforeAll(async () => {
	setupUrl = await bootFreshInstance();
});

test.afterAll(() => {
	if (server?.pid !== undefined) {
		try {
			process.kill(-server.pid, 'SIGTERM');
		} catch {
			server.kill('SIGTERM');
		}
	}
});

async function waitForServer(): Promise<void> {
	const deadline = Date.now() + 30_000;
	while (Date.now() < deadline) {
		try {
			const response = await fetch(`${SETUP_BASE}/login`);
			if (response.ok) {
				return;
			}
		} catch {
			// not listening yet
		}
		await new Promise((resolve) => setTimeout(resolve, 250));
	}
	throw new Error(`Setup instance on ${SETUP_BASE} never came up`);
}

test('an invalid setup token shows the locked page', async ({ page }) => {
	await waitForServer();
	const response = await page.goto(`${SETUP_BASE}/setup?token=not-a-real-token`);
	expect(response?.status()).toBe(403);
	await expect(page.locator('h2')).toHaveText('Setup is locked');
	await expect(page.locator('form')).toHaveCount(0);
});

test('the wizard creates the first administrator and closes setup', async ({ page }) => {
	await page.goto(setupUrl);
	await expect(page.locator('h1')).toHaveText('Set up your instance');
	await expect(page.locator('input[name="url"]')).toHaveValue(SETUP_BASE);

	await page.locator('#setup-name').fill('Setup E2E');
	await page.locator('#setup-description').fill('Fresh-instance wizard coverage');
	await page.locator('#setup-contact').fill('admin@setup-e2e.test');
	await page.locator('#setup-handle').fill('root');
	await page.locator('#setup-email').fill('root@setup-e2e.test');
	await page.locator('#setup-display-name').fill('Root Admin');
	// Optional SMTP fields ride the same form; the wizard must accept them
	// without requiring a reachable server (delivery stays queued in tests).
	await page.locator('#setup-mail-transport').selectOption('smtp');
	await page.locator('#setup-smtp-host').fill('smtp.setup-e2e.test');
	await page.locator('#setup-smtp-port').fill('2525');
	await page.locator('#setup-smtp-encryption').selectOption('tls');
	await page.locator('#setup-smtp-user').fill('alohasocial');
	await page.locator('#setup-smtp-password').fill('e2e-smtp-secret');
	await page.locator('#setup-mail-from').fill('postmaster@setup-e2e.test');
	await page.locator('#setup-password').fill(PASSWORD);
	await page.locator('#setup-password-confirm').fill(PASSWORD);
	await page.locator('button[type="submit"]').click();

	await page.waitForURL(/\/login\?setup=1/, { timeout: 15_000 });
	await expect(page.locator('body')).toContainText('Setup E2E');

	// The one-time token is consumed and the instance is no longer fresh, so
	// web setup reports itself closed instead of accepting the replayed link.
	const token = new URL(setupUrl).searchParams.get('token') ?? '';
	await page.goto(`${SETUP_BASE}/setup?token=${token}`);
	await expect(page.locator('body')).toContainText('Web setup is closed');

	// The created administrator can actually sign in and reach the admin UI.
	await page.goto(`${SETUP_BASE}/login`);
	await page.locator('input[name="handle"]').fill('root');
	await page.locator('input[name="password"]').fill(PASSWORD);
	await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
	await page.waitForURL(/\/app/, { timeout: 15_000 });
	await page.goto(`${SETUP_BASE}/app#/admin/overview`);
	await expect(page.locator('.a-admin-health__item, .a-admin, main').first()).toBeVisible({ timeout: 15_000 });
});
