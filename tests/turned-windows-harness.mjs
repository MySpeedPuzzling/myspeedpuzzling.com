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
    <div><button id="display" data-bs-toggle="dropdown">Display</button><ul class="dropdown-menu"><li>
        <button id="line" data-controller="line-up-sheet" data-line-up-sheet-url-value="/line-ups" data-action="line-up-sheet#open"></button>
    </li></ul></div>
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
// An iPad's innerWidth is still the old one in the `resize` of a turn
let innerWidth = null;
Object.defineProperties(window, { innerWidth: { get: () => innerWidth ?? screen.width }, innerHeight: { get: () => screen.height } });
Object.defineProperty(document.documentElement, 'clientWidth', { get: () => screen.width });
window.Element.prototype.getBoundingClientRect = () => ({ left: screen.left, right: screen.left + 30, width: 30, top: screen.top, bottom: screen.top + 20, height: 20 });
const hidden = new Set();
window.Element.prototype.getClientRects = function () { return hidden.has(this.id) ? [] : [{}]; };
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

// The page moves after the turn: what was tapped stands at each `top` in turn. Then a finger, and a scroll far away. The finger of
// `touched` comes between the page's last move and its frame
const settles = async (it, from, to, tops) => {
    const where = () => (Array.isArray(it.look()) ? it.look() : it.look().at);
    screen = answer = from;
    await it.open();
    innerWidth = from.width;
    const scrolledTo = async (top) => {
        screen = { ...to, top };
        window.dispatchEvent(new window.Event('scroll'));
        await clock.advance(20);

        return where();
    };
    screen = answer = { ...to, top: -900 };
    say.resize();
    await clock.advance(20);
    const facts = { turned: where(), moved: [] };
    for (const top of tops) facts.moved.push(await scrolledTo(top));
    innerWidth = null;
    screen = { ...to, top: tops.at(-1) + 90 };
    window.dispatchEvent(new window.Event('scroll'));
    document.dispatchEvent(new window.Event('pointerdown', { bubbles: true }));
    await clock.advance(20);
    facts.touched = where();
    facts.scrolled = [await scrolledTo(tops.at(-1) + 40), await scrolledTo(-900), await scrolledTo(tops.at(-1))];
    await it.close();

    return facts;
};
out.settles = { card: await settles(windows.card, TABLET_UPRIGHT, TABLET_SIDE, [-300, 700, 200]), lineUp: await settles(windows.lineUp, TABLET_UPRIGHT, TABLET_SIDE, [-300, 700, 200]) };

// Nobody turns anything: the card goes with the person, out of the window above and below
screen = answer = TABLET_SIDE;
await windows.card.open();
out.scrolls = [];
for (const top of [TABLET_SIDE.top, 60, -900, 1500, TABLET_SIDE.top]) {
    screen = { ...TABLET_SIDE, top };
    window.dispatchEvent(new window.Event('scroll'));
    await clock.advance(20);
    out.scrolls.push(windows.card.look().at);
}
await windows.card.close();

