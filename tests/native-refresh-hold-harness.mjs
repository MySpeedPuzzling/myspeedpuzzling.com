// The Android app's pull to refresh under a card or a sheet (assets/native_refresh_hold.js), with the real player card, the
// real Bootstrap windows and the real list behind ⋯ in jsdom, for tests/NativeRefreshHoldScriptTest.php: scenario names on stdin
// as JSON, one fact object each on stdout. The app is a flag here, as in Hotwire Android: true = no refresh from this touch.
//
// By hand: echo '["card"]' | node tests/native-refresh-hold-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const dist = (name, file) => pathToFileURL(path.join(path.dirname(require.resolve(`${name}/package.json`)), file)).href;
const modules = { '@hotwired/stimulus': dist('@hotwired/stimulus', 'dist/stimulus.js'), bootstrap: dist('bootstrap', 'dist/js/bootstrap.esm.js'), '@popperjs/core': dist('@popperjs/core', 'dist/esm/index.js') };

registerHooks({
    resolve(specifier, context, next) {
        return modules[specifier] === undefined ? next(specifier, context) : { url: modules[specifier], format: 'module', shortCircuit: true };
    },
});

const shell = (id, attributes = '') => `<div class="modal fade" id="${id}" tabindex="-1" ${attributes}><div class="modal-dialog"><div class="modal-content"><div class="modal-header" id="${id}-head"><button type="button" id="${id}-x" data-bs-dismiss="modal">x</button></div><div class="modal-body"><p id="${id}-text">Words</p></div></div></div></div>`;
const { window } = new JSDOM(`<!doctype html><html><body data-controller="players-card">
    <p id="page">Page</p><a id="anna" href="/anna" data-player-card="/card/anna">Anna</a><a id="tom" href="/tom" data-player-card="/card/tom">Tom</a>
    <template id="player-card-waiting"><div>shapes</div></template>
    <template id="sheet-handle"><button type="button" class="sheet-handle" aria-label="Close"></button></template>
    ${shell('look', 'data-sheet="look"')}${shell('question')}${shell('dynamic-modal-container')}${shell('form')}
    <dialog id="asks"><p id="asks-text">Sure?</p></dialog>
    <div class="lg-container" id="viewer"><p id="viewer-text">Photo</p></div>
    <div class="offcanvas offcanvas-bottom filter-sheet" id="filters" tabindex="-1" data-native-prevent-pull-to-refresh><p id="filters-text">Pieces</p></div>
    <div class="offcanvas offcanvas-start" id="menu" tabindex="-1"></div>
    <div class="dropdown"><button type="button" id="more" data-bs-toggle="dropdown">⋯</button><ul class="dropdown-menu action-list" id="lines" data-native-prevent-pull-to-refresh><li><button type="button" class="dropdown-item" id="line">Edit</button></li></ul></div>
</body></html>`, { url: 'https://msp.test/en/players', pretendToBeVisual: true });

let phone = true;
window.matchMedia = (query) => ({ get matches() { return query.includes('reduced-motion') ? false : (query.includes('max-width') ? phone : !phone); }, addEventListener() {} });
window.scrollTo = () => {};
// jsdom has no popovers and no CSS.escape()
globalThis.CSS = window.CSS = { escape: (value) => value };
window.HTMLElement.prototype.showPopover = () => {};
window.HTMLElement.prototype.hidePopover = () => {};
window.isNativeApp = true;
window.nativePlatform = 'android';
globalThis.window = window;
for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'CSS', 'getComputedStyle', 'DOMParser', 'SVGElement', 'ShadowRoot']) {
    globalThis[name] ??= window[name];
}
globalThis.Element = window.Element;
globalThis.Event = window.Event;
globalThis.CustomEvent = window.CustomEvent;
globalThis.AbortController = window.AbortController;

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { document } = window;
const $ = (selector) => document.querySelector(selector);

