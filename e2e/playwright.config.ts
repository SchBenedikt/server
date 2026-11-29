import { defineConfig } from '@playwright/test';

const port = Number(process.env.ALOHASOCIAL_E2E_PORT ?? 4173);
const baseURL = `http://127.0.0.1:${port}`;

export default defineConfig({
	testDir: './tests',
	timeout: 30_000,
	retries: process.env.CI ? 1 : 0,
	workers: 1,
	reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
	use: {
		baseURL,
		trace: 'retain-on-failure',
	},
	webServer: {
		// Boots a disposable instance (migrations + two accounts) and serves it
		// with `php -S`; the script stays in the foreground for the run.
		command: 'php ../bin/e2e-serve.php',
		url: `${baseURL}/login`,
		reuseExistingServer: !process.env.CI,
		timeout: 90_000,
	},
	projects: [
		{ name: 'chromium', use: { browserName: 'chromium' } },
		{
			// Phone-class viewport coverage for the core journeys (#198). The
			// full suite stays desktop; mobile.spec.ts is the mobile canary.
			name: 'mobile',
			use: {
				browserName: 'chromium',
				viewport: { width: 390, height: 844 },
				isMobile: true,
				hasTouch: true,
			},
			testMatch: 'mobile.spec.ts',
		},
	],
});
