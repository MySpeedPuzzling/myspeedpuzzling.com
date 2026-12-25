// Runs assets/controllers/filter_sheet_controller.js with the real @hotwired/stimulus and Bootstrap's own offcanvas in jsdom,
// for tests/FilterSheetScriptTest.php. jsdom has no layout: the page says that the sheet is the panel of a computer. Prints
// {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

const { window } = new JSDOM('<!doctype html><body></body>', { url: 'https://msp.test/', pretendToBeVisual: true });
window.matchMedia = () => Object.assign(new window.EventTarget(), { matches: true });
window.HTMLElement.prototype.getClientRects = () => [{}];
Object.defineProperty(window.HTMLElement.prototype, 'offsetParent', { get() { return this.parentElement; }, configurable: true });

for (const name of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'DOMParser', 'getComputedStyle', 'MutationObserver', 'ShadowRoot', 'SVGElement']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

globalThis.CSS = { escape: (text) => text };
globalThis.bootstrap = require('bootstrap');

// Only now: the hooks would catch the require() above too
registerHooks({
    resolve(specifier, context, nextResolve) {
        const url = {
            '@hotwired/stimulus': stimulusUrl,
            bootstrap: 'data:text/javascript,export const { Modal, Offcanvas } = globalThis.bootstrap;',
            '@symfony/ux-live-component': 'data:text/javascript,export const getComponent = async () => globalThis.liveComponent;',
        }[specifier];

        return url === undefined ? nextResolve(specifier, context) : { url, format: 'module', shortCircuit: true };
    },
});

const renders = [];
globalThis.liveComponent = { on: (name, callback) => renders.push(callback), off: (name, callback) => renders.splice(renders.indexOf(callback), 1) };

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: FilterSheetController } = await import('../assets/controllers/filter_sheet_controller.js');

const errors = [];
const application = new Application(window.document.documentElement);
await application.start();
application.handleError = (error) => errors.push(error);
application.register('filter-sheet', FilterSheetController);

const { document } = window;
const $ = (selector) => document.querySelector(selector);
const settle = () => clock.advance(20);
const tap = (element) => {
    element.dispatchEvent(new window.Event('pointerdown', { bubbles: true, cancelable: true }));
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
};
const escape = (target = document.activeElement) => target.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));

const pill = (key, words) => `<button type="button" class="filter-pill" id="filter-${key || 'all'}" data-filter-opens="${key}" data-action="filter-sheet#open">${words}</button>`;
const BAR = `<div class="filter-bar" data-filter-sheet-target="bar">
    ${pill('', 'Filters')}
    <span class="filter-pill filter-pill--chosen" id="filter-brand-on"><button type="button" class="filter-pill-open" data-filter-opens="brand" data-action="filter-sheet#open">Trefl</button><button type="button" class="filter-pill-remove">×</button></span>
    ${pill('country', 'Country')}
    ${pill('pieces', 'Pieces')}
    <button type="button" class="filter-pill" id="filter-first" aria-pressed="false">First tries</button>
</div>`;
const SHEET = `<div class="offcanvas-lg filter-sheet" id="sheet" tabindex="-1" style="position: absolute" data-filter-sheet-target="sheet">
    <div data-filter-sheet-target="handle"><h2 data-filter-sheet-target="title">Filters</h2></div>
    <div class="filter-sheet-body">
        <div data-filter-part="country" data-filter-name="Country"><input id="in-country"></div>
        <div data-filter-part="brand" data-filter-name="Brand"></div>
        <div data-filter-part="pieces" data-filter-name="Pieces"></div>
    </div>
</div>`;

const mount = async (sheet = SHEET) => {
    document.body.innerHTML = '';
    await settle();
    errors.length = 0;
    document.body.innerHTML = `<div data-controller="live"><div id="place" class="filter-place" data-controller="filter-sheet">${BAR}${sheet}</div><p id="beside">A list</p></div>`;
    await settle();
};
const isOpen = () => $('#sheet').classList.contains('is-panel-open');
const title = () => $('[data-filter-sheet-target="title"]').textContent;