// "Estimates for" is a line of the menu of "Display": tapped, the menu closes
const inTheMenu = async (from, to, gone) => {
    screen = answer = from;
    await click(document.querySelector('#line'));
    gone.forEach((id) => hidden.add(id));
    const middle = () => document.querySelector('#line-up-sheet').classList.contains('lu-sheet--middle');
    const at = [];
    for (const next of [to, from, to]) {
        screen = answer = next;
        say.resize();
        await clock.advance(20);
        at.push([...windows.lineUp.look(), middle()]);
    }
    await windows.lineUp.close();
    hidden.clear();

    return at;
};
out.menuLine = {
    display: await inTheMenu(TABLET_SIDE, TABLET_UPRIGHT, ['line']),
    otherWay: await inTheMenu(TABLET_UPRIGHT, TABLET_SIDE, ['line']),
    nothing: await inTheMenu(TABLET_SIDE, TABLET_UPRIGHT, ['line', 'display']),
};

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
// The puzzle's page in the app: its list has no height for a moment when the columns change, and WebKit cuts the scroll position.
// The row stands at 2000 px in one column and at 1700 px in two
const { default: PlaceAtTurn } = await import('../assets/controllers/place_at_turn_controller.js');
const puzzlePage = async (platform, longest = Infinity) => {
    screen = answer = TABLET_UPRIGHT;
    window.nativePlatform = platform;
    const row = document.body.appendChild(document.createElement('div'));
    row.className = 'times-row';
    let y = 1900;
    const went = [];
    Object.defineProperty(window, 'scrollY', { configurable: true, get: () => y });
    row.getBoundingClientRect = () => ({ top: (screen.width >= 992 ? 1700 : 2000) - y });
    document.elementFromPoint = () => row;
    const moves = (to) => { y = to; window.dispatchEvent(new window.Event('scroll')); };
    // A browser goes no further than the page is long, and says nothing when nothing moved
    window.scrollTo = ({ top }) => {
        const to = Math.min(top, screen.width >= 992 ? longest : Infinity);
        went.push(top);
        if (to !== y) moves(to);
    };
    const before = listening;
    const page = Object.create(PlaceAtTurn.prototype);
    page.connect();
    await clock.advance(200);
    const listens = listening - before;

    return {
        y: () => y,
        moves,
        // Cut to the top before the first event (`first`), as seen from the side to upright, or 90 ms after the query's answer, with
        // the `resize` (`later`), as seen from upright to the side; or not at all
        turn: async (to, order, cut) => {
            screen = to;
            moves(cut === 'first' ? 0 : y);
            if (cut === 'later') {
                say.query(to);
                await clock.advance(90);
                y = 0;
                say.resize();
                moves(y);
            } else {
                order.forEach((event) => say[event](to));
            }
            await clock.advance(200);

            return y;
        },
        finger: () => document.dispatchEvent(new window.Event('pointerdown', { bubbles: true })),
        leave: () => {
            page.disconnect();
            row.remove();

            return { went: went.length, listening: [listens, listening - before] };
        },
    };
};
const turnedPuzzle = async (platform, toTheSide, toUpright) => {
    const page = await puzzlePage(platform);
    const turned = [
        await page.turn(TABLET_SIDE, late, toTheSide),
        await page.turn(TABLET_UPRIGHT, late, toUpright),
        await page.turn(TABLET_SIDE, early, toTheSide),
        await page.turn(TABLET_UPRIGHT, early, toUpright),
    ];
    // A finger scrolls to the top: that is no lost place
    page.finger();
    page.moves(0);
    await clock.advance(200);

    return { turned, finger: page.y(), ...page.leave() };
};
out.puzzlePage = {
    lost: await turnedPuzzle('ios', 'first', 'first'),
    lostLater: await turnedPuzzle('ios', 'later', 'first'),
    kept: await turnedPuzzle('ios'),
    web: await turnedPuzzle('web'),
};
// Cut again after it was put back
const again = await puzzlePage('ios');
await again.turn(TABLET_SIDE, late, 'later');
again.moves(0);
out.puzzlePage.again = [again.y(), again.leave().went];
// On its side the page ends before the row's place; nobody cuts anything on the way back
const shorter = await puzzlePage('ios', 1500);
out.puzzlePage.shorter = [await shorter.turn(TABLET_SIDE, late, 'later'), await shorter.turn(TABLET_UPRIGHT, late), shorter.leave().went];
// A tap on the clock or on the tab, VoiceOver: no touch on the page. In the turn itself, and after it
const clockTapped = async (cut) => {
    const page = await puzzlePage('ios');
    await page.turn(TABLET_SIDE, late, cut);
    await clock.advance(1000);
    page.moves(900);
    page.moves(0);
    await clock.advance(200);
    const top = page.y();
    page.leave();

    return top;
};
out.puzzlePage.clock = [await clockTapped('later'), await clockTapped()];
out.errors = clock.errors.map(String);

process.stdout.write(JSON.stringify(out), () => process.exit(0));
