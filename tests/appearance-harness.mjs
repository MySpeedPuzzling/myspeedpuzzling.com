// Runs the real dark_notice_controller.js and chosen_look_controller.js (with the real @hotwired/stimulus) in jsdom, on a
// clock of its own, for tests/AppearanceScriptTest.php. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { mock } from 'node:test';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        const url = { '@hotwired/stimulus': stimulusUrl }[specifier];

        return url ? { url, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/en/faq', pretendToBeVisual: true });

for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'AbortController']) {
    globalThis[name] = window[name];
}

globalThis.window = window;
const { document } = window;
let visibility = 'visible';
Object.defineProperty(document, 'visibilityState', { get: () => visibility });

mock.timers.enable({ apis: ['setTimeout'] });
window.setTimeout = (...parameters) => globalThis.setTimeout(...parameters);
window.clearTimeout = (timer) => globalThis.clearTimeout(timer);

// The device: dark or light, a phone or wider
const dark = Object.assign(new window.EventTarget(), { matches: true });
let isPhone = true;
window.matchMedia = (question) => (question.includes('color-scheme') ? dark : { matches: isPhone });
const turnsDark = (isDark) => { dark.matches = isDark; dark.dispatchEvent(new window.Event('change')); };

const { Application } = await import(stimulusUrl);
const { default: DarkNotice } = await import('../assets/controllers/dark_notice_controller.js');
const { default: ChosenLook } = await import('../assets/controllers/chosen_look_controller.js');
const { SETTLED_MS, BUSY_MS } = await import('../assets/quiet_page.js');
const application = Application.start(document.documentElement);
application.register('dark-notice', DarkNotice);
application.register('chosen-look', ChosenLook);

const NOTICE = '<div hidden data-controller="dark-notice"><template data-dark-notice-target="phone">phone</template><template data-dark-notice-target="device">device</template></div>';
let told = [];
document.addEventListener('toast:show', ({ detail }) => told.push(detail.html));
const flush = async () => { for (let i = 0; i < 5; i++) { await new Promise((resolve) => { setImmediate(resolve); }); } };
const pass = async (ms) => { mock.timers.tick(ms); await flush(); };
const page = async (html = NOTICE) => { document.body.innerHTML = html; await flush(); };
const choose = (look) => { document.cookie = `msp_look=${look}`; };
const forget = () => { document.cookie = 'msp_look=; expires=Thu, 01 Jan 1970 00:00:00 GMT'; };
const visible = (state) => { visibility = state; document.dispatchEvent(new window.Event('visibilitychange')); };

const scenarios = {
    async 'a dark page that stays says it once on this phone'() {
        await page();
        await pass(SETTLED_MS - 1);
        assert.deepEqual(told, []);
        await pass(1);
        assert.deepEqual(told, ['phone']);
        await page();
        await pass(SETTLED_MS * 5);
        assert.deepEqual(told, ['phone']);
    },
    async 'wider than a phone it says device'() {
        isPhone = false;
        await page();
        await pass(SETTLED_MS);
        assert.deepEqual(told, ['device']);
    },
    async 'a light page says nothing until the phone turns dark'() {
        turnsDark(false);
        await page();
        await pass(SETTLED_MS * 5);
        assert.deepEqual(told, []);
        turnsDark(true);
        await pass(SETTLED_MS - 100);
        turnsDark(false);
        await pass(SETTLED_MS);
        assert.deepEqual(told, []);
        turnsDark(true);
        await pass(SETTLED_MS);
        assert.deepEqual(told, ['phone']);
    },
    async 'a tab nobody looks at waits, and it is not told yet'() {
        visibility = 'hidden';
        await page();
        await pass(SETTLED_MS * 5);
        assert.deepEqual(told, []);
        assert.equal(window.localStorage.length, 0);
        visible('visible');
        await pass(SETTLED_MS);
        assert.deepEqual(told, ['phone']);
    },
    async 'never over another message or a window'() {
        await page(`<p data-toast-target="message">Saved.</p><div class="modal show"></div>${NOTICE}`);
        await pass(SETTLED_MS + BUSY_MS);
        document.querySelector('.modal').remove();
        await pass(BUSY_MS);
        assert.deepEqual(told, []);
        document.querySelector('p').remove();
        await pass(BUSY_MS);
        assert.deepEqual(told, ['phone']);
    },
    async 'an announcement goes first, the next page tells'() {
        await page(`<div data-controller="announcement-modal"></div>${NOTICE}`);
        await pass(SETTLED_MS * 5);
        assert.deepEqual(told, []);
        await page();
        await pass(SETTLED_MS);
        assert.deepEqual(told, ['phone']);
    },
    async 'a page kept from before the choice says nothing, Automatic is a choice too'() {
        choose('auto');
        await page();
        await pass(SETTLED_MS * 5);
        assert.deepEqual(told, []);
    },
    async 'where nothing can be kept it never comes'() {
        const storage = Object.getOwnPropertyDescriptor(window, 'localStorage');
        Object.defineProperty(window, 'localStorage', { configurable: true, get: () => { throw new Error('blocked'); } });
        await page();
        await pass(SETTLED_MS * 5);
        assert.deepEqual(told, []);
        Object.defineProperty(window, 'localStorage', storage);
    },
    async 'a kept page and the menu behind it show the choice of now'() {
        const choices = ['auto', 'light', 'dark'];
        await page(`<form data-controller="chosen-look">${choices.map((look) => `<button name="look" value="${look}" aria-pressed="${look === 'auto'}" data-chosen-look-target="choice"></button>`).join('')}</form>
            <span data-controller="chosen-look">${choices.map((look) => `<span data-chosen-look-target="word" data-look="${look}"${look === 'auto' ? '' : ' hidden'}></span>`).join('')}</span>`);
        const shown = () => [document.querySelector('[aria-pressed="true"]').value, document.querySelector('span > span:not([hidden])').dataset.look];
        assert.deepEqual(shown(), ['auto', 'auto']);

        // The apps' menu is loaded and visible all the time: nothing changes until the shell says that it shows
        choose('dark');
        await flush();
        assert.deepEqual(shown(), ['auto', 'auto']);

        for (const [look, sign] of [['dark', () => document.dispatchEvent(new window.Event('msp:menu-opened'))], ['light', () => window.dispatchEvent(new window.Event('pageshow'))], ['auto', () => visible('visible')]]) {
            choose(look);
            sign();
            assert.deepEqual(shown(), [look, look]);
        }
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    told = [];
    visibility = 'visible';
    dark.matches = true;
    isPhone = true;
    window.localStorage.clear();
    forget();

    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.stack ?? error);
    }

    await page('');
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