// Hotwire Android 1.4.1: the channel into the app (Session.kt), and its own two listeners (core/assets/js/turbo.js)
const ATTRIBUTE = 'data-native-prevent-pull-to-refresh';
const app = { noRefresh: false, heard: [] };
const CHANNEL = {
    postMessage(message) {
        const { name, args } = JSON.parse(message);
        app.heard.push(name);

        if (name === 'elementTouchStarted') {
            app.noRefresh = args[0];
        } else if (name === 'elementTouchEnded') {
            app.noRefresh = false;
        }
    },
};
window.TurboSessionChannel = CHANNEL;
document.addEventListener('touchstart', ({ target }) => { app.noRefresh = target.closest(`[${ATTRIBUTE}]`) !== null; });
document.addEventListener('touchend', () => { app.noRefresh = false; });

const { Application } = await import('@hotwired/stimulus');
const { Modal, Offcanvas, Dropdown } = await import('bootstrap');
const { installActionLists } = await import('../assets/action_list.js');
const { installNativeSheets } = await import('../assets/native_sheets.js');
const { installNativeRefreshHold } = await import('../assets/native_refresh_hold.js');
const { default: PlayersCard } = await import('../assets/controllers/players_card_controller.js');
const application = new Application(document.documentElement);
application.handleError = (error) => { process.stderr.write(`${error.stack}\n`); process.exit(1); };
await application.start();
application.register('players-card', PlayersCard);
await clock.advance(20);
// In the order of app.js
installActionLists(Dropdown);
installNativeRefreshHold(window);
installNativeSheets(Modal, window);
document.addEventListener('click', (event) => event.target.closest('a') && event.preventDefault());

