// Runs the real Turbo, assets/sending.js and assets/button_ring.js in jsdom, for tests/SendingScriptTest.php: the ring in a
// button while its form is on its way, no second tap, and what a form says that could not be sent. Virtual time
// (harness-clock.mjs). jsdom draws nothing: `data-box` is an element's place on the screen, `data-words` that of its words.
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const page = (title) => `<!DOCTYPE html><html><head><title>${title}</title><style>button { border: 0; } .d-none { display: none; }</style></head><body>
    <form id="comment" action="/comment" method="post"><textarea name="text"></textarea>
        <button class="btn btn-primary" data-box="0,0,358,44" data-words="150,12,58,20">Send</button>
        <button class="btn other" name="more" value="1" data-box="0,50,358,44" data-words="150,62,58,20">Send and add another</button></form>
    <form id="icon" action="/icon" method="post"><button class="btn" data-box="0,0,120,44" data-words="50,12,50,20"><i class="bi" data-box="20,14,16,16"></i>Follow</button></form>
    <form id="narrow" action="/narrow" method="post"><button class="btn" data-box="100,0,92,44" data-words="122,12,48,20">Save</button></form>
    <form id="small" action="/small" method="post"><button class="btn btn-sm" data-box="0,0,60,30" data-words="10,6,40,18">Add</button></form>
    <form id="row" action="/row" method="post"><button class="card" data-box="0,0,358,90" data-words="10,6,200,18"><b>A whole row</b></button></form>
    <form id="code" action="/code" method="post"><input name="code"><button class="btn" data-working-words="Verifying…" data-box="0,0,358,44" data-words="150,12,58,20">Verify</button></form>
    <form id="search" action="/search" method="get"><input name="q"><button class="btn" data-box="0,0,358,44" data-words="150,12,58,20">Search</button></form>
    <form id="add" action="/add" method="post" data-controller="submit-prevention"><button class="btn">Save time</button></form>
    <form id="wish" action="/wish" method="post" data-puzzle-toggle="wish"><button class="btn">Wish</button></form>
    <div data-controller="results-import-check"><form id="check" action="/check" method="post"><button class="btn">Check</button></form></div>
    <form id="browser" action="/browser" method="post" data-turbo="false"><button class="btn" data-box="0,0,358,44" data-words="150,12,58,20">Pay</button></form>
    <div class="show-more"><form id="board" class="lb-reveal-form" action="/rows" method="get" data-turbo-stream><button class="btn" data-box="0,0,358,44" data-words="150,12,58,20">Show 50 more</button></form></div>
    <turbo-frame id="rows"><p class="row">1</p><div class="show-more"><a id="next" class="show-more-button" href="/rows?2" data-turbo-frame="rows">Show 50 more <span class="show-more-ring d-none" data-show-more-wheel></span></a>
        <p class="show-more-count"><a id="every" href="/rows?all" data-turbo-frame="rows">Show all</a></p></div></turbo-frame>
    <turbo-frame id="earlier"><a id="quiet" href="/earlier" data-turbo-frame="earlier" data-brings-more>Show earlier comments</a></turbo-frame>
    <a id="file" class="btn" data-turbo="false" href="/export.csv" data-box="0,0,358,44" data-words="150,12,58,20">CSV</a>
    <a id="top" class="btn" data-turbo="false" href="#top" data-box="0,0,358,44" data-words="150,12,58,20">Back to top</a>
    <a id="page" class="btn" href="/page" data-box="0,0,358,44" data-words="150,12,58,20">Page</a>
    <dialog id="question"></dialog>
    <div id="toast-container" data-working-text="Loading" data-not-sent="Not sent" data-not-sent-words="Words still here" data-lost-action="Check if it worked" data-lost-view="It did not load." data-slow-text="It takes long." data-again-text="Try again"></div>
    <template id="floating-message-template"><div data-kind="trouble"><p data-floating-message-text></p></div></template>
    </body></html>`;
