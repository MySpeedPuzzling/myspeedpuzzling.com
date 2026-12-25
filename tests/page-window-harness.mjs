// The page's window while its content is on the way (assets/controllers/dynamic_modal_controller.js, the real Stimulus and
// Bootstrap in jsdom) for tests/PageWindowScriptTest.php. The 300 ms go by when the script says so. Prints the facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const modules = {
    '@hotwired/stimulus': pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href,
    bootstrap: pathToFileURL(path.join(path.dirname(require.resolve('bootstrap/package.json')), 'dist/js/bootstrap.esm.js')).href,
};

registerHooks({
    resolve: (specifier, context, nextResolve) => (modules[specifier]
        ? { url: modules[specifier], format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM(`<!doctype html><html lang="en"><body>
    <a id="link" href="/card" data-turbo-frame="modal-frame">Edit</a>
    <table><tbody><tr id="row" data-controller="row-link"><td><a id="row-link" href="/card" data-turbo-frame="modal-frame" data-row-link-target="link">Time</a></td></tr></tbody></table>
    <div class="dropdown"><button id="menu" data-bs-toggle="dropdown">…</button>
        <div class="dropdown-menu"><a id="item" href="/card" data-turbo-frame="modal-frame">Report</a></div></div>
    <div id="dynamic-modal-container" class="modal fade" tabindex="-1" data-controller="dynamic-modal"><div class="modal-dialog"><div class="modal-content">
        <div id="shapes" data-dynamic-modal-target="loading" hidden><button class="ls-again" data-action="dynamic-modal#retry">Try again</button></div>
        <div id="error" data-dynamic-modal-target="error" hidden></div>
        <turbo-frame id="modal-frame" data-dynamic-modal-target="frame"></turbo-frame>
    </div></div></div></body></html>`, { url: 'https://example.test/en/players', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame', 'history']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value, configurable: true, writable: true });
}

// The wait before the shapes is the only timer of 300 ms; everything else runs at once
const realSetTimeout = globalThis.setTimeout;
const realClearTimeout = globalThis.clearTimeout;
let shapesDue = null;
globalThis.setTimeout = (run, wait, ...rest) => {
    if (wait !== 300) return realSetTimeout(run, wait, ...rest);
    shapesDue = run;

    return 'shapes';
};
globalThis.clearTimeout = (id) => {
    if (id === 'shapes') shapesDue = null;
    else realClearTimeout(id);
};
// Turbo's own history, which the window pauses while it has an entry of its own
let turboListens = true;
window.Turbo = { session: { history: { stop: () => { turboListens = false; }, start: () => { turboListens = true; } } } };
const settle = () => new Promise((resolve) => { realSetTimeout(resolve, 20); });
const $ = (id) => document.getElementById(id);

const { Application } = await import(modules['@hotwired/stimulus']);
const { default: DynamicModalController } = await import('../assets/controllers/dynamic_modal_controller.js');
Application.start(document.documentElement).register('dynamic-modal', DynamicModalController);
await settle();

const frame = $('modal-frame');
const facts = () => ({
    window: $('dynamic-modal-container').classList.contains('show') ? ($('shapes').hidden ? ($('error').hidden ? frame.textContent : 'failed') : 'shapes') : null,
    pressed: [...document.querySelectorAll('[data-window-coming]')].map((element) => element.id),
    busy: [...document.querySelectorAll('a[aria-busy="true"]')].map((element) => element.id),
});
const start = (id) => {
    $(id).addEventListener('click', (event) => event.preventDefault(), { once: true });
    $(id).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    frame.dispatchEvent(new CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: new URL('https://example.test/card') } }));
};
const tap = async (id) => {
    start(id);
    await settle();
};
const wait300 = async () => {
    shapesDue?.();
    await settle();
};
const answer = async (content = 'Content') => {
    frame.innerHTML = content;
    frame.dispatchEvent(new CustomEvent('turbo:frame-load', { bubbles: true }));
    await settle();
};
const fail = async () => {
    frame.dispatchEvent(new CustomEvent('turbo:fetch-request-error', { bubbles: true, cancelable: true, detail: {} }));
    await settle();
};
const stream = async () => {
    frame.dispatchEvent(new CustomEvent('turbo:before-fetch-response', { bubbles: true, detail: { fetchResponse: { contentType: 'text/vnd.turbo-stream.html; charset=utf-8' } } }));
    await settle();
};
const escape = () => {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    $('dynamic-modal-container').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
};
const close = async () => {
    escape();
    await settle();
};
// A result's window: Back closes it
const RESULT = '<div data-modal-size="" data-modal-history>Result</div>';
const entry = () => ({ window: facts().window, pressed: facts().pressed, ownEntry: history.state?.dynamicModal === true, turboListens });

const out = {};
await tap('link');
out.tapped = facts();
await answer();
out.quickAnswer = facts();
await close();

await tap('row-link');
out.rowTapped = facts();
await wait300();
out.slow = facts();
frame.src = 'before';
$('shapes').querySelector('.ls-again').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
await settle();
out.askedAgain = { ...facts(), asks: String(frame.src) };
await answer();
out.slowAnswer = facts();
await close();

await tap('item');
out.menuTapped = facts();
await fail();
out.failed = facts();
await close();

await tap('link');
await wait300();
await close();
await answer();
out.closedWhileWaiting = facts();

// The entry of a window goes with it, whatever a link tapped while it closes answers
const closingTap = async (ends) => {
    await tap('link');
    await answer(RESULT);
    const open = entry();
    escape();
    start('row-link');
    await settle();
    await ends();
    const after = entry();
    await wait300();

    return { open, after, later: entry() };
};
out.closingThenStream = await closingTap(stream);
out.closingThenSlowStream = await closingTap(async () => {
    await wait300();
    await stream();
});
out.closingThenFailed = await closingTap(fail);
await close();
out.closingThenFailedClosed = entry();
out.closingThenWindow = await closingTap(() => answer(RESULT));
history.back();
await settle();
out.back = entry();

// The request fails before the window is closed
await tap('link');
await answer(RESULT);
escape();
start('link');
await fail();
out.failedWhileClosing = entry();
await close();

// A slow window takes its entry when its content is there
await tap('link');
await wait300();
await answer(RESULT);
out.slowResult = entry();
history.back();
await settle();
out.slowResultBack = entry();

process.stdout.write(JSON.stringify(out));
process.exit(0);
