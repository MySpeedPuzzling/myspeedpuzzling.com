// The strips behind the iPhone app's bars (assets/native_window_strips.js) and the one dim (assets/native_window_dim.js) in
// jsdom, for tests/NativeWindowStripsScriptTest.php: scenario names on stdin as JSON, one fact object each on stdout. Frames run by hand.
//
// By hand: echo '["opens","closes"]' | node tests/native-window-strips-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

import { DIM_AS_BEFORE, installNativeWindowDim } from '../assets/native_window_dim.js';
import { installNativeWindowStrips, watchDockedRow } from '../assets/native_window_strips.js';
import { prepareSnapshot } from '../assets/native_page_cache.js';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
        ? { url: stimulus, format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});
const DIM = 'rgba(0, 0, 0, 0.5)';
const EDGE = '<div class="bottom-edge"></div>';

// Timers of the script (the half second after closing) run by hand too
const timers = new Map();
let timer = 0;
let delay = null;
globalThis.setTimeout = (callback, ms) => { timers.set(++timer, callback); delay = ms; return timer; };
globalThis.clearTimeout = (id) => timers.delete(id);
const wait = () => { [...timers].forEach(([id, callback]) => { timers.delete(id); callback(); }); };
const settle = () => new Promise((resolve) => { setImmediate(resolve); });

function page({ platform = 'ios', webkit26 = true, webkit27 = false, body = EDGE, bar = null, ground = null, told = null } = {}) {
    timers.clear();
    const { window } = new JSDOM(`<!doctype html><html class="native-app"><body>${body}</body></html>`, { url: 'https://example.test/en' });
    const { document } = window;
    let frames = [];
    let state = 'visible';
    window.nativePlatform = platform;
    // Only an iPad's app listens
    if (told !== null) {
        window.webkit = { messageHandlers: { mspTopStrip: { postMessage: (colour) => { told.push(colour); } } } };
    }
    window.CSS = { supports: (feature) => (feature === 'overflow-anchor' ? webkit27 : webkit26) };
    const looks = new window.EventTarget();
    window.matchMedia = (query) => (query.includes('color-scheme') ? looks : { matches: true });
    window.requestAnimationFrame = (callback) => frames.push(callback);
    window.cancelAnimationFrame = () => { frames = []; };
    window.console.warn = () => { page.warned = true; };
    page.warned = false;
    // Nor whether something is drawn, nor a popover
    window.HTMLElement.prototype.checkVisibility = function () { return this.closest('[data-hidden-bar]') === null; };
    window.HTMLElement.prototype.showPopover = function () { this.shown = (this.shown ?? 0) + 1; };
    // jsdom knows no ::backdrop
    const { getComputedStyle } = window;
    window.getComputedStyle = (element, pseudo) => (pseudo === '::backdrop' ? { backgroundColor: DIM } : getComputedStyle(element));
    Object.defineProperty(document, 'visibilityState', { get: () => state });
    document.elementsFromPoint = () => [...document.querySelectorAll('.bar')];
    if (ground !== null) {
        document.body.style.backgroundColor = ground;
    }
    if (bar !== null) {
        document.body.insertAdjacentHTML('afterbegin', `<header class="bar" style="position: sticky; background-color: ${bar}"></header>`);
        Object.defineProperty(document.querySelector('.bar'), 'offsetWidth', { value: window.innerWidth });
    }

    installNativeWindowDim(document);
    installNativeWindowStrips(window);

    const it = {
        window,
        document,
        // Bootstrap's events come from the window, up to the document
        say: (type, target = type.includes('.bs.') ? document.body : document) => target.dispatchEvent(new window.Event(type, { bubbles: true })),
        // Turbo puts the next page in place
        replace: () => {
            const detail = { render() {} };
            document.dispatchEvent(new window.CustomEvent('turbo:before-render', { detail }));
            detail.render(document.body, null);
        },
        frame: () => { const due = frames; frames = []; due.forEach((callback) => callback()); },
        run: (count = 12) => { for (let i = 0; i < count; i++) { it.frame(); } },
        moving: () => frames.length > 0,
        // The phone's look changes; the page's ground with it
        turn: (color) => { document.body.style.backgroundColor = color; looks.dispatchEvent(new window.Event('change')); },
        see: (visible) => { state = visible ? 'visible' : 'hidden'; it.say('visibilitychange'); },
        dim: (opacity, html = '<div class="modal-backdrop"></div>') => {
            document.body.insertAdjacentHTML('beforeend', html);
            const dim = document.body.lastElementChild;
            dim.style.cssText = `background-color: ${DIM}; opacity: ${opacity}`;

            return dim;
        },
        strips: () => [...(document.querySelector('.window-strips')?.shadowRoot.children ?? [])],
        colours: () => it.strips().map((box) => box.style.backgroundColor),
    };

    return it;
}

