// A tablet or a phone is turned while a small window is open: the player's card, an event's ⋯ menu and the line-up window
// (players_card_controller.js, event_manage_menu_controller.js, line_up_sheet_controller.js, the real Stimulus in jsdom) for
// tests/TurnedWindowsScriptTest.php. WebKit often sends `resize` before a media query has its new answer, and nothing after it:
// both orders are played. And the events page, whose bar has slid away (events_page_controller.js). jsdom has no layout: what was tapped stands where PLACES says. Prints the observed facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bootstrap = 'data:text/javascript,export const Modal = { getOrCreateInstance: () => ({ show() {} }), getInstance: () => null };';

registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (specifier === '@hotwired/turbo') return { url: 'data:text/javascript,export const visit = null, session = null;', format: 'module', shortCircuit: true };
        if (specifier === 'bootstrap') return { url: bootstrap, format: 'module', shortCircuit: true };

        return next(specifier, context);
    },
});

const { window } = new JSDOM(`<!doctype html><html><body data-controller="players-card">
    <a id="person" href="/anna" data-player-card="/card/anna">Anna</a>
    <template id="player-card-waiting"><div>shapes</div></template>
    <div data-controller="event-manage-menu" data-event-manage-menu-loading-value="Loading" data-event-manage-menu-close-value="Close"></div>
    <a id="event" href="/event/menu" data-ev-manage-menu>⋯</a>
    <button id="chip" data-controller="line-up-sheet" data-line-up-sheet-url-value="/line-ups" data-action="line-up-sheet#open"></button>
    <div id="line-up-sheet"><turbo-frame id="line-up-chooser" data-line-up-sheet-frame></turbo-frame><template data-line-up-sheet-waiting></template></div>
</body></html>`, { url: 'https://msp.test/en/players', pretendToBeVisual: true });
const { document } = window;

// ---- The screen: on its side it is wide, upright it is a phone's ----
const SIDE = { width: 900, height: 400, left: 300, top: 100 };
const UPRIGHT = { width: 400, height: 900, left: 40, top: 500 };
// Another tablet: wide both ways
const TABLET_SIDE = { width: 1200, height: 800, left: 900, top: 100 };
const TABLET_UPRIGHT = { width: 800, height: 1200, left: 500, top: 300 };
let screen = SIDE;
// What the queries say, which may still be of the screen before
let answer = SIDE;
const queries = new Map();
// How many listen to a turn now: of the window and of each query, one function may listen to both
let listening = 0;
const counted = (target, name) => {
    const heard = new Set();
    const { addEventListener, removeEventListener } = target;
    target.addEventListener = function (type, listener, options) { if (type === name && !heard.has(listener)) { heard.add(listener); listening++; } addEventListener.call(target, type, listener, options); };
    target.removeEventListener = function (type, listener, options) { if (type === name && heard.delete(listener)) listening--; removeEventListener.call(target, type, listener, options); };

    return target;
};
counted(window, 'resize');
window.matchMedia = (query) => {
    if (!queries.has(query)) {
        const [, side, width] = /(min|max)-width: ([\d.]+)px/.exec(query) ?? [null, 'min', Infinity];
        queries.set(query, counted(Object.defineProperty(new window.EventTarget(), 'matches', { get: () => (side === 'min' ? answer.width >= width : answer.width <= width) }), 'change'));
    }

    return queries.get(query);
};
Object.defineProperties(window, { innerWidth: { get: () => screen.width }, innerHeight: { get: () => screen.height } });
Object.defineProperty(document.documentElement, 'clientWidth', { get: () => screen.width });
window.Element.prototype.getBoundingClientRect = () => ({ left: screen.left, right: screen.left + 30, width: 30, top: screen.top, bottom: screen.top + 20, height: 20 });
window.Element.prototype.getClientRects = () => [{}];
Object.defineProperties(window.HTMLElement.prototype, { offsetWidth: { get: () => 300 }, offsetHeight: { get: () => 200 } });

globalThis.window = window;
for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'CSS', 'getComputedStyle']) {
    globalThis[name] = window[name];
}

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const application = new Application(document.documentElement);
application.handleError = (error) => { throw error; };
await application.start();
for (const [name, file] of [['players-card', 'players_card'], ['event-manage-menu', 'event_manage_menu'], ['line-up-sheet', 'line_up_sheet']]) {
    application.register(name, (await import(`../assets/controllers/${file}_controller.js`)).default);
}
await clock.advance(20);

