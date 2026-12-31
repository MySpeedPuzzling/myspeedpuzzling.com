// Runs assets/list_end.js and assets/list_over_keyboard.js in jsdom with the real Tom Select, for tests/ListOverKeyboardScriptTest.php.
// jsdom has no layout: every box is worked out from where it stands on the page. The numbers are Safari's on an iPhone (695 px of
// page, 365 px left above the keyboard and its bar). Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const { listHeight } = await import('../assets/list_end.js');

// A clock of its own, for Tom Select as well: nothing waits, and a busy machine changes no order
const { setImmediate } = globalThis;
const clock = { now: 0, last: 0, timers: new Map() };
globalThis.setTimeout = (run, ms = 0, ...values) => {
    clock.timers.set(++clock.last, { at: clock.now + Math.max(1, ms), run: () => run(...values) });

    return clock.last;
};
globalThis.clearTimeout = (id) => { clock.timers.delete(id); };
Object.defineProperty(globalThis, 'performance', { value: { now: () => clock.now }, configurable: true });

async function wait(ms) {
    const until = clock.now + ms;

    for (;;) {
        // What the observers have to say comes first
        await new Promise((resolve) => { setImmediate(resolve); });
        const [next] = [...clock.timers].filter(([, { at }]) => at <= until).sort(([, a], [, b]) => a.at - b.at);

        if (!next) {
            break;
        }

        clock.timers.delete(next[0]);
        clock.now = next[1].at;
        next[1].run();
    }

    clock.now = until;
}

const PAGE = 695;
const SEEN = 365;
const HEAD = 56;
const CARD = 49;
const FIELD = 48;

