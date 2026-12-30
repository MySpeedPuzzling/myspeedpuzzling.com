// Runs the real assets/controllers/announcement_modal_controller.js (with the real @hotwired/stimulus) in jsdom, on a
// clock of its own, for tests/AnnouncementModalScriptTest.php. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { mock } from 'node:test';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bootstrapStub = 'data:text/javascript,export const Modal = { getInstance: () => null };';

registerHooks({
    resolve(specifier, context, nextResolve) {
        const url = { '@hotwired/stimulus': stimulusUrl, bootstrap: bootstrapStub }[specifier];

        return url ? { url, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/en/notifications?tab=1', pretendToBeVisual: true });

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

const { Application } = await import(stimulusUrl);
const { default: AnnouncementModalController } = await import('../assets/controllers/announcement_modal_controller.js');
const { SETTLED_MS, BUSY_MS } = await import('../assets/quiet_page.js');
const application = Application.start(document.documentElement);
application.register('announcement-modal', AnnouncementModalController);

const MARKER = '<div hidden data-controller="announcement-modal" data-announcement-modal-url-value="/-/announcement-modal/en/christmas_2026"></div>';
const MODAL = '<div class="modal fade" id="announcement-modal">Merry Christmas</div>';
let asked = [];
let answer;
// Lets MutationObserver callbacks and promises run; the clock above does not touch setImmediate
const flush = async () => { for (let i = 0; i < 5; i++) { await new Promise((resolve) => { setImmediate(resolve); }); } };
const pass = async (ms) => { mock.timers.tick(ms); await flush(); };
const page = async (html = '') => { document.body.innerHTML = html + MARKER; await flush(); };
const modals = () => document.querySelectorAll('#announcement-modal').length;
const visible = (state) => { visibility = state; document.dispatchEvent(new window.Event('visibilitychange')); };
const turbo = (name) => document.dispatchEvent(new window.Event(`turbo:${name}`));

globalThis.fetch = async (url, options) => {
    asked.push({ url, method: options.method, page: options.body.get('page') });

    return answer();
};

const scenarios = {
    async 'a page that stays asks once and shows the modal'() {
        await page();
        await pass(SETTLED_MS - 1);
        assert.equal(asked.length, 0);
        await pass(1);
        assert.deepEqual(asked, [{ url: '/-/announcement-modal/en/christmas_2026', method: 'POST', page: '/en/notifications?tab=1' }]);
        assert.equal(modals(), 1);
        turbo('load');
        visible('visible');
        await pass(SETTLED_MS * 5);
        assert.equal(asked.length, 1);
    },
    async 'three loads in 1.5 seconds, as the iPhone app starts: only the one that stays asks'() {
        await page();
        await pass(203);
        await page();
        await pass(1283);
        assert.equal(asked.length, 0);
        await page();
        await pass(SETTLED_MS);
        assert.equal(asked.length, 1);
        assert.equal(modals(), 1);
    },
    async 'a hidden page (another tab, loaded ahead) waits until it is looked at'() {
        visibility = 'hidden';
        await page();
        await pass(SETTLED_MS * 5);
        assert.equal(asked.length, 0);
        visible('visible');
        await pass(SETTLED_MS - 100);
        visible('hidden');
        await pass(SETTLED_MS);
        assert.equal(asked.length, 0);
        visible('visible');
        await pass(SETTLED_MS);
        assert.equal(asked.length, 1);
    },
    async 'a link was tapped: the page that goes does not ask, one that stayed does'() {
        await page();
        await pass(SETTLED_MS - 100);
        turbo('visit');
        await pass(SETTLED_MS * 5);
        assert.equal(asked.length, 0);
        turbo('load');
        await pass(SETTLED_MS);
        assert.equal(asked.length, 1);
    },
    async 'never over another window, while typing or on a preview of the page'() {
        await page('<div class="modal show" id="other"></div><input id="field">');
        await pass(SETTLED_MS + BUSY_MS);
        assert.equal(asked.length, 0);
        document.querySelector('#other').remove();
        document.querySelector('#field').focus();
        await pass(BUSY_MS * 3);
        assert.equal(asked.length, 0);
        document.querySelector('#field').blur();
        document.documentElement.setAttribute('data-turbo-preview', '');
        await pass(BUSY_MS);
        assert.equal(asked.length, 0);
        document.documentElement.removeAttribute('data-turbo-preview');
        await pass(BUSY_MS);
        assert.equal(asked.length, 1);
        assert.equal(modals(), 1);
    },
    async 'after a window that thanked: only when the thank-you is gone, and then it does come'() {
        await page('<div class="modal show" id="other"></div>');
        await pass(SETTLED_MS + BUSY_MS);
        document.querySelector('#other').outerHTML = '<div data-toast-target="message">Thank you!</div>';
        await pass(BUSY_MS * 6);
        assert.equal(asked.length, 0, 'not even asked: the server hands it out once ever');
        document.querySelector('[data-toast-target]').remove();
        await pass(BUSY_MS);
        assert.equal(asked.length, 1);
        assert.equal(modals(), 1);
    },
    async 'a message that comes while the server answers: the modal waits for it and is not lost'() {
        let send;
        answer = () => new Promise((resolve) => { send = () => resolve(new Response(MODAL, { status: 200 })); });
        await page('<p id="message"></p>');
        await pass(SETTLED_MS);
        document.querySelector('#message').dataset.toastTarget = 'message';
        send();
        await flush();
        await pass(BUSY_MS * 3);
        assert.equal(modals(), 0);
        document.querySelector('#message').remove();
        await pass(BUSY_MS);
        assert.equal(modals(), 1);
        assert.equal(asked.length, 1);
    },
    async 'the server says no, fails, is not there, or sends the sign-in page: nothing opens and nobody asks again'() {
        for (const no of [
            () => new Response(null, { status: 204 }),
            () => new Response('not here yet', { status: 404 }),
            () => new Response('<form>Sign in</form>', { status: 200 }),
            () => { throw new TypeError('offline'); },
        ]) {
            asked = [];
            answer = no;
            await page();
            await pass(SETTLED_MS * 5);
            assert.equal(asked.length, 1);
            assert.equal(modals(), 0);
        }
    },
    async 'Turbo\'s copy of the page holds neither the modal nor the marker'() {
        await page();
        await pass(SETTLED_MS);
        document.querySelector('#announcement-modal').classList.add('show');
        document.body.classList.add('modal-open');
        turbo('before-cache');
        assert.equal(modals(), 0);
        assert.equal(document.querySelectorAll('[data-controller]').length, 0);
        assert.equal(document.body.classList.contains('modal-open'), false);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    asked = [];
    answer = () => new Response(MODAL, { status: 200 });
    visibility = 'visible';
    document.body.className = '';

    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }

    document.body.innerHTML = '';
    await flush();
}

console.log(JSON.stringify(results));
process.exit(0);