const touch = (type, element, y, time) => {
    const event = new window.Event(type, { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'touches', { value: type === 'touchend' ? [] : [{ clientX: 100, clientY: y }] });
    Object.defineProperty(event, 'timeStamp', { value: time });
    element.dispatchEvent(event);
};
/** A finger that only touches: what the app was told while it was down */
const touches = (element) => {
    touch('touchstart', element, 100, 1000);
    const during = app.noRefresh;
    touch('touchend', element, 100, 1050);

    return during;
};
const tap = async (element) => {
    touches(element);
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
    await clock.advance(1);
};
const flick = async (element) => {
    touch('touchstart', element, 100, 1000);
    touch('touchmove', element, 110, 1010);
    touch('touchmove', element, 210, 1030);
    touch('touchend', element, 210, 1031);
    await clock.advance(400);
};
const wait = () => clock.advance(400);
const say = (type, target = document) => target.dispatchEvent(new window.Event(type, { bubbles: true }));
const card = () => $('.players-card-layer');
const escape = () => document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
const marks = () => [...document.querySelectorAll(`[${ATTRIBUTE}]`)].map((element) => element.id || element.classList[0]);

/** [the answer stands before a finger comes, also after one has lifted, the app may refresh again once it is closed, and so after a touch on the page] */
const cycle = async (open, close) => {
    await open();
    await clock.advance(50);
    const facts = [app.noRefresh];
    touches($('.players-card-layer:not([hidden]) .players-card-dialog, .modal.show p, .offcanvas.show, .action-list.show'));
    facts.push(app.noRefresh);
    await close();
    await wait();
    facts.push(!app.noRefresh, !touches($('#page')) && !app.noRefresh);

    return facts;
};
const window_ = (id) => Modal.getOrCreateInstance($(`#${id}`));

const scenarios = {
    async card() {
        const open = () => tap($('#anna'));
        const facts = {
            handle: await cycle(open, () => tap(card().querySelector('.sheet-handle'))),
            beside: await cycle(open, () => tap($('.players-card-scrim'))),
            back: await cycle(open, escape),
            flick: await cycle(open, () => flick($('.players-card-dialog .sheet-handle'))),
            'the same person': await cycle(open, () => tap($('#anna'))),
        };
        // Somebody else: still a card
        await open();
        await tap($('#tom'));
        facts.next = app.noRefresh;
        // A finger on the dark beside it
        facts.dark = touches($('.players-card-scrim'));
        // A pull too short: it stays, and so does the answer
        touch('touchstart', $('.players-card-dialog'), 100, 1000);
        touch('touchmove', $('.players-card-dialog'), 140, 1400);
        touch('touchend', $('.players-card-dialog'), 140, 1800);
        await wait();
        facts.short = [card().hidden, app.noRefresh];
        escape();
        await wait();
        facts.marks = marks().includes('players-card-layer');

        return facts;
    },

    async window() {
        const open = () => window_('look').show();

        return {
            handle: await cycle(open, () => tap($('#look .sheet-handle'))),
            back: await cycle(open, () => window_('look').hide()),
            flick: await cycle(open, () => flick($('#look-text'))),
            marks: marks().includes('look'),
        };
    },

    async sheets() {
        const filters = Offcanvas.getOrCreateInstance($('#filters'));
        const list = Dropdown.getOrCreateInstance($('#more'));
        const facts = {
            filters: await cycle(() => filters.show(), () => filters.hide()),
            list: await cycle(() => list.show(), () => list.hide()),
        };
        filters.show();
        await wait();
        facts.dark = touches($('.offcanvas-backdrop'));
        filters.hide();
        await wait();
        // Their own, from the template
        facts.marks = marks();

        return facts;
    },

    // Nobody lost anything there: as ever
    async others() {
        const menu = Offcanvas.getOrCreateInstance($('#menu'));

        return { menu: await cycle(() => menu.show(), () => menu.hide()) };
    },

    // A window no finger closes: held as long as it stands, and never a moment longer, whichever way it goes
    async windows() {
        const open = () => window_('form').show();
        const gone = async () => { $('#form').remove(); };
        const beside = async () => { for (const type of ['mousedown', 'click']) { $('#form').dispatchEvent(new window.MouseEvent(type, { bubbles: true, cancelable: true })); } };
        const facts = {
            x: await cycle(open, () => tap($('#form-x'))),
            cancel: await cycle(open, () => window_('form').hide()),
            back: await cycle(open, () => $('#form').dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))),
            beside: await cycle(open, beside),
            saved: await cycle(open, () => { $('#form-text').replaceWith(Object.assign(document.createElement('p'), { id: 'form-text' })); window_('form').hide(); }),
        };
        phone = false;
        facts.wide = await cycle(open, () => tap($('#form-x')));
        phone = true;
        open();
        await clock.advance(400);
        // A finger on its head, and on the dark beside it
        facts.places = [touches($('#form-head')), touches($('#form'))];
        // The page under it is drawn anew and the window with it, nobody says that it is gone: the next finger finds the page free
        await gone();
        facts.taken = [touches($('#page')), app.noRefresh];

        return facts;
    },

    // A question of the page (<dialog>) and the photo viewer
    async questions() {
        const asks = (is) => async () => { $('#asks').toggleAttribute('open', is); };
        const viewer = (is) => async () => { $('#viewer').classList.toggle('lg-show', is); document.documentElement.classList.toggle('lg-on', is); };
        const over = async (open, close, inside) => {
            await open();
            await clock.advance(1);
            const facts = [app.noRefresh, touches($(inside)), app.noRefresh];
            await close();
            await clock.advance(1);
            facts.push(!app.noRefresh, !touches($('#page')) && !app.noRefresh);

            return facts;
        };
        const facts = {
            dialog: await over(asks(true), asks(false), '#asks-text'),
            viewer: await over(viewer(true), viewer(false), '#viewer-text'),
            // The lock of a viewer that went with its page
            left: await over(async () => document.documentElement.classList.add('lg-on'), async () => document.documentElement.classList.remove('lg-on'), '#page'),
        };
        facts.marks = marks();

        return facts;
    },

    // One over the other: only the last one gives it back
    async stacked() {
        const held = [];
        const now = async () => { await wait(); held.push(app.noRefresh); };
        window_('look').show();
        await now();
        window_('question').show();
        await now();
        $('#asks').setAttribute('open', '');
        await now();
        $('#asks').removeAttribute('open');
        await now();
        window_('question').hide();
        await now();
        // "Leave without sending?" keeps the window
        $('#look').addEventListener('hide.bs.modal', (event) => event.preventDefault(), { once: true });
        window_('look').hide();
        await now();
        window_('look').hide();
        await now();

        return [held, touches($('#page')), marks()];
    },

    // The one from the server: its content says what it is after it has come, and the next one is none
    async shared() {
        const shared = $('#dynamic-modal-container');
        window_('dynamic-modal-container').show();
        await clock.advance(50);
        const facts = [app.noRefresh];
        shared.classList.add('achievement-sheet-open');
        say('turbo:frame-load', shared.querySelector('p'));
        facts.push(app.noRefresh);
        shared.classList.remove('achievement-sheet-open');
        say('turbo:frame-load', shared.querySelector('p'));
        facts.push(app.noRefresh, shared.hasAttribute(ATTRIBUTE));
        window_('dynamic-modal-container').hide();
        await wait();

        return facts;
    },

    // The page goes with the card open
    async leaves() {
        const facts = {};
        const open = async () => { await tap($('#anna')); return app.noRefresh; };

        for (const type of ['turbo:before-cache', 'turbo:before-render', 'pagehide']) {
            const before = await open();
            const copy = () => document.body.cloneNode(true).querySelector(`.players-card-layer[${ATTRIBUTE}]`) !== null;
            const marked = copy();
            say(type, type === 'pagehide' ? window : document);
            facts[type] = [before, marked, app.noRefresh, copy()];
            // The page stayed after all: held again from the next finger on
            touches($('.players-card-dialog'));
            facts[type].push(app.noRefresh);
            escape();
            await wait();
        }

        // Turbo puts the next page in its place
        const page = document.body;
        await open();
        const next = document.createElement('body');
        next.innerHTML = '<p id="next">Next</p>';
        document.documentElement.replaceChild(next, page);
        await clock.advance(1);
        say('turbo:render');
        facts.visit = [app.noRefresh, touches($('#next')), app.noRefresh];
        document.documentElement.replaceChild(page, next);
        await clock.advance(20);
        // Taken out by a render of the server, nobody says a word: the next touch on the page is as ever
        await open();
        card().remove();
        facts.silent = [touches($('#page')), app.noRefresh];

        return facts;
    },

    async onlineEvent() {
        document.body.classList.add('links-as-before');
        app.heard = [];
        const before = marks();
        await tap($('#anna'));
        const facts = { card: app.noRefresh, marks: marks().filter((mark) => !before.includes(mark)).filter((mark) => mark !== 'players-card-dialog') };
        escape();
        window_('look').show();
        await clock.advance(50);
        touches($('#page'));
        facts.window = app.noRefresh;
        window_('look').hide();
        await wait();
        facts.heard = app.heard;
        document.body.classList.remove('links-as-before');

        return facts;
    },

    async edges() {
        const facts = {};
        // A window over the card: it closes, the card is still there
        await tap($('#anna'));
        window_('look').show();
        await clock.advance(50);
        await flick($('#look-text'));
        facts.two = [$('#look').classList.contains('show'), card().hidden, app.noRefresh, $('#look').hasAttribute(ATTRIBUTE)];
        escape();
        await wait();
        facts.two.push(app.noRefresh);
        // The phone takes the finger away in the middle of a flick: the card stays, then Back
        await tap($('#anna'));
        touch('touchstart', $('.players-card-dialog .sheet-handle'), 100, 1000);
        touch('touchmove', $('.players-card-dialog .sheet-handle'), 140, 1010);
        touch('touchcancel', $('.players-card-dialog .sheet-handle'), 140, 1020);
        facts.cancel = [card().hidden, app.noRefresh];
        escape();
        await wait();
        facts.cancel.push(app.noRefresh);
        // The finger is on something of the page that scrolls by itself while the window still goes away: that answer stands
        window_('look').show();
        await clock.advance(50);
        window_('look').hide();
        touch('touchstart', $('#lines'), 100, 1000);
        await wait();
        facts.early = [app.noRefresh];
        touch('touchend', $('#lines'), 100, 1500);
        facts.early.push(app.noRefresh, touches($('#page')));

        return facts;
    },

    // An app without the channel, and one that fails: the card opens and closes as ever
    async otherApps() {
        const facts = {};

        for (const [name, channel] of Object.entries({ none: undefined, fails: { postMessage() { throw new Error('gone'); } } })) {
            window.TurboSessionChannel = channel;
            await tap($('#anna'));
            facts[name] = [card().hidden, touches($('.players-card-dialog'))];
            await flick($('.players-card-dialog .sheet-handle'));
            facts[name].push(card().hidden, touches($('#page')));
        }

        window.TurboSessionChannel = CHANNEL;

        return facts;
    },
};

const facts = [];
for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    facts.push(await scenarios[name]());
}

process.stdout.write(JSON.stringify(facts));
process.exit(0);
