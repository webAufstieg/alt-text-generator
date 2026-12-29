// Isolated browser test of the extension module. Core's modal/browser is an adapter fixture.
// Run with Playwright installed: node Tests/JavaScript/folder-restrictions.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.AUTOALT_PLAYWRIGHT_MODULE || 'playwright');
const source = fs.readFileSync(path.join(__dirname, '../../Resources/Public/JavaScript/folder-restrictions.js'), 'utf8');

(async () => {
  const browser = await chromium.launch({ headless: true, args: ['--no-sandbox'] });
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
      const url = new URL(route.request().url());
      if (url.pathname === '/folders.js') return route.fulfill({ contentType: 'text/javascript', body: source });
      if (url.pathname === '/modal.js') return route.fulfill({ contentType: 'text/javascript', body: `
        export const Sizes = {large: 'large'};
        export default {types: {iframe: 'iframe'}, advanced(options) {
          const modal = document.createElement('div'); modal.dataset.testModal = '';
          const frame = document.createElement('iframe'); frame.src = options.content;
          const close = document.createElement('button'); close.type = 'button'; close.dataset.testClose = ''; close.textContent = 'Close';
          close.addEventListener('click', () => { modal.dispatchEvent(new CustomEvent('typo3-modal-hidden')); modal.remove(); });
          modal.append(close, frame); document.body.append(modal); return modal;
        }};
      ` });
      if (url.pathname === '/browser') return route.fulfill({ contentType: 'text/html', body: '<!doctype html><p>Folder-browser message adapter</p>' });
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html>
        <script type="importmap">{"imports":{"@typo3/backend/modal.js":"/modal.js"}}</script>
        <form data-autoalt-settings-page><div data-autoalt-folder-restrictions>
          <select name="settings[generationFolderScope]" data-folder-scope><option value="all">All folders</option><option value="selected">Selected</option></select>
          <div data-folder-selection><ul data-folder-list></ul>
            <button type="button" data-folder-browse data-browser-url="/browser">Browse</button>
            <input name="settings[generationFoldersRecursive]" type="checkbox" value="1" checked>
            <p data-folder-status></p>
          </div>
        </div></form>
        <script type="module">import init from '/folders.js'; init(document.querySelector('form')); init(document.querySelector('form')); await import('/folders.js?second-module-copy=1'); window.ready = true;</script>
      ` });
    });
    await page.goto('http://autoalt.test/');
    await page.waitForFunction(() => window.ready);
    assert.equal(await page.locator('[data-folder-selection]').isVisible(), false);
    await page.locator('[data-folder-scope]').selectOption('selected');
    assert.equal(await page.locator('[data-folder-selection]').isVisible(), true);
    assert.match(await page.locator('[data-folder-status]').textContent(), /No folders selected/);
    await page.locator('[data-folder-browse]').click();
    assert.equal(await page.locator('iframe').count(), 1);
    await page.locator('[data-folder-browse]').click();
    assert.equal(await page.locator('iframe').count(), 1);
    await page.locator('[data-test-close]').click();
    assert.equal(await page.locator('iframe').count(), 0);
    await page.locator('[data-folder-browse]').click();
    assert.equal(await page.locator('iframe').count(), 1);
    let frame = await (await page.locator('iframe').elementHandle()).contentFrame();
    await frame.waitForLoadState();
    const send = async (value, extra = {}) => {
      await frame.evaluate(({ value, extra }) => parent.postMessage({ actionName: 'typo3:elementBrowser:elementAdded', fieldName: 'autoalt-generation-folders', value, ...extra }, location.origin), { value, extra });
    };
    await send('1:/customer-a/');
    await page.waitForFunction(() => document.querySelectorAll('[data-folder-list] li').length === 1);
    await send('1:/customer-a/');
    await send('2:/photos/');
    await page.waitForFunction(() => document.querySelectorAll('[data-folder-list] li').length === 2);
    // Same-origin page messages are not a trusted folder-browser iframe.
    await page.evaluate(() => window.postMessage({ actionName: 'typo3:elementBrowser:elementAdded', fieldName: 'autoalt-generation-folders', value: '1:/forged/' }, location.origin));
    await send('1:/wrong-field/', { fieldName: 'other-form' });
    await send({ invalid: true });
    await page.evaluate(() => window.dispatchEvent(new MessageEvent('message', { origin: 'https://untrusted.test', source: document.querySelector('iframe').contentWindow, data: { actionName: 'typo3:elementBrowser:elementAdded', fieldName: 'autoalt-generation-folders', value: '1:/wrong-origin/' } })));
    await send('1:/synchronization-marker/');
    await page.waitForFunction(() => document.querySelectorAll('[data-folder-list] li').length === 3);
    assert.deepEqual(await page.locator('[data-folder-list] input').evaluateAll((inputs) => inputs.map((input) => input.value)), ['1:/customer-a/', '2:/photos/', '1:/synchronization-marker/']);
    await page.locator('[data-folder-remove]').nth(2).click();
    assert.equal(await page.locator('[data-folder-list] li').count(), 2);
    assert.equal(await page.locator('input[type=checkbox]').isChecked(), true);
    await page.locator('input[type=checkbox]').uncheck();
    assert.equal(await page.locator('input[type=checkbox]').isChecked(), false);
    await send('1:/<img src=x onerror=alert(1)>/');
    await page.waitForFunction(() => document.querySelectorAll('[data-folder-list] li').length === 3);
    assert.equal(await page.locator('[data-folder-list] img').count(), 0);
    assert.match(await page.locator('[data-folder-list]').textContent(), /<img/);
    await page.locator('[data-folder-remove]').nth(2).click();
    await page.evaluate(() => {
      window.addEventListener('message', (event) => {
        if (event.data?.value === '1:/stale-browser/') window.cleanupMessageObserved = true;
      });
      document.querySelector('[data-test-modal]').dispatchEvent(new CustomEvent('typo3-modal-hidden'));
    });
    await send('1:/stale-browser/');
    await page.waitForFunction(() => window.cleanupMessageObserved);
    assert.equal(await page.locator('[data-folder-list] li').count(), 2);
    await page.locator('[data-folder-browse]').click();
    frame = await (await page.locator('iframe').last().elementHandle()).contentFrame();
    await frame.waitForLoadState();
    // Bound the selection and keep the submitted field names/values intact.
    await frame.evaluate(() => {
      for (let i = 0; i < 99; i++) parent.postMessage({ actionName: 'typo3:elementBrowser:elementAdded', fieldName: 'autoalt-generation-folders', value: '1:/folder-' + i + '/' }, location.origin);
    });
    await page.waitForFunction(() => document.querySelectorAll('[data-folder-list] li').length === 100);
    assert.match(await page.locator('[data-folder-status]').textContent(), /100/);
    assert.equal(await page.locator('[data-folder-list] input[name="settings[generationFolders][]"]').count(), 100);
    await page.locator('[data-folder-scope]').selectOption('all');
    assert.equal(await page.locator('[data-folder-selection]').isVisible(), false);
    assert.equal(await page.locator('[data-folder-list] li').count(), 100);
    await page.evaluate(async () => {
      const markup = document.querySelector('form').outerHTML;
      document.querySelector('form').remove();
      Object.defineProperty(document, 'readyState', { configurable: true, get: () => 'loading' });
      await import('/folders.js?late-dom=1');
      document.body.insertAdjacentHTML('beforeend', markup);
      document.dispatchEvent(new Event('DOMContentLoaded'));
      delete document.readyState;
    });
    await page.locator('[data-folder-scope]').selectOption('selected');
    const priorFrames = await page.locator('iframe').count();
    await page.locator('[data-folder-browse]').click();
    assert.equal(await page.locator('iframe').count(), priorFrames + 1);
    assert.deepEqual(errors, []);
    console.log('Folder selection browser regression passed: mode switching, multiple storages, deduplication/removal, recursion control, trusted iframe messages, safe text, selection limit, listener cleanup, cross-module initialization, single-dialog close/reopen and late DOM startup.');
  } finally {
    await browser.close();
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
