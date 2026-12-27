import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'e2e-smoke-password';
const CORE_ROUTES = [
	['', 'home'], ['explore', 'explore'], ['search', 'search'], ['about', 'about'],
	['u/alice', 'profile'],
	['drafts', 'drafts'], ['archived', 'archived'], ['scheduled', 'scheduled'],
	['collections', 'collections'], ['starter-packs', 'starter-packs'], ['memories', 'memories'],
	['lists', 'lists'], ['filters', 'filters'], ['muted', 'muted'], ['blocked', 'blocked'],
	['follow-requests', 'follow-requests'], ['settings', 'settings'], ['kokua', 'kokua'],
] as const;
const ADMIN_SECTIONS = [
	'overview', 'users', 'reports', 'moderation', 'federation', 'communications',
	'queue', 'settings', 'announcements', 'pages', 'invitations', 'audit',
] as const;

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

// Same settle contract as the a11y sweep: boot splash gone, no skeleton
// still showing, finite animations finished, fonts loaded — otherwise
// the screenshot captures a mid-render frame and flakes.
async function settle(page: Page): Promise<void> {
	await expect(page.locator('.a-boot')).toHaveCount(0, { timeout: 15_000 });
	await expect(page.locator('.a-skeleton, .a-admin-skeleton')).toHaveCount(0, { timeout: 15_000 });
	await page.waitForFunction(
		() => document.getAnimations().every((animation) => {
			const timing = animation.effect?.getComputedTiming();
			return animation.playState !== 'running' || timing?.iterations === Infinity;
		}),
		undefined,
		{ timeout: 15_000 },
	);
	await page.evaluate(async () => {
		await document.fonts.ready;
	});
}

// Everything that legitimately changes while the suite runs on one shared
// instance: timestamps, instance/profile/admin counters, and the settings
// selects (earlier specs change alice's preferences). Masking them keeps
// the baselines about layout, not about suite-accumulated state.
// Earlier specs in the same run rename alice (release-gate) and create
// throwaway accounts; restore the seeded name so the profile/settings
// baselines stay deterministic regardless of suite order.
async function resetAliceName(page: Page, csrf: string): Promise<void> {
	const res = await page.request.patch('/api/v1/host/profile', {
		headers: { 'X-CSRF-Token': csrf },
		data: { display_name: 'alice' },
	});
	expect(res.ok(), 'alice display name reset').toBeTruthy();
	// The shell session snapshot still carries the mutated name (sidebar
	// avatar) until the next full load.
	await page.reload();
}

async function timeMask(page: Page) {
	// Hide volatile text without Playwright's opaque mask overlay or layout shifts.
	await page.evaluate(() => {
		const railPeople = Array.from(document.querySelectorAll<HTMLElement>('.a-rail__card'))
			.find((card) => card.querySelector('h2')?.textContent?.trim() === 'People you should know');
		railPeople?.setAttribute('data-visual-baseline-hide', '');
		const failureClasses = Array.from(document.querySelectorAll<HTMLElement>('.a-admin-stat'))
			.find((stat) => stat.querySelector('.a-admin-stat__label')?.textContent?.trim() === 'Failure classes');
		failureClasses?.setAttribute('data-visual-baseline-hide', '');
	});
	if (await page.locator('style[data-visual-baseline]').count() === 0) {
		const style = await page.addStyleTag({
			content: `
				time, .a-onboarding__lead, .a-rail .a-stats dd, .a-rail .a-tag-row__copy,
				.a-rail .a-person__copy, .a-profile__stats, .a-admin-stat__value,
				.a-admin-stat__meta, .a-settings select, .a-nav__badge { visibility: hidden !important; }
				.a-admin-table tbody td:nth-child(4), .a-admin-table tbody td:nth-child(5),
				.a-admin-table tbody td:nth-child(6) { visibility: hidden !important; }
				[data-visual-baseline-section="people"] .a-people,
				[data-visual-baseline-section="people"] .a-person,
				[data-visual-baseline-section="people"] .a-muted,
				[data-visual-baseline-hide] { display: none !important; }
				[data-visual-baseline-media] .a-feed__list,
				[data-visual-baseline-media] .a-feed__end { display: none !important; }
				[data-visual-baseline-section="people"] { min-height: 98px !important; }
				[data-visual-baseline-section="people"]::after {
					content: "As others post, you will discover them here.";
					display: block;
					margin-top: 16px;
					color: var(--a-muted);
					font-size: 13px;
					line-height: 1.55;
				}
			`,
		});
		await style.evaluate((element) => element.setAttribute('data-visual-baseline', ''));
	}
	return [];
}

