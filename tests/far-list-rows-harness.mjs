// A very long list in the Android app (assets/far_list_rows.js through the real puzzle_load_more_controller.js, jsdom) for
// tests/FarListRowsScriptTest.php. jsdom lays nothing out: every row says the height of `globalThis.high`, and how often it was asked.
// Input on stdin: {platform, reader: what the app has said about a screen reader, or null}; prints the observed facts as JSON.

import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const input = JSON.parse(readFileSync(0, 'utf8'));
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const stand = {
    '@hotwired/turbo': 'export const session = { restorationIdentifier: "r1" };',
    '@symfony/ux-live-component': 'export const getComponent = async () => ({ set: () => {}, on: (name, callback) => { (globalThis.hooks[name] ??= new Set()).add(callback); }, off: (name, callback) => { globalThis.hooks[name]?.delete(callback); } });',
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return specifier in stand ? { url: `data:text/javascript,${stand[specifier]}`, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const rows = (from, to) => Array.from({ length: to - from + 1 }, (_, i) => `<div class="row" id="solved-${from + i}"><a href="/en/result/${from + i}">Result</a></div>`).join('');
const page = (whose, count) => `<div data-controller="live"><div data-controller="puzzle-load-more"><div data-puzzle-load-more-target="grid"${whose === null ? '' : ` data-far-rows="${whose}"`}>${rows(1, count)}</div>`
    + '<div data-puzzle-load-more-target="footer"><button type="button" data-action="puzzle-load-more#load" data-puzzle-load-more-target="button" data-next-url="/rows"></button><span data-show-more-label></span><span data-show-more-count></span></div></div></div>';

const { window } = new JSDOM(`<!doctype html><html class="${input.platform}"><body></body></html>`, { url: 'https://msp.test/en/results' });
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'sessionStorage', 'location']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
if (input.reader !== null) {
    window.mspScreenReader = input.reader;
}
// What leaves the page
const sent = [];
window.navigator.sendBeacon = (...said) => sent.push(JSON.stringify(said));
globalThis.hooks = {};
globalThis.high = 100;
globalThis.display = 'grid';
globalThis.CSS = { supports: () => true, escape: (text) => text };
globalThis.CSSStyleSheet = class {
    replaceSync(text) {
        this.text = text;
    }
};
globalThis.getComputedStyle = () => ({ display: globalThis.display, getPropertyValue: (name) => (name === 'padding-top' ? '12px' : '') });
document.adoptedStyleSheets = [];
let asked = 0;
window.Element.prototype.getBoundingClientRect = () => {
    asked++;

    return { height: globalThis.high };
};
let last = 200;
globalThis.fetch = async (...asked) => (sent.push(JSON.stringify(asked)), { ok: true, json: async () => ({ html: rows(last + 1, last += 10), hasMore: true, nextUrl: '/rows', allUrl: null, buttonLabel: '', countLabel: '' }) });

const { Application } = await import('@hotwired/stimulus');
const { default: LoadMore } = await import('../assets/controllers/puzzle_load_more_controller.js');
Application.start(document.documentElement).register('puzzle-load-more', LoadMore);
// Node has said its own by now
await new Promise((resolve) => setTimeout(resolve, 20));
for (const level of ['log', 'info', 'warn', 'error', 'debug']) {
    console[level] = (...said) => sent.push(JSON.stringify(said));
}
const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const grid = () => document.querySelector('[data-puzzle-load-more-target="grid"]');
const out = {};
// All that a kept copy, a script of somebody else or the next page could read
const whole = () => createHash('sha256').update(document.documentElement.outerHTML + JSON.stringify({ ...sessionStorage }) + document.cookie).digest('hex');
const pages = [];
// The sheets of the document: how many rules each has and its last one; how many rows were asked for their height since
const note = (step) => {
    pages.push(whole());
    out[step] = { sheets: document.adoptedStyleSheets.map((sheet) => `${sheet.text.split('\n').length} ${sheet.text.split('\n').at(-1)}`), asked };
    asked = 0;
};
const show = async (whose, count) => {
    // A player's results ask the server for their rows, nothing is remembered here (`kept`)
    sessionStorage.clear();
    document.body.innerHTML = page(whose, count);
    await settle();
};
// The app's word while the page stands
const says = (reader) => {
    window.mspScreenReader = reader;
    document.dispatchEvent(new window.Event('msp:screen-reader'));
};
const more = async () => {
    document.querySelector('button').click();
    await settle();
};

await show('solo-a', 200);
note('usual');
document.querySelector('button').click();
await settle();
note('grown');
document.querySelector('button').click();
await settle();
note('further');

globalThis.high = 130;
document.dispatchEvent(new window.Event('turbo:before-cache'));
note('left');
globalThis.high = 129.994;
document.dispatchEvent(new window.Event('turbo:before-cache'));
note('leftAgain');

// Back: a new <body> with the same rows
await show('solo-a', 220);
note('back');
window.dispatchEvent(new window.Event('resize'));
note('keyboard');

document.documentElement.style.setProperty('--letters', '1.3');
globalThis.high = 160;
window.dispatchEvent(new window.Event('resize'));
note('letters');

await show('solo-b', 210);
note('another');
await show(null, 210);
note('notAsking');

// A filter: the component draws a short list
await show('solo-b', 210);
grid().innerHTML = rows(1, 20);
globalThis.hooks['render:finished'].forEach((callback) => callback());
note('filtered');

// More long lists one after the other, on the way back to one of them, and another list in the place of the one shown
await show('solo-b', 210);
await show('solo-c', 210);
await show('solo-b', 210);
await show('solo-d', 210);
note('several');
grid().dataset.farRows = 'pair-d';
globalThis.hooks['render:finished'].forEach((callback) => callback());
note('inItsPlace');

// A tablet turned: a real table
document.documentElement.style.setProperty('--letters', '1');
globalThis.display = 'table-row';
await show('solo-e', 210);
note('table');

// A screen reader is switched on while a long list stands and two others are kept, and off again
await show('solo-f', 200);
globalThis.display = 'grid';
await more();
note('beforeReader');
says('on');
note('readerOn');
await more();
note('moreWithReader');
says('off');
await more();
note('sameListAfterwards');
await show('solo-f', 230);
note('nextPage');

// Without a mouse: every row can be reached, one after the other, nothing in it is hidden or left out
const links = [...grid().querySelectorAll('a')].filter((link) => link.tabIndex >= 0 && link.closest('[hidden], [inert], [aria-hidden]') === null);
out.reached = links.filter((link) => (link.focus(), document.activeElement === link)).length;
out.sent = sent;
out.pages = pages;

process.stdout.write(JSON.stringify(out));
process.exit(0);
