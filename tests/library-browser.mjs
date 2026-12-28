import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import path from 'node:path';
const require = createRequire(import.meta.url);
let pw; try { pw = require('playwright'); } catch { pw = require(path.join(process.env.APPDATA, 'npm/node_modules/playwright')); }
const root = fileURLToPath(new URL('../../../../', import.meta.url));
const cli = args => execFileSync(process.env.ComSpec || 'cmd.exe', ['/d', '/s', '/c', 'tools\\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/reader-fixture.php ' + args], {cwd: root, encoding: 'utf8'}).trim();
const fixture = JSON.parse(cli('create-sync').split(/\r?\n/).at(-1));
let checks = 0;
const check = (condition, label) => { assert.ok(condition, label); checks++; console.log('PASS: ' + label); };
const url = (slug, hash = '') => fixture.seriesUrl + slug + '/' + hash;
try {
  for (const engine of (process.env.MV_READER_ENGINE ? [process.env.MV_READER_ENGINE] : ['chromium', 'webkit'])) {
    const browser = await pw[engine].launch({headless: true});
    try {
      const errors = [];
      const open = async cookies => { const context = await browser.newContext({viewport: {width: 1200, height: 900}}); if (cookies) await context.addCookies(cookies); const page = await context.newPage(); // The reader opts out of theme page transitions; Chromium reports that as an error.
        page.on('pageerror', error => { if (error.message !== 'Transition was skipped') errors.push(error.message); }); page.on('crash', () => console.log('Browser page crashed: ' + engine)); return page; };
      const library = async page => { await page.goto(fixture.libraryUrl); await page.locator('[data-content]').waitFor({state: 'visible'}); };
      const at = (page, number) => page.waitForFunction(number => document.getElementById('mv-reader-progress')?.textContent.startsWith('Page ' + number + ' of'), number);
      const enter = async (page, address) => { await page.goto(address); await page.waitForFunction(() => document.getElementById('mv-reader-state') && !document.getElementById('mv-reader-state').hidden); };

      const guest = await open(); await library(guest);
      check(await guest.locator('[data-no-reading]').isVisible() && await guest.locator('[data-no-bookmarks]').isVisible() && await guest.locator('[data-guest]').isVisible(), engine + ': empty guest library explains itself');
      await guest.goto(fixture.seriesUrl); await guest.waitForTimeout(400);
      check(await guest.locator('[data-mv-continue]').isHidden(), engine + ': no Continue button before reading');
      await enter(guest, url('open')); await guest.selectOption('#mv-reader-jump', '149'); await at(guest, 150); await guest.click('#mv-reader-bookmark');
      await library(guest);
      const row = guest.locator('[data-reading] li');
      check(await row.count() === 1 && (await row.innerText()).includes('Page 150 of 500'), engine + ': guest progress is listed');
      await row.locator('a.wp-element-button').click(); await at(guest, 150);
      check(!guest.url().includes('#'), engine + ': Continue resumes at the saved page');
      await guest.selectOption('#mv-reader-jump', '9'); await at(guest, 10); await library(guest);
      await guest.locator('[data-bookmarks] a').click(); await at(guest, 150);
      check(true, engine + ': bookmark opens its page');
      await guest.goto(fixture.seriesUrl); const button = guest.locator('[data-mv-continue]'); await button.waitFor({state: 'visible'});
      check(/Continue chapter 1, page \d+/.test(await button.innerText()), engine + ': series page offers Continue');
      await library(guest); await guest.locator('[data-bookmarks] button').click(); await guest.locator('[data-no-bookmarks]').waitFor({state: 'visible'}); await library(guest);
      check(await guest.locator('[data-bookmarks] li').count() === 0, engine + ': guest bookmark stays removed');
      await enter(guest, url('open')); await guest.selectOption('#mv-reader-jump', '499'); await at(guest, 500); await library(guest);
      check((await row.locator('a.wp-element-button').innerText()) === 'Read chapter 2' && (await row.locator('a.wp-element-button').getAttribute('href')) === url('next'), engine + ': finished chapter leads to the next');

      const reader = await open(fixture.accounts.a.cookies); await library(reader);
      check(await reader.locator('[data-guest]').isHidden(), engine + ': logged-in readers get no device notice');
      await enter(reader, url('open')); await reader.selectOption('#mv-reader-jump', engine === 'webkit' ? '219' : '199'); await at(reader, engine === 'webkit' ? 220 : 200);
      const saved = reader.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/me/bookmarks') && response.ok()); await reader.click('#mv-reader-bookmark'); await saved;
      const second = await open(fixture.accounts.a.cookies); await library(second);
      check((await second.locator('[data-reading]').innerText()).includes((engine === 'webkit' ? 'Page 220' : 'Page 200') + ' of 500') && await second.locator('[data-bookmarks] li').count() === 1, engine + ': progress and bookmark follow the account to another device');
      await second.goto(fixture.seriesUrl); await second.locator('[data-mv-continue]').click(); await at(second, engine === 'webkit' ? 220 : 200);
      check(true, engine + ': account Continue button resumes');
      await library(second); await second.locator('[data-bookmarks] button').click(); await second.locator('[data-no-bookmarks]').waitFor({state: 'visible'}); await library(reader);
      check(await reader.locator('[data-bookmarks] li').count() === 0, engine + ': removed bookmark is gone everywhere');
      const other = await open(fixture.accounts.b.cookies); await library(other);
      check(await other.locator('[data-reading] li').count() === 0, engine + ': accounts never see each other');
      await other.route('**/library/chapters*', route => route.fulfill({status: 503, body: '{}'})); await other.route('**/admin-ajax.php*', route => route.fulfill({status: 503, body: ''}));
      await other.goto(fixture.libraryUrl); await other.locator('[data-retry]').waitFor({state: 'visible'});
      check((await other.locator('[data-status]').innerText()).includes('could not be loaded'), engine + ': failure offers a retry');
      await guest.setViewportSize({width: 390, height: 800}); await library(guest);
      check(await guest.evaluate(() => document.documentElement.scrollWidth <= innerWidth), engine + ': fits a phone');
      check(errors.length === 0, engine + ': no JavaScript errors: ' + errors.join('; '));
    } finally { await browser.close(); }
  }
  console.log(checks + ' library browser checks passed.');
} finally { console.log(cli('cleanup ' + fixture.seriesId)); }
