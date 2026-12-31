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
globalThis.getComputedStyle = window.getComputedStyle.bind(window);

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
const errors = [];
application.handleError = (error) => errors.push(error.message);
application.register('scroll-tabs', ScrollTabs);

const settled = () => new Promise((resolve) => { setTimeout(resolve, 0); });

// Six tabs of 100 px; the open one is `current`
async function row({ width, current = 5, height = 48, itself = false, room = 0 }) {
    window.document.querySelector('main').innerHTML = `<nav><div data-scroll-tabs-target="scroller">${Array.from({ length: 6 }, (_, at) => `<a href="#${at}"${at === current ? ' aria-current="page"' : ''}>${at}</a>`).join('')}</div></nav>`;
    const scroller = window.document.querySelector('nav').firstElementChild;
    const nav = itself ? scroller : scroller.parentElement;
    const size = { width, height };
    scroller.style.padding = `0 ${room}px`;
    let left = 0;
    const moves = [];

    Object.defineProperties(scroller, {
        clientWidth: { get: () => size.width },
        clientHeight: { get: () => size.height },
        scrollWidth: { get: () => Math.max(size.width, [...scroller.children].filter((tab) => !tab.hidden).length * TAB) },
        scrollLeft: {
            get: () => left,
            set(value) {
                left = Math.min(Math.max(value, 0), Math.max(6 * TAB - size.width, 0));
                moves.push(left);
            },
        },
    });
    scroller.getBoundingClientRect = () => ({ left: 0, right: size.width });
    [...scroller.children].forEach((tab, at) => {
        Object.defineProperty(tab, 'offsetWidth', { get: () => TAB });
        tab.getBoundingClientRect = () => ({ left: at * TAB - left, right: (at + 1) * TAB - left });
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
    async 'the filters above a list: the row itself fades, also after a pill is hidden or shown'() {
        const pills = await row({ width: 500, current: -1, itself: true });
        const goesOn = () => pills.scroller.classList.contains('can-scroll-end');
        assert.equal(goesOn(), true);
        pills.scroller.lastElementChild.hidden = true;
        await settled();
        assert.equal(goesOn(), false);
        pills.scroller.lastElementChild.hidden = false;
        await settled();
        assert.equal(goesOn(), true);
    },
    async 'only the room at the end of the row is out of sight: nothing moves and nothing fades'() {
        const pills = await row({ width: 590, current: 5, itself: true, room: 16 });
        assert.deepEqual(pills.moves, []);
        assert.equal(pills.scroller.className, '');
        pills.resize({ width: 580 });
        assert.equal(pills.scroller.classList.contains('can-scroll-start'), true, 'the last pill is cut: the row goes to it');
        pills.swipe(10);
        assert.equal(pills.scroller.className, '', 'the first pill is whole again, and the last one too');
    },
    async 'the keyboard: what it reaches comes in past the fade, a tap moves nothing'() {
        const pills = await row({ width: 320, current: -1, itself: true });
        const focus = (at, byKeyboard = true) => {
            pills.moves.length = 0;
            const pill = pills.scroller.children[at];
            pill.matches = (selector) => byKeyboard && selector.includes(':focus-visible');
            pill.dispatchEvent(new window.Event('focusin', { bubbles: true }));
        };
        focus(3, false);
        assert.deepEqual(pills.moves, []);
        focus(1);
        assert.deepEqual(pills.moves, [], 'whole and clear of the edge');
        focus(3);
        assert.deepEqual(pills.moves, [128], '400 + 48 - 320');
        focus(5);
        assert.deepEqual(pills.moves, [280], 'the last one: to the end');
        focus(2);
        assert.deepEqual(pills.moves, [152], '200 - 48');
        window.document.body.classList.add('links-as-before');
        focus(5);
        window.document.body.classList.remove('links-as-before');
        assert.deepEqual(pills.moves, [], 'the pages of online events stay as they were');
    },
    async 'aria-current="false" is not the open one'() {
        const pills = await row({ width: 320, current: 5, itself: true });
        pills.scroller.children[5].setAttribute('aria-current', 'false');
        pills.swipe(0);
        pills.resize({ width: 300 });
        assert.deepEqual(pills.moves, []);
    },
    async 'a row that left the page listens no more'() {
        const tabs = await row({ width: 320 });
        tabs.nav.remove();
        await settled();
        assert.equal(observers.size, 0);
    },
    // A puzzle's times, from a tab with filters to one without: the answer turns the same element into the count or the empty place
    async 'the row becomes something else, its marks go in one step'() {
        const pills = await row({ width: 320, current: -1, itself: true });
        assert.equal(pills.scroller.className, 'can-scroll-end');
        pills.scroller.removeAttribute('data-controller');
        pills.scroller.removeAttribute('data-scroll-tabs-target');
        await settled();
        assert.deepEqual(errors, []);
        assert.equal(observers.size, 0);
        assert.equal(pills.scroller.className, '', 'what fades is the row, not what stands in its place');
        pills.swipe(100);
        assert.equal(pills.scroller.className, '', 'it listens no more');
    },
    async 'the row alone goes: nothing fades, and a call that was on its way finds nothing'() {
        const tabs = await row({ width: 320, current: 0 });
        const [late] = observers;
        assert.equal(tabs.nav.className, 'can-scroll-end');
        tabs.scroller.remove();
        await settled();
        late.callback([]);
        assert.deepEqual(errors, []);
        assert.equal(observers.size, 0);
        assert.equal(tabs.nav.className, '');
    },
    async 'a swap brings another row: that one is followed, the old one is not'() {
        const tabs = await row({ width: 320, current: 0 });
        const other = tabs.scroller.cloneNode(true);
        let left = 0;
        Object.defineProperties(other, { clientWidth: { get: () => 320 }, scrollWidth: { get: () => 600 }, scrollLeft: { get: () => left, set(value) { left = value; } } });
        tabs.scroller.replaceWith(other);
        await settled();
        assert.equal(observers.size, 1);
        assert.equal(tabs.nav.className, 'can-scroll-end');
        left = 280;
        other.dispatchEvent(new window.Event('scroll'));
        assert.equal(tabs.nav.className, 'can-scroll-start');
        tabs.swipe(0);
        assert.equal(tabs.nav.className, 'can-scroll-start', 'the old row says nothing any more');
        assert.deepEqual(errors, []);
    },
    async 'a row that leaves the page and comes back is followed again'() {
        const tabs = await row({ width: 320, current: 0 });
        const page = tabs.nav.parentElement;
        tabs.nav.remove();
        await settled();
        assert.equal(observers.size, 0);
        page.append(tabs.nav);
        await settled();
        assert.equal(observers.size, 1);
        assert.equal(tabs.nav.className, 'can-scroll-end');
        tabs.swipe(280);
        assert.equal(tabs.nav.className, 'can-scroll-start');
        assert.deepEqual(errors, []);
    },
    async 'without a row nothing happens, until one comes'() {
        window.document.querySelector('main').innerHTML = '<nav data-controller="scroll-tabs"></nav>';
        await settled();
        assert.deepEqual(errors, []);
        assert.equal(observers.size, 0);
        window.document.querySelector('nav').innerHTML = '<div data-scroll-tabs-target="scroller"></div>';
        await settled();
        assert.equal(observers.size, 1);
        window.document.querySelector('nav').remove();
        await settled();
        assert.deepEqual(errors, []);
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
