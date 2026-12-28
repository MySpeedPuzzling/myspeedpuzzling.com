// The page's window while its content is on the way (assets/controllers/dynamic_modal_controller.js, the real Stimulus and
// Bootstrap in jsdom) for tests/PageWindowScriptTest.php. No time goes by: the timers run by hand. Prints the facts as JSON.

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

// Every timer - Bootstrap's animations, jsdom's way to popstate - runs by hand, one after the other in its order: a slow
// machine sees the same as a quick one. The wait before the shapes is the only one of 300 ms, it is over when the script says so
const timers = new Map();
let now = 0;
let lastTimer = 0;
globalThis.setTimeout = (run, wait = 0, ...rest) => {
    timers.set(++lastTimer, { run: () => run(...rest), at: now + wait, shapes: wait === 300 });

    return lastTimer;
};
globalThis.clearTimeout = (id) => { timers.delete(id); };
const microtasks = () => new Promise((resolve) => { setImmediate(resolve); });
const runTimer = async ([id, timer]) => {
    timers.delete(id);
    now = Math.max(now, timer.at);
    timer.run();
    await microtasks();
};
const nextTimer = () => [...timers].filter(([, timer]) => !timer.shapes).sort(([, a], [, b]) => a.at - b.at)[0];
// Until nothing is on its way any more
const settle = async () => {
    await microtasks();
    for (let ran = 0; nextTimer() !== undefined; ran++) {
        if (ran === 1000) throw new Error('The timers never come to an end');
        await runTimer(nextTimer());
    }
};
// Until this event, and no further
const until = async (type, target) => {
    let came = false;
    target.addEventListener(type, () => { came = true; }, { once: true });
    while (!came) {
        if (nextTimer() === undefined) throw new Error(`${type} never comes`);
        await runTimer(nextTimer());
    }
};
// Turbo's own history, which the window pauses while it has an entry of its own
let turboListens = true;
window.Turbo = { session: { history: { stop: () => { turboListens = false; }, start: () => { turboListens = true; } } } };
const $ = (id) => document.getElementById(id);

const { Application } = await import(modules['@hotwired/stimulus']);
const { default: DynamicModalController } = await import('../assets/controllers/dynamic_modal_controller.js');
const application = new Application(document.documentElement);
application.register('dynamic-modal', DynamicModalController);
await application.start();
await settle();

