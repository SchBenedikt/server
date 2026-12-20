import { defineConfig } from '@playwright/test';

const port = Number(process.env.ALOHASOCIAL_E2E_PORT ?? 4173);
// ALOHASOCIAL_E2E_BASE_URL points the suite at an already-running instance —
// the compose-smoke release leg runs the journeys against the production
// image instead of the disposable `php -S` boot, so the webServer is skipped.
// ALOHASOCIAL_E2E_PORT still names the port: specs derive the log-mail
// directory and the verification/reset links from it.
const externalBaseURL = process.env.ALOHASOCIAL_E2E_BASE_URL;
const baseURL = externalBaseURL ?? `http://127.0.0.1:${port}`;

export default defineConfig({
	testDir: './tests',
	timeout: 30_000,
	retries: process.env.CI ? 1 : 0,
	workers: 1,
	reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
	use: {
		baseURL,
		// Pin the browser locale so local runs on a non-English machine match
		// CI and the visual baselines; the German-locale spec sets the account
		// preference explicitly and is unaffected.
		locale: 'en-US',
		trace: 'retain-on-failure',
	},
	// Visual baselines (tests/visual.spec.ts): animation/caret noise is
	// disabled by the screenshot itself; the small pixel allowance absorbs
	// sub-pixel antialiasing variance between local and CI Chromium builds
	// while still catching layout regressions.
	expect: {
		toHaveScreenshot: {
			maxDiffPixelRatio: 0.01,
			animations: 'disabled',
			caret: 'hide',
		},
	},
	webServer: externalBaseURL
		? undefined
		: {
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
			// Phone-class viewport coverage for the core journeys (#198):
			// mobile.spec.ts is the shell/overflow canary and
			// mobile-journeys.spec.ts runs the key signed-in journeys at
			// 390×844. The full suite stays desktop.
			name: 'mobile',
			use: {
				browserName: 'chromium',
				viewport: { width: 390, height: 844 },
				isMobile: true,
				hasTouch: true,
			},
			testMatch: ['mobile.spec.ts', 'mobile-journeys.spec.ts'],
		},
		{
			// TLS-terminating proxy leg (#198): only runs when the TLS harness
			// (e2e/scripts/tls-serve.mjs) published ALOHASOCIAL_E2E_TLS_URL.
			// The spec skips itself otherwise so plain `npm test` stays green.
			name: 'tls',
			use: {
				browserName: 'chromium',
				ignoreHTTPSErrors: true,
			},
			testMatch: 'tls.spec.ts',
		},
	],
});