const click = async (element) => {
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await clock.advance(20);
};
const escape = async () => {
    document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    await clock.advance(20);
};

const layered = (opener, layer) => ({
    open: () => click(document.querySelector(opener)),
    close: escape,
    look: () => {
        const { classList, hidden } = document.querySelector(layer);
        const { style, ariaModal } = document.querySelector(`${layer} [role="dialog"]`);

        return { open: !hidden, sheet: classList.contains('is-sheet'), modal: ariaModal ?? document.querySelector(`${layer} [role="dialog"]`).getAttribute('aria-modal'), at: [style.left, style.top] };
    },
});
const windows = {
    card: layered('#person', '.players-card-layer'),
    menu: layered('#event', '.ev-menu-layer'),
    lineUp: {
        open: () => click(document.querySelector('#chip')),
        close: async () => { document.querySelector('#line-up-sheet').dispatchEvent(new window.Event('hidden.bs.modal')); },
        look: () => {
            const { classList, style } = document.querySelector('#line-up-sheet');

            // Below 576 px it is Bootstrap's sheet, and nobody reads where the popover was
            return classList.contains('lu-sheet--popover') ? ['left', 'top', 'bottom', 'max-height'].map((name) => style.getPropertyValue(`--lu-${name}`)) : 'sheet';
        },
    },
};
// A window that opened or closed (Android's Back): a turn is neither
let told = 0;
document.addEventListener('msp:overlay-changed', () => { told++; });
const say = {
    resize: () => window.dispatchEvent(new window.Event('resize')),
    query: (to) => {
        const before = new Map([...queries].map(([name, query]) => [name, query.matches]));
        answer = to;
        // A browser tells only those that have another answer
        queries.forEach((query, name) => before.get(name) !== query.matches && query.dispatchEvent(new window.Event('change')));
    },
};

const late = ['resize', 'query'];
const early = ['query', 'resize'];
const out = {};
for (const [name, it] of Object.entries(windows)) {
    const turn = async (from, to, order) => {
        screen = answer = from;
        await it.open();
        const before = it.look();
        const open = listening;
        told = 0;
        screen = to;
        order.forEach((event) => say[event](to));
        await clock.advance(20);
        const facts = { before, after: it.look(), told };
        await it.close();

        return { ...facts, listening: [open, listening] };
    };
    out[name] = {
        upright: [await turn(SIDE, UPRIGHT, late), await turn(SIDE, UPRIGHT, early)],
        onItsSide: [await turn(UPRIGHT, SIDE, late), await turn(UPRIGHT, SIDE, early)],
        // No query changes
        tablet: [await turn(TABLET_SIDE, TABLET_UPRIGHT, late)],
    };
}

// Scrolled down upright, the bar of the events page is away; nobody scrolls after the turn
const { default: EventsPage } = await import('../assets/controllers/events_page_controller.js');
const turnedEvents = async (from, to, order) => {
    screen = answer = from;
    const element = document.createElement('div');
    const toolbar = element.appendChild(document.createElement('div'));
    const page = Object.create(EventsPage.prototype, { element: { value: element }, hasToolbarTarget: { value: true }, toolbarTarget: { value: toolbar } });
    const look = () => [toolbar.classList.contains('is-away') ? 'away' : 'there', element.style.getPropertyValue('--ev-toolbar-height')];
    let y = 0;
    Object.defineProperty(window, 'scrollY', { configurable: true, get: () => y });
    page.startToolbar();
    y = 600;
    window.dispatchEvent(new window.Event('scroll'));
    await clock.advance(300);
    const before = look();
    const open = listening;
    screen = to;
    order.forEach((event) => say[event](to));
    await clock.advance(300);
    const after = look();
    page.stopToolbar();

    return { before, after, listening: [open, listening] };
};
out.eventsBar = {
    onItsSide: [await turnedEvents(TABLET_UPRIGHT, TABLET_SIDE, late), await turnedEvents(TABLET_UPRIGHT, TABLET_SIDE, early)],
    upright: [await turnedEvents(TABLET_SIDE, TABLET_UPRIGHT, late), await turnedEvents(TABLET_SIDE, TABLET_UPRIGHT, early)],
    // Turned and still narrow: it stays away
    phone: [await turnedEvents(UPRIGHT, SIDE, late), await turnedEvents(UPRIGHT, SIDE, early)],
};
out.errors = clock.errors.map(String);

process.stdout.write(JSON.stringify(out), () => process.exit(0));
