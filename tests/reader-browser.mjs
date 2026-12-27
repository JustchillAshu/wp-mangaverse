import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import os from 'node:os';
const require = createRequire(import.meta.url);
let playwright;
try { playwright = require('playwright'); }
catch { playwright = require(path.join(process.env.APPDATA, 'npm/node_modules/playwright')); }
const root = fileURLToPath(new URL('../../../../', import.meta.url));
function cli(args) {
  return execFileSync(process.env.ComSpec || 'cmd.exe', ['/d', '/s', '/c', 'tools\\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/reader-fixture.php ' + args], {cwd: root, encoding: 'utf8'}).trim();
}
const fixture = JSON.parse(cli('create').split(/\r?\n/).at(-1));
let checks = 0;
function check(condition, label) { assert.ok(condition, label); checks++; console.log('PASS: ' + label); }
const ready = async page => {
  try { await page.waitForFunction(() => document.querySelectorAll('#mv-reader-jump option').length === 500 && document.querySelectorAll('#mv-reader-pages img').length > 0); }
  catch (error) { console.log(await page.evaluate(() => ({status:document.getElementById('mv-reader-status')?.textContent,root:document.getElementById('mangaverse-reader-root')?.dataset.disabled,rest:document.getElementById('mangaverse-reader-root')?.dataset.rest,scripts:[...document.scripts].map(s=>s.src),geometry:typeof window.MangaverseReaderWindow,labels:typeof window.mangaverseReaderText,ready:document.readyState}))); throw error; }
};
try {
  for (const name of ['chromium', 'webkit']) {
    const browser = await playwright[name].launch({headless: true});
    try {
      const context = await browser.newContext({viewport: name === 'webkit' ? {width:390,height:844} : {width:1280,height:900}});
      const page = await context.newPage();
      const errors = []; page.on('pageerror', error => { errors.push(error.message); console.log('Browser error:', error.message); });
      if (!process.env.MV_READER_QUERY_ONLY) {
      const response = await page.goto(fixture.openUrl);
      await ready(page);
      check(response.status() === 200, name + ': reader HTTP 200');
      await page.waitForFunction(() => [...document.querySelectorAll('#mv-reader-pages img')].every(img => img.complete && img.naturalWidth > 0));
      check(await page.locator('#mv-reader-pages img').count() <= 5, name + ': initial image bound');
      await page.selectOption('#mv-reader-jump', '250');
      await page.waitForFunction(() => document.getElementById('mv-reader-progress').textContent.includes('251'));
      check(await page.locator('#mv-reader-pages img').count() <= 5, name + ': image bound after long jump');
      check(await page.locator('#mv-reader-pages img[alt="Page 1"]').count() === 0, name + ': old images unmounted');
      check(await page.evaluate(() => {
        const slots = document.querySelectorAll('.mv-reader-page');
        return Math.abs(slots[250].getBoundingClientRect().bottom - slots[251].getBoundingClientRect().top) < 1;
      }), name + ': no slice gaps');
      await page.setViewportSize({width:600,height:900});
      await page.selectOption('#mv-reader-jump', '499');
      await page.waitForFunction(() => document.getElementById('mv-reader-progress').textContent.includes('500 of 500'));
      check(await page.locator('#mv-reader-pages img').count() <= 5, name + ': resize and last-page jump');
      await page.selectOption('#mv-reader-jump', '0');
      await page.waitForFunction(() => document.getElementById('mv-reader-progress').textContent.includes('Page 1 of 500'));
      check(await page.locator('#mv-reader-pages img[alt="Page 1"]').count() === 1, name + ': backwards navigation remounts images');
      const pretty = new URL(fixture.openUrl); pretty.search = ''; pretty.pathname += 'open/';
      const prettyResponse = await page.goto(pretty.href); await ready(page);
      check(prettyResponse.status() === 200, name + ': pretty chapter permalink');
      await page.waitForFunction(() => [...document.querySelectorAll('#mv-reader-pages img')].every(img => img.complete && img.naturalWidth > 0));
      await page.screenshot({path:path.join(os.tmpdir(), 'mangaverse-reader-' + name + '.png')});
      const locked = await page.goto(fixture.lockedUrl);
      check(locked.status() === 403 && await page.locator('#mv-reader-status').textContent() === 'This chapter is locked.', name + ': server-side locked state');
      check(await page.locator('#mv-reader-pages img').count() === 0, name + ': no locked images');
      const hidden = await page.goto(fixture.privateUrl);
      check(hidden.status() === 404 && await page.locator('#mv-reader-pages img').count() === 0, name + ': private chapter hidden');
      await page.goto(fixture.emptyUrl);
      await page.waitForFunction(() => document.getElementById('mv-reader-status').textContent === 'This chapter has no pages yet.');
      check(await page.locator('#mv-reader-pages img').count() === 0, name + ': empty chapter');
      const manifestPattern = '**/wp-json/wp-mangaverse/v1/chapters/*/pages';
      await page.route(manifestPattern, route => route.fulfill({status:503,contentType:'application/json',body:'{}'}));
      await page.goto(fixture.openUrl);
      await page.getByRole('button', {name:'Try again', exact:true}).waitFor();
      await page.unroute(manifestPattern);
      await page.getByRole('button', {name:'Try again', exact:true}).click(); await ready(page);
      check(await page.locator('#mv-reader-pages img').count() <= 5, name + ': API failure retry');
      await page.route(fixture.imageUrl, route => route.abort());
      await page.reload(); await ready(page);
      await page.locator('.mv-reader-image-error button').first().waitFor();
      await page.unroute(fixture.imageUrl);
      await page.locator('.mv-reader-image-error button').first().click();
      await page.waitForFunction(() => [...document.querySelectorAll('#mv-reader-pages img')].some(img => !img.hidden && img.complete && img.naturalWidth > 0));
      check(true, name + ': failed image retry');
      }
      const scriptPattern = '**/assets/build/reader.js?*';
      await page.route(scriptPattern, route => route.fulfill({status:200,contentType:'application/javascript',body:''}));
      await page.goto(fixture.openUrl);
      await page.locator('#mangaverse-reader-root').evaluate((root, api) => { root.dataset.rest = api; }, new URL('/index.php?rest_route=/wp-mangaverse/v1', fixture.openUrl).href);
      await page.unroute(scriptPattern);
      await page.addScriptTag({url:new URL('/wp-content/plugins/wp-mangaverse/assets/build/reader.js?query-route-test=1', fixture.openUrl).href});
      await ready(page);
      check(true, name + ': query-string REST routing');
      await page.route('**/index.php?rest_route=*', async route => {
        if (!new URL(route.request().url()).searchParams.get('rest_route')?.endsWith('/pages')) { await route.continue(); return; }
        const response = await route.fetch();
        const manifest = await response.json();
        manifest.pages = manifest.pages.map(page => ({...page, height:20}));
        await route.fulfill({status:200,contentType:'application/json',body:JSON.stringify(manifest)});
      });
      // Reload uses the normal REST base again; intercept its manifest as well.
      await page.route('**/wp-json/wp-mangaverse/v1/chapters/*/pages', async route => {
        const response = await route.fetch(); const manifest = await response.json();
        manifest.pages = manifest.pages.map(page => ({...page,height:20}));
        await route.fulfill({status:200,contentType:'application/json',body:JSON.stringify(manifest)});
      });
      await page.reload(); await ready(page);
      check(await page.locator('#mv-reader-pages img').count() < 100, name + ': short-slice window stays bounded');
      check(await page.evaluate(() => {
        const top = document.querySelector('.mv-reader-toolbar').getBoundingClientRect().bottom;
        return [...document.querySelectorAll('.mv-reader-page')].filter(slot => {
          const rect = slot.getBoundingClientRect(); return rect.bottom > top && rect.top < innerHeight;
        }).every(slot => slot.querySelector('img'));
      }), name + ': short slices fill visible viewport');
      check(errors.length === 0, name + ': no JavaScript errors: ' + errors.join('; '));
      await context.close();
    } finally { await browser.close(); }
  }
  console.log(checks + ' browser checks passed.');
} finally { console.log(cli('cleanup ' + fixture.seriesId)); }
