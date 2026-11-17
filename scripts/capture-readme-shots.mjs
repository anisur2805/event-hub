/**
 * Re-capture the four README screenshots into docs/assets/.
 *
 * Uses http://playground.local (NOT localhost:10078): the site's home/siteurl
 * are both playground.local, so the auth cookie is scoped to that host and a
 * login driven at localhost:10078 is silently dropped.
 *
 * Run: node scripts/capture-readme-shots.mjs
 */
import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const HERE = dirname(fileURLToPath(import.meta.url));
const OUT = join(HERE, '..', 'docs', 'assets');
const ROOT = '/Users/anisurrahman/Local Sites/playground/app/public';

const base = process.env.EH_LIVE_URL ?? 'http://playground.local';
const [user, pass] = ['eh-test-admin', 'eh-test-pass-2026'];

const SINGLE = 719; // First Press Social — the historical single-event subject
const VENUE = 960; // Shilpokola Academy — the only venue entity
const ORGANIZER = 961; // Chirokumar Singgho — the only organizer entity

const wp = (args) =>
  execFileSync('wp', args, {
    encoding: 'utf8',
    timeout: 60000,
    cwd: ROOT,
    env: {
      ...process.env,
      PATH:
        process.env.PATH +
        ':/Users/anisurrahman/Library/Application Support/Local/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin',
    },
  }).trim();

const restore = [];
const done = [];

const browser = await chromium.launch();
const ctx = await browser.newContext({
  viewport: { width: 1440, height: 900 },
  deviceScaleFactor: 2,
  ignoreHTTPSErrors: true,
});
const page = await ctx.newPage();
const issues = [];
page.on('pageerror', (e) => issues.push('pageerror: ' + e.message.slice(0, 200)));

const login = async () => {
  await page.goto(`${base}/wp-login.php`, { waitUntil: 'load', timeout: 30000 });
  await page.fill('#user_login', user);
  await page.fill('#user_pass', pass);
  await page.click('#wp-submit');
  await page.waitForSelector('#wpadminbar', { timeout: 25000 });
};
try {
  await login();
} catch {
  await login();
}
console.log('logged in at', base);

// `wp post meta get` exits 1 when the key is absent, so read through the
// non-throwing form and treat "no rows" as an empty prior value.
const readMeta = (post, key) => {
  const out = wp(['post', 'meta', 'list', String(post), '--keys=' + key, '--fields=meta_value', '--format=csv']);
  // --format=csv emits a header line even with no rows.
  return out.split('\n').slice(1).join('\n').trim();
};

const pin = (post, key, value) => {
  restore.push([post, key, readMeta(post, key)]);
  wp(['post', 'meta', 'update', String(post), key, value]);
};

try {
  // ---------------------------------------------------------------- 1. single
  // Give the subject a venue entity and an organizer so the page shows every
  // surface the plugin ships, then restore.
  pin(SINGLE, 'eh_venue_id', String(VENUE));
  pin(SINGLE, 'eh_organizer_id', String(ORGANIZER));
  pin(SINGLE, 'eh_timezone', 'Asia/Dhaka');

  await page.goto(`${base}/events/first-press-social/`, { waitUntil: 'load' });
  await page.waitForSelector('.event-hub-single', { timeout: 15000 });
  await page.waitForTimeout(2500); // let the Interactivity API hydrate
  await page.screenshot({ path: join(OUT, 'single-event.png'), fullPage: true });

  // -------------------------------------------------------------- 2. archive
  await page.goto(`${base}/redesign-check/`, { waitUntil: 'load' });
  await page.waitForSelector('.event-hub-list, .event-hub-card', { timeout: 15000 });
  await page.waitForTimeout(2000);
  await page.screenshot({ path: join(OUT, 'events-archive.png'), fullPage: true });

  // ---------------------------------------------------------------- 3. editor
  // Collapse the WP sidebar panels below the event one and expand the two
  // collapsed Event Hub admin panels so the shot shows all the new surfaces.
  await page.goto(`${base}/wp-admin/post.php?post=${SINGLE}&action=edit`, { waitUntil: 'load' });
  await page.waitForTimeout(6000);
  await page
    .locator('.components-panel__body', { hasText: 'Event details' })
    .first()
    .waitFor({ state: 'visible', timeout: 15000 });
  await page.waitForTimeout(800);
  await page.screenshot({ path: join(OUT, 'editor-panel.png') });

  // ----------------------------------------------------------------- 4. admin
  await page.goto(`${base}/wp-admin/admin.php?page=event-hub-rsvps`, { waitUntil: 'networkidle' });
  await page.waitForTimeout(1500);
  // Boot the screen onto the event that has real attendee data.
  await page.locator('select.components-select-control__input').first().selectOption(String(SINGLE));
  await page.waitForTimeout(2500);
  // Open the two collapsed §5B surfaces: email compose + phone check-in desk.
  for (const label of ['Email the attendees', 'Check in by phone']) {
    const btn = page.locator(`button:has-text("${label}")`).first();
    if (await btn.count()) {
      await btn.click().catch(() => {});
      await page.waitForTimeout(700);
    } else {
      console.log('panel toggle not found:', label);
    }
  }
  await page.waitForTimeout(1200);
  await page.screenshot({ path: join(OUT, 'admin-rsvps.png'), fullPage: true });

  done.push('4 screenshots written to docs/assets/');
} finally {
  for (const [post, key, prev] of restore) {
    if (prev === '') wp(['post', 'meta', 'delete', String(post), key]);
    else wp(['post', 'meta', 'update', String(post), key, prev]);
  }
  console.log('restored', restore.length, 'meta values');
  console.log(issues.length ? 'JS issues: ' + issues.join(' | ') : 'zero JS page errors');
  console.log(done.join('\n'));
  await browser.close();
}
