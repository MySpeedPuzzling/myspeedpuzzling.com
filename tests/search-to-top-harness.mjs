// Runs assets/search_to_top.js in jsdom with boxes and a scroll of its own, for tests/SearchToTopScriptTest.php. The numbers are a
// phone's: 700 px high, 95 px of head. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');

async function phone({ top = 400, listEnd = 2000, scroll = 0, isPhone = true, before = '', tabs = 0, body = '' } = {}) {
    const { window } = new JSDOM(`<main><div id="content">${tabs > 0 ? '<nav style="position: sticky"></nav>' : ''}<div id="around">${before}<input id="field" type="search"></div></div></main>`, { url: 'https://msp.test/', pretendToBeVisual: true });
    const { document } = window;
    document.body.className = body;
    const field = document.getElementById('field');
    const moves = [];
    const page = { top: scroll };
    window.matchMedia = () => ({ matches: isPhone });
    window.innerHeight = 700;
    document.documentElement.style.setProperty('--header-height', '95px');
    Object.defineProperty(document, 'scrollingElement', { value: document.documentElement });
    Object.defineProperties(document.documentElement, {
        scrollTop: { get: () => page.top, set: (value) => { page.top = value; moves.push(value); } },
        scrollHeight: { get: () => scroll + listEnd + room() },
    });
    const box = (element, from, to) => { element.getBoundingClientRect = () => ({ top: from + scroll - page.top, bottom: to + scroll - page.top, left: 0, width: 300, height: to - from }); };
    const room = () => Number.parseInt(document.querySelector('[data-search-room]')?.style.height ?? '0', 10);
    Object.defineProperty(window.HTMLElement.prototype, 'offsetHeight', { get() { return Number.parseInt(this.style.height || '0', 10); } });
    box(field, top, top + 44);
    box(document.getElementById('content'), 100, listEnd);
    const nav = document.querySelector('nav');
    if (nav) nav.getBoundingClientRect = () => ({ top: 95, bottom: 95 + tabs });
    document.elementsFromPoint = () => (nav && field.getBoundingClientRect().top < 95 + tabs ? [nav, field] : [field]);
    Object.assign(globalThis, { window, document, getComputedStyle: window.getComputedStyle.bind(window), Element: window.Element });

    return { window, document, field, moves, room, page, shorter: (end) => { listEnd = end; }, ...await import('../assets/search_to_top.js') };
}

const wait = () => new Promise((resolve) => setTimeout(resolve, 5));

const scenarios = {
    async 'the field moves under the head, once, and has the focus without the browser moving anything'() {
        const { document, field, moves, bringSearchUp } = await phone();
        const asked = [];
        const focus = field.focus.bind(field);
        field.focus = (options) => { asked.push(options); focus(); };
        assert.equal(bringSearchUp(field), true);
        assert.deepEqual(moves, [400 - 95 - 8]);
        assert.deepEqual(asked, [{ preventScroll: true }]);
        assert.equal(document.activeElement, field);
        assert.equal(bringSearchUp(field), false, 'the next tap moves the cursor only');
        assert.equal(moves.length, 1);
    },
    async 'near the top, or nothing long below it: the page stays'() {
        for (const place of [{ top: 160 }, { top: 250, listEnd: 340 }]) {
            const { document, field, moves, bringSearchUp } = await phone(place);
            assert.equal(bringSearchUp(field), true);
            assert.deepEqual(moves, []);
            assert.equal(document.activeElement, field);
        }
    },
    async 'nothing on a computer'() {
        const { document, field, moves, room, bringSearchUp, holdPage } = await phone({ isPhone: false, scroll: 300 });
        assert.equal(bringSearchUp(field), false);
        holdPage(field);
        assert.deepEqual(moves, []);
        assert.equal(room(), 0);
        assert.notEqual(document.activeElement, field);
    },
    async 'nothing on a page that stays as it is until the online events are over'() {
        const { document, field, moves, room, bringSearchUp, holdPage } = await phone({ scroll: 300, body: 'lang-en links-as-before' });
        assert.equal(bringSearchUp(field), false);
        holdPage(field);
        assert.deepEqual(moves, []);
        assert.equal(room(), 0);
        assert.notEqual(document.activeElement, field, 'the browser gives the focus');
    },
    async 'never from a window, a sheet, or what stands still'() {
        for (const around of ['<dialog open>', '<div class="modal">', '<div popover>', '<div style="position: fixed">']) {
            const { document, field, moves, bringSearchUp } = await phone();
            const holder = new window.DOMParser().parseFromString(around, 'text/html').body.firstElementChild;
            document.getElementById('around').append(document.adoptNode(holder));
            holder.append(field);
            assert.equal(bringSearchUp(field), false, around);
            assert.deepEqual(moves, [], around);
        }
    },
    async 'below tabs that stick under the head'() {
        const { field, page, bringSearchUp } = await phone({ tabs: 49 });
        bringSearchUp(field);
        assert.equal(400 - page.top, 95 + 49 + 8);
    },
    async 'a list that gets short while somebody types does not pull the page down, and the room goes later'() {
        const { window, field, room, page, shorter, bringSearchUp } = await phone();
        bringSearchUp(field);
        assert.equal(room(), 700);
        shorter(500);
        window.dispatchEvent(new window.Event('scroll'));
        assert.equal(room(), 700, 'nothing while the field has the focus');
        assert.equal(window.document.body.style.overflowAnchor, 'none', 'the browser holds on to nothing of the old list');
        field.blur();
        await wait();
        assert.equal(room(), 700, 'the answer to the last letter can still come');
        window.dispatchEvent(new window.Event('scroll'));
        assert.equal(room(), page.top + 700 - 500, 'what is still needed');
        page.top = 0;
        shorter(900);
        window.dispatchEvent(new window.Event('scroll'));
        assert.equal(window.document.querySelector('[data-search-room]'), null);
        assert.equal(window.document.body.style.overflowAnchor ?? '', '');
    },
    async 'the focus by another way keeps the page where it is'() {
        const { document, field, moves, room, holdPage } = await phone({ scroll: 300 });
        holdPage(field);
        assert.equal(room(), 700);
        assert.deepEqual(moves, []);
        document.dispatchEvent(new window.Event('turbo:before-cache'));
        assert.equal(document.querySelector('[data-search-room]'), null, 'not in the copy kept for Back');
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