const { window } = new JSDOM(page('Page'), { url: 'https://msp.test/here', pretendToBeVisual: true });

for (const key of Object.getOwnPropertyNames(window)) {
    if (!(key in globalThis)) {
        globalThis[key] = window[key];
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'FormData', 'AbortController', 'AbortSignal']) {
    globalThis[key] = window[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'getComputedStyle']) {
    globalThis[key] = window[key].bind(window);
}
window.scrollTo = globalThis.scrollTo = () => {};
globalThis.window = window;
globalThis.document = window.document;

const boxOf = (numbers) => {
    const [left, top, width, height] = (numbers ?? '0,0,0,0').split(',').map(Number);

    return { left, top, width, height, right: left + width, bottom: top + height };
};
window.Element.prototype.getBoundingClientRect = function () { return boxOf(this.dataset?.box); };
window.Range.prototype.getClientRects = function () { return [boxOf(this.startContainer.parentElement.closest('[data-words]')?.dataset.words)]; };

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

// Turbo throws a failed request again after it has said so: a browser writes it to the console
process.on('unhandledRejection', (error) => {
    if (error?.message !== 'Failed to fetch') {
        throw error;
    }
});

const server = { got: [], stopped: 0, down: false, takes: 0, status: 200, redirected: true, type: 'text/html; charset=utf-8' };
globalThis.fetch = window.fetch = async (url, options = {}) => {
    const to = new URL(String(url.url ?? url));
    server.got.push(to.pathname + (String(options.body ?? '').includes('more=1') ? '+more' : ''));
    await new Promise((resolve, reject) => {
        setTimeout(resolve, server.takes);
        options.signal?.addEventListener('abort', () => {
            server.stopped += 1;
            reject(Object.assign(new Error('Stopped'), { name: 'AbortError' }));
        });
    });
    if (server.down) {
        throw new TypeError('Failed to fetch');
    }
    const response = new Response(to.pathname === '/rows' ? '<!DOCTYPE html><title>Error</title><p>An error page</p>' : page('Done'), { status: server.status, headers: { 'Content-Type': server.type } });
    Object.defineProperties(response, { redirected: { value: server.redirected }, url: { value: 'https://msp.test/here?done' } });

    return response;
};
let online = true;
Object.defineProperty(window.navigator, 'onLine', { get: () => online, configurable: true });
let hidden = false;
Object.defineProperty(window.document, 'hidden', { get: () => hidden, configurable: true });

// What jsdom has not and Turbo's frames ask for
globalThis.CSS = window.CSS = { escape: (text) => text };
globalThis.IntersectionObserver = window.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };
window.isNativeApp = true;
window.nativePlatform = 'ios';
await import(pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href);
const { installSending } = await import('../assets/sending.js');
const { hideRing, showRing } = await import('../assets/button_ring.js');
installSending();
const { installShowMoreLate } = await import('../assets/show_more_late.js');
installShowMoreLate();
const { installFrameMore } = await import('../assets/frame_more.js');
installFrameMore();

const $ = (selector) => document.querySelector(selector);
const press = (element, detail = 1) => element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail }));
const ring = (selector) => $(`${selector} .btn-ring`);
const place = (selector) => ['left', 'top', 'width'].map((name) => parseFloat(ring(selector).style[name]));
const said = () => [...document.querySelectorAll('#toast-container [data-floating-message-text]')].map((text) => text.textContent);
const lines = () => [...document.querySelectorAll('.show-more-late')].map((line) => line.textContent);
const spoken = () => $('#leaderboard-window-live')?.textContent ?? '';

async function open(answer = {}) {
    await clock.advance(30000);
    clock.reset();
    document.documentElement.innerHTML = new window.DOMParser().parseFromString(page('Page'), 'text/html').documentElement.innerHTML;
    window.history.replaceState(window.history.state, '', '/here');
    Object.assign(server, { got: [], stopped: 0, down: false, takes: 0, status: 200, redirected: true, type: 'text/html; charset=utf-8' }, answer);
    online = true;
    hidden = false;
    window.dispatchEvent(new window.Event('pageshow'));
}

