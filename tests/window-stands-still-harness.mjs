// During a whole move nothing changes its place but what is touched (docs/design-system/windows.md "A window that stands
// still"): the real scripts in jsdom with the real Stimulus and Bootstrap, for tests/WindowStandsStillTest.php. jsdom has no
// layout, so this is the order of things; the places are measured in a browser. Scenario names on stdin as JSON.
//
// By hand: echo '["window","answer"]' | node tests/window-stands-still-harness.mjs

import { readFileSync } from 'node:fs';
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

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/collections/1', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame', 'history']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value, configurable: true, writable: true });
}

// "Longer than usual" is after ten seconds: here soon
const { setTimeout: after } = globalThis;
globalThis.setTimeout = (run, ms, ...rest) => after(run, ms === 10000 ? 250 : ms, ...rest);

// The keyboard of the Android app makes the page lower; a finger, or a mouse
let high = true;
let finger = true;
const asked = [];
window.matchMedia = (query) => {
    const media = {
        get matches() { return query.includes('min-height') ? high : query.includes('coarse') && finger; },
        addEventListener: (type, run) => asked.push(run),
        removeEventListener: () => {},
    };

    return media;
};
window.scrollBy = () => {};

const { Application } = await import(modules['@hotwired/stimulus']);
const { Modal } = await import('bootstrap');
const { afterWindow, leaveTogether } = await import('../assets/after_window.js');
const application = Application.start(document.documentElement);

for (const [name, file] of [['dynamic-modal', 'dynamic_modal'], ['slim-header', 'slim_header'], ['puzzle-collection-form', 'puzzle_collection_form']]) {
    application.register(name, (await import(`../assets/controllers/${file}_controller.js`)).default);
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const until = async (done, cap = 5000) => {
    const start = Date.now();
    while (!done() && Date.now() - start < cap) {
        await wait(5);
    }
    await wait(40);
};
const shared = () => document.getElementById('dynamic-modal-container');
const frame = () => document.getElementById('modal-frame');
const visible = (element) => element !== null && element.closest('[hidden], .d-none') === null;

const PAGE = `<div class="player-header--slim" data-controller="slim-header"><i data-slim-header-target="start"></i><div class="player-slim" data-slim-header-target="row"></div></div>
    <div id="list"><div id="row-1">1</div><div id="row-2">2</div><div id="row-3">3</div></div>
    <button id="known" data-window-waiting="window-waiting-move">Move to…</button><button id="unknown">Labels</button>
    <template id="window-waiting-move"><div data-modal-size="modal-lg" data-modal-scrollable><h5 class="modal-title">Waiting</h5>
        <i data-window-soon>Move</i><p data-window-slow hidden>Longer</p><button data-window-slow hidden data-action="dynamic-modal#retry">Again</button></div></template>
    <form id="bar" data-turbo-frame="modal-frame"><button id="ticked" data-window-waiting="window-waiting-move">Move to…</button></form>
    <div id="dynamic-modal-container" class="modal fade" tabindex="-1" data-controller="dynamic-modal"><div class="modal-dialog"><div class="modal-content">
        <div class="dynamic-modal-loading" data-dynamic-modal-target="loading" hidden><div class="ls"></div></div><div data-dynamic-modal-target="error" hidden><button data-action="dynamic-modal#retry">Try again</button></div>
        <turbo-frame id="modal-frame" data-dynamic-modal-target="frame"></turbo-frame></div></div></div>`;

async function page() {
    high = true;
    document.body.innerHTML = PAGE;
    await until(() => Modal.getInstance(shared()) !== null);
}

const ask = (button) => {
    document.getElementById(button).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    frame().dispatchEvent(new CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: '/en/collections/1/selected/move' } }));
};

// The answer as Turbo puts it in: the render of its event, two frames later the load
const answer = async (html) => {
    const next = document.createElement('turbo-frame');
    next.innerHTML = html;
    const event = new CustomEvent('turbo:before-frame-render', { bubbles: true, detail: { render: (current, coming) => { current.innerHTML = coming.innerHTML; } } });
    frame().dispatchEvent(event);
    event.detail.render(frame(), next);
    await wait(30);
    frame().dispatchEvent(new Event('turbo:frame-load', { bubbles: true }));
};
const FORM = '<div data-modal-size="modal-lg" data-modal-scrollable><h5 class="modal-title">Move 3 puzzles</h5><form></form></div>';
const look = () => ({
    open: shared().classList.contains('show'),
    layout: shared().querySelector('.modal-dialog').className.replace('modal-dialog ', ''),
    titles: [...shared().querySelectorAll('.modal-title')].filter(visible).map((title) => title.textContent),
    focus: document.activeElement.textContent.trim().startsWith('Move 3') ? 'title' : document.activeElement.id,
});

