import { chromium } from '@playwright/test';
const b = await chromium.launch();
const page = await b.newPage({ viewport: { width: 320, height: 720 } });
await page.goto('http://localhost:4173/login');
await page.locator('input[name="handle"]').fill('alice');
await page.locator('input[name="password"]').fill('e2e-smoke-password');
await page.locator('button[type="submit"], button:has-text("Sign in")').first().click();
await page.waitForURL(/\/app/, { timeout: 15000 });
await page.evaluate(() => fetch('/api/v1/host/preferences', {method:'PATCH',headers:{'Content-Type':'application/json','X-CSRF-Token':document.getElementById('aloha-social').dataset.csrf},body:JSON.stringify({ui_locale:'de'})}));
await page.goto('http://localhost:4173/app#/explore');
await page.waitForTimeout(1200);
const info = await page.evaluate(() => {
  const posts = [...document.querySelectorAll('.a-post')];
  return posts.map(p => {
    const r = p.getBoundingClientRect();
    // find widest descendant
    let worst = null, worstW = 0;
    p.querySelectorAll('*').forEach(el => {
      const er = el.getBoundingClientRect();
      if (er.width > worstW) { worstW = er.width; worst = el; }
    });
    return {
      postW: Math.round(r.width), postRight: Math.round(r.right),
      worst: worst ? `${worst.tagName}.${String(worst.className?.baseVal ?? worst.className).slice(0,60)} w=${Math.round(worstW)} text=${(worst.textContent||'').slice(0,60)}` : null,
      content: (p.querySelector('.a-post__content, .a-post__text, p')?.textContent || '').slice(0, 80),
    };
  }).filter(x => x.postRight > 320 || x.postW > 320);
});
console.log(JSON.stringify(info, null, 1));
await b.close();
