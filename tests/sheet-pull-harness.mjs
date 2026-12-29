// The sheet in the apps (assets/sheet_pull.js, native_sheets.js) under the real player card (players_card_controller.js), the
// real Stimulus and the real Bootstrap windows in jsdom, for tests/SheetPullScriptTest.php: scenario names on stdin as JSON,
// one fact object each on stdout.
//
// By hand: echo '["limits"]' | node tests/sheet-pull-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const dist = (name, file) => pathToFileURL(path.join(path.dirname(require.resolve(`${name}/package.json`)), file)).href;
const modules = { '@hotwired/stimulus': dist('@hotwired/stimulus', 'dist/stimulus.js'), bootstrap: dist('bootstrap', 'dist/js/bootstrap.esm.js'), '@popperjs/core': dist('@popperjs/core', 'dist/esm/index.js'), '@symfony/ux-live-component': 'data:text/javascript,export const getComponent = async () => ({ on() {}, off() {} });' };

registerHooks({
    resolve(specifier, context, next) {
        return modules[specifier] === undefined ? next(specifier, context) : { url: modules[specifier], format: 'module', shortCircuit: true };
    },
});

const HANDLE = '<template id="sheet-handle"><button type="button" class="sheet-handle" aria-label="Close"></button></template>';
const shell = (id, attributes, inside) => `<div class="modal fade" id="${id}" tabindex="-1" ${attributes}><div class="modal-dialog modal-dialog-scrollable"><div class="modal-content">${inside}</div></div></div>`;
const { window } = new JSDOM(`<!doctype html><html><body data-controller="players-card">
    <a id="anna" href="/anna" data-player-card="/card/anna">Anna</a><a id="tom" href="/tom" data-player-card="/card/tom">Tom</a>
    <div class="puzzle-row" id="harbour"><img id="somebody" src="/somebody.jpg"><a id="harbour-picture" href="/harbour?people=2" data-opens-puzzle-card="/card/harbour" data-card-name="Harbour" data-card-facts="500 pieces" data-card-box="two"><img id="harbour-box" src="/box.jpg"></a>
        <a id="harbour-name" class="puzzle-row-name" href="/harbour?people=2" data-opens-puzzle-card="/card/harbour" data-card-name="Harbour" data-card-facts="500 pieces" data-card-box="two">Harbour</a></div>
    <div class="puzzle-row"><a id="lake-name" class="puzzle-row-name" href="/lake" data-opens-puzzle-card="/card/lake" data-card-name="A lake with a name that needs a smaller size" data-card-facts="1000 pieces" data-card-box="under"><img id="lake-box" src="/img/placeholder-puzzle.jpg">Lake</a></div>
    <div class="puzzle-row"><span class="puzzle-row-picture"><img id="moon-box" src="/moon.jpg"></span><a id="moon-name" class="puzzle-row-name" href="/moon" data-opens-puzzle-card="/card/moon" data-card-name="Moon" data-card-facts="99 pieces" data-card-box="none">Moon</a></div>
    <article class="hf-card" id="busy"><a class="hf-thumb" id="cover" href="/hill" data-opens-puzzle-card="/card/hill" data-card-name="Hill" data-card-facts="500 pieces" data-card-box="one"><img id="cover-picture" src="/hill.jpg"></a>
        <a class="hf-thumb" id="other-cover" href="/bay" data-opens-puzzle-card="/card/bay" data-card-name="Bay" data-card-facts="500 pieces" data-card-box="one"><img id="other-cover-picture" src="/bay.jpg"></a>
        <ul><li class="hf-compact" id="hill-row"><a href="/hill" data-opens-puzzle-card="/card/hill" data-card-name="Hill" data-card-facts="500 pieces" data-card-box="one"><img src="/hill.jpg"></a><a class="hf-compact-puzzle" id="hill-name" href="/hill" data-opens-puzzle-card="/card/hill" data-card-name="Hill" data-card-facts="500 pieces" data-card-box="one">Hill</a></li></ul></article>
    <template id="puzzle-card-waiting"><div class="waits"><span data-waiting-picture></span><h2 id="puzzle-card-name"><a href="#" data-puzzle-card-page><span data-waiting-name></span></a></h2><span data-waiting-facts></span><i data-waiting-box></i><i data-waiting-numbers></i><a href="#" data-puzzle-card-add="/add/00000000-0000-0000-0000-000000000000">Add</a></div></template>
    <template id="player-card-waiting"><div>shapes</div></template>${HANDLE}
    ${shell('look', 'data-sheet="look"', `<div class="modal-body">
        <p id="text">Words</p><div data-sheet-grip id="name">Name</div><input id="range" type="range"><canvas id="chart"></canvas><textarea id="comment"></textarea>
        <div id="photos" style="overflow-x: auto"><img id="photo"></div><ul id="tiles"><li id="tile" draggable="true">1</li></ul>
        <div id="reorder" data-touch="none">2</div><div id="list" popover="manual"><p id="line">Edit</p></div>
        <div id="notes" style="overflow-y: auto"><p id="note">Long</p></div></div>`)}
    ${shell('end-the-round', '', '<div class="modal-body" id="end">End the round?</div>')}
    ${shell('dynamic-modal-container', '', '<div class="modal-body">From the server</div>')}
    ${shell('over', 'data-sheet="look"', '<div class="modal-body" id="members">Members only</div>')}
</body></html>`, { url: 'https://msp.test/en/players', pretendToBeVisual: true });

