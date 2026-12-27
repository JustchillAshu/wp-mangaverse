import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import path from 'node:path';
import os from 'node:os';
const require = createRequire(import.meta.url);
let pw; try { pw = require('playwright'); } catch { pw = require(path.join(process.env.APPDATA,'npm/node_modules/playwright')); }
const root = fileURLToPath(new URL('../../../../', import.meta.url));
const cli = args => execFileSync(process.env.ComSpec || 'cmd.exe',['/d','/s','/c','tools\\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/reader-fixture.php ' + args],{cwd:root,encoding:'utf8'}).trim();
const fixture = JSON.parse(cli('create').split(/\r?\n/).at(-1));
let checks = 0;
const openSettings=async page=>{if(await page.locator('#mv-reader-settings').getAttribute('aria-expanded')==='false')await page.click('#mv-reader-settings');};
const check = (condition,label) => { assert.ok(condition,label); checks++; console.log('PASS: '+label); };
try {
  for (const engine of ['chromium','webkit']) {
    const browser = await pw[engine].launch({headless:true});
    try {
      const page = await browser.newPage({viewport:{width:1200,height:900},hasTouch:true});
      const errors = []; page.on('pageerror',error=>errors.push(error.message));
      const images = () => page.locator('#mv-reader-pages img');
      const active = () => images().evaluateAll(nodes=>nodes.map(node=>node.alt));
      const expectPages = async indices => {
        await page.waitForFunction(expected => {
          const actual = [...document.querySelectorAll('#mv-reader-pages img')].map(node=>node.alt);
          return JSON.stringify(actual) === JSON.stringify(expected.map(index=>'Page '+index));
        },indices);
      };
      await page.goto(fixture.openUrl);
      await page.waitForFunction(()=>document.querySelectorAll('#mv-reader-jump option').length===500);
      await openSettings(page);
      await page.selectOption('#mv-reader-jump','99');
      await page.waitForFunction(()=>document.getElementById('mv-reader-progress').textContent.includes('100 of 500'));
      await page.selectOption('#mv-reader-mode','single'); await expectPages([100]);
      check(true,engine+': switch to single retains current page');
      await page.click('#mv-reader-next'); await expectPages([101]);
      await page.click('#mv-reader-previous'); await expectPages([100]);
      check(true,engine+': single-page forward/back buttons');
      await page.selectOption('#mv-reader-jump','0'); await expectPages([1]);
      check(await page.locator('#mv-reader-previous').isDisabled(),engine+': first-page boundary');
      await page.selectOption('#mv-reader-direction','rtl'); await page.evaluate(()=>document.activeElement.blur());
      await page.keyboard.press('ArrowLeft'); await expectPages([2]);
      await page.keyboard.press('ArrowRight'); await expectPages([1]);
      check(true,engine+': RTL arrow navigation');
      await page.selectOption('#mv-reader-direction','ltr'); await page.evaluate(()=>document.activeElement.blur());
      await page.keyboard.press('ArrowRight'); await expectPages([2]);
      check(true,engine+': LTR arrow navigation');
      await page.focus('#mv-reader-direction'); await page.keyboard.press('ArrowLeft'); await expectPages([2]);
      check(true,engine+': focused select does not turn pages');
      await page.selectOption('#mv-reader-jump','0');
      await page.selectOption('#mv-reader-mode','spread'); await expectPages([1]);
      check(true,engine+': cover displayed alone');
      await page.click('#mv-reader-next'); await expectPages([2,3]);
      const ordered = async () => page.locator('#mv-reader-pages img').evaluateAll(nodes=>nodes.map(node=>node.getBoundingClientRect().left));
      let positions = await ordered(); check(positions[0]<positions[1],engine+': LTR spread placement');
      await page.selectOption('#mv-reader-direction','rtl');
      positions = await ordered(); check(positions[0]>positions[1],engine+': RTL spread placement');
      await page.click('#mv-reader-next'); await expectPages([4,5]);
      await page.click('#mv-reader-previous'); await expectPages([2,3]);
      check(true,engine+': spread navigation has no page skips');
      await page.selectOption('#mv-reader-jump','2'); await expectPages([2,3]);
      check(true,engine+': jump resolves containing spread');
      await page.uncheck('#mv-reader-cover'); await page.selectOption('#mv-reader-jump','0'); await expectPages([1,2]);
      check(true,engine+': optional first-page pairing');
      await page.selectOption('#mv-reader-jump','499'); await expectPages([499,500]);
      check(await page.locator('#mv-reader-next').isDisabled(),engine+': final spread boundary');
      await page.check('#mv-reader-cover'); await page.selectOption('#mv-reader-jump','499'); await expectPages([500]);
      check(true,engine+': odd trailing spread displayed alone');
      await page.route('**/wp-json/wp-mangaverse/v1/chapters/*/pages',async route=>{
        const response = await route.fetch(); const manifest = await response.json();
        manifest.pages[3] = {...manifest.pages[3],width:1600,height:800};
        await route.fulfill({status:200,contentType:'application/json',body:JSON.stringify(manifest)});
      });
      await page.reload(); await page.waitForFunction(()=>document.querySelectorAll('#mv-reader-jump option').length===500);
      await openSettings(page); await page.selectOption('#mv-reader-mode','spread'); await page.click('#mv-reader-next'); await expectPages([2,3]);
      await page.click('#mv-reader-next'); await expectPages([4]);
      check(true,engine+': panorama occupies full spread');
      await page.click('#mv-reader-next'); await expectPages([5,6]);
      await page.setViewportSize({width:390,height:844}); await expectPages([5]);
      check(true,engine+': narrow-screen spread fallback preserves page');
      await page.setViewportSize({width:1200,height:900}); await expectPages([5,6]);
      check(true,engine+': resize restores spread without page loss');
      await page.waitForFunction(()=>[...document.querySelectorAll('#mv-reader-pages img')].every(img=>img.complete&&img.naturalWidth>0));
      check(await images().evaluateAll(nodes=>nodes.every(img=>img.getBoundingClientRect().height>300 && img.getBoundingClientRect().width>100)),engine+': spread images have visible dimensions');
      check(await images().first().evaluate(img=>{
        const canvas = document.createElement('canvas'); canvas.width=canvas.height=2;
        const context = canvas.getContext('2d'); context.drawImage(img,0,0);
        return [...context.getImageData(0,0,1,1).data].every(value=>value===255);
      }),engine+': image pixels decode correctly');
      await page.screenshot({path:path.join(os.tmpdir(),'mangaverse-spread-'+engine+'.png')});
      await page.selectOption('#mv-reader-mode','single'); await page.selectOption('#mv-reader-direction','rtl');
      await page.dispatchEvent('#mv-reader-pages','pointerdown',{pointerType:'touch',clientX:100,clientY:250});
      await page.dispatchEvent('#mv-reader-pages','pointerup',{pointerType:'touch',clientX:240,clientY:255}); await expectPages([6]);
      check(true,engine+': RTL touch swipe');
      await page.selectOption('#mv-reader-mode','vertical');
      await page.waitForFunction(()=>document.getElementById('mv-reader-progress').textContent.includes('6 of 500'));
      check(await images().count()<=5 && await page.locator('#mv-reader-pages img[alt="Page 6"]').count()===1,engine+': return to vertical retains position and image bound');
      check(await page.locator('#mv-reader-direction').isDisabled(),engine+': direction inactive for vertical mode');
      check(errors.length===0,engine+': no JavaScript errors: '+errors.join('; '));
      await page.close();
    } finally { await browser.close(); }
  }
  console.log(checks+' paged-reader browser checks passed.');
} finally { console.log(cli('cleanup '+fixture.seriesId)); }