const scenarios = {
    async 'a quick answer shows nothing'() {
        await open({ takes: 300, status: 422, redirected: false });
        press($('#comment button'));
        await clock.advance(299);
        assert.equal(ring('#comment'), null);
        await clock.advance(2000);
        assert.deepEqual([server.got, document.querySelectorAll('.btn-ring').length, spoken()], [['/comment'], 0, '']);
    },
    async 'a slow one turns a ring left of the words, which stay; said once to a screen reader'() {
        await open({ takes: 5000 });
        const button = $('#comment button');
        press(button);
        await clock.advance(1);
        assert.equal(button.hasAttribute('data-working'), true, 'it keeps its colours at once');
        await clock.advance(390);
        assert.equal(ring('#comment'), null);
        await clock.advance(200);
        assert.deepEqual([place('#comment'), button.textContent, button.getAttribute('aria-busy'), button.disabled], [[122, 14, 16], 'Send', 'true', true]);
        assert.equal(button.classList.contains('is-only-ring'), false);
        assert.equal(spoken(), 'Loading');
    },
    async 'the ring takes the place of an icon; 14 px inside a narrow button; the place of the words only where no room is'() {
        await open({ takes: 5000 });
        press($('#icon button'));
        await clock.advance(500);
        assert.deepEqual([place('#icon'), $('#icon i').classList.contains('is-under-ring'), ring('#icon').classList.contains('btn-ring--alone')], [[20, 14, 16], true, false]);
        await open({ takes: 5000 });
        press($('#narrow button'));
        await clock.advance(500);
        assert.deepEqual(place('#narrow'), [4, 15, 14]);
        await open({ takes: 5000 });
        press($('#small button'));
        await clock.advance(500);
        assert.deepEqual([place('#small'), $('#small button').classList.contains('is-only-ring')], [[23, 8, 14], true]);
        await open({ takes: 5000 });
        press($('#row button'));
        await clock.advance(500);
        assert.deepEqual([ring('#row'), $('#row button').getAttribute('aria-busy')], [null, 'true'], 'a whole row is never emptied');
    },
    async 'a second tap sends nothing, not on the button beside it either; a list may be asked for again'() {
        await open({ takes: 5000 });
        press($('#comment button'));
        await clock.advance(100);
        press($('#comment button'));
        press($('#comment .other'));
        await clock.advance(100);
        assert.deepEqual(server.got, ['/comment']);
        await open({ takes: 5000 });
        press($('#search button'));
        await clock.advance(100);
        $('#search').requestSubmit();
        await clock.advance(100);
        assert.deepEqual(server.got, ['/search', '/search']);
    },
    async 'a leaderboard that takes long: "Try again" stops the first question before it asks once more'() {
        await open({ takes: 60000 });
        const button = $('#board button');
        const words = () => [...document.querySelectorAll('.show-more-late')].map((line) => line.textContent);
        press(button);
        await clock.advance(500);
        // The end of `show-more-late` (_show-more.scss), ten seconds after the tap
        const late = () => ring('#board').dispatchEvent(Object.assign(new window.Event('animationend', { bubbles: true }), { animationName: 'show-more-late' }));
        late();
        assert.deepEqual([words(), server.got, server.stopped], [['It takes long.Try again'], ['/rows'], 0]);
        press($('.show-more-late button'));
        await clock.advance(100);
        assert.deepEqual([words(), server.got, server.stopped, said()], [[], ['/rows', '/rows'], 1, []], 'nothing says that it failed');
        await clock.advance(500);
        assert.notEqual(ring('#board'), null, 'the ring turns for the second one');
        late();
        server.takes = 0;
        await clock.advance(60000);
        assert.deepEqual([words(), ring('#board'), button.disabled, server.got.length], [[], null, false, 2]);
    },
    async 'a link that brings rows into a frame: a ring, one question, words after ten seconds, the first question dropped by "Try again"'() {
        for (const [id, isQuiet] of [['quiet', true], ['next', false], ['every', false]]) {
            await open({ takes: 60000 });
            const at = $(`#${id}`).getAttribute('href').split('?')[0];
            const wheel = () => $('#rows .show-more-ring');
            press($(`#${id}`));
            await clock.advance(100);
            assert.deepEqual([wheel().classList.contains('d-none'), document.querySelectorAll('.show-more-behind').length], [isQuiet, isQuiet ? 1 : 0], id);
            assert.equal(document.documentElement.style.getPropertyValue('overflow-anchor'), isQuiet ? '' : 'none', 'earlier comments come above what is read: there the browser holds on to it');
            press($(`#${id}`));
            await clock.advance(100);
            assert.deepEqual(server.got, [at], 'a second tap asks nothing');
            const late = () => (isQuiet ? $('.show-more-behind') : wheel()).dispatchEvent(Object.assign(new window.Event('animationend', { bubbles: true }), { animationName: 'show-more-late' }));
            late();
            assert.deepEqual(lines(), ['It takes long.Try again']);
            const taps = [];
            $(`#${id}`).addEventListener('click', ({ detail }) => taps.push(detail));
            press($('.show-more-late button'), isQuiet ? 0 : 1);
            await clock.advance(100);
            assert.deepEqual(taps, [isQuiet ? 0 : 1], 'a tap stays a tap and a key a key: the first new row has a frame only after a key (new_rows.js)');
            assert.deepEqual([lines(), server.got, server.stopped, wheel().classList.contains('d-none')], [[], [at, at], 1, isQuiet], id);
        }
    },
    async 'a link into a frame that gets no answer, or an error page, says so and keeps the rows'() {
        for (const answer of [{ down: true }, { status: 500, redirected: false }, { status: 429, type: 'text/plain' }]) {
            await open(answer);
            const heardAround = [];
            ['turbo:frame-missing', 'turbo:fetch-request-error'].forEach((name) => $('#rows').parentElement.addEventListener(name, (event) => heardAround.push(event.defaultPrevented)));
            press($('#next'));
            await clock.advance(100);
            assert.deepEqual(heardAround, answer.status === 429 ? [] : [answer.down !== true], 'a window around the list hears that a missing frame is dealt with, and stays');
            assert.deepEqual([lines(), $('#rows .row').textContent, $('.show-more-ring').classList.contains('d-none')], [['It did not load.Try again'], '1', true]);
            assert.equal($('.show-more-late').previousElementSibling.id, 'next');
            Object.assign(server, { down: false, takes: 60000 });
            press($('.show-more-late button'));
            await clock.advance(100);
            assert.deepEqual([lines(), server.got.length, $('.show-more-ring').classList.contains('d-none')], [[], 2, false]);
        }
    },
    async 'the words come into view under a link that is seen, and nobody is brought back to one they scrolled away from'() {
        const shown = [];
        window.Element.prototype.scrollIntoView = function (how) { shown.push([this.className, how.block]); };

        for (const [seen, expected] of [['#next', [['ls-words show-more-late', 'nearest']]], ['.row', []]]) {
            shown.length = 0;
            await open({ down: true });
            document.elementFromPoint = () => $(seen);
            press($('#next'));
            await clock.advance(100);
            assert.deepEqual([lines().length, shown], [1, expected]);
        }

        delete document.elementFromPoint;
        delete window.Element.prototype.scrollIntoView;
    },
    async 'the pages of online events keep the plain link'() {
        await open({ takes: 60000 });
        document.body.classList.add('links-as-before');
        press($('#next'));
        await clock.advance(100);
        assert.deepEqual([server.got, $('.show-more-ring').classList.contains('d-none')], [['/rows'], true]);
        document.body.classList.remove('links-as-before');
    },
    async 'the name and value of the button go with the form'() {
        await open();
        press($('#comment .other'));
        await clock.advance(100);
        assert.deepEqual(server.got, ['/comment+more']);
    },
    async 'a refused form gives the button back as it was'() {
        await open({ takes: 1000, status: 422, redirected: false });
        const button = $('#icon button');
        const before = button.outerHTML;
        press(button);
        await clock.advance(900);
        assert.notEqual(ring('#icon'), null);
        let after = null;
        document.addEventListener('turbo:submit-end', () => setTimeout(() => { after = button.outerHTML; }, 0), { once: true });
        await clock.advance(1000);
        assert.equal(after.replace(' class="bi"', '').replace(' style=""', ''), before.replace(' class="bi"', ''));
    },
    async 'the ring stays until the next page is there, and never comes back with a kept copy'() {
        await open({ takes: 1000 });
        const button = $('#comment button');
        press(button);
        await clock.advance(900);
        let atEnd = null;
        let kept = null;
        document.addEventListener('turbo:submit-end', () => { atEnd = button.querySelector('.btn-ring') !== null; }, { once: true });
        document.addEventListener('turbo:before-render', () => { kept = button.querySelector('.btn-ring') !== null; }, { once: true });
        await clock.advance(1000);
        assert.deepEqual([atEnd, kept, document.title, document.querySelectorAll('.btn-ring, [data-working]').length], [true, false, 'Done', 0]);
    },
    async 'back from the browser\'s memory: no ring'() {
        await open({ takes: 60000 });
        press($('#comment button'));
        await clock.advance(500);
        assert.notEqual(ring('#comment'), null);
        window.dispatchEvent(new window.Event('pageshow'));
        assert.deepEqual([ring('#comment'), $('#comment button').hasAttribute('data-working')], [null, false]);
    },
    async 'no connection: said at the bottom, the words only where there are some'() {
        await open({ down: true });
        online = false;
        $('#comment textarea').value = 'Lovely picture';
        press($('#comment button'));
        await clock.advance(100);
        assert.deepEqual([said(), $('#comment textarea').value, $('#comment button').disabled], [['Words still here'], 'Lovely picture', false]);
        await open({ down: true });
        online = false;
        press($('#icon button'));
        await clock.advance(100);
        assert.deepEqual(said(), ['Not sent']);
    },
    async 'a connection that dropped on the way: it may have arrived'() {
        await open({ down: true, takes: 1000 });
        $('#comment textarea').value = 'Lovely picture';
        press($('#comment button'));
        await clock.advance(2000);
        assert.deepEqual([said(), ring('#comment')], [['Check if it worked'], null]);
    },
    async 'nothing is said while the page is being left, nor for a form that is gone'() {
        await open({ down: true, takes: 1000 });
        press($('#comment button'));
        window.dispatchEvent(new window.Event('beforeunload'));
        await clock.advance(2000);
        assert.deepEqual(said(), []);
        await open({ down: true, takes: 1000 });
        press($('#comment button'));
        await clock.advance(100);
        $('#comment').remove();
        await clock.advance(2000);
        assert.deepEqual(said(), []);
    },
    async 'left alone: the add form, what shows by itself that it works, the pages of online events, a form the question waits for'() {
        const untouched = async (id) => {
            press($(`#${id} button`));
            await clock.advance(1000);
            assert.equal(document.querySelectorAll('.btn-ring, [data-working]').length, 0, id);
        };
        await open({ takes: 5000 });
        await untouched('add');
        await open({ takes: 5000 });
        await untouched('wish');
        await open({ takes: 5000 });
        await untouched('check');
        await open({ takes: 5000 });
        document.body.classList.add('links-as-before');
        await untouched('comment');
        await open({ takes: 5000 });
        Object.defineProperty($('#question'), 'open', { value: true });
        await untouched('comment');
    },
    async 'sent by a script: the ring stands in the main button, its own words are spoken'() {
        await open({ takes: 5000 });
        $('#code').requestSubmit();
        await clock.advance(600);
        assert.deepEqual([ring('#code') !== null, spoken()], [true, 'Verifying…']);
    },
    async 'a form the browser sends: a ring for a while, one that a script stopped has none'() {
        await open();
        // jsdom has no navigation: its "not implemented" is all that happens
        press($('#browser button'));
        await clock.advance(500);
        assert.notEqual(ring('#browser'), null);
        await clock.advance(20000);
        assert.equal(ring('#browser'), null);
        $('#browser').addEventListener('submit', (event) => event.preventDefault());
        press($('#browser button'));
        await clock.advance(500);
        assert.equal(ring('#browser'), null);
    },
    async 'the apps: a file or a page in the phone\'s browser, until it is there'() {
        await open();
        const file = $('#file');
        file.addEventListener('click', (event) => setTimeout(() => event.preventDefault(), 1), { once: true });
        press(file);
        await clock.advance(500);
        assert.notEqual(ring('#file'), null);
        let second = 0;
        const count = () => second++;
        file.addEventListener('click', count);
        press(file);
        assert.equal(second, 0);
        hidden = true;
        document.dispatchEvent(new window.Event('visibilitychange'));
        assert.equal(ring('#file'), null);
        // Most pages are not kept, so Turbo does not put the ring away here
        document.head.insertAdjacentHTML('beforeend', '<meta name="turbo-cache-control" content="no-cache">');
        press($('#top'));
        await clock.advance(500);
        assert.equal(document.querySelectorAll('.btn-ring').length, 0, 'a place on this page');
        press($('#page'));
        await clock.advance(500);
        assert.equal(document.querySelectorAll('.btn-ring').length, 0, 'an ordinary link');
    },
    async 'the question on an online event\'s page keeps its ring in the middle'() {
        await open();
        showRing($('#comment button'), { after: 0, inMiddle: true });
        assert.deepEqual([place('#comment'), $('#comment button').classList.contains('is-only-ring')], [[169, 12, 20], true]);
        hideRing($('#comment button'));
        assert.deepEqual([ring('#comment'), $('#comment button').classList.contains('is-only-ring')], [null, false]);
    },
    // "Leave without saving?" (leave_question_controller.js) stops the visit an answered form leads to
    async 'who stays on the page has no ring: the question of the site'() {
        await open({ takes: 1000 });
        const stay = (event) => event.preventDefault();
        document.addEventListener('turbo:before-visit', stay);
        press($('#search button'));
        await clock.advance(900);
        assert.notEqual(ring('#search'), null);
        await clock.advance(200);
        document.removeEventListener('turbo:before-visit', stay);
        assert.equal(ring('#search'), null);
        assert.equal($('#search button').disabled, false);
    },
    async 'who stays on the page has no ring: the box of the browser'() {
        await open();
        const button = $('#browser button');
        const stay = (event) => event.preventDefault();
        window.addEventListener('beforeunload', stay);
        const sent = () => button.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
        // jsdom sends no form: the browser would ask now
        sent();
        await clock.advance(500);
        assert.notEqual(ring('#browser'), null);
        window.dispatchEvent(new window.Event('beforeunload', { cancelable: true }));
        window.removeEventListener('beforeunload', stay);
        await clock.advance(1);
        assert.equal(ring('#browser'), null);
        // And it may be sent again at once
        assert.equal(sent(), true);
    },
    async 'who stays while a form is on its way keeps its ring'() {
        await open({ takes: 5000 });
        press($('#comment button'));
        await clock.advance(500);
        const stopped = new window.CustomEvent('turbo:before-visit', { bubbles: true, cancelable: true, detail: { url: 'https://msp.test/there' } });
        stopped.preventDefault();
        document.documentElement.dispatchEvent(stopped);
        await clock.advance(1);
        assert.notEqual(ring('#comment'), null);
    },
    async 'shown at once, and gone by itself'() {
        await open();
        showRing($('#page'), { after: 0, atMost: 3000 });
        assert.notEqual(ring('#page'), null);
        await clock.advance(2999);
        assert.notEqual(ring('#page'), null);
        await clock.advance(2);
        assert.equal(ring('#page'), null);
        hideRing($('#page'));
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