let phone = true;
let still = false;
window.matchMedia = (query) => ({ addEventListener() {}, removeEventListener() {}, get matches() { return query.includes('reduced-motion') ? still : (query.includes('max-width') ? phone : !phone); } });
window.scrollTo = () => {};
// Nor does it know touch-action
const { getComputedStyle } = window;
window.getComputedStyle = (element, pseudo) => {
    const style = getComputedStyle(element, pseudo);

    return element.dataset?.touch === undefined ? style : Object.create(style, { touchAction: { value: element.dataset.touch } });
};
// Nor animations: what goes with one is put on the element itself by its own scenario
window.Element.prototype.animate = () => ({ cancel() {} });
globalThis.window = window;
for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'CSS', 'getComputedStyle', 'DOMParser', 'SVGElement', 'ShadowRoot']) {
    globalThis[name] ??= window[name];
}
globalThis.document = window.document;
globalThis.Element = window.Element;
globalThis.Event = window.Event;
globalThis.CustomEvent = window.CustomEvent;

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { document } = window;
const $ = (selector) => document.querySelector(selector);
// The photo row is wider than the screen; jsdom lays nothing out
Object.defineProperty($('#photos'), 'scrollWidth', { value: 900 });
Object.defineProperty($('#photos'), 'clientWidth', { value: 300 });

const { Application } = await import('@hotwired/stimulus');
const { Modal } = await import('bootstrap');
const { installNativeSheets } = await import('../assets/native_sheets.js');
const { settleHeight } = await import('../assets/sheet_pull.js');
const { default: PlayersCard } = await import('../assets/controllers/players_card_controller.js');
const application = new Application(document.documentElement);
await application.start();
application.register('players-card', PlayersCard);
await clock.advance(20);
installNativeSheets(Modal, window);
document.addEventListener('click', (event) => event.target.closest('a') && event.preventDefault());

const click = async (element) => {
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await clock.advance(1);
};

/** A finger: `path` = [dx, dy, ms] from where it started. Says how far the sheet was at the end and whether the page may scroll.
 * `from`: how far from the left edge; `liftsAt`: where it lifts, its last place without it; `lifts`: which finger (0 is the one that pulls) */