const scenarios = {
    // The very tap opens the window its button knows; the content takes its place in it
    async window() {
        await page();
        let opened = 0;
        shared().addEventListener('show.bs.modal', () => { opened++; });
        ask('known');
        await wait(0);
        const atOnce = look();
        await wait(400);
        const waiting = look();
        await answer(FORM);
        await wait(60);

        return { atOnce, waiting, there: look(), opened, left: shared().querySelectorAll('.has-own-window').length };
    },
    // The answer is there before the window has finished opening. A field that took the focus meanwhile (a mouse) keeps it
    async quick() {
        const focusOf = async (inField) => {
            await page();
            const shown = new Promise((resolve) => shared().addEventListener('shown.bs.modal', () => resolve(), { once: true }));
            ask('known');
            frame().innerHTML = FORM.replace('<form>', '<form><input id="field">');
            frame().dispatchEvent(new Event('turbo:frame-load', { bubbles: true }));

            if (inField) {
                document.getElementById('field').focus();
            }

            await shown;
            await wait(20);

            return look().focus;
        };

        return { mouse: await focusOf(true), finger: await focusOf(false) };
    },
    // Sent from the buttons far down, refused as a whole: its top, the sentence has the focus. A field that is wrong: as before
    async refused() {
        const back = async (inside, asBefore = false) => {
            await page();
            document.body.classList.toggle('links-as-before', asBefore);
            ask('known');
            await until(() => shared().classList.contains('show'));
            await wait(350);
            await answer(`${FORM.replace('<form>', '<form class="modal-body">').replace('</form>', '<button id="save">Save</button></form>')}`);
            await wait(60);
            document.getElementById('save').focus();
            shared().scrollTop = 300;
            shared().querySelector('.modal-content').scrollTop = 200;
            frame().dispatchEvent(new CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: '/', fetchOptions: { method: 'POST' } } }));
            await answer(FORM.replace('<form>', `<form class="modal-body">${inside}`));
            await wait(60);
            document.body.classList.remove('links-as-before');

            return [document.activeElement === shared() ? 'the window' : document.activeElement.textContent.trim(), shared().scrollTop, shared().querySelector('.modal-content').scrollTop];
        };

        return {
            form: await back('<div class="alert alert-danger">For members only</div>'),
            place: await back('<div role="alert"><p>Rated already</p></div>'),
            both: await back('<div class="alert alert-danger">For members only</div><p class="form-end-wrong">One field</p>'),
            hidden: await back('<div class="alert alert-danger" hidden>Later</div>'),
            field: await back('<p class="invalid-feedback">Too long</p><p class="form-end-wrong">One field</p>'),
            online: await back('<div class="alert alert-danger">For members only</div>', true),
        };
    },
    // Every other window: nothing for 300 ms, as before
    async others() {
        await page();
        ask('unknown');
        await wait(0);
        const atOnce = look().open;
        await until(() => shared().classList.contains('show'));

        return { atOnce, later: look().open, titles: look().titles };
    },
    // Tapped twice in a row, closed before the answer: no second waiting window, no late content
    async closedBefore() {
        await page();
        ask('known');
        await until(() => shared().classList.contains('show'));
        await wait(350);
        document.dispatchEvent(new CustomEvent('modal:close'));
        await until(() => document.querySelector('.modal-backdrop') === null);
        await answer(FORM);
        const closed = look();
        ask('known');
        await until(() => shared().classList.contains('show'));

        return { closed: closed.open, again: look().titles };
    },
    // The rows leave when the window has gone, all in one go
    async answer() {
        await page();
        ask('known');
        await answer(FORM);
        await until(() => shared().classList.contains('show'));
        await wait(350);
        const order = [];
        shared().addEventListener('hidden.bs.modal', () => order.push(`window gone, ${document.getElementById('list').children.length} rows`));
        frame().innerHTML = '';
        afterWindow(() => {
            leaveTogether([document.getElementById('row-1'), document.getElementById('row-3')]);
            order.push(`${document.getElementById('list').children.length} row`);
        });
        await until(() => order.length === 2);

        return { order };
    },
    // No window (one tap on Reserve), and one that never says it is gone: the answer is not lost
    async noWindow() {
        await page();
        const said = [];
        afterWindow(() => said.push('at once'));
        await wait(30);
        const first = [...said];
        document.body.insertAdjacentHTML('beforeend', '<div class="modal show"></div>');
        afterWindow(() => said.push('late'));
        await wait(1000);
        const meanwhile = [...said];
        await wait(700);

        return { first, meanwhile, end: said };
    },
    // The keyboard makes the page low behind the window
    async header() {
        await page();
        const header = document.querySelector('.player-header--slim');
        const keyboard = (up) => { high = !up; asked.forEach((run) => run()); return header.classList.contains('is-kept'); };
        ask('known');
        await answer(FORM);
        await until(() => shared().classList.contains('show'));
        await wait(350);
        const withKeyboard = [header.classList.contains('is-kept'), keyboard(true)];
        keyboard(false);
        document.dispatchEvent(new CustomEvent('modal:close'));
        await until(() => document.querySelector('.modal-backdrop') === null);
        const closed = header.classList.contains('is-kept');
        high = false;
        ask('known');
        await until(() => shared().classList.contains('show'));

        return { withKeyboard, closed, lowBefore: header.classList.contains('is-kept') };
    },
    // Ten seconds without an answer: Try again sends the bar's form once more, with the button that was tapped
    async slow() {
        await page();
        const form = document.getElementById('bar');
        const sent = [];
        form.requestSubmit = (button) => { sent.push(button.id); fetches(); };
        const fetches = () => form.dispatchEvent(new CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: '/', fetchOptions: { method: 'POST', headers: { 'Turbo-Frame': 'modal-frame' } } } }));
        const seen = () => [...shared().querySelectorAll('[data-window-soon], [data-window-slow]')].filter(visible).map((part) => part.textContent);
        const tapped = document.getElementById('ticked');
        tapped.addEventListener('click', (event) => event.preventDefault());
        tapped.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        fetches();
        const first = seen();
        await until(() => seen().includes('Again'));
        const late = seen();
        [...shared().querySelectorAll('button')].find((button) => button.textContent === 'Again').click();
        const again = seen();
        await answer(FORM);
        await wait(300);
        const there = look();

        // The connection is gone: the window says so, and Try again is the same
        await page();
        const offline = document.getElementById('bar');
        offline.requestSubmit = (button) => sent.push(`${button.id} offline`);
        const button = document.getElementById('ticked');
        button.addEventListener('click', (event) => event.preventDefault());
        button.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        offline.dispatchEvent(new CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: '/', fetchOptions: { method: 'POST', headers: { 'Turbo-Frame': 'modal-frame' } } } }));
        await until(() => shared().classList.contains('show'));
        await wait(100);
        offline.dispatchEvent(new CustomEvent('turbo:fetch-request-error', { bubbles: true }));
        const failed = !shared().querySelector('[data-dynamic-modal-target="error"]').hidden;
        shared().querySelector('[data-dynamic-modal-target="error"] button').click();

        return { first, late, again, there: there.titles, failed, afterwards: seen(), sent };
    },
    // On a touch screen the list is open and the field has no focus: the keyboard waits for a tap
    async list() {
        await page();
        document.body.insertAdjacentHTML('beforeend', '<div id="form" data-controller="puzzle-collection-form" data-puzzle-collection-form-open-list-value="true"><select data-puzzle-collection-form-target="collection"><option value=""></option></select></div>');
        await wait(20);
        const field = document.querySelector('#form select');
        const calls = [];
        const options = {};
        field.dispatchEvent(new CustomEvent('autocomplete:pre-connect', { bubbles: true, detail: { options } }));
        field.tomselect = Object.assign(Object.create({ focus: () => calls.push('focus') }), {
            options: { a: {}, b: {} },
            control: document.getElementById('form'),
            on: (name, run) => { calls.closed = run; },
            refreshOptions: () => calls.push('options'),
            open() { this.focus(); calls.push('open'); },
        });
        options.onInitialize();
        await wait(20);
        const atOnce = [...calls];
        let closing = 0;
        document.getElementById('form').addEventListener('click', () => { closing++; });
        const tap = () => field.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        tap();
        const typing = [...calls];
        tap();

        // With a mouse the list opens with the focus, ready to type
        finger = false;
        calls.length = 0;
        options.onInitialize();
        await wait(20);
        finger = true;

        return { atOnce, typing, closing, mouse: calls };
    },
    // Every tick writes how many into the windows of the bar, so they say it with the tap
    async words() {
        const { default: Selection } = await import('../assets/controllers/collection_selection_controller.js');
        application.register('collection-selection', Selection);
        const words = JSON.stringify({ message: 'Move 1 puzzle|Move %count% puzzles', locale: 'en' });
        document.body.innerHTML = `<div data-controller="collection-selection">
            ${['a', 'b'].map((id) => `<input type="checkbox" value="${id}" data-collection-selection-target="checkbox" data-action="click->collection-selection#toggle">`).join('')}
            <template id="window-waiting-move" data-collection-selection-target="waiting"><h5 data-count-words='${words}'><i class="ls-bar"></i></h5></template>
            <div data-collection-selection-target="bar" hidden></div></div>`;
        await wait(20);
        const says = () => document.getElementById('window-waiting-move').content.querySelector('h5').textContent;
        const before = says();
        const [a, b] = document.querySelectorAll('input');
        a.click();
        const one = says();
        b.click();

        return { before, one, two: says() };
    },
};

const results = {};
for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    results[name] = await scenarios[name]();
}
process.stdout.write(JSON.stringify(results));
process.exit(0);
