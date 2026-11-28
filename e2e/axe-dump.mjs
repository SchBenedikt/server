import { chromium } from '@playwright/test';
import { AxeBuilder } from '@axe-core/playwright';

// Dumps axe violations for the login page, the guest app shell and the
// signed-in app shell against the disposable e2e instance on :4173.
const browser = await chromium.launch();
const page = await (await browser.newContext()).newPage();
const tags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

const scan = async (label) => {
	const res = await new AxeBuilder({ page }).withTags(tags).analyze();
	console.log('=== ' + label);
	for (const v of res.violations) {
		console.log(v.id, '(' + v.impact + ')', '-', v.help);
		for (const n of v.nodes) console.log('   ', n.html.slice(0, 160));
	}
};

await page.goto('http://127.0.0.1:4173/login');
await page.waitForTimeout(1500);
await scan('/login');

await page.goto('http://127.0.0.1:4173/app');
await page.waitForTimeout(2500);
await scan('/app guest');

await page.goto('http://127.0.0.1:4173/login');
await page.locator('input[name="handle"]').fill('alice');
await page.locator('input[name="password"]').fill('e2e-smoke-password');
await page.locator('button[type="submit"]').click();
await page.waitForURL('**/app**', { timeout: 15000 });
await page.waitForTimeout(3000);
await scan('/app signed-in');

await browser.close();
