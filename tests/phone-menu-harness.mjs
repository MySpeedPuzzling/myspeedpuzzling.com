// Runs the real Turbo and assets/phone_menu.js in jsdom, for tests/PhoneMenuScriptTest.php: what the ☰ opens, everything that
// closes the menu, and that the history is afterwards as if it had never been open. jsdom has no <dialog>: showModal() and
// close() are played here. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const page = (title, bar = true) => `<!DOCTYPE html><html><head><title>${title}</title></head><body class="${bar ? 'has-phone-bar' : ''}">
    <header><button class="navbar-toggler" aria-expanded="false">☰</button></header>
    ${bar ? `<dialog class="phone-menu" id="phone-menu"><div id="panel"><h2 tabindex="-1" autofocus>Menu</h2><button data-phone-menu-close>×</button>
        <a id="faq" href="/faq"><span>FAQ</span></a><a id="outside" href="https://elsewhere.test/" target="_blank">Instagram</a>
        <a id="here" aria-current="true">English</a><a id="plain" href="/get-app" data-turbo="false">Get the app</a></div></dialog>` : ''}
    <main>${title}</main></body></html>`;
const { window } = new JSDOM(page('Page'), { url: 'https://msp.test/start', pretendToBeVisual: true });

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

// A browser sends `popstate` straight to the window, and its listeners hear it in the order they were added: Turbo's own comes
// before a later one with `capture`. jsdom would let that one go first
const listen = window.addEventListener.bind(window);
window.addEventListener = globalThis.addEventListener = (type, listener, options) => listen(type, listener, type === 'popstate' ? true : options);

let wide = false;
const turned = [];
window.matchMedia = globalThis.matchMedia = (query) => ({
    get matches() { return query.includes('575.98') ? !wide : false; },
    addEventListener: (type, listener) => turned.push(listener),
});
window.HTMLDialogElement.prototype.showModal = function () {
    this.setAttribute('open', '');
    this.querySelector('[autofocus]').focus();
};
window.HTMLDialogElement.prototype.close = function () {
    this.removeAttribute('open');
    setTimeout(() => this.dispatchEvent(new window.Event('close')));
};
globalThis.fetch = window.fetch = async (url) => {
    const to = new URL(String(url.url ?? url));
    const response = new Response(page(to.pathname), { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    Object.defineProperty(response, 'url', { value: to.href });

    return response;
};

// As app.js: what asks before Back hears it first, then the menu, then Turbo
const { askBeforeBack } = await import('../assets/back_question.js');
const { installPhoneMenu, scrolls, BACK_MS } = await import('../assets/phone_menu.js');
await import(pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href);
installPhoneMenu(window);

// Bootstrap's own listener of the ☰, on the document
let oldList = 0;
document.addEventListener('click', (event) => { oldList += event.target.closest?.('.navbar-toggler') ? 1 : 0; }, true);
let visits = [];
document.addEventListener('turbo:visit', ({ detail }) => visits.push(`${detail.action} ${new URL(detail.url).pathname}`));

const $ = (selector) => document.querySelector(selector);
const pause = (ms = 30) => new Promise((resolve) => { setTimeout(resolve, ms); });
const tap = (selector, more = {}) => {
    const event = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1, ...more });
    $(selector).dispatchEvent(event);

    return event;
};
const until = async (is, what) => {
    for (let i = 0; i < 100 && !is(); i += 1) {
        await pause(10);
    }
    assert.ok(is(), what);
};
const isOpen = () => $('#phone-menu').hasAttribute('open');
const index = () => window.Turbo.session.history.currentIndex;
const back = async () => {
    window.history.back();
    await pause();
};
const start = async () => {
    wide = false;
    window.Turbo.cache.clear();
    window.Turbo.visit('/start');
    await until(() => $('main').textContent === '/start' && window.location.pathname === '/start', 'the first page');
    await pause();
    visits = [];
    oldList = 0;
};
const opened = async () => {
    const before = { length: window.history.length, index: index(), id: window.history.state.turbo.restorationIdentifier };
    tap('.navbar-toggler');
    assert.ok(isOpen());
    assert.equal($('.navbar-toggler').getAttribute('aria-expanded'), 'true');
    assert.equal(document.activeElement.textContent, 'Menu');

    return before;
};
const asBefore = ({ index: at, id }) => {
    assert.equal(isOpen(), false);
    assert.equal($('.navbar-toggler').getAttribute('aria-expanded'), 'false');
    assert.deepEqual([window.history.state.turbo.restorationIdentifier, window.history.state.phoneMenu, index()], [id, undefined, at]);
    assert.deepEqual(visits, []);
};

const scenarios = {
    async 'the ☰ of a phone opens the menu, never the old list'() {
        await start();
        const before = await opened();
        assert.equal(oldList, 0);
        await back();
        asBefore(before);
        assert.equal(document.activeElement, $('.navbar-toggler'));
    },
    async 'wider, or without the bar, it is the old list'() {
        await start();
        wide = true;
        assert.equal(tap('.navbar-toggler').defaultPrevented, false);
        wide = false;
        document.body.classList.remove('has-phone-bar');
        tap('.navbar-toggler');
        document.body.classList.add('has-phone-bar');
        assert.deepEqual([oldList, isOpen()], [2, false]);
    },
    async 'the ×, a tap beside it, Escape and the browser itself close it, each with its entry'() {
        await start();
        for (const close of [
            () => tap('[data-phone-menu-close]'),
            () => tap('#phone-menu'),
            () => $('#panel').dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })),
            () => $('#phone-menu').dispatchEvent(new window.Event('cancel', { cancelable: true })),
            () => $('#phone-menu').close(),
        ]) {
            const before = await opened();
            close();
            await pause();
            asBefore(before);
        }
    },
    async 'a tap on the panel leaves it open'() {
        await start();
        const before = await opened();
        tap('#panel');
        tap('#here');
        assert.ok(isOpen());
        await back();
        asBefore(before);
    },
    async 'a line leads on, and Back from there to this page without the menu'() {
        await start();
        const before = await opened();
        tap('#faq span');
        assert.equal(isOpen(), false);
        await until(() => $('main').textContent === '/faq', 'the page of the line');
        assert.deepEqual(visits, ['advance /faq']);
        assert.equal(index(), before.index + 1);
        await back();
        await until(() => $('main').textContent === '/start', 'the page before');
        assert.equal(isOpen(), false);
        assert.equal(window.history.state.turbo.restorationIdentifier, before.id);
    },
    async 'the question about something unsaved comes over the closed menu; who stays has the page as it was'() {
        await start();
        const before = await opened();
        const asked = [];
        const ask = (event) => {
            asked.push(isOpen());
            event.preventDefault();
        };
        document.addEventListener('turbo:before-visit', ask);
        tap('#faq');
        await pause();
        document.removeEventListener('turbo:before-visit', ask);
        assert.deepEqual(asked, [false]);
        asBefore(before);
    },
    async 'the way out of the menu is no Back of the page'() {
        await start();
        const heard = [];
        const stop = askBeforeBack((event) => heard.push(event.state?.turbo?.restorationIndex));
        const before = await opened();
        tap('[data-phone-menu-close]');
        await pause();
        stop();
        asBefore(before);
        // The page that asks compares the place: the same one, so it asks nothing
        assert.deepEqual(heard, [before.index]);
    },
    async 'a link Turbo leaves alone is tapped once more too, one with a tab of its own leaves the menu'() {
        await start();
        const taps = [];
        const listen = (event) => {
            taps.push([event.target.id, isOpen()]);
            event.preventDefault();
        };
        document.addEventListener('click', listen);
        const before = await opened();
        tap('#outside');
        assert.deepEqual(taps, [['outside', true]]);
        tap('#plain');
        await pause();
        document.removeEventListener('click', listen);
        assert.deepEqual(taps[1], ['plain', false]);
        asBefore(before);
    },
    async 'open again before the browser was back'() {
        await start();
        const before = await opened();
        tap('[data-phone-menu-close]');
        tap('.navbar-toggler');
        await pause();
        assert.ok(isOpen());
        await back();
        asBefore(before);
    },
    async 'Forward opens it once more'() {
        await start();
        const before = await opened();
        await back();
        window.history.forward();
        await pause();
        assert.ok(isOpen());
        assert.deepEqual(visits, []);
        await back();
        asBefore(before);
    },
    async 'a page that goes by itself takes the menu along, its copy for Back has it closed'() {
        await start();
        await opened();
        window.Turbo.visit('/faq');
        await until(() => $('main').textContent === '/faq', 'the other page');
        assert.equal(isOpen(), false);
        await back();
        await until(() => $('main').textContent === '/start', 'the copy');
        assert.equal(isOpen(), false);
        // And the next one works
        visits = [];
        const before = await opened();
        await back();
        asBefore(before);
    },
    async 'turned on its side it closes'() {
        await start();
        const before = await opened();
        wide = true;
        turned.forEach((listener) => listener());
        await pause();
        asBefore(before);
    },
    async 'the tap is not lost when the browser never says that it went back'() {
        await start();
        await opened();
        const real = window.history.back;
        window.history.back = () => {};
        tap('#faq');
        window.history.back = real;
        await pause(BACK_MS + 50);
        await until(() => $('main').textContent === '/faq', 'the page of the line');
    },
    'the page behind never comes along'() {
        assert.equal(scrolls({ scrollTop: 0, clientHeight: 700, scrollHeight: 700 }, -20), false);
        assert.equal(scrolls({ scrollTop: 0, clientHeight: 700, scrollHeight: 900 }, 20), false);
        assert.equal(scrolls({ scrollTop: 0, clientHeight: 700, scrollHeight: 900 }, -20), true);
        assert.equal(scrolls({ scrollTop: 200, clientHeight: 700, scrollHeight: 900 }, -20), false);
        assert.equal(scrolls({ scrollTop: 200, clientHeight: 700, scrollHeight: 900 }, 20), true);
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