function finger(element, sheet, path, { up = true, touches = 1, from = 100, rests = 0, liftsAt = path.at(-1)?.[1] ?? 0, lifts = 0 } = {}) {
    let time = 1000;
    let kept = false;
    const say = (type, x, y) => {
        const event = new window.Event(type, { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'touches', { value: type === 'touchend' ? [] : Array.from({ length: touches }, () => ({ clientX: x, clientY: y, identifier: 0 })) });
        Object.defineProperty(event, 'changedTouches', { value: [{ clientX: x, clientY: y, identifier: type === 'touchend' ? lifts : 0 }] });
        Object.defineProperty(event, 'timeStamp', { value: time });
        element.dispatchEvent(event);
        kept ||= event.defaultPrevented;
    };
    say('touchstart', from, 100);
    path.forEach(([dx, dy, ms]) => { time += ms; say('touchmove', from + dx, 100 + dy); });
    const moved = sheet.style.transform;

    if (up) {
        time += rests;
        say('touchend', from, 100 + liftsAt);
    }

    return { moved, kept };
}

const SLOW = (distance) => [[0, 8, 100], [0, 8 + distance / 2, 400], [0, 8 + distance, 400]];
const FLICK = (distance) => [[0, 8, 10], [0, 8 + distance, 20]];
const sheetOf = (id) => $(`#${id} .modal-content`);
const open = async (id) => { Modal.getOrCreateInstance($(`#${id}`)).show(); await clock.advance(50); };
const isOpen = (id) => $(`#${id}`).classList.contains('show');
const shut = async (id) => { if (isOpen(id)) { Modal.getInstance($(`#${id}`)).hide(); } await clock.advance(400); };
const card = () => $('.players-card-layer');
const cardIsOpen = () => card() !== null && !card().hidden && !card().classList.contains('is-leaving');
const native = (on) => { window.isNativeApp = on; };

const scenarios = {
    async limits() {
        const closed = {};

        for (const [name, path] of Object.entries({ 97: SLOW(97), 96: SLOW(96), 'flick 25': FLICK(25), 'flick 24': FLICK(24), 'slow 25': SLOW(25), up: [[0, -30, 100]], sideways: [[30, 12, 100], [40, 200, 100]] })) {
            await open('look');
            finger($('#text'), sheetOf('look'), path);
            closed[name] = !isOpen('look');
            await shut('look');
        }

        return closed;
    },

    // How a finger really comes: [px from its start, ms since the event before]
    async flicks() {
        const RECORDED = [[0, 16, 134], [0, 35, 16], [0, 52.7, 17], [0, 60, 17]];
        const ways = {
            'a steady 1 px/ms, its last step cut short (iPhone, recorded)': [RECORDED],
            'the same, then the finger rests for 50 ms': [RECORDED, 50],
            '80 px slowly': [[[0, 8, 60], ...Array.from({ length: 20 }, (_, i) => [0, 8 + 4 * (i + 1), 16])]],
            'faster and faster': [[[0, 8, 16], [0, 9, 16], [0, 11, 16], [0, 16, 16], [0, 26, 16], [0, 42, 16]]],
            'down fast and up again': [[[0, 8, 16], [0, 40, 16], [0, 80, 16], [0, 70, 16]]],
            'a page that hangs, two events': [[[0, 8, 10], [0, 98, 120]]],
        };
        const closed = {};

        for (const [name, [path, rests]] of Object.entries(ways)) {
            await open('look');
            finger($('#text'), sheetOf('look'), path, { rests });
            closed[name] = !isOpen('look');
            await shut('look');
        }

        return closed;
    },

    // A page that hung hears of the way in one move: [how far the sheet was at the end, closed]
    async oneMove() {
        const rests = Array.from({ length: 5 }, (_, i) => [0, i % 2, 100]);
        const ways = {
            'a flick': [[0, 60, 60]],
            'its smallest, 33 px': [[0, 33, 40]],
            '32 px': [[0, 32, 40]],
            'far enough, slowly': [[0, 105, 600]],
            '90 px slowly': [[0, 98, 600]],
            'one small move': [[0, 10, 100]],
            'a rest on the handle, then slowly': [...rests, ...Array.from({ length: 12 }, (_, i) => [0, 5 * (i + 1), 16])],
            'a rest on the handle, then a flick': [...rests, [0, 50, 50]],
            'down and up again in the next': [[0, 120, 60], [0, 0, 60]],
        };
        const facts = {};

        for (const [name, path] of Object.entries(ways)) {
            await open('look');
            facts[name] = [finger($('#look .sheet-handle'), sheetOf('look'), path).moved, !isOpen('look')];
            await shut('look');
        }

        await open('look');
        $('#look .modal-body').scrollTop = 200;
        facts['the content, not at its top'] = [finger($('#text'), sheetOf('look'), [[0, 60, 60]]).moved, !isOpen('look')];
        $('#look .modal-body').scrollTop = 0;
        await shut('look');

        return facts;
    },

    // The page missed the finger's last moves: [where the sheet was seen, closed]
    async lifts() {
        const ways = {
            'a flick, lifted further down': [SLOW(70), { liftsAt: 160, rests: 40 }],
            'one move, then further down': [[[0, 20, 60]], { liftsAt: 160, rests: 60 }],
            'slowly, lifted 97 px down': [SLOW(80), { liftsAt: 105, rests: 400 }],
            'slowly, lifted 96 px down': [SLOW(80), { liftsAt: 104, rests: 400 }],
            'a flick told ahead of the finger (Android, recorded)': [[[0, 27, 13], [0, 54, 17], [0, 77, 18], [0, 101, 16]], { liftsAt: 99, rests: 25 }],
            'the same, 9 px ahead': [[[0, 14, 9], [0, 36, 11], [0, 61, 16], [0, 83, 15], [0, 108, 18]], { liftsAt: 99, rests: 21 }],
            'the page heard it going back up': [[[0, 60, 30], [0, 90, 16], [0, 80, 16]], { liftsAt: 78, rests: 10 }],
            'the same, lifted lower again': [[[0, 60, 30], [0, 90, 16], [0, 80, 16]], { liftsAt: 95, rests: 10 }],
            'down fast, lifted on its way back up': [FLICK(60), { liftsAt: 40, rests: 60 }],
            '100 px, lifted at 90': [SLOW(100), { liftsAt: 98, rests: 100 }],
            'a page that hangs, lifted 1 px further': [[[0, 100, 150]], { liftsAt: 101, rests: 5 }],
            'no move heard': [[], { liftsAt: 200, rests: 60 }],
            'another finger lifts far down': [SLOW(40), { liftsAt: 300, lifts: 1, rests: 100 }],
        };
        const facts = {};

        for (const [name, [path, how]] of Object.entries(ways)) {
            await open('look');
            facts[name] = [finger($('#look .sheet-handle'), sheetOf('look'), path, how).moved, !isOpen('look')];
            await shut('look');
        }

        return facts;
    },

    async spring() {
        await open('look');
        const sheet = sheetOf('look');
        const { moved } = finger($('#text'), sheet, SLOW(60));
        const back = [sheet.style.transform, sheet.style.transition];
        await clock.advance(200);
        const rest = [sheet.style.transform, sheet.style.transition];
        still = true;
        finger($('#text'), sheet, SLOW(60));
        const atOnce = sheet.style.transition;
        still = false;
        await shut('look');

        return { moved, back, rest, atOnce };
    },

    async theirs() {
        await open('look');
        const sheet = sheetOf('look');
        const moves = (selector, options) => finger($(selector), sheet, SLOW(40), { ...options }).moved !== '';
        const facts = {};

        for (const selector of ['#text', '#range', '#chart', '#photo', '#tile', '#reorder', '#line', '#comment']) {
            facts[selector] = moves(selector);
            await clock.advance(200);
        }

        $('#comment').focus();
        facts['#comment, typing'] = moves('#comment');
        $('#comment').blur();
        await clock.advance(200);
        $('#notes').scrollTop = 30;
        facts['#note, scrolled'] = moves('#note');
        facts['two fingers'] = moves('#text', { touches: 2 });
        await shut('look');

        return facts;
    },

    // The iPhone's swipe back over the handle: [the page keeps the finger, closed]
    async swipeBack() {
        const root = document.documentElement;
        const BACK = [[7, 1, 16], [40, 3, 16], [250, 9, 150]];
        const facts = {};
        const tries = async (name, from, path) => {
            await open('look');
            facts[name] = [finger($('#look .sheet-handle'), sheetOf('look'), path, { from }).kept, !isOpen('look')];
            await shut('look');
        };

        await tries('a browser', 5, BACK);
        root.className = 'native-app platform-android';
        await tries('Android', 5, BACK);
        root.className = 'native-app';
        await tries('the iPhone app', 5, BACK);
        await tries('not from the edge', 100, BACK);
        await tries('a pull from the edge', 5, SLOW(120));
        await tries('a pull from the edge, sideways first', 5, [[4, 1, 16], [6, 4, 16], [6, 60, 100], [8, 160, 200]]);
        document.body.classList.add('links-as-before');
        await tries('a page of an online event', 5, BACK);
        document.body.classList.remove('links-as-before');
        root.className = '';

        return facts;
    },

    async scrolled() {
        await open('look');
        const sheet = sheetOf('look');
        $('#look .modal-body').scrollTop = 200;
        const facts = {
            content: finger($('#text'), sheet, SLOW(40)),
            name: finger($('#name'), sheet, [[0, 4, 50]], { up: false }).kept,
        };
        await clock.advance(200);
        facts.nameMoves = finger($('#name'), sheet, SLOW(40)).moved;
        await clock.advance(200);
        finger($('#look .sheet-handle'), sheet, SLOW(120));
        facts.handleCloses = !isOpen('look');
        $('#look .modal-body').scrollTop = 0;
        await shut('look');

        return facts;
    },

    async window() {
        await open('look');
        const sheet = sheetOf('look');
        const first = sheet.firstElementChild;
        const facts = { first: [first.tagName, first.className, first.getAttribute('aria-label')], android: sheet.hasAttribute('data-native-prevent-pull-to-refresh') };
        await click(first);
        facts.dim = $('.modal-backdrop')?.classList.contains('is-leaving');
        facts.tapCloses = !isOpen('look');
        await clock.advance(400);
        facts.dimGone = $('.modal-backdrop') === null;
        await open('look');
        facts.dimBack = !$('.modal-backdrop').classList.contains('is-leaving');
        facts.handles = sheet.querySelectorAll('.sheet-handle').length;
        facts.coming = document.body.classList.contains('sheet-coming');
        // Something asks first
        const ask = (event) => event.preventDefault();
        $('#look').addEventListener('hide.bs.modal', ask);
        finger($('#text'), sheet, SLOW(200));
        facts.refused = [isOpen('look'), sheet.style.transform, $('.modal-backdrop').classList.contains('is-leaving')];
        $('#look').removeEventListener('hide.bs.modal', ask);
        await shut('look');

        return facts;
    },

    // Closed before it was fully there, then an ordinary one
    async closedWhileComing() {
        const say = (type) => $('#look').dispatchEvent(new window.Event(type, { bubbles: true }));
        const coming = () => document.body.classList.contains('sheet-coming');
        say('show.bs.modal');
        const facts = [coming()];
        say('hidden.bs.modal');
        facts.push(coming());
        say('show.bs.modal');
        Modal.getOrCreateInstance($('#end-the-round')).show();
        facts.push(coming());
        await clock.advance(50);
        await shut('end-the-round');

        return facts;
    },

    async asBefore() {
        await open('end-the-round');
        const sheet = sheetOf('end-the-round');
        const { moved, kept } = finger($('#end'), sheet, SLOW(200));
        const facts = { handles: sheet.querySelectorAll('.sheet-handle').length, moved, kept, open: isOpen('end-the-round') };
        await shut('end-the-round');
        // The one from the server: no sheet, then its content is one, then the next is none
        const keepsThePage = () => sheetOf('dynamic-modal-container').hasAttribute('data-native-prevent-pull-to-refresh');
        await open('dynamic-modal-container');
        facts.shared = [keepsThePage()];
        $('#dynamic-modal-container').setAttribute('data-sheet', 'look');
        await clock.advance(1);
        facts.shared.push(keepsThePage());
        await shut('dynamic-modal-container');
        $('#dynamic-modal-container').removeAttribute('data-sheet');
        await clock.advance(1);
        facts.shared.push(keepsThePage());
        phone = false;
        await open('look');
        facts.wide = [finger($('#text'), sheetOf('look'), SLOW(200)).moved, isOpen('look')];
        await shut('look');
        phone = true;

        return facts;
    },

    async card() {
        native(true);
        await click($('#anna'));
        const dialog = $('.players-card-dialog');
        const first = dialog.firstElementChild;
        const facts = { first: [first.className, first.getAttribute('aria-label')], focus: null };
        $('#player-card').dispatchEvent(new window.CustomEvent('turbo:frame-load', { bubbles: true }));
        facts.focus = document.activeElement === dialog;
        await click(first);
        facts.goesDown = [cardIsOpen(), card().hidden, document.activeElement.id];
        // Another person while it still goes
        await click($('#tom'));
        facts.next = [cardIsOpen(), $('#player-card').getAttribute('src'), document.querySelectorAll('#player-card').length];
        await clock.advance(400);
        facts.stays = cardIsOpen();
        const { moved } = finger($('#player-card'), dialog, SLOW(97));
        facts.pulled = [moved, cardIsOpen(), card().hidden, dialog.style.transform];
        await clock.advance(200);
        facts.gone = [card().hidden, $('#player-card')];
        await click($('#anna'));
        finger($('#player-card'), dialog, SLOW(96));
        facts.short = [cardIsOpen(), dialog.style.transition];
        await clock.advance(200);
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
        await clock.advance(200);
        facts.escape = card().hidden;
        still = true;
        await click($('#anna'));
        await click(card().querySelector('.sheet-handle'));
        facts.still = card().hidden;
        still = false;

        return facts;
    },

    async puzzle() {
        native(false);
        // jsdom loads no picture
        for (const [property, value] of Object.entries({ complete: true, naturalWidth: 400, naturalHeight: 300, currentSrc: 'https://msp.test/box.jpg' })) {
            ['#somebody', '#harbour-box', '#lake-box', '#moon-box'].forEach((image) => Object.defineProperty($(image), property, { value: property === 'currentSrc' ? $(image).src : value }));
        }
        const parts = () => [...$('#puzzle-card').querySelectorAll('[data-waiting-box], [data-waiting-numbers]')].map((part) => (part.dataset.waitingBox === undefined ? 'numbers' : `box${part.className && ` ${part.className}`}`));
        await click($('#harbour-picture'));
        const facts = {
            opened: [cardIsOpen(), $('#puzzle-card').getAttribute('src'), $('.players-card-dialog').getAttribute('aria-labelledby')],
            waits: [$('[data-waiting-name]').textContent, $('[data-waiting-facts]').textContent, $('[data-puzzle-card-page]').getAttribute('href'), $('[data-puzzle-card-add]').getAttribute('href')],
            row: $('#harbour').classList.contains('is-on-its-card'),
            two: parts(),
            picture: [...$('[data-waiting-picture]').children].map(({ src, width, height }) => [src, width, height]),
        };
        // The card is there: its ways to the page are the row's
        $('#puzzle-card').innerHTML = '<a data-puzzle-card-page href="/harbour">Open</a><span id="big"><a data-photo-viewer-target="item" href="/big.jpg">Big</a></span>';
        $('#puzzle-card').dispatchEvent(new window.CustomEvent('turbo:frame-load', { bubbles: true }));
        facts.address = $('[data-puzzle-card-page]').getAttribute('href');
        // The big picture lies over it: neither a key nor the tap that closes it reaches the card
        document.body.insertAdjacentHTML('beforeend', '<div class="lg-container"><p id="viewer">Big</p></div>');
        document.documentElement.classList.add('lg-on');
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
        document.documentElement.classList.remove('lg-on');
        window.dispatchEvent(new window.MouseEvent('pointerdown'));
        await click($('#viewer'));
        facts.underTheViewer = cardIsOpen();
        const rings = [];
        const { focus } = window.HTMLElement.prototype;
        window.HTMLElement.prototype.focus = function (options) { rings.push(options.focusVisible); focus.call(this, options); };
        $('#big').dispatchEvent(new window.CustomEvent('lgAfterClose'));
        facts.focusAfterTheViewer = [document.activeElement.textContent, rings.pop() === false];
        document.activeElement.blur();
        window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
        $('#big').dispatchEvent(new window.CustomEvent('lgAfterClose'));
        facts.focusAfterAKey = [document.activeElement.textContent, rings.pop() === false];
        window.HTMLElement.prototype.focus = focus;
        window.dispatchEvent(new window.MouseEvent('pointerdown'));
        $('.lg-container').remove();
        // The name of the same row closes it
        await click($('#harbour-name'));
        facts.sameRow = [cardIsOpen(), document.activeElement.id, $('#harbour').classList.contains('is-on-its-card')];
        await click($('#lake-name'));
        // The one of a puzzle without a picture is none
        facts.under = [parts(), $('#puzzle-card h2').classList.contains('is-long'), $('[data-waiting-picture] img')];
        // Its picture is no link of its own: the name's lies over the whole row (puzzle/_row_compact.html.twig)
        await click($('#moon-name'));
        facts.covered = $('[data-waiting-picture] img').getAttribute('src');
        facts.none = [parts(), $('[data-waiting-numbers]').className, $('#puzzle-card h2').classList.contains('is-long'), document.querySelectorAll('#puzzle-card').length];
        // One card at a time, of a person too
        await click($('#anna'));
        facts.person = [cardIsOpen(), $('#puzzle-card'), $('#player-card').getAttribute('src'), $('.players-card-dialog').getAttribute('aria-labelledby')];
        await click($('.players-card-scrim'));

        return facts;
    },

    // Several puzzles on one card of Home's feed: the picture and the row are the ones of the tapped puzzle
    async feed() {
        native(false);
        ['#cover-picture', '#other-cover-picture'].forEach((image) => Object.entries({ complete: true, naturalWidth: 400, naturalHeight: 300, currentSrc: $(image).src }).forEach(([property, value]) => Object.defineProperty($(image), property, { value })));
        const marked = () => [...document.querySelectorAll('.is-on-its-card')].map(({ id }) => id);
        const facts = {};
        await click($('#other-cover'));
        facts.cover = [$('#puzzle-card').getAttribute('src'), $('[data-waiting-picture] img').src, marked()];
        // The same puzzle in the opened list is another row: it opens there
        await click($('#cover'));
        await click($('#hill-name'));
        facts.row = [cardIsOpen(), $('#puzzle-card').getAttribute('src'), marked()];
        await click($('.players-card-scrim'));

        return facts;
    },

    // In the apps it is the player's card's sheet: a pull closes it, and its height goes over to the one that comes
    async puzzlePulled() {
        native(true);
        await click($('#harbour-name'));
        const dialog = $('.players-card-dialog');
        const facts = { handle: dialog.firstElementChild.className };
        finger($('#puzzle-card'), dialog, SLOW(96));
        facts.short = cardIsOpen();
        await clock.advance(200);
        const { moved } = finger($('#puzzle-card'), dialog, SLOW(97));
        facts.pulled = [moved, cardIsOpen(), card().hidden];
        await clock.advance(200);
        facts.gone = [card().hidden, $('#puzzle-card'), $('#harbour').classList.contains('is-on-its-card')];
        await click($('#harbour-name'));
        const frame = $('#puzzle-card');
        const heights = [];
        Object.defineProperty(dialog, 'offsetHeight', { configurable: true, get: () => (frame.textContent === 'Harbour' ? 472 : 428) });
        dialog.animate = ([from, to]) => heights.push([from.height, to.height]);
        const newFrame = document.createElement('turbo-frame');
        newFrame.textContent = 'Harbour';
        const detail = { newFrame, render: (current, next) => current.replaceChildren(...next.childNodes) };
        frame.dispatchEvent(new window.CustomEvent('turbo:before-frame-render', { bubbles: true, detail }));
        detail.render(frame, newFrame);
        facts.settles = heights;
        delete dialog.offsetHeight;
        delete dialog.animate;
        await click($('.players-card-scrim'));
        await clock.advance(400);

        return facts;
    },

    // What still follows the link: `true` = the script left the click alone
    async puzzleLink() {
        native(false);
        const leftAlone = async (options = {}) => {
            const event = new window.MouseEvent('click', { bubbles: true, cancelable: true, ...options });
            let answered = null;
            // Above <body>, where the script listens
            document.documentElement.addEventListener('click', () => { answered = event.defaultPrevented; }, { once: true });
            $('#harbour-name').dispatchEvent(event);
            await clock.advance(1);
            const left = answered === false && !cardIsOpen();

            if (cardIsOpen()) {
                await click($('.players-card-scrim'));
            }

            return left;
        };
        const facts = { tap: await leftAlone(), ctrl: await leftAlone({ ctrlKey: true }), cmd: await leftAlone({ metaKey: true }), shift: await leftAlone({ shiftKey: true }), middle: await leftAlone({ button: 1 }) };
        document.body.classList.add('links-as-before');
        facts.onlineEvent = await leftAlone();
        await click($('#anna'));
        facts.personThere = cardIsOpen();
        await click($('.players-card-scrim'));
        document.body.classList.remove('links-as-before');
        const waiting = $('#puzzle-card-waiting');
        waiting.remove();
        facts.noWaitingCard = await leftAlone();
        document.body.append(waiting);

        return facts;
    },

    // The pages of online events, in the apps: gone at once however it is closed, only a pull slides
    async cardOfAnOnlineEvent() {
        native(true);
        document.body.classList.add('links-as-before');
        const ways = {
            handle: () => click(card().querySelector('.sheet-handle')),
            beside: () => click($('.players-card-scrim')),
            escape: () => document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' })),
            pull: () => finger($('#player-card'), $('.players-card-dialog'), SLOW(97)),
        };
        const facts = {};

        for (const [name, way] of Object.entries(ways)) {
            await click($('#anna'));
            await way();
            facts[name] = card().hidden;
            await clock.advance(400);
        }

        facts.pulled = card().hidden;
        await click($('#anna'));
        const { moved } = finger($('#player-card'), $('.players-card-dialog'), [[0, 60, 60]]);
        facts.oneMove = [moved, cardIsOpen()];
        finger($('#player-card'), $('.players-card-dialog'), SLOW(40), { liftsAt: 200, rests: 40 });
        facts.lifts = cardIsOpen();
        await click($('.players-card-scrim'));
        await clock.advance(400);
        document.body.classList.remove('links-as-before');

        return facts;
    },

    // The card's content is 44px lower than its grey shapes: in the apps the sheet goes down, in a browser it is as before
    async cardSettles() {
        const settles = async (app) => {
            native(app);
            await click($('#anna'));
            const dialog = $('.players-card-dialog');
            const frame = $('#player-card');
            const moved = [];
            Object.defineProperty(dialog, 'offsetHeight', { configurable: true, get: () => (frame.textContent === 'Anna' ? 384 : 428) });
            dialog.animate = ([from, to]) => moved.push([from.height, to.height]);
            const newFrame = document.createElement('turbo-frame');
            newFrame.innerHTML = 'Anna<turbo-frame id="inner"></turbo-frame>';
            const detail = { newFrame, render: (current, next) => current.replaceChildren(...next.childNodes) };
            frame.dispatchEvent(new window.CustomEvent('turbo:before-frame-render', { bubbles: true, detail }));
            detail.render(frame, newFrame);
            const inner = { render: 'its own' };
            $('#inner').dispatchEvent(new window.CustomEvent('turbo:before-frame-render', { bubbles: true, detail: inner }));
            await click($('.players-card-scrim'));
            await clock.advance(400);

            return [frame.textContent, moved, inner.render];
        };

        const facts = { app: await settles(true), browser: await settles(false) };
        document.body.classList.add('links-as-before');
        facts.onlineEvent = await settles(true);
        document.body.classList.remove('links-as-before');

        return facts;
    },

    async under() {
        native(true);
        await click($('#anna'));
        await open('over');
        finger($('#members'), sheetOf('over'), SLOW(120));
        const facts = { closed: [isOpen('over'), cardIsOpen()], dim: $('.modal-backdrop').classList.contains('is-leaving') };
        await clock.advance(400);
        facts.after = cardIsOpen();
        await click($('.players-card-scrim'));
        await clock.advance(200);
        facts.cardClosed = card().hidden;

        return facts;
    },

    // The content that took the place of the shapes: [px before, px now]; jsdom lays nothing out and moves nothing
    async settles() {
        const step = (before, now) => {
            let moved = null;
            const sheet = document.createElement('div');
            Object.defineProperty(sheet, 'offsetHeight', { value: now });
            sheet.animate = ([from, to], { duration }) => { moved = [from.height, to.height, duration]; };
            settleHeight(sheet, before, window);

            return moved;
        };
        const facts = { lower: step(704, 425), same: step(704, 704), higher: step(428, 472) };
        phone = false;
        facts.wide = step(704, 425);
        phone = true;
        still = true;
        facts.still = step(704, 425);
        still = false;

        return facts;
    },

    // The layer is made once: a page of its own for a browser, where there is no handle
    // The dark behind it: [while it is pulled, how it goes from there, what is left on the element at once and later]
    async dim() {
        const pull = async (from, sheet, element, down, { taken = false } = {}) => {
            Object.defineProperty(sheet, 'offsetHeight', { configurable: true, value: 300 });
            const goes = [];
            element.animate = ([first, last], { duration, fill }) => {
                const motion = [Number(first.opacity), last.opacity, duration, fill ?? 'none'];
                goes.push(motion);

                return { cancel: () => motion.push('over') };
            };
            const left = () => [element.style.opacity, element.style.transition];
            finger(from, sheet, SLOW(down), { up: false });
            const pulled = left();
            const lifts = new window.Event(taken ? 'touchcancel' : 'touchend', { bubbles: true });
            Object.defineProperty(lifts, 'timeStamp', { value: 9999 });
            from.dispatchEvent(lifts);
            const after = left();
            await clock.advance(400);

            return [pulled, goes, after];
        };
        const dim = () => $('body > .modal-backdrop');
        const facts = {};
        const styles = document.createElement('style');
        // Bootstrap's on the website; the apps' is a see-through colour at 1, as the card's is everywhere
        styles.textContent = '.modal-backdrop { opacity: .4; } .players-card-scrim { opacity: 1; }';
        document.head.append(styles);
        window.nativePlatform = 'android';
        await open('look');
        facts.back = await pull($('#text'), sheetOf('look'), dim(), 75);
        facts.taken = await pull($('#text'), sheetOf('look'), dim(), 75, { taken: true });
        await open('over');
        facts.under = await pull($('#members'), sheetOf('over'), dim(), 75);
        await shut('over');
        // Something asks first
        const ask = (event) => event.preventDefault();
        $('#look').addEventListener('hide.bs.modal', ask);
        facts.refused = await pull($('#text'), sheetOf('look'), dim(), 150);
        $('#look').removeEventListener('hide.bs.modal', ask);
        facts.closes = await pull($('#text'), sheetOf('look'), dim(), 150);
        facts.closed = !isOpen('look');
        await open('look');
        // Back, with the finger still on it
        const held = dim();
        finger($('#text'), sheetOf('look'), SLOW(75), { up: false });
        facts.held = held.style.opacity;
        await shut('look');
        facts.shutWhileHeld = [held.style.opacity, held.style.transition];
        $('#text').dispatchEvent(new window.Event('touchcancel', { bubbles: true }));
        await open('look');
        const desk = document.createElement('div');
        desk.dataset.controller = 'results-desk';
        document.body.append(desk);
        facts.resultsDesk = await pull($('#text'), sheetOf('look'), dim(), 75);
        desk.remove();
        still = true;
        facts.still = await pull($('#text'), sheetOf('look'), dim(), 75);
        still = false;
        window.nativePlatform = 'ios';
        facts.iPhoneApp = await pull($('#text'), sheetOf('look'), dim(), 75);
        await shut('look');
        window.nativePlatform = 'web';
        native(false);
        await click($('#anna'));
        const scrim = $('.players-card-scrim');
        facts.browser = await pull($('#player-card'), $('.players-card-dialog'), scrim, 150);
        document.body.classList.add('links-as-before');
        await click($('#anna'));
        facts.onlineEvent = await pull($('#player-card'), $('.players-card-dialog'), scrim, 75);
        document.body.classList.remove('links-as-before');
        await click(scrim);
        styles.remove();

        return facts;
    },

    // The two with a pull of their own: [while it is pulled, how the dark goes from there, whether it is still there after 250 ms, what is left on it], let go early and late
    async dimOfTheirOwn() {
        const { default: FilterSheet } = await import('../assets/controllers/filter_sheet_controller.js');
        const { default: AchievementSheet } = await import('../assets/controllers/achievement_sheet_controller.js');
        application.register('filter-sheet', FilterSheet);
        application.register('achievement-sheet', AchievementSheet);
        native(false);
        window.nativePlatform = 'web';
        const styles = document.createElement('style');
        styles.textContent = `.modal-backdrop, .offcanvas-backdrop { opacity: .4; transition-duration: .15s; transition-delay: 0s; }
            #filters { transition-duration: .3s; transition-timing-function: ease-in-out; } .modal-dialog { transition-duration: .3s; transition-timing-function: ease; }`;
        document.head.append(styles);
        const pull = async (handle, sheet, dim, down) => {
            Object.defineProperty(sheet, 'offsetHeight', { configurable: true, value: 300 });
            const goes = [];
            dim.animate = ([first, last], { duration, easing }) => {
                const motion = [Number(first.opacity), last.opacity, duration, easing];
                goes.push(motion);

                return { cancel: () => motion.push('over') };
            };
            const say = (type, y, time) => {
                const event = new window.Event(type, { bubbles: true, cancelable: true });
                Object.entries({ pointerId: 1, button: 0, clientY: y, timeStamp: time }).forEach(([name, value]) => Object.defineProperty(event, name, { value }));
                handle.dispatchEvent(event);
            };
            say('pointerdown', 100, 1000);
            say('pointermove', 100 + down, 1800);
            const pulled = Number(dim.style.opacity);
            say('pointerup', 100 + down, 2800);
            await clock.advance(250);
            const there = dim.isConnected;
            await clock.advance(400);

            return [pulled, goes, there, dim.style.opacity + dim.style.transition];
        };
        const facts = {};

        const place = document.createElement('div');
        place.dataset.controller = 'filter-sheet';
        place.innerHTML = '<div class="filter-bar" data-filter-sheet-target="bar"></div><div class="offcanvas offcanvas-bottom" id="filters" tabindex="-1" style="position: fixed" data-filter-sheet-target="sheet"><div id="filters-top" data-filter-sheet-target="handle"><h2 data-filter-sheet-target="title">Filters</h2></div></div>';
        document.body.append(place);
        await clock.advance(20);
        const { Offcanvas } = await import('bootstrap');
        const filters = $('#filters');
        Offcanvas.getOrCreateInstance(filters).show();
        await clock.advance(600);
        const shade = $('.offcanvas-backdrop');
        facts.filters = [await pull($('#filters-top'), filters, shade, 75), await pull($('#filters-top'), filters, shade, 150), filters.classList.contains('show')];
        place.remove();

        const shared = $('#dynamic-modal-container');
        const inside = $('#dynamic-modal-container .modal-content');
        const before = inside.innerHTML;
        inside.innerHTML = '<div data-controller="achievement-sheet"><div id="medal-top" data-achievement-sheet-target="handle"><h5 data-achievement-sheet-target="heading">Speed</h5></div><div data-achievement-sheet-target="body">What it is for</div></div>';
        // As dynamic_modal_controller.js does
        const close = () => Modal.getInstance(shared).hide();
        document.addEventListener('modal:close', close);
        await open('dynamic-modal-container');
        await clock.advance(400);
        const dialog = $('#dynamic-modal-container .modal-dialog');
        const dark = $('body > .modal-backdrop');
        facts.achievement = [await pull($('#medal-top'), dialog, dark, 75), await pull($('#medal-top'), dialog, dark, 150), isOpen('dynamic-modal-container')];
        document.removeEventListener('modal:close', close);
        inside.innerHTML = before;
        await clock.advance(20);
        styles.remove();

        return facts;
    },

    async browser() {
        native(false);
        card()?.remove();
        $('#sheet-handle').remove();
        await click($('#anna'));
        const facts = { handles: card().querySelectorAll('.sheet-handle').length };
        await click($('.players-card-scrim'));
        facts.atOnce = card().hidden;
        await click($('#anna'));
        finger($('#player-card'), $('.players-card-dialog'), SLOW(97));
        facts.pulled = [cardIsOpen(), card().hidden];
        await clock.advance(200);
        facts.gone = card().hidden;

        return facts;
    },
};

const facts = [];
for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    facts.push(await scenarios[name]());
}

process.stdout.write(JSON.stringify(facts));
process.exit(0);