async function phone({ body = 'lists-to-keyboard', touch = true, app = false, row = 56, seen = SEEN, words = true, help = 0, iphone = false } = {}) {
    clock.timers.clear();
    const { window } = new JSDOM(`<!doctype html><body class="${body}" data-list-close="Close"><main><div id="content">
        ${words ? '<label for="first" id="words"><span class="field-label-text">Brand <span class="field-star">*</span></span></label>' : ''}<input type="text" id="first"><input type="text" id="second"><button type="button" id="other">Other</button></div></main></body>`, { url: 'https://msp.test/', pretendToBeVisual: true });
    const { document } = window;
    if (iphone) Object.defineProperty(window.navigator, 'userAgent', { value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X)' });
    const viewport = Object.assign(new window.EventTarget(), { height: PAGE, offsetTop: 0, scale: 1 });
    let scrollY = 0;
    // Every place a script moved the page to
    const moves = [];
    const turned = { onItsSide: false, run: () => {} };
    Object.defineProperty(viewport, 'pageTop', { get: () => scrollY });
    Object.defineProperties(window, {
        visualViewport: { value: viewport }, innerHeight: { value: PAGE }, isNativeApp: { value: app },
        scrollY: { get: () => scrollY }, matchMedia: { value: (query) => ({ matches: touch && !(turned.onItsSide && query.includes('max-width')), addEventListener: (type, run) => { if (query.includes('orientation')) turned.run = run; } }) },
    });
    document.hasFocus = () => true;
    document.documentElement.style.setProperty('--header-height', `${HEAD}px`);
    Object.defineProperty(document, 'scrollingElement', { value: document.documentElement });
    Object.defineProperties(document.documentElement, { scrollTop: { get: () => scrollY, set: (to) => { scrollY = Math.min(to, 3000 - PAGE); moves.push(scrollY); } }, scrollHeight: { get: () => 3000 } });
    document.elementsFromPoint = () => [];
    for (const name of ['window', 'document', 'Element', 'HTMLElement', 'MutationObserver', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'Event', 'navigator']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (run) => setTimeout(() => run(clock.now), 16);
    const { getComputedStyle } = window;
    globalThis.getComputedStyle = window.getComputedStyle = (element) => (element.matches?.('.create')
        ? { position: element.parentElement.classList.contains('is-lowest') || element.parentElement.querySelectorAll('.option').length < 2 ? 'static' : 'sticky', marginTop: '5px', marginBottom: '0px' }
        : getComputedStyle.call(window, element));

    const TomSelect = require('tom-select');
    const options = ['Garden at Noon', 'Garden Party', 'Garden Gate', 'Garden Wall', 'Garden Path', 'Garden Shed', 'Winter Garden', 'Harbour'].map((name) => ({ value: name, text: name }));
    const pick = (id) => new TomSelect(document.getElementById(id), { create: true, createOnBlur: true, maxItems: 1, options, render: { option_create: () => '<div class="create">Add</div>' } });
    const first = pick('first');
    const second = pick('second');
    // Where things stand on the page
    const places = new Map([[first, 500], [second, 588]]);
    const box = (element, from, height) => { element.getBoundingClientRect = () => ({ top: from() - scrollY, bottom: from() + height() - scrollY, left: 0, width: 300, height: height() }); };

    for (const [tom, top] of places) {
        box(tom.wrapper, () => top, () => FIELD);
        const content = tom.dropdown_content;
        const card = () => (content.classList.contains('is-low') ? 36 : CARD);
        const natural = () => row * content.querySelectorAll('.option').length + (content.querySelector('.create') ? card() + 5 : 0);
        const high = () => Math.min(natural(), Number.parseInt(content.style.maxHeight, 10) || 200);
        box(content, () => top + FIELD + 4, high);
        const line = () => (help > 0 && !content.querySelector('.create') && !tom.dropdown.classList.contains('is-without-help') ? help : 0);
        box(tom.dropdown, () => top + FIELD + 4, () => high() + line());

        if (help > 0) {
            tom.dropdown.insertAdjacentHTML('beforeend', '<div class="ts-list-help"></div>');
            Object.defineProperty(tom.dropdown.lastElementChild, 'offsetHeight', { get: line });
        }

        new window.MutationObserver(() => {
            content.querySelectorAll('.option').forEach((option, at) => box(option, () => top + FIELD + 4 + row * at - content.scrollTop, () => row));
            const add = content.querySelector('.create');
            if (add) box(add, () => top + FIELD + 4 + high() - card(), card);
        }).observe(content, { childList: true });
    }

    box(document.getElementById('content'), () => 100, () => 2000);

    if (words) {
        box(document.getElementById('words'), () => 476, () => 20);
        Object.defineProperty(document.getElementById('words'), 'offsetHeight', { value: 20 });
        first.control_input.id = 'first-ts-control';
        document.getElementById('words').htmlFor = 'first-ts-control';
    }

    const { installListOverKeyboard } = await import('../assets/list_over_keyboard.js');
    installListOverKeyboard();
    const { installListSwipe } = await import('../assets/list_swipe.js');
    installListSwipe();
    const keyboard = (up) => { viewport.height = up ? seen : PAGE; viewport.dispatchEvent(new window.Event('resize')); };

    return {
        document, first, second, wait, keyboard,
        tap: async (element) => {
            for (const type of ['mousedown', 'click']) element.dispatchEvent(new window.MouseEvent(type, { bubbles: true, cancelable: true, composed: true }));
            await wait(10);
        },
        type: async (tom, text) => {
            tom.control_input.value = text;
            tom.control_input.dispatchEvent(new window.Event('input', { bubbles: true }));
            tom.refreshOptions(true);
            await wait(10);
        },
        // Another head, and the browser holds on to what it likes: the page is somewhere else
        turn: async (onItsSide, head, to) => {
            turned.onItsSide = onItsSide;
            turned.run();
            await wait(100);
            document.documentElement.style.setProperty('--header-height', `${head}px`);
            scrollY = to;
            viewport.height = onItsSide ? 304 : PAGE;
            viewport.dispatchEvent(new window.Event('resize'));
        },
        scrollTo: (to) => { scrollY = to; window.dispatchEvent(new window.Event('scroll')); },
        page: () => scrollY,
        moves,
        height: (tom) => tom.dropdown_content.style.maxHeight,
        close: (tom) => tom.wrapper.querySelector('.ts-list-close'),
    };
}

const rows = (height, count, start = 0) => Array.from({ length: count }, (_, at) => ({ top: start + at * height, bottom: start + (at + 1) * height }));

/** The picker in the scanner's sheet, the page behind it at 95 */
async function inSheet() {
    const the = await phone();
    const { document, first, scrollTo } = the;
    scrollTo(95);
    // The sheet: 84 to 600. Its part that scrolls: 122 to 520, the field at 318, the end of its form 40 px under the part's end
    const sheet = document.createElement('div');
    sheet.className = 'multiscan-sheet';
    const part = document.createElement('div');
    part.className = 'multiscan-sheet-body';
    // It grows as soon as it may: its form is longer than it is
    const grown = () => (sheet.style.maxHeight ? 72 : 0);
    sheet.getBoundingClientRect = () => ({ top: 84 - grown(), bottom: 600, height: 516 + grown() });
    const content = document.getElementById('content');
    content.before(sheet);
    sheet.append(part);
    part.append(content);
    let scrolled = 0;
    Object.defineProperties(part, {
        clientHeight: { get: () => 398 + grown() }, offsetHeight: { get: () => 398 + grown() },
        scrollHeight: { get: () => Math.max(398 + grown(), 438 + (Number.parseFloat(part.style.paddingBottom) || 0)) },
        scrollTop: { get: () => scrolled, set: (to) => { scrolled = Math.min(to, part.scrollHeight - part.clientHeight); } },
    });
    part.getBoundingClientRect = () => ({ top: 122 - grown(), bottom: 520 });
    const label = document.getElementById('words');
    const place = (element, top, high) => { element.getBoundingClientRect = () => ({ top: top - scrolled - grown(), bottom: top + high() - scrolled - grown(), left: 0, width: 300, height: high() }); };
    const list = first.dropdown_content;
    const card = () => (list.classList.contains('is-low') ? 36 : CARD);
    const rowsThere = () => [...list.querySelectorAll('.option')];
    const high = () => Math.min(44 * rowsThere().length + (list.querySelector('.create') ? card() + 5 : 0), Number.parseInt(list.style.maxHeight, 10) || 200);
    place(label, 294, () => 20);
    place(first.wrapper, 318, () => FIELD);
    place(list, 370, high);
    place(first.dropdown, 370, high);
    new document.defaultView.MutationObserver(() => {
        rowsThere().forEach((option, at) => place(option, 370 + 44 * at, () => 44));
        const add = list.querySelector('.create');
        if (add) place(add, 370, card);
    }).observe(list, { childList: true });

    const asBefore = () => assert.deepEqual([scrolled, the.page(), sheet.style.maxHeight, part.style.height, part.style.paddingBottom], [0, 95, '', '', '']);

    return { ...the, sheet, part, list, asBefore };
}

const scenarios = {
    async 'a list ends inside a row, whatever the height of the rows'() {
        for (const height of [44, 56, 74, 92, 130]) {
            for (let room = 200; room <= 480; room++) {
                for (const pinned of [0, 56]) {
                    const all = rows(height, 30);
                    const end = listHeight(room, all, pinned);
                    const part = ((end - pinned) / height) % 1;
                    assert.ok(end <= room, `${height}, ${room}: never higher than the room`);
                    // Two rows are not there: the first stays whole, whatever shows of the second
                    if (room - pinned >= height * 4 / 3) assert.ok(part > 0.32 && part <= 0.5, `${height}, ${room}, ${pinned}: ${part}`);
                }
            }
        }
    },
    async 'a list that is whole, and the words of "Add as a new" after the last row, are left alone'() {
        assert.equal(listHeight(300, rows(56, 3), 56), 300);
        const card = [...rows(56, 3), { top: 168, bottom: 210, last: true }];
        assert.equal(listHeight(200, card), 200);
        assert.equal(listHeight(175, card), 137, 'only its edge would be seen: a part of the row before it instead');
    },
    async 'the tap brings the field with its words under the head, the list goes down to the keyboard'() {
        const { first, tap, type, keyboard, page, height, close } = await phone();
        await tap(first.control_input);
        assert.equal(first.isOpen, true);
        assert.equal(page(), 476 - HEAD - 8);
        keyboard(true);
        await type(first, 'garden');
        // 8 px stay free: 217 px. Under two rows and a bit of the third stands the card
        assert.equal(500 + FIELD + 4 - page(), 140);
        assert.equal(height(first), `${Math.floor(2.45 * 56 + CARD + 5)}px`);
        assert.equal(close(first).getAttribute('aria-label'), 'Close');
    },
    async 'before the keyboard is there the list keeps clear of it, and takes the room when none comes'() {
        const { first, tap, height, wait } = await phone();
        await tap(first.control_input);
        assert.ok(140 + Number.parseInt(height(first), 10) <= PAGE / 2);
        await wait(760);
        // All eight rows fit
        assert.equal(height(first), '480px');
    },
    async 'an entry is chosen: the page is back, the × gone'() {
        const { first, tap, keyboard, page, close, wait, scrollTo } = await phone();
        scrollTo(120);
        await tap(first.control_input);
        keyboard(true);
        await tap(first.dropdown_content.querySelector('.option'));
        first.blur();
        await wait(150);
        assert.equal(first.items[0], 'Garden at Noon');
        assert.equal(page(), 120);
        assert.equal(close(first), null);
    },
    async 'the × adds nothing of what was typed'() {
        const { first, tap, type, keyboard, page, close, wait } = await phone();
        await tap(first.control_input);
        keyboard(true);
        await type(first, 'gard');
        await tap(close(first));
        await wait(150);
        assert.equal(first.isOpen, false);
        assert.deepEqual(first.items, []);
        assert.equal(page(), 0);
    },
    async 'the cursor goes on to the next picker: that one is brought up, the page goes back at the end'() {
        const { first, second, tap, keyboard, page, wait, close } = await phone();
        await tap(first.control_input);
        keyboard(true);
        second.control_input.focus();
        await wait(150);
        assert.equal(page(), 588 - HEAD - 8);
        assert.equal(close(first), null);
        second.blur();
        await wait(150);
        assert.equal(page(), 0);
    },
    async 'a chosen brand gives its puzzles the focus: the browser moves nothing beside us, but does where the page is not up'() {
        const { document, first, second, tap, keyboard, page, wait } = await phone();
        const { focusNextField } = await import('../assets/list_over_keyboard.js');
        const { prototype } = document.defaultView.HTMLElement;
        const { focus } = prototype;
        const asked = [];
        prototype.focus = function (options) {
            if (this === second.control_input) asked.push(options?.preventScroll === true);
            focus.call(this, options);
        };
        const next = () => focusNextField(second.control_input, () => second.control_input.focus());

        await tap(first.control_input);
        keyboard(true);
        next();
        await wait(150);
        assert.ok(asked.length > 0 && !asked.includes(false), JSON.stringify(asked));
        assert.deepEqual([document.activeElement === second.control_input, page()], [true, 588 - HEAD - 8]);
        second.blur();
        await wait(150);
        assert.equal(Object.hasOwn(second.control_input, 'focus'), false, 'left: its next focus scrolls as always');

        // No field is up: the browser brings it into view as always
        asked.length = 0;
        next();
        await wait(150);
        assert.deepEqual([asked[0], Object.hasOwn(second.control_input, 'focus')], [false, false]);
        second.blur();
        await wait(150);

        // A field that nobody can bring up
        await tap(first.control_input);
        second.wrapper.parentElement.insertAdjacentHTML('beforeend', '<dialog open></dialog>');
        document.querySelector('dialog').append(second.wrapper);
        asked.length = 0;
        next();
        assert.deepEqual([asked.at(-1), Object.hasOwn(second.control_input, 'focus')], [false, false]);
    },
    async 'a swipe on a list whose rows are all in sight stops, every other touch goes on'() {
        // Down, up, a long list at its end, sideways, two fingers, a zoomed page, no longer to be stopped, a tap
        const swipe = ({ document }, list, moves, { fingers = 1, cancelable = true } = {}) => {
            const touch = (type, x, y) => {
                const event = new document.defaultView.Event(type, { bubbles: true, cancelable: type === 'touchmove' && cancelable });
                Object.defineProperty(event, 'touches', { value: Array.from({ length: fingers }, () => ({ clientX: x, clientY: y })) });
                list.firstElementChild.dispatchEvent(event);

                return event.defaultPrevented;
            };
            touch('touchstart', 100, 300);

            return moves.map(([x, y]) => touch('touchmove', x, y));
        };
        const down = [[101, 303], [102, 340]];
        const up = [[100, 298], [100, 250]];
        const rowsOf = ({ first }, all, seen, at = 0) => {
            Object.defineProperties(first.dropdown_content, { scrollHeight: { value: all, configurable: true }, clientHeight: { value: seen, configurable: true } });
            first.dropdown_content.scrollTop = at;

            return first.dropdown_content;
        };

        for (const app of [false, true]) {
            const the = await phone({ app });
            await the.tap(the.first.control_input);
            const short = rowsOf(the, 170, 170);
            assert.deepEqual([swipe(the, short, down), swipe(the, short, up)], [[true, true], [true, true]]);
            assert.deepEqual(swipe(the, short, [[110, 302], [160, 340]]), [false, false], 'sideways');
            assert.deepEqual(swipe(the, short, down, { fingers: 2 }), [false, false], 'two fingers');
            assert.deepEqual(swipe(the, short, down, { cancelable: false }), [false, false], 'the browser scrolls already');
            assert.deepEqual(swipe(the, short, []), [], 'a tap');
            the.document.defaultView.visualViewport.scale = 2;
            assert.deepEqual(swipe(the, short, down), [false, false], 'zoomed');
            the.document.defaultView.visualViewport.scale = 1;
            // Its style keeps the page still, and a finger that turns round scrolls it
            assert.deepEqual([swipe(the, rowsOf(the, 616, 137), down), swipe(the, rowsOf(the, 616, 137, 479), up)], [[false, false], [false, false]], 'a long list');
        }

        // Grey rows on their way are cut off, the words over them scroll where they do not fit
        const waits = await phone();
        await waits.tap(waits.first.control_input);
        const grey = rowsOf(waits, 505, 83);
        grey.style.overflowY = 'hidden';
        assert.deepEqual([swipe(waits, grey, down), swipe(waits, grey, up)], [[true, true], [true, true]], 'grey rows');
        const late = waits.document.createElement('div');
        late.className = 'ts-waiting__late';
        late.style.overflowY = 'auto';
        grey.prepend(late);
        assert.deepEqual(swipe(waits, grey, up), [true, true], 'words that fit');
        Object.defineProperties(late, { scrollHeight: { value: 200 }, clientHeight: { value: 112 } });
        assert.deepEqual(swipe(waits, grey, up), [false, false], 'words that scroll');

        // The pages that stay as they are
        const the = await phone({ body: 'links-as-before' });
        await the.tap(the.first.control_input);
        assert.deepEqual(swipe(the, rowsOf(the, 170, 170), down), [false, false]);
    },
    async 'who scrolled meanwhile stays there'() {
        const { first, tap, page, scrollTo, wait } = await phone();
        await tap(first.control_input);
        scrollTo(460);
        first.blur();
        await wait(150);
        assert.equal(page(), 460);
    },
    async 'the phone is turned with the list open: the field comes up again, its words and the × clear of the head'() {
        const { first, tap, keyboard, page, close, turn, wait, height } = await phone();
        await tap(first.control_input);
        keyboard(true);
        const up = 476 - HEAD - 8;
        assert.equal(page(), up);
        // On its side it is wider than a phone's page, and lower: no room for the words
        await turn(true, 100, up + 45);
        await wait(140);
        assert.equal(page(), up + 45, 'not before the page stands still');
        await wait(20);
        assert.equal(page(), 500 - 100 - 8);
        assert.equal(close(first), null);
        assert.equal(first.control_input.placeholder, 'Brand');
        assert.ok(108 + FIELD + 4 + Number.parseInt(height(first), 10) <= 304);
        await turn(false, HEAD, up + 45);
        await wait(200);
        assert.equal(page(), up, 'also down, and by less than a tap would move it');
        assert.notEqual(close(first), null);
        first.blur();
        await wait(150);
        assert.equal(page(), up, 'where it stood before is no place on a turned page');
    },
    async 'a phone that is turned without a field that is up moves nothing'() {
        const { first, tap, page, scrollTo, turn, wait } = await phone();
        scrollTo(120);
        await turn(true, 100, 140);
        await wait(2000);
        assert.equal(page(), 140);
        await tap(first.control_input);
        first.blur();
        await wait(150);
        await turn(false, HEAD, 130);
        await wait(2000);
        assert.equal(page(), 130);
    },
    async 'little room: the card gets lower, then it comes after the last row, and below 64 px the list is as before'() {
        for (const [seen, look] of [[SEEN, ''], [250, 'is-low'], [244, 'is-low is-lowest']]) {
            const { first, tap, type, keyboard } = await phone({ seen, words: false, row: 60 });
            await tap(first.control_input);
            keyboard(true);
            await type(first, 'garden');
            assert.equal(first.dropdown_content.className.replace('ts-dropdown-content', '').trim(), look, String(seen));
        }

        const { first, tap, type, keyboard, height } = await phone({ seen: 185, words: false });
        await tap(first.control_input);
        keyboard(true);
        await type(first, 'garden');
        assert.equal(height(first), '');
    },
    async 'the help line goes where fewer than two whole rows would stand above it'() {
        // 217 px for list and line, 150 px in the lower one
        for (const [seen, help, out, height] of [[SEEN, 58, false, Math.floor(2.45 * 56)], [SEEN, 120, true, Math.floor(3.45 * 56)], [298, 58, true, Math.floor(2.45 * 56)], [215, 58, true, 67]]) {
            const { first, tap, keyboard, type, height: high } = await phone({ seen, help });
            await tap(first.control_input);
            keyboard(true);
            const of = `${seen}, ${help}`;
            assert.equal(first.dropdown.classList.contains('is-without-help'), out, of);
            assert.equal(high(first), `${height}px`, of);
            const was = high(first);
            keyboard(true);
            assert.deepEqual([first.dropdown.classList.contains('is-without-help'), high(first)], [out, was], `${of}: measured again`);
            await type(first, 'garden');
            await type(first, '');
            assert.equal(first.dropdown.classList.contains('is-without-help'), out, `${of}: after typing`);
        }
    },
    async 'no room for the words: the name stands in the field until it is left, and a tap beside it or the keyboard\'s own key closes the list'() {
        const { document, first, tap, keyboard, page, close, wait } = await phone({ seen: 230 });
        // The first tap does not know the keyboard yet
        await tap(first.control_input);
        assert.equal(first.control_input.placeholder, '');
        keyboard(true);
        first.blur();
        keyboard(false);
        await wait(150);

        for (const leave of [() => tap(document.getElementById('content')), () => first.control_input.blur()]) {
            await tap(first.control_input);
            keyboard(true);
            assert.equal(page(), 500 - HEAD - 8);
            assert.equal(close(first), null);
            assert.equal(first.control_input.placeholder, 'Brand');
            await leave();
            await wait(150);
            keyboard(false);
            assert.deepEqual([first.isOpen, first.control_input.placeholder, page()], [false, '', 0]);
        }
    },
    async 'in the scanner\'s sheet its own part brings the field up, the page behind stays, and all is as before once it is left'() {
        const { first, tap, type, keyboard, page, height, close, wait, sheet, part, list, asBefore } = await inSheet();
        await tap(first.control_input);
        keyboard(true);
        await type(first, 'garden');
        const top = first.wrapper.getBoundingClientRect().top;
        assert.equal(sheet.getBoundingClientRect().top, 12, 'the sheet goes up as in the apps');
        assert.equal(part.style.height, '470px');
        assert.equal(part.style.getPropertyPriority('padding-bottom'), 'important', 'a `py-…` of the part would win otherwise');
        assert.equal(top, 82, 'under the sheet\'s head, its words above it');
        assert.equal(page(), 95);
        assert.equal(close(first), null, 'the sheet has an × of its own');
        assert.ok(top + FIELD + 4 + Number.parseInt(height(first), 10) <= SEEN - 8, 'above the keyboard');
        assert.ok(Number.parseInt(height(first), 10) >= 44 + 44 / 3, 'a row and a bit of the next');
        assert.equal(list.classList.contains('is-lowest'), false, '"Add as a new" stays in view');
        // Again without leaving the field: it goes back to where it was at first
        first.close(false);
        await tap(first.control_input);
        first.setTextboxValue('');
        first.blur();
        await wait(150);
        asBefore();
    },
    async 'without an × of its own the list in the sheet closes with the arrow, Escape, a tap beside it and a choice'() {
        const ways = {
            arrow: ({ first, tap }) => tap(first.control),
            Escape: ({ first }) => {
                const key = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
                Object.defineProperty(key, 'keyCode', { value: 27 });
                first.control_input.dispatchEvent(key);
            },
            beside: ({ part, tap }) => tap(part),
            choice: ({ first, tap }) => tap(first.dropdown_content.querySelector('.option')),
        };

        for (const [name, way] of Object.entries(ways)) {
            const the = await inSheet();
            await the.tap(the.first.control_input);
            the.keyboard(true);
            assert.equal(the.first.isOpen, true, name);
            await way(the);
            assert.equal(the.first.isOpen, false, name);
            assert.equal(the.first.getValue(), name === 'choice' ? 'Garden at Noon' : '', name);
            the.first.blur();
            the.keyboard(false);
            await the.wait(150);
            the.asBefore();
        }
    },
    async 'a link beside the words makes room for the x while the list is open'() {
        const { document, first, tap, keyboard, wait } = await phone();
        const link = document.createElement('a');
        document.getElementById('words').after(link);
        link.getBoundingClientRect = () => ({ top: 0, bottom: 20, left: 0, right: 90 });
        document.getElementById('other').getBoundingClientRect = () => ({ top: 700, bottom: 744, left: 0, right: 300 });
        document.defaultView.HTMLButtonElement.prototype.getBoundingClientRect = () => ({ top: 0, bottom: 44, left: 60, right: 104 });
        await tap(first.control_input);
        keyboard(true);
        assert.equal(link.style.visibility, 'hidden');
        assert.equal(document.getElementById('other').style.visibility, '', 'only what stands in its place');
        first.blur();
        await wait(150);
        assert.equal(link.style.visibility, '');
    },
    async 'Safari on an iPhone: one pixel and back once the keyboard has gone, so that the head takes its own taps'() {
        const { first, tap, keyboard, page, moves, close, wait, scrollTo } = await phone({ iphone: true });
        scrollTo(120);
        await tap(first.control_input);
        keyboard(true);
        await tap(first.dropdown_content.querySelector('.option'));
        first.blur();
        await wait(150);
        assert.deepEqual([first.items[0], close(first), page()], ['Garden at Noon', null, 120], 'back at once, as everywhere');

        moves.length = 0;
        keyboard(false);
        await wait(50);
        assert.deepEqual(moves, [121, 120]);

        // At the page's end there is no pixel below
        scrollTo(3000 - PAGE);
        await tap(first.control_input);
        keyboard(true);
        first.blur();
        await wait(150);
        moves.length = 0;
        keyboard(false);
        await wait(50);
        assert.deepEqual(moves.slice(-2), [3000 - PAGE - 1, 3000 - PAGE]);
        scrollTo(120);

        // Only once, and nothing where no keyboard was there, one connected by Bluetooth
        keyboard(false);
        await tap(first.control_input);
        first.blur();
        await wait(150);
        moves.length = 0;
        keyboard(false);
        await wait(50);
        assert.deepEqual([moves, page()], [[], 120]);
    },
    async 'Safari on an iPhone: no pixel for a page scrolled by hand or a tap back into the field, nor on any other phone'() {
        const { first, tap, keyboard, page, moves, wait, scrollTo } = await phone({ iphone: true });
        const leave = async () => { await tap(first.control_input); keyboard(true); first.blur(); await wait(150); };

        await leave();
        scrollTo(500);
        moves.length = 0;
        keyboard(false);
        await wait(50);
        assert.deepEqual([moves, page()], [[], 500], 'moved already: it stays there');

        scrollTo(100);
        await leave();
        await tap(first.control_input);
        moves.length = 0;
        keyboard(false);
        await wait(50);
        assert.deepEqual([moves, page()], [[], 476 - HEAD - 8], 'the page is up for the field again');

        const other = await phone();
        other.scrollTo(120);
        await other.tap(other.first.control_input);
        other.keyboard(true);
        other.first.blur();
        await other.wait(150);
        other.moves.length = 0;
        other.keyboard(false);
        await other.wait(50);
        assert.deepEqual([other.moves, other.page()], [[], 120]);
    },
    async 'nothing with the switch off, with a mouse or in an app'() {
        for (const off of [{ body: '' }, { touch: false }, { app: true }]) {
            const { first, tap, keyboard, type, page, height, close } = await phone(off);
            await tap(first.control_input);
            keyboard(true);
            await type(first, 'garden');
            assert.equal(first.isOpen, true);
            assert.deepEqual([page(), height(first), close(first)], [0, '', null], JSON.stringify(off));
        }
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error).slice(0, 700);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
