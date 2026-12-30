// The menus of the computer's top bar in jsdom (assets/controllers/desk_menu_controller.js, the real Stimulus) for
// tests/DeskMenuScriptTest.php: hover, click, touch, keyboard, one open at a time, leaving the page. Bootstrap's Dropdown
// is a stand-in for the bell's list; jsdom has no layout. Time is virtual (harness-clock.mjs). Prints one object of
// observed facts per scenario as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const clock = createVirtualClock();
installVirtualClock(clock);

const mouse = 'pointerenter->desk-menu#enter pointerleave->desk-menu#leave';
const menu = (id) => `<button type="button" id="word-${id}" aria-expanded="false" aria-controls="desk-${id}" data-desk-menu-target="word" data-action="${mouse} desk-menu#toggle">${id}</button>`
    + `<div class="desk-panel" id="desk-${id}" data-desk-menu-target="panel" data-action="${mouse} click->desk-menu#chosen"><a href="#1" id="${id}-1">1</a><a href="#2" id="${id}-2">2</a></div>`;
const html = `<!doctype html><html><body><header data-controller="desk-menu">${menu('more')}${menu('me')}<a id="bell" href="#" data-bs-toggle="dropdown">bell</a></header><main><input id="field"></main></body></html>`;

let window = null;
let application = null;
let bell = null;
let wide = true;
let fits = 0;

const $ = (id) => window.document.getElementById(id);

async function freshPage({ moved = true } = {}) {
    application?.stop();
    window?.close();
    clock.reset();
    window = new JSDOM(html, { url: 'https://msp.test/en/hub', pretendToBeVisual: true }).window;
    installVirtualClock(clock, [window]);
    for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'AbortController']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
    }
    wide = true;
    fits = 0;
    window.fitDeskBar = () => { fits += 1; };
    window.matchMedia = () => ({ matches: wide });
    window.Element.prototype.getClientRects = () => (wide ? [{}] : []);
    bell = { hide: () => $('bell').classList.remove('show') };
    window.bootstrap = { Dropdown: { getInstance: (toggle) => (toggle === $('bell') ? bell : null) } };

    const { Application } = await import('@hotwired/stimulus');
    const { default: DeskMenuController } = await import('../assets/controllers/desk_menu_controller.js');
    application = new Application(window.document.documentElement);
    // The default prints the elements around it - too much for node
    application.handleError = (error) => { throw error; };
    application.register('desk-menu', DeskMenuController);
    await application.start();

    if (moved) {
        pointer('pointermove', 'field', 'mouse', true);
    }
}

const opened = () => ['more', 'me'].filter((id) => $(`desk-${id}`).classList.contains('is-open') && $(`word-${id}`).getAttribute('aria-expanded') === 'true').join() || 'none';
const consistent = () => ['more', 'me'].every((id) => $(`desk-${id}`).classList.contains('is-open') === ($(`word-${id}`).getAttribute('aria-expanded') === 'true'));
// Each event is somewhere else on the screen, unless `at` says where: a mouse at rest
let place = 0;
const pointer = (type, id, pointerType = 'mouse', bubbles = false, at = (place += 10)) => {
    const event = new window.MouseEvent(type, { bubbles, screenX: at, screenY: 20 });
    Object.defineProperty(event, 'pointerType', { value: pointerType });
    $(id).dispatchEvent(event);
};
const enter = (id, type) => pointer('pointerenter', id, type);
const leave = (id, type) => pointer('pointerleave', id, type);
const press = (id) => pointer('pointerdown', id, 'mouse', true);
const click = (id, options = {}) => $(id).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, ...options }));
const key = (name) => (window.document.activeElement ?? window.document.body).dispatchEvent(new window.KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true }));
const focused = () => window.document.activeElement.id;