async function normalizeExploreScreenshot(page: Page, featuredPostId: string): Promise<void> {
	await page.locator('[data-visual-baseline-section], [data-visual-baseline-hide], [data-visual-baseline-media]')
		.evaluateAll((elements) => {
			for (const element of elements) {
				element.removeAttribute('data-visual-baseline-section');
				element.removeAttribute('data-visual-baseline-hide');
				element.removeAttribute('data-visual-baseline-media');
			}
		});
	const peopleSection = page.locator('.a-explore-section').filter({
		has: page.getByRole('heading', { name: 'People', exact: true }),
	});
	await expect(peopleSection.locator('.a-people--wide, p.a-muted')).toBeVisible();
	await peopleSection.evaluate((section) => section.setAttribute('data-visual-baseline-section', 'people'));
	const freshSection = page.locator('.a-explore-section').filter({
		has: page.getByRole('heading', { name: 'Fresh from the network', exact: true }),
	});
	await expect(freshSection.locator('.a-feed__list, .a-empty')).toBeVisible();
	await page.evaluate((postId) => {
		const findSection = (title: string): HTMLElement | undefined => Array.from(
			document.querySelectorAll<HTMLElement>('.a-explore-section'),
		).find((section) => Array.from(section.querySelectorAll('h2')).some((heading) => heading.textContent?.trim() === title));
		const fresh = findSection('Fresh from the network');
		fresh?.setAttribute('data-visual-baseline-section', 'fresh');
		const videos = findSection('Videos');
		videos?.setAttribute('data-visual-baseline-hide', '');
		for (const item of fresh?.querySelectorAll('ol.a-feed__list > li') ?? []) {
			const postLink = item.querySelector<HTMLAnchorElement>('a[href^="#/p/"]');
			if (postLink?.getAttribute('href') !== `#/p/${postId}`) {
				item.setAttribute('data-visual-baseline-hide', '');
			}
		}
	}, featuredPostId);
	await timeMask(page);
	await expect(page.locator('[data-visual-baseline-section="people"]')).toHaveCount(1);
	await expect(page.locator('[data-visual-baseline-section="people"] .a-person').first()).toBeHidden();
}

async function normalizeMediaScreenshot(page: Page): Promise<void> {
	// Other specs populate local media; retain controls but hide variable feed rows.
	await page.locator('.a-page').first().evaluate((element) => {
		element.setAttribute('data-visual-baseline-media', '');
	});
}

async function resetAdminScroll(page: Page): Promise<void> {
	await page.evaluate(() => {
		window.scrollTo(0, 0);
		for (const tabs of document.querySelectorAll<HTMLElement>('.a-admin-tabs')) {
			tabs.scrollLeft = 0;
		}
	});
}