const window_ = (dialog, opacity = 1, ground = '', inside = '') => `<div class="modal show" style="display: block; opacity: ${opacity}"><div class="modal-dialog ${dialog}"><div class="modal-content" style="${ground}">${inside}</div></div></div>`;
const opened = (options) => {
    const it = page(options);
    it.backdrop = it.dim(1);
    it.say('show.bs.modal');
    it.run();

    return it;
};

const scenarios = {
    opens() {
        const it = page();
        const dim = it.dim(0);
        it.say('show.bs.modal');
        const seen = [];
        let before = [];
        let fresh = true;
        for (const opacity of [0, .25, .5, 1]) {
            dim.style.opacity = opacity;
            it.frame();
            seen.push(it.colours());
            fresh &&= it.strips().every((box) => !before.includes(box));
            before = it.strips();
        }
        it.run();

        return { seen, fresh, moving: it.moving(), hidden: it.document.querySelector('.window-strips').getAttribute('aria-hidden') === 'true' && it.strips().every((box) => box.childNodes.length === 0) };
    },
    anIPadsAppIsTold() {
        const it = page();
        const told = [];
        it.window.webkit = { messageHandlers: { mspTopStrip: { postMessage: (colour) => { told.push(colour); } } } };
        const dim = it.dim(.5);
        it.say('show.bs.modal');
        it.run();
        dim.style.opacity = 1;
        it.say('transitionrun', dim);
        it.run();
        dim.remove();
        it.say('hidden.bs.modal');
        it.run();
        wait();

        return { told };
    },
    /** The puzzle page's own small bar, docked under the app's bar (compact_bar_controller.js) */
    async dockedBar() {
        const BAR = 'rgb(200, 210, 220)';
        const body = `<div class="compact-bar" style="background-color: ${BAR}"></div>`;
        const told = [];
        const it = page({ told, body: body + EDGE });
        const bar = it.document.querySelector('.compact-bar');
        const dock = (there, on = it) => {
            on.document.querySelector('.compact-bar').classList.toggle('is-visible', there);
            on.say('msp:page-bar-changed');
        };
        const heard = () => told.splice(0);
        const facts = {};
        dock(false);
        facts.atFirst = heard();
        dock(true);
        facts.docked = heard();

        const dim = it.dim(1);
        it.say('show.bs.modal');
        it.run();
        facts.windowOpen = heard();
        dim.remove();
        it.say('hidden.bs.modal');
        it.run();
        wait();
        facts.windowClosed = heard();

        const { documentElement } = it.document;
        documentElement.classList.add('lg-on');
        await settle();
        facts.photo = heard();
        documentElement.classList.remove('lg-on');
        await settle();
        facts.photoClosed = heard();
        it.document.body.insertAdjacentHTML('beforeend', '<dialog class="question"></dialog>');
        const question = it.document.querySelector('dialog');
        question.setAttribute('open', '');
        await settle();
        facts.question = heard();
        question.removeAttribute('open');
        await settle();
        facts.answered = heard();

        bar.style.backgroundColor = 'rgb(28, 36, 58)';
        it.turn('rgb(15, 21, 38)');
        facts.dark = heard();
        dock(false);
        facts.away = heard();
        documentElement.classList.add('lg-on');
        await settle();
        documentElement.classList.remove('lg-on');
        await settle();
        facts.photoWithoutTheBar = heard();
        dock(true);
        bar.remove();
        it.say('msp:page-bar-changed');
        facts.pageLeft = heard();
        facts.boxes = [it.strips().length, it.moving()];

        const clear = page({ told, body: body + EDGE });
        clear.document.querySelector('.compact-bar').style.backgroundColor = 'rgba(200, 210, 220, 0.9)';
        dock(true, clear);
        facts.seeThrough = heard();
        dock(true, page({ told, body }));
        facts.ownSheet = heard();
        const iPhone = page({ body: body + EDGE });
        dock(true, iPhone);
        facts.iPhone = [iPhone.strips().length, iPhone.moving()];

        return facts;
    },
    /** A tablet is turned: `resize` and the media query's `change` come in either order, and the looks of the observers in between */
    async turnedRow() {
        const { default: SlimHeader } = await import('../assets/controllers/slim_header_controller.js');
        const turn = async ({ from, order, scrolled = 1040, copy = null, low = false, before = () => {} }) => {
            const told = [];
            const it = page({ told, body: `<div class="player-header--slim"><i></i><div class="player-slim" style="background-color: rgb(200, 210, 220)"><button data-bs-toggle="dropdown"></button></div></div>${EDGE}` });
            const { document, window } = it;
            const element = document.querySelector('.player-header--slim');
            const start = element.querySelector('i');
            const row = element.querySelector('.player-slim');
            if (copy !== null) {
                element.classList.add(...copy.classes);
                element.style.height = copy.height;
            }
            let wide = from === 'wide';
            const computer = Object.defineProperty(new window.EventTarget(), 'matches', { get: () => wide });
            const high = Object.assign(new window.EventTarget(), { matches: !low });
            window.matchMedia = (query) => (query.includes('min-width') ? computer : high);
            let hidden = 0;
            window.bootstrap = { Dropdown: { getInstance: () => ({ hide: () => { hidden++; } }) } };
            Object.defineProperty(row, 'offsetHeight', { get: () => (wide && element.classList.contains('is-thin') ? 59 : 110) });
            element.getBoundingClientRect = () => ({ top: -scrolled, height: 110 });
            let observers = [];
            Object.assign(globalThis, {
                window,
                document,
                CustomEvent: window.CustomEvent,
                getComputedStyle: window.getComputedStyle,
                IntersectionObserver: class {
                    constructor(tell, { rootMargin }) { Object.assign(this, { tell, line: -Number.parseFloat(rootMargin) }); }
                    observe(target) { this.target = target; observers.push(this); }
                    disconnect() { observers = observers.filter((observer) => observer !== this); }
                },
            });
            // What a browser says of each in its next frame: the start line has no box in the wide form
            const look = () => observers.forEach(({ target, line, tell }) => {
                const box = target === start && wide ? { top: 0, bottom: 0 } : { top: -scrolled, bottom: -scrolled + (target === start ? 1 : 110) };
                tell([{ isIntersecting: box.bottom > line, boundingClientRect: box }]);
            });
            const header = Object.create(SlimHeader.prototype, { element: { value: element }, startTarget: { value: start }, rowTarget: { value: row } });
            header.connect();
            look();
            before(it);
            // The thin bar keeps the height of its place from the first moment to the last, or the page gets shorter
            const thin = [];
            const noted = () => { const { classList, style } = element; thin.push(classList.contains('is-thin') === (style.height !== '') ? classList.contains('is-thin') : 'without its place'); };
            noted();
            told.splice(0);
            hidden = 0;
            const events = {
                resize: () => window.dispatchEvent(new window.Event('resize')),
                query: () => { wide = !wide; computer.dispatchEvent(new window.Event('change')); },
            };
            events[order[0]]();
            noted();
            look();
            noted();
            const closed = hidden;
            events[order[1]]();
            noted();
            look();
            look();
            noted();
            const facts = {
                stuck: element.classList.contains('is-stuck'),
                thin,
                height: element.style.height,
                bar: document.documentElement.style.getPropertyValue('--compact-bar-height'),
                watched: observers.map(({ target, line }) => `${target === start ? 'start' : 'header'} ${Math.abs(line)}`),
                told: told.at(-1) ?? null,
                kept: element.classList.contains('is-kept'),
                // By the second of the two
                menusClosed: hidden - closed,
            };
            row.dispatchEvent(new window.Event('animationend'));
            facts.arriving = element.classList.contains('is-arriving');
            header.disconnect();
            events.query();
            facts.afterwards = observers.length;

            return facts;
        };
        const late = ['resize', 'query'];
        const early = ['query', 'resize'];
        const openWindow = (it) => {
            it.document.body.insertAdjacentHTML('beforeend', '<div class="modal show"></div>');
            it.say('show.bs.modal');
        };

        return {
            onItsSide: [await turn({ from: 'narrow', order: late }), await turn({ from: 'narrow', order: early })],
            upright: [await turn({ from: 'wide', order: late }), await turn({ from: 'wide', order: early })],
            // Nothing is docked at the top of the page
            atTheTop: [await turn({ from: 'narrow', order: late, scrolled: -2 }), await turn({ from: 'wide', order: late, scrolled: -2 })],
            withAWindow: [await turn({ from: 'narrow', order: late, before: openWindow }), await turn({ from: 'wide', order: late, before: openWindow })],
            // Turbo's copy of the page is from before a turn
            copy: [
                await turn({ from: 'wide', order: late, copy: { classes: ['is-stuck'], height: '' } }),
                await turn({ from: 'narrow', order: late, copy: { classes: ['is-stuck', 'is-thin'], height: '110px' } }),
                // Opened again in a window so low that the row scrolls away: nobody watches it there
                await turn({ from: 'narrow', order: late, low: true, copy: { classes: ['is-stuck', 'is-thin'], height: '110px' } }),
            ],
        };
    },

    /** Home's chips: a sticky row in the feed's column, narrower than the page (home_feed_controller.js) */
    async chipsRow() {
        const home = ({ told = null, row = 'rgb(255, 255, 255)', ground = 'rgb(255, 255, 255)', width = 672, column = '' } = {}) => {
            const it = page({ told, ground, body: `<main><div class="hf-main" style="${column}"><div class="hf-chips-bar" style="background-color: ${row}"></div></div></main>${EDGE}` });
            const { document, window } = it;
            const bar = document.querySelector('.hf-chips-bar');
            const sizes = { '.hf-chips-bar': width, '.hf-main': width };
            Object.defineProperty(window, 'innerWidth', { value: 756 });
            Object.defineProperty(window.HTMLElement.prototype, 'offsetWidth', { get() { return sizes[Object.keys(sizes).find((name) => this.matches(name))] ?? 756; } });
            it.observers = [];
            window.IntersectionObserver = class {
                constructor(tell, { rootMargin }) { Object.assign(this, { tell, rootMargin }); }
                observe() { it.observers.push(this); }
                disconnect() { it.observers.splice(it.observers.indexOf(this), 1); }
            };
            it.at = (isIntersecting) => it.observers.at(-1).tell([{ isIntersecting }]);

            return { it, bar, window, document };
        };
        const told = [];
        const heard = () => told.splice(0);
        const facts = {};
        const { it, bar, window, document } = home({ told });
        let leave = watchDockedRow(bar, window);
        it.at(false);
        facts.atRest = [heard(), bar.className];
        facts.line = it.observers[0].rootMargin;
        it.at(true);
        facts.docked = heard();
        window.dispatchEvent(new window.Event('resize'));
        it.at(true);
        facts.turned = heard();
        bar.style.backgroundColor = 'rgb(15, 21, 38)';
        it.turn('rgb(15, 21, 38)');
        facts.dark = heard();
        it.dim(1);
        it.say('show.bs.modal');
        it.run();
        document.querySelector('.modal-backdrop').remove();
        it.say('hidden.bs.modal');
        it.run();
        wait();
        facts.window = heard();
        it.at(false);
        facts.away = [heard(), bar.className];

        // Another page comes, and Back puts the copy in
        it.at(true);
        heard();
        const copy = bar.cloneNode(true);
        const column = bar.parentElement;
        bar.remove();
        leave();
        facts.left = [heard(), it.observers.length];
        column.append(copy);
        leave = watchDockedRow(copy, window);
        facts.back = heard();
        it.at(false);
        facts.backAtTheTop = heard();
        leave();
        facts.leftAtTheTop = heard();

        // Another colour beside it, or a ground of the column alone; a row from edge to edge needs neither
        const docks = (options) => {
            const other = home({ told, ...options });
            watchDockedRow(other.bar, other.window);
            other.it.at(true);

            return heard();
        };
        facts.otherGround = docks({ ground: 'rgb(240, 240, 240)' });
        facts.groundOfTheColumn = docks({ ground: 'rgb(240, 240, 240)', column: 'background-color: rgb(255, 255, 255)' });
        facts.seeThrough = docks({ row: 'rgba(255, 255, 255, .9)' });
        facts.fullWidth = docks({ ground: 'rgb(240, 240, 240)', width: 756 });

        const iPhone = home();
        watchDockedRow(iPhone.bar, iPhone.window)();
        facts.iPhone = [iPhone.it.observers.length, iPhone.bar.className];
        watchDockedRow(null, window)();

        return facts;
    },

    /** A photo at full size: lightGallery's black comes and goes in a fade, and a finger pulls it away (photo_viewer_controller.js) */
    async fullSize() {
        const told = [];
        const heard = () => told.splice(0);
        const VIEWER = '<div class="lg-container"><div class="lg-backdrop" style="background-color: rgb(0, 0, 0); opacity: 0"></div></div>';
        const viewer = (it) => {
            it.document.body.insertAdjacentHTML('beforeend', VIEWER);
            const container = it.document.body.lastElementChild;
            const backdrop = container.firstElementChild;
            const html = it.document.documentElement.classList;
            backdrop.getBoundingClientRect = () => ({ top: 0, width: it.window.innerWidth });
            // Nothing tells of a step of the fade: only the frames see it
            const through = (steps) => steps.forEach((opacity) => { backdrop.style.opacity = opacity; it.frame(); });

            return {
                backdrop,
                open: async (steps) => {
                    container.classList.add('lg-show');
                    html.add('lg-on');
                    await settle();
                    backdrop.classList.add('in');
                    await settle();
                    through(steps);
                },
                close: async (steps) => {
                    html.remove('lg-on');
                    backdrop.classList.remove('in');
                    await settle();
                    through(steps);
                },
                gone: async () => {
                    container.classList.remove('lg-show');
                    await settle();
                    it.run();
                },
            };
        };
        const facts = {};
        const it = page({ told });
        const photo = viewer(it);
        await photo.open([.25, .5, 1]);
        facts.opens = heard();
        it.run();
        facts.stands = [heard(), it.moving()];
        photo.backdrop.style.opacity = .6;
        await settle();
        facts.pulled = heard();
        photo.backdrop.style.opacity = 1;
        await settle();
        facts.letGo = heard();
        await photo.close([.5, .25, 0]);
        facts.closes = heard();
        await photo.gone();
        facts.closed = [heard(), it.moving(), it.strips().length];

        // Over a docked bar in the dark look
        const dark = page({ told, ground: 'rgb(15, 21, 38)', body: `<div class="compact-bar is-visible" style="background-color: rgb(28, 36, 58)"></div>${EDGE}` });
        dark.say('msp:page-bar-changed');
        const overTheBar = viewer(dark);
        await overTheBar.open([.5, 1]);
        await overTheBar.close([.5, 0]);
        facts.docked = heard();

        // Over a window: its dim is there again under the photo that fades
        const window = page({ told });
        window.dim(1);
        window.say('show.bs.modal');
        window.run();
        const overTheWindow = viewer(window);
        heard();
        await overTheWindow.open([.5, 1]);
        await overTheWindow.close([.5, 0]);
        window.run();
        facts.window = [heard(), window.colours()];

        // On a nearly black page the colour stands still long before the fade ends: the last frame is still seen
        const black = page({ told, ground: 'rgb(1, 1, 1)' });
        const overBlack = viewer(black);
        await overBlack.open([1]);
        black.run();
        heard();
        await overBlack.close([.95, .9, .85, .8, .75, .7, .65, 0]);
        facts.nearlyBlack = heard();

        // The photo of one's own copy: a <dialog>, there and gone at once
        const copy = page({ told });
        copy.document.body.insertAdjacentHTML('beforeend', '<dialog style="background-color: rgba(0, 0, 0, 0.94); opacity: 1"></dialog>');
        const dialog = copy.document.body.lastElementChild;
        dialog.getBoundingClientRect = () => ({ top: 0, width: copy.window.innerWidth });
        dialog.setAttribute('open', '');
        await settle();
        copy.run();
        facts.copy = heard();
        dialog.removeAttribute('open');
        await settle();
        facts.copyClosed = heard();
        // Another page comes while it is open
        dialog.setAttribute('open', '');
        await settle();
        dialog.remove();
        copy.say('turbo:render');
        facts.pageLeft = heard();
        copy.document.body.append(dialog);
        dialog.removeAttribute('open');
        await settle();
        heard();
        // A question is a card in the middle
        dialog.getBoundingClientRect = () => ({ top: 200, width: 420 });
        dialog.setAttribute('open', '');
        await settle();
        facts.question = heard();

        // The desks and the pages of online events stay as they are, and an iPhone's WebKit looks for itself
        const desk = page({ told, body: `<div data-controller="results-desk"></div>${EDGE}` });
        await viewer(desk).open([1]);
        facts.desk = [heard(), desk.moving()];
        const iPhone = page();
        await viewer(iPhone).open([1]);
        facts.iPhone = [iPhone.moving(), iPhone.strips().length];

        return facts;
    },
    /** A player's page with the real script of its header, in the thin form and in the one of an upright iPad */
    async playersRow() {
        const { default: SlimHeader } = await import('../assets/controllers/slim_header_controller.js');
        const DARK = 'rgb(28, 36, 58)';
        const told = [];
        const it = page({ told, body: `<div class="player-header--slim"><i></i><div class="player-slim" style="background-color: rgb(200, 210, 220)"></div></div>${EDGE}` });
        const { document, window } = it;
        let computer = true;
        let high = true;
        const observers = [];
        window.matchMedia = (query) => ({ get matches() { return query.includes('min-width') ? computer : high; } });
        Object.assign(globalThis, {
            window,
            document,
            CustomEvent: window.CustomEvent,
            getComputedStyle: window.getComputedStyle,
            IntersectionObserver: class {
                constructor(tell) { this.tell = tell; }
                observe() { observers.push(this); }
                disconnect() { observers.splice(observers.indexOf(this), 1); }
            },
        });
        const element = () => document.querySelector('.player-header--slim');
        // What Stimulus gives it
        const connect = () => {
            const header = Object.create(SlimHeader.prototype, Object.fromEntries(Object.entries({
                element: element(),
                startTarget: element().querySelector('i'),
                rowTarget: element().querySelector('.player-slim'),
            }).map(([name, value]) => [name, { value }])));
            header.connect();

            return header;
        };
        const dock = () => observers[0].tell([{ isIntersecting: false, boundingClientRect: { top: -200 } }]);
        const back = () => observers.at(-1).tell([{ isIntersecting: true, boundingClientRect: { top: 200 } }]);
        const resize = () => window.dispatchEvent(new window.Event('resize'));
        const heard = () => told.splice(0);
        const facts = {};
        let header = connect();
        facts.atFirst = heard();
        dock();
        facts.docked = [heard(), element().className.includes('is-arriving')];
        dock();
        resize();
        facts.stays = heard();
        element().querySelector('.player-slim').style.backgroundColor = DARK;
        it.turn('rgb(15, 21, 38)');
        facts.dark = heard();
        back();
        facts.away = heard();
        resize();
        facts.measured = heard();

        // The iPad is turned: the other form decides anew
        dock();
        heard();
        computer = false;
        resize();
        facts.turned = heard();
        dock();
        facts.upright = heard();
        high = false;
        resize();
        facts.lowWindow = heard();
        high = true;
        resize();
        facts.highAgain = heard();

        // Another page comes, and Back puts the copy in: once from a page without a bar, once from the puzzle page
        dock();
        heard();
        const copy = element().cloneNode(true);
        element().remove();
        header.disconnect();
        facts.left = heard();
        document.body.prepend(copy.cloneNode(true));
        header = connect();
        facts.back = heard();
        element().remove();
        header.disconnect();
        heard();
        document.body.insertAdjacentHTML('afterbegin', '<div class="compact-bar is-visible" style="background-color: rgb(1, 2, 3)"></div>');
        it.say('msp:page-bar-changed');
        facts.puzzlePage = heard();
        document.querySelector('.compact-bar').remove();
        document.body.prepend(copy);
        it.say('msp:page-bar-changed');
        header = connect();
        facts.backFromThePuzzle = heard();
        back();
        element().remove();
        header.disconnect();
        facts.leftAtTheTop = heard();

        return facts;
    },
    closes() {
        const it = opened();
        it.backdrop.style.opacity = .5;
        it.say('transitionrun', it.backdrop);
        it.frame();
        const half = it.colours();
        it.backdrop.remove();
        it.say('hidden.bs.modal');
        it.run();
        const cleared = it.colours();
        const stays = delay;
        wait();
        const after = it.strips().length;
        const newer = opened({ webkit27: true });
        newer.backdrop.remove();
        newer.say('hidden.bs.modal');
        newer.run();

        return { half, cleared, stays, after, staysOnIos27: delay };
    },
    bar() {
        const it = opened({ bar: 'rgb(200, 200, 200)' });

        return { open: it.colours() };
    },
    /** An iPad: the filters are 640 px wide at most, in the middle of the window */
    wideWindow() {
        const filters = (width) => {
            const it = page({ body: `${EDGE}<div class="filter-sheet offcanvas-lg show" style="background-color: rgb(255, 255, 255)"></div>` });
            Object.defineProperty(it.document.querySelector('.filter-sheet'), 'offsetWidth', { value: width });
            it.dim(1, '<div class="offcanvas-backdrop"></div>');
            it.say('show.bs.offcanvas');
            it.run();

            return it.colours();
        };
        const wide = page().window.innerWidth;

        return { across: filters(wide), middle: filters(wide * .6) };
    },
    windows() {
        const result = {};
        for (const [name, html] of Object.entries({
            question: window_('modal-question'),
            fromTheBottom: window_(''),
            comingIn: window_('', .5),
        })) {
            result[name] = opened({ body: html + EDGE }).colours()[1];
        }
        const card = page({ body: `${EDGE}<div class="players-card-layer is-sheet"><div class="players-card-scrim" style="background-color: ${DIM}; opacity: 1"></div></div>` });
        card.say('msp:overlay-changed');
        card.run();
        [result.cardTop, result.card] = card.colours();
        card.dim(1);
        card.say('show.bs.modal');
        card.run();
        [, result.windowOverTheCard] = card.colours();

        return result;
    },
    // The dark look: every ground is read from the page, none is known to the script
    dark() {
        const PAGE = 'rgb(15, 21, 38)';
        const RAISED = 'background-color: rgb(41, 50, 76)';
        const HIGHER = 'background-color: rgb(60, 70, 90)';
        const dim = `background-color: ${DIM}; opacity: 1`;
        const dark = (body = '', options = {}) => opened({ ground: PAGE, body: body + EDGE, ...options });
        const sheet = (body) => {
            const it = page({ ground: PAGE, body: body + EDGE });
            it.say('msp:overlay-changed');
            it.run();

            return it.colours();
        };
        const question = `<div class="modal show" style="display: block; opacity: 1"><div class="modal-dialog modal-question"><div class="modal-content" style="${HIGHER}; box-shadow: rgba(214, 226, 255, 0.1) 0px 0px 0px 1px, ${DIM} 0px 0px 0px 874px"></div></div></div>`;
        const facts = {
            nothing: dark().colours(),
            bar: dark('', { bar: 'rgb(28, 36, 58)' }).colours(),
            window: dark(window_('', 1, RAISED)).colours(),
            comingIn: dark(window_('', .5, RAISED)).colours(),
            question: dark(window_('modal-question', 1, RAISED)).colours(),
            questionInside: dark(window_('', 1, RAISED, question)).colours(),
            windowOverWindow: dark(window_('', 1, RAISED) + window_('', 1, HIGHER)).colours(),
            seeThrough: dark(window_('', 1, 'background-color: rgba(41, 50, 76, .5)')).colours(),
            card: sheet(`<div class="players-card-layer is-sheet"><div class="players-card-scrim" style="${dim}"></div><div class="players-card-dialog" style="${RAISED}"></div></div>`),
            organisersMenu: sheet(`<div class="ev-menu-layer is-sheet"><div class="ev-menu-scrim" style="${dim}"></div><div class="ev-menu-dialog" style="${RAISED}"></div></div>`),
            scanTray: sheet(`<div class="multiscan-sheet-backdrop" style="${dim}"></div><div class="multiscan-sheet" style="${RAISED}"></div><div class="multiscan-sheet d-none" style="${HIGHER}"></div>`),
            filters: sheet(`<div class="filter-sheet offcanvas-lg show" style="${RAISED}"></div><div class="offcanvas-backdrop" style="${dim}"></div>`),
            list: sheet(`<div class="dropdown"><ul class="dropdown-menu action-list" style="${RAISED}"></ul><div class="action-list-shade" style="${dim}"></div></div>`),
            dialog: sheet(`<dialog class="modal" open style="opacity: 1"><div class="modal-dialog"><div class="modal-content" style="${RAISED}"></div></div></dialog>`),
            // The light look, as it was: a grey page and a window of any colour count as white
            greyPage: opened({ ground: 'rgb(242, 242, 247)' }).colours(),
            lightPageDarkWindow: opened({ body: window_('', 1, RAISED) + EDGE }).colours(),
        };

        const over = dark('<div class="players-card-layer is-sheet"><div class="players-card-scrim" style="opacity: 0"></div></div>' + window_('', 1, RAISED));
        facts.windowOverTheCard = over.colours();

        const closing = dark(window_('', 1, RAISED));
        const seen = new Set();
        closing.document.querySelector('.modal').remove();
        for (const opacity of [.75, .5, .25, 0]) {
            closing.backdrop.style.opacity = opacity;
            closing.say('transitionrun', closing.backdrop);
            closing.frame();
            closing.colours().forEach((colour) => seen.add(colour));
        }
        closing.backdrop.remove();
        closing.say('hidden.bs.modal');
        closing.run();
        facts.closed = closing.colours();
        facts.brightestWhileClosing = Math.max(...[...seen].flatMap((colour) => colour.match(/\d+/g).map(Number)));

        // The phone turns dark, and light again, while a window is open
        const evening = opened({ ground: 'rgb(255, 255, 255)' });
        const turned = [evening.colours()];
        for (const ground of [PAGE, 'rgb(255, 255, 255)']) {
            evening.turn(ground);
            evening.run();
            turned.push(evening.colours());
        }
        facts.turned = turned;
        facts.stillRunning = evening.moving();
        const quiet = page({ ground: 'rgb(255, 255, 255)' });
        quiet.turn(PAGE);
        facts.nothingOpen = [quiet.moving(), quiet.strips().length];

        return facts;
    },
    topLayer() {
        const it = page({ body: `${EDGE}<dialog class="modal" open><div class="modal-dialog"></div></dialog>` });
        it.say('toggle');
        it.run();
        const first = it.document.querySelector('.window-strips');
        const list = it.document.createElement('div');
        list.className = 'action-list-shade';
        list.style.cssText = `background-color: ${DIM}; opacity: 1`;
        it.document.querySelector('dialog').append(list);
        it.say('toggle');
        it.run();
        const raised = it.document.querySelector('.window-strips') !== first && it.document.querySelector('body > .window-strips').shown === 1;
        const top = it.colours()[0];
        list.remove();
        const count = it.strips().length;
        it.document.querySelector('dialog').removeAttribute('open');
        it.say('close');
        it.run();
        wait();

        return { raised, top, count, after: it.strips().length };
    },
    async photo() {
        const facts = {};
        for (const [name, open, close] of [
            ['viewer', (it) => it.document.documentElement.classList.add('lg-on'), (it) => it.document.documentElement.classList.remove('lg-on')],
            ['fullSize', (it) => it.document.body.insertAdjacentHTML('beforeend', '<dialog open></dialog>'), (it) => it.document.querySelector('dialog').remove()],
        ]) {
            const it = opened();
            const before = it.strips().length;
            open(it);
            await settle();
            it.run();
            const during = [it.strips().length, it.moving()];
            close(it);
            await settle();
            it.run();
            facts[name] = { before, during, after: it.colours() };
        }

        return facts;
    },
    async leftovers() {
        const after = {};
        for (const type of ['turbo:before-cache', 'turbo:before-render', 'pagehide']) {
            const it = page();
            it.dim(.5);
            it.say('show.bs.modal');
            it.frame();
            ({ pagehide: () => it.window.dispatchEvent(new it.window.Event(type)), 'turbo:before-render': it.replace })[type]?.() ?? it.say(type);
            after[type] = [it.strips().length, it.moving()];
        }

        // Away in the middle, and the window has gone meanwhile
        const away = page();
        const dim = away.dim(.5);
        away.say('show.bs.modal');
        away.frame();
        away.see(false);
        after.pausedWhileAway = away.moving();
        dim.remove();
        away.see(true);
        away.run();
        wait();
        after.away = [away.strips().length, away.moving()];

        // Closed before it was open
        const early = page();
        const short = early.dim(.2);
        early.say('show.bs.modal');
        early.frame();
        short.remove();
        early.say('hide.bs.modal');
        early.run();
        wait();
        after.closedWhileOpening = [early.strips().length, early.moving()];

        // Taken out by a re-render: no event at all
        const taken = opened();
        await settle();
        taken.run();
        taken.backdrop.remove();
        await settle();
        taken.run();
        wait();
        after.takenOut = [taken.strips().length, taken.moving()];

        // Opened again within the half second
        const again = opened();
        again.backdrop.remove();
        again.say('hidden.bs.modal');
        again.run();
        again.dim(1);
        again.say('show.bs.modal');
        again.run();
        wait();
        after.openedAgain = again.colours();

        // A copy of the page for Back made in that half second
        const copied = opened();
        copied.document.body.setAttribute('data-msp-fetched-at', '1');
        copied.backdrop.remove();
        const copy = copied.document.body.cloneNode(true);
        after.copy = [copy.querySelectorAll('.window-strips').length, prepareSnapshot(copy), copy.querySelectorAll('.window-strips').length];

        return after;
    },
    without() {
        return {
            olderIos: opened({ webkit26: false }).strips().length,
            android: opened({ platform: 'android' }).strips().length,
            web: opened({ platform: 'web' }).strips().length,
            ownSheet: opened({ body: '' }).strips().length,
            hiddenBar: (() => {
                const it = page({ body: `${EDGE}<div data-hidden-bar><div class="action-list-shade" style="background-color: ${DIM}; opacity: 1"></div></div>` });
                it.say('toggle');
                it.run();

                return it.strips().length;
            })(),
        };
    },
    fails() {
        const it = page();
        it.dim(.5);
        it.say('show.bs.modal');
        it.frame();
        const before = it.strips().length;
        it.window.getComputedStyle = () => { throw new Error('no'); };
        it.say('transitionrun');
        it.run();

        return { before, after: it.strips().length, moving: it.moving(), warned: page.warned };
    },
    asBefore() {
        const old = '<div class="modal" data-online-control-target="endDialog"></div>';
        const it = page({ body: old + EDGE });
        const dialog = it.document.querySelector('.modal');
        const marked = () => it.document.documentElement.classList.contains(DIM_AS_BEFORE);
        const facts = { atRest: marked() };
        it.say('show.bs.modal', dialog);
        facts.open = marked();
        const dim = it.dim(1);
        it.run();
        facts.strips = it.strips().length;
        dim.remove();
        it.say('hidden.bs.modal', dialog);
        facts.closed = marked();
        // Another window of the same page
        it.dim(1);
        it.say('show.bs.modal');
        it.run();
        facts.another = [marked(), it.strips().length];
        for (const controller of ['results-desk', 'participants-sheet']) {
            const desk = page({ body: `<div data-controller="${controller}"></div>${EDGE}` });
            facts[controller] = desk.document.documentElement.classList.contains(DIM_AS_BEFORE);
            desk.document.body.innerHTML = EDGE;
            desk.say('turbo:load');
            facts[`after ${controller}`] = desk.document.documentElement.classList.contains(DIM_AS_BEFORE);
        }

        // The page of an online event: the server says it on <body>, and Turbo changes the page in place
        const online = page({ body: EDGE });
        const now = () => {
            const dim = online.dim(1);
            online.say('show.bs.modal');
            online.run();
            const seen = [online.document.documentElement.classList.contains(DIM_AS_BEFORE), online.strips().length];
            dim.remove();
            online.say('hidden.bs.modal');
            online.run();
            wait();

            return seen;
        };
        const goTo = (body) => {
            online.replace();
            online.document.body.outerHTML = `<body class="${body}">${EDGE}</body>`;
            online.say('turbo:render');
        };
        facts.ordinary = now();
        goTo('lang-en links-as-before');
        facts['online event'] = now();
        goTo('lang-en');
        facts['ordinary again'] = now();

        return facts;
    },
};

const results = [];
for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    results.push(await scenarios[name]());
}
process.stdout.write(JSON.stringify(results));