const frame = $('modal-frame');
const facts = () => ({
    window: $('dynamic-modal-container').classList.contains('show') ? ($('shapes').matches('[hidden], .d-none') ? ($('error').hidden ? frame.textContent : 'failed') : 'shapes') : null,
    pressed: [...document.querySelectorAll('[data-window-coming]')].map((element) => element.id),
    busy: [...document.querySelectorAll('a[aria-busy="true"]')].map((element) => element.id),
});
const start = (id, url = 'https://example.test/card') => {
    $(id).addEventListener('click', (event) => event.preventDefault(), { once: true });
    $(id).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    frame.dispatchEvent(new CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: new URL(url) } }));
};
const tap = async (id) => {
    start(id);
    await settle();
};
const wait300 = async () => {
    const shapes = [...timers].find(([, timer]) => timer.shapes);
    if (shapes !== undefined) await runTimer(shapes);
    await settle();
};
// Like Turbo: it asks who wants to put the content in another way, puts it in, and says two frames later that it is loaded
const render = (content) => {
    const newFrame = document.createElement('turbo-frame');
    newFrame.innerHTML = content;
    const detail = { newFrame, render: (current, next) => current.replaceChildren(...next.childNodes) };
    frame.dispatchEvent(new CustomEvent('turbo:before-frame-render', { bubbles: true, cancelable: true, detail }));
    detail.render(frame, newFrame);
};
const loaded = async () => {
    frame.dispatchEvent(new CustomEvent('turbo:frame-load', { bubbles: true }));
    await settle();
};
const answer = async (content = 'Content') => {
    render(content);
    await loaded();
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

// The request fails while the window closes, when it is closed and its entry still on the way out, and after both
const failedAt = async (moment) => {
    await tap('link');
    await answer(RESULT);
    escape();
    start('link');
    await moment();
    const before = entry();
    await fail();
    const after = entry();
    await close();

    return { before, after, closed: entry() };
};
out.failedWhileClosing = await failedAt(async () => {});
out.failedBeforePopstate = await failedAt(() => until('hidden.bs.modal', $('dynamic-modal-container')));
out.failedAfterPopstate = await failedAt(settle);

// Closed while it still opens, and the next link tapped before that ends: its own tap, shapes and failure all the same
const closedWhileOpening = async (ends) => {
    start('link');
    frame.innerHTML = RESULT;
    frame.dispatchEvent(new CustomEvent('turbo:frame-load', { bubbles: true }));
    await microtasks();
    while (!$('dynamic-modal-container').classList.contains('show')) await runTimer(nextTimer());
    escape();
    start('row-link');
    const tapped = facts().pressed;
    await ends();
    const after = entry();
    await close();

    return { tapped, after, closed: entry() };
};
const shapesDue = async () => {
    await runTimer([...timers].find(([, timer]) => timer.shapes));
};
out.whileOpeningSlow = await closedWhileOpening(async () => {
    await settle();
    await wait300();
});
out.whileOpeningShapesDue = await closedWhileOpening(async () => {
    await shapesDue();
    await settle();
});
out.whileOpeningAnswer = await closedWhileOpening(() => answer(RESULT));
out.whileOpeningLateAnswer = await closedWhileOpening(async () => {
    await shapesDue();
    await settle();
    await answer(RESULT);
});
out.whileOpeningStream = await closedWhileOpening(async () => {
    await stream();
    await wait300();
});
out.whileOpeningFailed = await closedWhileOpening(fail);
out.whileOpeningFailedLater = await closedWhileOpening(async () => {
    await settle();
    await fail();
});

// A slow window takes its entry when its content is there
await tap('link');
await wait300();
await answer(RESULT);
out.slowResult = entry();
history.back();
await settle();
out.slowResultBack = entry();

// The content takes the place of the shapes, with its size, in the frame in which Turbo puts it in - not when it says so
const size = () => $('dynamic-modal-container').querySelector('.modal-dialog').classList.contains('modal-lg');
const LARGE = '<div data-modal-size="modal-lg">Large</div>';
await tap('link');
await wait300();
render(LARGE);
await microtasks();
out.contentIsIn = { ...facts(), large: size() };
await loaded();
out.contentLoaded = { ...facts(), large: size() };
await close();
// The next slow window has its shapes again
await tap('link');
await wait300();
out.shapesAgain = facts();
await close();
// The 300 ms are over between the two: no shapes over the content
await tap('link');
render(LARGE);
await wait300();
out.shapesTooLate = facts();
await loaded();
out.shapesTooLateLoaded = facts();
await close();
// Closed between the two: it stays closed. A frame inside the content is none of the window's
await tap('link');
await wait300();
render(LARGE);
escape();
await loaded();
out.closedBeforeLoaded = facts();
await tap('link');
await answer('<turbo-frame id="inner">Inner</turbo-frame>');
const innerDetail = { newFrame: document.createElement('turbo-frame'), render: 'its own' };
$('inner').dispatchEvent(new CustomEvent('turbo:before-frame-render', { bubbles: true, detail: innerDetail }));
out.innerFrame = innerDetail.render;
await close();

// In the apps: whether the shapes, the failure and the content are a sheet. Only a result says so before it is there
document.body.insertAdjacentHTML('beforeend', '<template id="sheet-handle" data-result="/ja/%E7%B5%90%E6%9E%9C/00000000-0000-0000-0000-000000000000"><button></button></template>');
const sheet = () => $('dynamic-modal-container').getAttribute('data-sheet');
const loads = async (url) => {
    start('link', url);
    await settle();
    await wait300();
    const seen = [sheet()];
    await fail();
    seen.push(sheet());
    await close();
    start('link', url);
    await settle();
    await wait300();
    await answer(url.includes('/card') ? 'Form' : '<div data-modal-size="" data-sheet="look">Result</div>');
    seen.push(sheet());
    await close();

    return [...seen, sheet()];
};
const RESULT_URL = 'https://example.test/ja/結果/018d0000-0000-0000-0000-000000000001?focus=comments';
out.sheetResult = await loads(RESULT_URL);
out.sheetForm = await loads('https://example.test/card');
document.body.classList.add('links-as-before');
out.sheetOnlineEvent = await loads(RESULT_URL);
// The content waits for turbo:frame-load there, also when the shapes come between the two
await tap('link');
await wait300();
render(LARGE);
await microtasks();
out.onlineEventIsIn = { ...facts(), large: size() };
await loaded();
out.onlineEventLoaded = { ...facts(), large: size() };
await close();
await tap('link');
render(LARGE);
await wait300();
out.onlineEventShapesLate = facts();
await loaded();
out.onlineEventShapesLateLoaded = facts();
await close();
document.body.classList.remove('links-as-before');

process.stdout.write(JSON.stringify(out));
process.exit(0);