const scenarios = {
    async aMouseRests() {
        enter('word-more');
        await clock.advance(199);
        const before = opened();
        await clock.advance(2);

        return { before, after: opened() };
    },
    async aPageUnderAMouseAtRest() {
        await freshPage({ moved: false });
        enter('word-more');
        await clock.advance(1000);
        const still = opened();
        pointer('pointermove', 'word-more', 'mouse', true);
        await clock.advance(201);

        return { still, moved: opened() };
    },
    async somethingOverTheBarCloses() {
        // The X of a big picture lies over Me: a click on it, and the word is under the mouse
        pointer('pointermove', 'field', 'mouse', true, 5000);
        pointer('pointerdown', 'field', 'mouse', true, 5000);
        pointer('pointerenter', 'word-me', 'mouse', false, 5000);
        await clock.advance(1000);
        const still = opened();
        // What a browser sends by itself after the page has changed
        pointer('pointermove', 'word-me', 'mouse', true, 5000);
        await clock.advance(1000);
        const sameSpot = opened();
        pointer('pointermove', 'word-me', 'mouse', true, 5002);
        await clock.advance(201);
        const moved = opened();

        // The same, and the mouse goes away without having been on the word
        await freshPage();
        pointer('pointerdown', 'field', 'mouse', true, 5000);
        pointer('pointerenter', 'word-me', 'mouse', false, 5000);
        leave('word-me');
        pointer('pointermove', 'field', 'mouse', true);
        await clock.advance(1000);
        const away = opened();

        // And a mouse that comes back opens as always
        enter('word-me');
        await clock.advance(201);

        return { still, sameSpot, moved, away, back: opened() };
    },
    async aMenuComesUnderAMouseAtRest() {
        enter('word-more');
        await clock.advance(201);
        leave('word-more');
        pointer('pointermove', 'field', 'mouse', true, 6000);
        // Its menu grows under it: it stays open
        pointer('pointerenter', 'desk-more', 'mouse', false, 6000);
        await clock.advance(1000);

        return { stays: opened() };
    },
    async aMouseCrosses() {
        enter('word-more');
        await clock.advance(100);
        leave('word-more');
        await clock.advance(1000);

        return { after: opened() };
    },
    async theWayFromTheWordToItsMenu() {
        enter('word-more');
        await clock.advance(201);
        leave('word-more');
        await clock.advance(400);
        const between = opened();
        enter('desk-more');
        await clock.advance(1000);
        const inMenu = opened();
        leave('desk-more');
        await clock.advance(499);
        const justLeft = opened();
        await clock.advance(2);

        return { between, inMenu, justLeft, after: opened() };
    },
    async aClickHolds() {
        enter('word-more');
        await clock.advance(201);
        click('word-more');
        leave('word-more');
        await clock.advance(2000);
        const held = opened();
        // Another word under the mouse does not take its place
        enter('word-me');
        await clock.advance(1000);
        const other = opened();
        leave('word-me');
        enter('word-more');
        click('word-more');
        const closed = opened();
        await clock.advance(1000);
        const quiet = opened();
        leave('word-more');
        enter('word-more');
        await clock.advance(201);

        return { held, other, closed, quiet, again: opened() };
    },
    async anotherWord() {
        click('word-more');
        click('word-me');

        return { after: opened(), consistent: consistent() };
    },
    async aFinger() {
        enter('word-more', 'touch');
        await clock.advance(1000);
        const resting = opened();
        click('word-more');
        leave('word-more', 'touch');
        await clock.advance(2000);
        const tapped = opened();
        click('word-more');

        return { resting, tapped, again: opened() };
    },
    async outside() {
        click('word-more');
        press('more-1');
        const inside = opened();
        press('field');

        return { inside, after: opened() };
    },
    async theKeyboard() {
        $('word-me').focus();
        key('ArrowUp');
        const up = opened();
        key('ArrowDown');
        const first = [opened(), focused()];
        key('ArrowDown');
        key('ArrowDown');
        const last = focused();
        key('ArrowUp');
        key('ArrowUp');
        const backOnWord = focused();
        key('ArrowDown');
        key('Escape');
        const escaped = [opened(), focused()];
        key('ArrowDown');
        $('me-2').focus();
        $('field').focus();

        return { up, first, last, backOnWord, escaped, tabbedOut: [opened(), focused()] };
    },
    async aWordThatIsInTheBarIsNoLineOfMore() {
        // jsdom has no layout: the first line stands for a word that has room in the bar
        $('more-1').getClientRects = () => [];
        $('word-more').focus();
        key('ArrowDown');
        const first = focused();
        key('ArrowUp');

        return { first, back: focused() };
    },
    async escapeAfterHover() {
        $('field').focus();
        enter('word-more');
        await clock.advance(201);
        key('Escape');

        return { after: [opened(), focused()] };
    },
    async theBell() {
        click('word-more');
        $('bell').dispatchEvent(new window.CustomEvent('show.bs.dropdown', { bubbles: true }));
        const opensTheBell = opened();
        $('bell').classList.add('show');
        enter('word-more');
        await clock.advance(1000);
        const hovered = opened();
        click('word-more');

        return { opensTheBell, hovered, clicked: opened(), bell: $('bell').classList.contains('show') };
    },
    async aLine() {
        click('word-more');
        click('more-1', { metaKey: true });
        const newTab = opened();
        click('more-1');

        return { newTab, after: opened() };
    },
    async leavingThePage() {
        click('word-more');
        window.document.dispatchEvent(new window.Event('turbo:before-cache'));
        const kept = opened();
        click('word-more');
        window.document.dispatchEvent(new window.Event('turbo:visit'));

        return { kept, visited: opened(), consistent: consistent() };
    },
    async anotherWindow() {
        const connected = fits;
        click('word-more');
        window.dispatchEvent(new window.Event('resize'));
        const wider = opened();
        wide = false;
        window.dispatchEvent(new window.Event('resize'));

        return { connected, fits, wider, narrow: opened() };
    },
};

const result = {};
for (const [name, scenario] of Object.entries(scenarios)) {
    await freshPage();
    result[name] = await scenario();
}
result.errors = clock.errors.map(String);

process.stdout.write(JSON.stringify(result), () => process.exit(0));
