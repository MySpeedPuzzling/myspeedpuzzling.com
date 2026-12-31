// Runs assets/controllers/scroll_tabs_controller.js with the real Stimulus in jsdom, for tests/ScrollTabsScriptTest.php.
// jsdom lays nothing out: the row's width, the tabs' places and ResizeObserver are stood in for. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const TAB = 100;
const { window } = new JSDOM('<input id="field"><main></main>', { url: 'https://msp.test/', pretendToBeVisual: true });

for (const name of ['document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MutationObserver']) {
    globalThis[name] = window[name];
}

globalThis.window = window;

const observers = new Set();
globalThis.ResizeObserver = class {
    constructor(callback) { this.callback = callback; }
    observe() { observers.add(this); this.callback([]); }
    disconnect() { observers.delete(this); }
};

const pageMoves = [];
window.scrollTo = (...where) => pageMoves.push(where);
window.HTMLElement.prototype.scrollIntoView = () => pageMoves.push('scrollIntoView');

const stimulus = path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js');
const { Application } = await import(pathToFileURL(stimulus).href);
const { default: ScrollTabs } = await import('../assets/controllers/scroll_tabs_controller.js');
const application = Application.start(window.document.documentElement);
application.register('scroll-tabs', ScrollTabs);

const settled = () => new Promise((resolve) => { setTimeout(resolve, 0); });

// Six tabs of 100 px; the open one is `current`
async function row({ width, current = 5, height = 48 }) {
    window.document.querySelector('main').innerHTML = `<nav><div data-scroll-tabs-target="scroller">${Array.from({ length: 6 }, (_, at) => `<a href="#${at}"${at === current ? ' aria-current="page"' : ''}>${at}</a>`).join('')}</div></nav>`;
    const nav = window.document.querySelector('nav');
    const scroller = nav.firstElementChild;
    const size = { width, height };
    let left = 0;
    const moves = [];

    Object.defineProperties(scroller, {
        clientWidth: { get: () => size.width },
        clientHeight: { get: () => size.height },
        scrollWidth: { get: () => Math.max(size.width, scroller.children.length * TAB) },
        scrollLeft: {
            get: () => left,
            set(value) {
                left = Math.min(Math.max(value, 0), Math.max(6 * TAB - size.width, 0));
                moves.push(left);
            },
        },
    });
    scroller.getBoundingClientRect = () => ({ left: 0 });
    [...scroller.children].forEach((tab, at) => {
        Object.defineProperty(tab, 'offsetWidth', { get: () => TAB });
        tab.getBoundingClientRect = () => ({ left: at * TAB - left });
    });

    nav.setAttribute('data-controller', 'scroll-tabs');
    await settled();

    return {
        nav,
        scroller,
        moves,
        resize(change) {
            Object.assign(size, change);
            // The browser keeps the place within what there is to scroll
            left = Math.min(left, Math.max(6 * TAB - size.width, 0));
            moves.length = 0;
            observers.forEach((observer) => observer.callback([]));
        },
        swipe(to) {
            left = to;
            scroller.dispatchEvent(new window.Event('scroll'));
            moves.length = 0;
        },
        touch(name, fingers) {
            scroller.dispatchEvent(Object.assign(new window.Event(name, { bubbles: true }), { touches: Array.from({ length: fingers }) }));
        },
        shown: () => current * TAB >= left && (current + 1) * TAB <= left + size.width,
    };
}

const scenarios = {
    async 'on load the open tab is in view'() {
        const tabs = await row({ width: 320 });
        assert.equal(tabs.shown(), true);
        assert.equal(tabs.nav.classList.contains('can-scroll-start'), true);
        assert.equal(tabs.nav.classList.contains('can-scroll-end'), false);
    },
    async 'a phone turned upright: the open tab comes back, at once and in one step'() {
        const tabs = await row({ width: 700, current: 4 });
        assert.equal(tabs.scroller.scrollLeft, 0, 'everything fitted');
        tabs.resize({ width: 320, height: 48 });
        assert.equal(tabs.shown(), true);
        assert.equal(tabs.moves.length, 1);
        assert.equal(tabs.nav.classList.contains('can-scroll-start'), true, 'the edges are drawn for the new place');
    },
    async 'cut off at the edge counts as hidden'() {
        const tabs = await row({ width: 700, current: 3 });
        tabs.resize({ width: 350 });
        assert.equal(tabs.shown(), true);
        assert.equal(tabs.moves.length, 1);
    },
    async 'still in view: the row stays where the player left it'() {
        const tabs = await row({ width: 320, current: 2 });
        tabs.swipe(150);
        tabs.resize({ width: 360 });
        assert.equal(tabs.scroller.scrollLeft, 150);
        assert.deepEqual(tabs.moves, []);
    },
    async 'another height alone (the keyboard, the address bar) moves nothing, also with the open tab out of view'() {
        const tabs = await row({ width: 320 });
        tabs.swipe(0);
        tabs.resize({ height: 60 });
        assert.equal(tabs.shown(), false);
        assert.deepEqual(tabs.moves, []);
    },
    async 'nothing under a finger, and none of it later; the next turn works again'() {
        const tabs = await row({ width: 320 });
        tabs.touch('touchstart', 1);
        tabs.swipe(0);
        tabs.resize({ width: 300 });
        assert.deepEqual(tabs.moves, []);
        tabs.touch('touchend', 0);
        tabs.resize({ height: 60 });
        assert.deepEqual(tabs.moves, []);
        tabs.resize({ width: 340 });
        assert.equal(tabs.shown(), true);
    },
    async 'one of two fingers lifted: the other still holds the row'() {
        const tabs = await row({ width: 320 });
        tabs.touch('touchstart', 2);
        tabs.touch('touchend', 1);
        tabs.swipe(0);
        tabs.resize({ width: 300 });
        assert.deepEqual(tabs.moves, []);
        tabs.touch('touchcancel', 0);
        tabs.resize({ width: 320 });
        assert.equal(tabs.shown(), true);
    },
    async 'neither the page nor the focus moves'() {
        const tabs = await row({ width: 700, current: 4 });
        window.document.querySelector('#field').focus();
        tabs.resize({ width: 320 });
        assert.equal(tabs.shown(), true);
        assert.equal(window.document.activeElement.id, 'field');
        assert.deepEqual(pageMoves, []);
    },
    async 'a row that fits, or without an open tab, is left alone'() {
        const fits = await row({ width: 700 });
        fits.resize({ width: 650 });
        assert.deepEqual(fits.moves, []);
        const none = await row({ width: 320, current: -1 });
        none.resize({ width: 300 });
        assert.deepEqual(none.moves, []);
    },
    async 'one more and one less: the edge fades only while the row goes on'() {
        const tabs = await row({ width: 600, current: 0 });
        const goesOn = () => tabs.nav.classList.contains('can-scroll-end');
        assert.equal(goesOn(), false, 'all six fit');
        tabs.scroller.append(window.document.createElement('span'));
        await settled();
        assert.equal(goesOn(), true);
        tabs.scroller.lastElementChild.remove();
        await settled();
        assert.equal(goesOn(), false);
    },
    async 'a row that left the page listens no more'() {
        const tabs = await row({ width: 320 });
        tabs.nav.remove();
        await settled();
        assert.equal(observers.size, 0);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = error.message;
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
