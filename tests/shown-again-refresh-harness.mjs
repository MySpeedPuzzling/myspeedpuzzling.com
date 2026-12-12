// A page shown again in the apps hears `msp:shown-again` and - on a class B page, once the morph is in -
// `msp:page-refreshed` within a second (native_page_refresh.js); each asked the server for fresh counts. Runs the
// applause and comment counts' hooks (reactions_controller.js hookRefresh, result_comments_refresh_controller.js - the
// real Stimulus) and assets/refresh_coalesce.js in jsdom for tests/ShownAgainRefreshScriptTest.php: one ask per page
// shown again, and another page (Back to Home inside the window - its held feed is refreshed only by these asks) asks
// again. Prints what was asked as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/turbo') {
            return { url: 'data:text/javascript,export const renderStreamMessage = () => {};', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const html = '<!doctype html><html lang="en"><body>'
    + '<a class="post-comments" data-rc-time="t1" data-controller="result-comments-refresh" data-result-comments-refresh-url-value="/en/result-comments/counts">'
    + '<span class="rc-entry-n-t1">1</span><span class="rc-entry-unread-t1"></span></a>'
    + '<div class="rx-row" data-rx-time="t1"></div></body></html>';
const dom = new JSDOM(html, { url: 'https://msp.test/en/result/t1', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
globalThis.CSS = { escape: (value) => String(value).replace(/[^a-zA-Z0-9_-]/g, (c) => `\\${c}`) };

const asked = [];
globalThis.fetch = async (url) => {
    asked.push(String(url));

    return { ok: true, json: async () => ({ counts: { t1: 4 }, unread: { t1: '' }, labels: { t1: 'Comments, 4' } }) };
};
const comments = () => asked.filter((url) => url.includes('/result-comments/counts')).length;
const reactions = () => asked.filter((url) => url.includes('/result-reactions/counts')).length;

const { Application } = await import('@hotwired/stimulus');
const { default: Controller } = await import('../assets/controllers/result_comments_refresh_controller.js');
const { hookRefresh } = await import('../assets/controllers/reactions_controller.js');
const { coalesced, COALESCE_MS } = await import('../assets/refresh_coalesce.js');
hookRefresh('/en/result-reactions/counts');
const application = Application.start(window.document.documentElement);
application.register('result-comments-refresh', Controller);

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
await wait(50);

// Shown again, then the morph's "refreshed" 400 ms later: one ask
window.document.dispatchEvent(new window.Event('msp:shown-again'));
await wait(400);
window.document.dispatchEvent(new window.Event('msp:page-refreshed'));
await wait(100);
const afterShownAgain = { comments: comments(), reactions: reactions() };
const count = window.document.querySelector('.rc-entry-n-t1').textContent;

// Back to Home a second later (another page, still inside the window): its refresh asks again
window.history.pushState({}, '', '/en/hub');
window.document.dispatchEvent(new window.Event('msp:page-refreshed'));
await wait(100);
const afterAnotherPage = { comments: comments(), reactions: reactions() };

// The window as a clock: a call after it asks again
let clock = 0;
let calls = 0;
const refresh = coalesced(() => calls++, COALESCE_MS, () => clock, () => 'same page');
refresh();
clock = COALESCE_MS - 1;
refresh();
const insideWindow = calls;
clock = COALESCE_MS * 2;
refresh();

process.stdout.write(JSON.stringify({ afterShownAgain, count, afterAnotherPage, insideWindow, afterWindow: calls }));
process.exit(0);