test.describe('visual baselines', () => {
	test('login page (desktop and phone width)', async ({ page }) => {
		await page.goto('/login');
		await expect(page.locator('input[name="handle"]')).toBeVisible();
		await page.evaluate(async () => {
			await document.fonts.ready;
		});

		await expect(page).toHaveScreenshot('login.png');

		await page.setViewportSize({ width: 390, height: 844 });
		await expect(page.locator('input[name="handle"]')).toBeVisible();
		await expect(page).toHaveScreenshot('login-mobile.png');
	});

	test('guest landing page has a composed desktop hero', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 1000 });
		await page.goto('/app');
		await settle(page);

		await expect(page.locator('.a-home--guest .a-welcome')).toBeVisible();
		await expect(page.getByRole('heading', { name: 'Your place on the open web.' })).toBeVisible();
		const layout = await page.evaluate(() => {
			const copy = document.querySelector('.a-welcome__copy')?.getBoundingClientRect();
			const visual = document.querySelector('.a-welcome__visual')?.getBoundingClientRect();
			const heroElement = document.querySelector('.a-home--guest .a-welcome');
			const hero = heroElement?.getBoundingClientRect();
			const primaryAction = heroElement?.querySelector('.a-btn--primary') ?? null;
			const visualSurface = heroElement?.querySelector('.a-welcome__featured, .a-welcome__side-photo, .a-welcome__art') ?? null;
			return {
				buttonRadius: primaryAction === null ? '' : getComputedStyle(primaryAction).borderRadius,
				copyRight: copy?.right ?? 0,
				documentWidth: document.documentElement.scrollWidth,
				heroHeight: hero?.height ?? 0,
				heroRadius: heroElement === null ? '' : getComputedStyle(heroElement).borderRadius,
				visualLeft: visual?.left ?? 0,
				visualRadius: visualSurface === null ? '' : getComputedStyle(visualSurface).borderRadius,
				viewportWidth: window.innerWidth,
			};
		});
		expect(layout.documentWidth).toBeLessThanOrEqual(layout.viewportWidth);
		expect(layout.heroHeight).toBeGreaterThan(500);
		expect(layout.heroRadius).toBe('16px');
		expect(layout.buttonRadius).toBe('8px');
		expect(layout.visualLeft).toBeGreaterThan(layout.copyRight);
		expect(layout.visualRadius).toBe('12px');
		await expect(page).toHaveScreenshot('guest-home-desktop.png', {
			mask: [page.locator('.a-welcome__visual'), page.locator('.a-guest-stats dd')],
			maskColor: '#20434b',
			clip: { x: 0, y: 0, width: 1440, height: 720 },
		});

		await page.setViewportSize({ width: 1024, height: 768 });
		const laptopWidths = await page.evaluate(() => ({
			document: document.documentElement.scrollWidth,
			viewport: window.innerWidth,
		}));
		expect(laptopWidths.document).toBeLessThanOrEqual(laptopWidths.viewport);
	});

	test('signup and account overview pages', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 900 });
		await page.goto('/signup');
		await expect(page.locator('.auth-story')).toBeVisible();
		await expect(page.locator('input[name="handle"]')).toBeVisible();
		await page.evaluate(async () => {
			await document.fonts.ready;
		});
		await expect(page).toHaveScreenshot('signup.png');

		await signIn(page);
		await page.goto('/');
		await expect(page.getByRole('heading', { name: 'Hello, alice' })).toBeVisible();
		const appLink = page.getByRole('link', { name: 'Open Aloha Social' });
		await expect(appLink).toHaveCSS('color', 'rgb(255, 255, 255)');
		await expect(page.locator('.host-overview__hero')).toHaveCSS('border-radius', '16px');
		await expect(page).toHaveScreenshot('account-overview.png');
	});

	test('standalone admin console stays within phone width', async ({ page }) => {
		await signIn(page, 'admin');
		const hostStylesheet = page.waitForResponse((response) => (
			response.url().endsWith('/host.css') && response.status() === 200
		));
		await page.goto('/admin');
		await hostStylesheet;
		await expect(page.locator('.admin-loading')).toHaveCount(0);
		await expect(page.locator('.admin-nav')).toBeVisible();
		await expect(page).toHaveScreenshot('standalone-admin.png', {
			mask: [page.locator('.admin-stat strong'), page.locator('.admin-split > div:nth-child(2)')],
		});

		await page.setViewportSize({ width: 390, height: 844 });
		const widths = await page.evaluate(() => ({
			document: document.documentElement.scrollWidth,
			viewport: window.innerWidth,
		}));
		expect(widths.document).toBeLessThanOrEqual(widths.viewport);
	});

	test('profile feed with a seeded post', async ({ page }) => {
		const adminCsrf = await signIn(page, 'admin');
		const handle = 'visual-feed-snapshot';
		const account = await page.request.post('/api/v1/host/admin/users', {
			headers: { 'X-CSRF-Token': adminCsrf, 'Content-Type': 'application/json' },
			data: { handle, email: `${handle}@example.test`, password: PASSWORD },
		});
		expect([201, 409]).toContain(account.status());
		await page.context().clearCookies();
		const csrf = await signIn(page, handle);
		const previousStatuses = await page.request.get(`/api/v1/accounts/${handle}/statuses?limit=50`);
		expect(previousStatuses.ok()).toBeTruthy();
		const existingPosts = ((await previousStatuses.json()) as { posts?: Array<{ id?: string; content?: string }> }).posts ?? [];
		for (const post of existingPosts) {
			if (post.id === undefined || !post.content?.includes('Visual baseline post')) {
				continue;
			}
			const removed = await page.request.delete(`/api/v1/posts/${encodeURIComponent(post.id)}`, {
				headers: { 'X-CSRF-Token': csrf },
			});
			expect([200, 204]).toContain(removed.status());
		}
		const created = await page.request.post('/api/v1/statuses', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { status: 'Visual baseline post' },
		});
		expect(created.status()).toBe(200);
		// Discard the signed-in feed state loaded before the API cleanup and seed.
		await page.reload();
		await settle(page);

		// The home surface is the recommendation feed (own posts are not
		// candidates there); the profile timeline is where the seeded
		// post deterministically renders as a feed card.
		await page.goto(`/app#/u/${handle}`);
		await settle(page);
		const seededPost = page.locator('.a-post__content').filter({ hasText: 'Visual baseline post' });
		await expect(seededPost).toHaveCount(1);
		await expect(seededPost).toBeVisible();

		await expect(page).toHaveScreenshot('feed.png', { mask: await timeMask(page), clip: { x: 0, y: 0, width: 900, height: 720 } });
	});

	test('composer dialog', async ({ page }) => {
		await signIn(page);
		await page.locator('.a-sidebar__compose').click();

		const dialog = page.locator('dialog.a-composer');
		await expect(dialog).toBeVisible({ timeout: 10_000 });
		await dialog.locator('textarea').first().fill('Visual baseline draft');

		await expect(dialog).toHaveScreenshot('composer.png');
	});

	test('settings page', async ({ page }) => {
		const csrf = await signIn(page);
		await resetAliceName(page, csrf);
		await page.goto('/app#/settings');
		await settle(page);

		await expect(page).toHaveScreenshot('settings.png', { mask: await timeMask(page), clip: { x: 0, y: 0, width: 900, height: 720 } });
	});

	test('admin overview', async ({ page }) => {
		await signIn(page, 'admin');
		await page.goto('/app#/admin/overview');
		await settle(page);

		await expect(page).toHaveScreenshot('admin-overview.png', { mask: await timeMask(page) });
	});

	test('signed-in route catalog at 1440px', async ({ page }) => {
		test.setTimeout(180_000);
		const csrf = await signIn(page);
		await resetAliceName(page, csrf);
		await page.setViewportSize({ width: 1440, height: 900 });

		const postResponse = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: 'Visual route post detail' },
		});
		expect(postResponse.ok(), 'a visual post can be created').toBeTruthy();
		const postBody = (await postResponse.json()) as { post?: { id?: string } };
		const postId = postBody.post?.id ?? '';
		expect(postId).not.toBe('');

		const directResponse = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: 'Visual direct conversation', visibility: 'direct', recipient_ids: ['bob'] },
		});
		expect(directResponse.ok(), 'a visual direct conversation can be created').toBeTruthy();

		const mediaContext = await page.context().browser()!.newContext({ baseURL: new URL(page.url()).origin });
		try {
			const mediaPage = await mediaContext.newPage();
			const adminCsrf = await signIn(mediaPage, 'admin');
			const mediaHandle = 'visual-media-snapshot';
			const created = await mediaPage.request.post('/api/v1/host/admin/users', {
				headers: { 'X-CSRF-Token': adminCsrf, 'Content-Type': 'application/json' },
				data: { handle: mediaHandle, email: `${mediaHandle}@example.test`, password: PASSWORD },
			});
			expect([201, 409]).toContain(created.status());
			await mediaContext.clearCookies();
			await signIn(mediaPage, mediaHandle);
			await mediaPage.setViewportSize({ width: 1440, height: 900 });

			const mediaRoutes = [['media', 'media'], ['media/videos', 'videos']] as const;
			for (const [route, name] of mediaRoutes) {
				await mediaPage.goto(`/app#/${route}`);
				await settle(mediaPage);
				await normalizeMediaScreenshot(mediaPage);
				await expect(mediaPage).toHaveScreenshot(`app-${name}.png`, { mask: await timeMask(mediaPage) });
			}
			await mediaPage.goto(`/app#/u/${mediaHandle}/media`);
			await settle(mediaPage);
			await expect(mediaPage.locator('.a-empty')).toBeVisible();
			await expect(mediaPage).toHaveScreenshot('app-profile-media.png', { mask: await timeMask(mediaPage) });
			await mediaPage.goto('/app#/bookmarks');
			await settle(mediaPage);
			await expect(mediaPage.locator('.a-empty')).toBeVisible();
			await expect(mediaPage).toHaveScreenshot('app-bookmarks.png', { mask: await timeMask(mediaPage) });

			await mediaPage.evaluate(() => localStorage.setItem('aloha.theme', 'dark'));
			await mediaPage.reload();
			await settle(mediaPage);
			for (const [route, name] of mediaRoutes) {
				await mediaPage.goto(`/app#/${route}`);
				await settle(mediaPage);
				await normalizeMediaScreenshot(mediaPage);
				await expect(mediaPage).toHaveScreenshot(`dark-app-${name}.png`, { mask: await timeMask(mediaPage) });
			}
			await mediaPage.goto(`/app#/u/${mediaHandle}/media`);
			await settle(mediaPage);
			await expect(mediaPage.locator('.a-empty')).toBeVisible();
			await expect(mediaPage).toHaveScreenshot('dark-app-profile-media.png', { mask: await timeMask(mediaPage) });
			await mediaPage.goto('/app#/bookmarks');
			await settle(mediaPage);
			await expect(mediaPage.locator('.a-empty')).toBeVisible();
			await expect(mediaPage).toHaveScreenshot('dark-app-bookmarks.png', { mask: await timeMask(mediaPage) });
		} finally {
			await mediaContext.close();
		}

		const routes = [...CORE_ROUTES, [`p/${encodeURIComponent(postId)}`, 'post-detail'], ['messages/bob', 'conversation'], ['tag/aloha', 'tag'] as const] as const;
		for (const [route, name] of routes) {
			await page.goto(route === '' ? '/app' : `/app#/${route}`);
			await settle(page);
			if (route === 'explore') {
				await normalizeExploreScreenshot(page, postId);
			}
			if (route === '') {
				await expect(page.locator('.a-rail__instance-name')).toHaveCount(0);
				await expect(page.locator('.a-rail__card').filter({ hasText: 'Kokua' })).toHaveCount(0);
			}
			await expect(page).toHaveScreenshot(`app-${name}.png`, { mask: await timeMask(page) });
		}

		await page.evaluate(() => localStorage.setItem('aloha.theme', 'dark'));
		await page.reload();
		await settle(page);
		for (const [route, name] of routes) {
			await page.goto(route === '' ? '/app' : `/app#/${route}`);
			await settle(page);
			if (route === 'explore') {
				await normalizeExploreScreenshot(page, postId);
			}
			await expect(page).toHaveScreenshot(`dark-app-${name}.png`, { mask: await timeMask(page) });
		}
	});

	test('empty notifications view at 1440px', async ({ page }) => {
		const adminCsrf = await signIn(page, 'admin');
		const handle = 'visual-inbox-snapshot';
		const created = await page.request.post('/api/v1/host/admin/users', {
			headers: { 'X-CSRF-Token': adminCsrf, 'Content-Type': 'application/json' },
			data: { handle, email: `${handle}@example.test`, password: PASSWORD },
		});
		expect([201, 409]).toContain(created.status());

		const context = await page.context().browser()!.newContext({ baseURL: new URL(page.url()).origin });
		try {
			const inbox = await context.newPage();
			await signIn(inbox, handle);
			await inbox.setViewportSize({ width: 1440, height: 900 });
			await inbox.goto('/app#/notifications');
			await settle(inbox);
			await expect(inbox.getByRole('heading', { name: 'No notifications yet' })).toBeVisible();
			await expect(inbox).toHaveScreenshot('app-notifications.png', { mask: await timeMask(inbox) });
			await inbox.evaluate(() => localStorage.setItem('aloha.theme', 'dark'));
			await inbox.reload();
			await settle(inbox);
			await expect(inbox).toHaveScreenshot('dark-app-notifications.png', { mask: await timeMask(inbox) });
		} finally {
			await context.close();
		}
	});

	test('all administration sections at desktop width', async ({ page }) => {
		test.setTimeout(180_000);
		await signIn(page, 'admin');
		await page.setViewportSize({ width: 1440, height: 900 });

		for (const section of ADMIN_SECTIONS) {
			await page.goto(`/app#/admin/${section}`);
			await settle(page);
			if (section === 'users') {
				await page.getByPlaceholder('Handle, email or display name').fill('alice');
				await page.getByRole('button', { name: 'Search', exact: true }).click();
				await expect(page.locator('.a-admin-table tbody tr')).toHaveCount(1);
			}
			if (section === 'queue') {
				const failedTab = page.getByRole('tab', { name: 'Failed', exact: true });
				await failedTab.click();
				await expect(failedTab).toHaveAttribute('aria-selected', 'true');
				await expect(page.locator('.a-admin-table tbody tr')).toHaveCount(1);
			}
			await resetAdminScroll(page);
			await expect(page).toHaveScreenshot(`admin-route-${section}.png`, { mask: await timeMask(page) });
		}

		await page.evaluate(() => localStorage.setItem('aloha.theme', 'dark'));
		await page.reload();
		await settle(page);
		for (const section of ADMIN_SECTIONS) {
			await page.goto(`/app#/admin/${section}`);
			await settle(page);
			if (section === 'users') {
				await page.getByPlaceholder('Handle, email or display name').fill('alice');
				await page.getByRole('button', { name: 'Search', exact: true }).click();
				await expect(page.locator('.a-admin-table tbody tr')).toHaveCount(1);
			}
			if (section === 'queue') {
				const failedTab = page.getByRole('tab', { name: 'Failed', exact: true });
				await failedTab.click();
				await expect(failedTab).toHaveAttribute('aria-selected', 'true');
				await expect(page.locator('.a-admin-table tbody tr')).toHaveCount(1);
			}
			await resetAdminScroll(page);
			await expect(page).toHaveScreenshot(`dark-admin-${section}.png`, { mask: await timeMask(page) });
		}

		await page.evaluate(() => localStorage.setItem('aloha.theme', 'light'));
		await page.reload();
		await settle(page);

		for (const width of [390, 768, 1024, 1920]) {
			await page.setViewportSize({ width, height: 900 });
			await page.goto('/app#/admin/overview');
			await settle(page);
			await resetAdminScroll(page);
			const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
			expect(overflow, `admin does not overflow at ${width}px`).toBeLessThanOrEqual(1);
			await expect(page).toHaveScreenshot(`admin-${width}.png`, { mask: await timeMask(page) });
		}
	});

	test('dark, phone, and responsive-width baselines', async ({ page }) => {
		test.setTimeout(180_000);
		const csrf = await signIn(page);
		await resetAliceName(page, csrf);
		const postResponse = await page.request.post('/api/v1/posts', {
			headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
			data: { content: 'Visual route post detail' },
		});
		expect(postResponse.ok(), 'a responsive visual post can be created').toBeTruthy();
		const postBody = (await postResponse.json()) as { post?: { id?: string } };
		const responsivePostId = postBody.post?.id ?? '';
		expect(responsivePostId).not.toBe('');
		await page.setViewportSize({ width: 1440, height: 900 });
		await page.evaluate(() => localStorage.setItem('aloha.theme', 'dark'));
		await page.reload();
		await settle(page);

		for (const [route, name] of [['', 'home'], ['settings', 'settings']] as const) {
			await page.goto(route === '' ? '/app' : `/app#/${route}`);
			await settle(page);
			await expect(page).toHaveScreenshot(`dark-${name}.png`, { mask: await timeMask(page) });
		}

		await page.evaluate(() => localStorage.setItem('aloha.theme', 'light'));
		await page.reload();
		await settle(page);
		await page.setViewportSize({ width: 390, height: 844 });
		for (const [route, name] of [['', 'home'], ['explore', 'explore'], ['settings', 'settings']] as const) {
			await page.goto(route === '' ? '/app' : `/app#/${route}`);
			await settle(page);
			if (route === 'explore') {
				await normalizeExploreScreenshot(page, responsivePostId);
			}
			const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
			expect(overflow, `${name} does not overflow at 390px`).toBeLessThanOrEqual(1);
			await expect(page).toHaveScreenshot(`phone-${name}.png`, { mask: await timeMask(page) });
		}

		const inboxContext = await page.context().browser()!.newContext({ baseURL: new URL(page.url()).origin });
		try {
			const inbox = await inboxContext.newPage();
			const adminCsrf = await signIn(inbox, 'admin');
			const handle = 'visual-inbox-snapshot';
			const created = await inbox.request.post('/api/v1/host/admin/users', {
				headers: { 'X-CSRF-Token': adminCsrf, 'Content-Type': 'application/json' },
				data: { handle, email: `${handle}@example.test`, password: PASSWORD },
			});
			expect([201, 409]).toContain(created.status());
			await inboxContext.clearCookies();
			await signIn(inbox, handle);
			await inbox.setViewportSize({ width: 1440, height: 900 });
			await inbox.goto('/app#/messages');
			await settle(inbox);
			await expect(inbox).toHaveScreenshot('dark-messages.png', { mask: await timeMask(inbox) });
			await inbox.evaluate(() => localStorage.setItem('aloha.theme', 'light'));
			await inbox.reload();
			await settle(inbox);
			await inbox.setViewportSize({ width: 390, height: 844 });
			await inbox.goto('/app#/messages');
			await settle(inbox);
			const inboxOverflow = await inbox.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
			expect(inboxOverflow, 'empty messages view does not overflow at 390px').toBeLessThanOrEqual(1);
			await expect(inbox).toHaveScreenshot('phone-messages.png', { mask: await timeMask(inbox) });
		} finally {
			await inboxContext.close();
		}

		await page.emulateMedia({ reducedMotion: 'reduce' });
		const reducedMotionDuration = await page.locator('.a-btn').first().evaluate((button) => getComputedStyle(button).transitionDuration);
		expect(Number.parseFloat(reducedMotionDuration)).toBeLessThanOrEqual(0.01);
		for (const width of [360, 768, 1024, 1920]) {
			await page.setViewportSize({ width, height: 900 });
			await page.goto('/app#/explore');
			await settle(page);
			await normalizeExploreScreenshot(page, responsivePostId);
			const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
			expect(overflow, `explore does not overflow at ${width}px`).toBeLessThanOrEqual(1);
			await expect(page).toHaveScreenshot(`explore-${width}.png`, { mask: await timeMask(page) });
		}
	});
});
