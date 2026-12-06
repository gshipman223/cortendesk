// Modified by GIA Consulting: staging screenshots for GIA RD remote management.
// Usage: NODE_PATH=/opt/homebrew/lib/node_modules node gia/tools/shoot.mjs [only-name]
import { createRequire } from 'module';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:18480';
const OUT = new URL('../screenshots/', import.meta.url).pathname;
const only = process.argv[2] || '';
const USER = process.env.STG_USER || 'admin';
const PASS = process.env.STG_PASS || 'changeme';
const DEV = process.env.DEV_ID || '';

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 1 });
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', e => errors.push('pageerror: ' + e.message));
page.on('console', m => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
page.on('response', r => { if (r.status() >= 500) errors.push(`HTTP ${r.status()} ${r.url()}`); });

await page.goto(BASE + '/login');
await page.fill('input[name=username]', USER);
await page.fill('input[name=password]', PASS);
await page.press('input[name=password]', 'Enter');
await page.waitForURL(u => !u.pathname.startsWith('/login'), { timeout: 15000 });
console.log('logged in ->', page.url());

async function shot(name, fn) {
  if (only && !name.includes(only)) return;
  try { await fn(); await page.waitForTimeout(700); await page.screenshot({ path: OUT + name + '.png', fullPage: true }); console.log('ok', name); }
  catch (e) { console.log('FAIL', name, e.message.split('\n')[0]); }
}

const deviceUrl = BASE + '/devices/' + DEV;
const panels = ['status', 'processes', 'services', 'logs', 'software', 'network', 'scripts', 'files', 'history'];
for (const p of panels) {
  await shot('manage-' + p, async () => {
    await page.goto(deviceUrl + '#manage');
    await page.waitForSelector('.rd-mgmt', { timeout: 10000 });
    if (p !== 'status') { await page.click(`.rd-mgmt-pills a:has-text("${p === 'history' ? 'History' : p[0].toUpperCase() + p.slice(1)}")`); await page.waitForTimeout(900); }
    if (p === 'history') { const row = page.locator('.rd-mgmt table tbody tr').first(); await row.click(); }
  });
}
await shot('manage-restart-modal', async () => {
  await page.goto(deviceUrl + '#manage'); await page.waitForSelector('.rd-mgmt');
  await page.click('.rd-mgmt button:has-text("Restart")'); await page.waitForSelector('.modal.show');
});
await shot('manage-wol-modal', async () => {
  await page.goto(BASE + '/devices/' + (process.env.OFFLINE_ID || DEV) + '#manage'); await page.waitForSelector('.rd-mgmt');
  await page.click('.rd-mgmt button:has-text("Wake")'); await page.waitForSelector('.modal.show');
});
await shot('device-list-kebab', async () => {
  await page.goto(BASE + '/devices'); await page.waitForSelector('table');
  await page.locator('.rd-mgmt-kebab > a').first().click(); await page.waitForTimeout(300);
});
await shot('device-list-bulk', async () => {
  await page.goto(BASE + '/devices'); await page.waitForSelector('table');
  const boxes = page.locator('tbody input[type=checkbox]');
  await boxes.nth(0).check(); await page.waitForTimeout(500); await boxes.nth(1).check(); await page.waitForTimeout(800);
  await page.locator('.rd-mgmt-bulk > button').first().click(); await page.waitForTimeout(300);
});
for (const [n, u] of [['packages', '/mgmt/packages'], ['scripts', '/mgmt/scripts'], ['alerts', '/mgmt/alerts'], ['jobs', '/mgmt/jobs'], ['settings', '/mgmt/settings']]) {
  await shot('page-' + n, async () => { await page.goto(BASE + u); await page.waitForSelector('.card'); });
}
if (process.env.MAIL_HTML) {
  await shot('alert-email', async () => { await page.goto('file://' + process.env.MAIL_HTML); });
}
console.log(errors.length ? errors.join('\n') : 'no browser errors');
await browser.close();