const scenarios = {
    async 'a pill with a part of its own moves the panel to it, the same pill closes it'() {
        await mount();
        tap($('#filter-country'));
        assert.deepEqual([isOpen(), title()], [true, 'Country']);
        tap($('#filter-pieces'));
        assert.deepEqual([isOpen(), title()], [true, 'Pieces']);
        tap($('#filter-pieces'));
        assert.equal(isOpen(), false);
    },

    async 'any other tap in the row closes the panel, and it stays closed after the list has changed'() {
        for (const other of ['#filter-first', '.filter-pill-remove', '#beside']) {
            await mount();
            tap($('#filter-country'));
            assert.equal(isOpen(), true, other);
            tap($(other));
            assert.equal(isOpen(), false, other);
            renders.forEach((rendered) => rendered());
            assert.equal(isOpen(), false, other);
            assert.equal($('#filter-country').getAttribute('aria-expanded'), 'false', other);
        }
    },

    async 'a row slid to the side goes back to its start when something is chosen, a yes/no pill too'() {
        await mount();
        const bar = $('.filter-bar');
        const drawAgain = () => renders.forEach((rendered) => rendered());
        bar.scrollLeft = 200;
        drawAgain();
        assert.equal(bar.scrollLeft, 200, 'nothing was chosen');

        tap($('#filter-first'));
        $('#filter-first').setAttribute('aria-pressed', 'true');
        $('#filter-all').after($('#filter-first'));
        drawAgain();
        assert.equal(bar.scrollLeft, 0);
    },

    async 'the pills keep their places while the panel is open, and what was chosen moves to the front once it is closed'() {
        await mount();
        const row = () => [...$('.filter-bar').children].map((pill) => [pill.id, pill.style.order]);
        const before = row();
        tap($('#filter-pieces'));
        // The server's answer: "500 pieces" stands right after "Filters"
        const drawAgain = () => {
            $('#filter-pieces').remove();
            $('#filter-all').insertAdjacentHTML('afterend', '<span class="filter-pill filter-pill--chosen" id="filter-pieces-500"><button type="button" class="filter-pill-open" data-filter-opens="pieces" data-action="filter-sheet#open">500 pieces</button><button type="button" class="filter-pill-remove">×</button></span>');
            renders.forEach((rendered) => rendered());
        };
        drawAgain();
        assert.deepEqual(row(), [['filter-all', '0'], ['filter-pieces-500', '3'], ['filter-brand-on', '1'], ['filter-country', '2'], ['filter-first', '4']]);
        assert.equal(isOpen(), true);

        // Pressed: nothing moves before the press is a click
        $('#filter-first').dispatchEvent(new window.Event('pointerdown', { bubbles: true }));
        assert.deepEqual([isOpen(), $('#filter-pieces-500').style.order], [false, '3']);
        $('#filter-first').dispatchEvent(new window.MouseEvent('click', { bubbles: true, detail: 1 }));
        assert.deepEqual(row().map(([, order]) => order), before.map(([, order]) => order));

        await mount();
        tap($('#filter-pieces'));
        drawAgain();
        escape();
        assert.equal($('#filter-pieces-500').style.order, '');
    },

    async 'a panel that ends below the screen moves the page up, its pill never under the header'() {
        const moves = [];
        window.scrollBy = ({ top }) => moves.push(top);
        const at = (element, top, bottom) => { element.getBoundingClientRect = () => ({ top, bottom, left: 0, right: 100, width: 100, height: bottom - top }); };

        for (const [pillTop, panelBottom] of [[300, 700], [700, 1068], [200, 1068]]) {
            await mount();
            at($('#filter-country'), pillTop, pillTop + 36);
            at($('#sheet'), pillTop + 44, panelBottom);
            tap($('#filter-country'));
        }

        const gap = moves[0] - (1068 - window.innerHeight);
        assert.equal(gap > 0 && gap < 30, true);
        assert.deepEqual(moves.slice(1), [60]);
    },

    async 'a part that asks the server for its choices asks when it opens, not before and not for another one'() {
        await mount();
        let asked = 0;
        const button = document.createElement('button');
        button.setAttribute('data-filter-loads', '');
        button.addEventListener('click', () => asked++);
        document.querySelector('[data-filter-part="country"]').append(button);
        tap($('#filter-pieces'));
        assert.equal(asked, 0);
        tap($('#filter-country'));
        assert.equal(asked, 1);
        assert.equal(isOpen(), true);
    },

    async 'a tap inside the panel leaves it open'() {
        await mount();
        tap($('#filter-country'));
        tap($('#in-country'));
        assert.equal(isOpen(), true);
    },

    async 'Escape closes the list in the panel first (it says so), the next one the panel'() {
        await mount();
        tap($('#filter-country'));
        const field = $('#in-country');
        field.focus();
        field.addEventListener('keydown', (event) => event.preventDefault(), { once: true });
        escape(field);
        assert.equal(isOpen(), true);
        escape(field);
        assert.equal(isOpen(), false);
    },

    async 'a row without a sheet is no error, and its sheet works once a render brings it and takes it away'() {
        await mount('');
        tap($('#filter-country'));
        assert.deepEqual(errors, []);
        $('#place').insertAdjacentHTML('beforeend', SHEET);
        await settle();
        tap($('#filter-country'));
        assert.equal(isOpen(), true);
        assert.equal(renders.length, 1);
        $('#sheet').remove();
        await settle();
        assert.equal(renders.length, 0);
        tap($('#filter-country'));
        tap($('#beside'));
        $('#place').remove();
        await settle();
        assert.deepEqual(errors, []);
    },
};

const answers = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        assert.deepEqual(errors, []);
        answers[name] = 'ok';
    } catch (error) {
        answers[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
