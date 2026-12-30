// The script of templates/_kept_look.html.twig in jsdom, in the very pages the server sends, for tests/KeptLookTest.php.
// Input (stdin): { pages: { auto, light, dark } }. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const { JSDOM, CookieJar } = createRequire(import.meta.url)('jsdom');
const { pages } = JSON.parse(readFileSync(0, 'utf8'));
const MARK = 'msp:look-turned';

// The other scripts of a page have tests of their own
const onlyOurs = (html) => html.replace(/<script\b[^>]*>[\s\S]*?<\/script>/g, (script) => (script.includes(MARK) ? script : ''));

// A page as people have it; `cookie` is there before the first byte is read
function open(look, cookie) {
    const cookieJar = new CookieJar();
    const url = 'https://msp.test/en/faq';

    if (cookie !== null) {
        cookieJar.setCookieSync(`msp_look=${cookie}`, url);
    }

    const heard = { turned: 0, cleared: 0 };
    const { window } = new JSDOM(onlyOurs(pages[look]), {
        url,
        cookieJar,
        runScripts: 'dangerously',
        beforeParse(win) {
            win.Turbo = { cache: { clear: () => { heard.cleared++; } } };
            win.document.addEventListener(MARK, () => { heard.turned++; });
        },
    });

    return { window, heard, choose: (word) => { window.document.cookie = `msp_look=${word}`; } };
}

// What is left once the script itself, the second it was made in and the frame round a picture without a choice are gone
function asSent(window) {
    const page = window.document.documentElement.cloneNode(true);
    page.querySelectorAll('script, meta[name="msp-rendered-at"]').forEach((element) => element.remove());
    page.querySelectorAll('picture').forEach((picture) => picture.querySelector('source') === null && picture.replaceWith(...picture.childNodes));

    return page.outerHTML.replace(/\s+/g, ' ').replace(/> </g, '><');
}

// Turbo compares exactly this (HeadSnapshot.trackedElementSignature)
const tracked = (window) => [...window.document.head.querySelectorAll('[data-turbo-track="reload"]')].map((element) => element.outerHTML).join('');

const servers = Object.fromEntries(Object.entries(pages).map(([look, html]) => {
    const { window } = new JSDOM(onlyOurs(html));

    return [look, { tracked: tracked(window), page: asSent(window) }];
}));

function assertIsTheServers({ window }, look, message) {
    assert.equal(tracked(window), servers[look].tracked, `${message}: Turbo`);
    assert.equal(asSent(window), servers[look].page, `${message}: the page`);
}

const loaded = ({ window }) => new Promise((resolve) => {
    window.document.readyState === 'complete' ? resolve() : window.addEventListener('load', () => resolve());
});

const EVENTS = {
    pageshow: (window) => window,
    focus: (window) => window,
    visibilitychange: (window) => window.document,
    'turbo:before-fetch-response': (window) => window.document.documentElement,
};

const scenarios = {
    async 'the three pages differ'() {
        assert.equal(new Set(Object.values(servers).map(({ page }) => page)).size, 3);
        assert.equal(new Set(Object.values(servers).map(({ tracked: signature }) => signature)).size, 3);
    },
    async 'read from the cache of the browser, a page is as the server sends it now'() {
        for (const from of ['auto', 'dark']) {
            for (const to of ['auto', 'light', 'dark']) {
                const page = open(from, to);
                await loaded(page);
                assertIsTheServers(page, to, `${from} to ${to}`);
                assert.equal(page.heard.turned, from === to ? 0 : 1);
            }
        }
    },
    async 'a page that stood there turns whenever it comes in front, and before Turbo looks at an answer'() {
        const directions = [['auto', 'light'], ['auto', 'dark'], ['dark', 'light'], ['dark', 'auto']];

        // Every event and every direction, not every pair
        for (const [index, [name, target]] of Object.entries(EVENTS).entries()) {
            const [from, to] = directions[index];
            const page = open(from, from);
            await loaded(page);
            const fire = () => target(page.window).dispatchEvent(new page.window.Event(name, { bubbles: true }));
            fire();
            assert.deepEqual(page.heard, { turned: 0, cleared: 0 }, `${name}: nothing was chosen`);
            page.choose(to);
            fire();
            assertIsTheServers(page, to, `${name}, ${from} to ${to}`);
            fire();
            assert.deepEqual(page.heard, { turned: 1, cleared: 1 }, `${name}: once`);
        }
    },
    async 'from one look to the next and on'() {
        const page = open('auto', null);
        await loaded(page);

        for (const look of ['dark', 'auto', 'dark', 'light']) {
            page.choose(look);
            page.window.dispatchEvent(new page.window.Event('pageshow'));
            assertIsTheServers(page, look, look);
        }

        // Without its sheet it cannot turn back: that is a new load (pwa_lifecycle_controller.js, Turbo)
        page.choose('dark');
        page.window.dispatchEvent(new page.window.Event('pageshow'));
        assertIsTheServers(page, 'light', 'no way back');
    },
    async 'what was typed stays'() {
        const page = open('auto', null);
        await loaded(page);
        const field = page.window.document.createElement('textarea');
        page.window.document.body.append(field);
        field.value = 'typed';
        page.choose('light');
        page.window.dispatchEvent(new page.window.Event('focus'));
        assert.ok(field.isConnected);
        assert.equal(field.value, 'typed');
        assert.equal(page.heard.turned, 1);
    },
    async 'no cookies, a word nobody knows, a longer name: automatic'() {
        for (const cookie of [null, 'Dark', '']) {
            const page = open('auto', cookie);
            await loaded(page);
            page.window.document.cookie = 'my_msp_look=dark';
            page.window.dispatchEvent(new page.window.Event('pageshow'));
            assert.deepEqual(page.heard, { turned: 0, cleared: 0 }, String(cookie));
        }

        const page = open('auto', null);
        await loaded(page);
        Object.defineProperty(page.window.document, 'cookie', { get() { throw new Error('SecurityError'); } });
        page.window.dispatchEvent(new page.window.Event('pageshow'));
        assert.deepEqual(page.heard, { turned: 0, cleared: 0 });
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.message ?? error).slice(0, 1500);
    }
}

process.stdout.write(JSON.stringify(results));
