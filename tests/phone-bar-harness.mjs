// Runs assets/phone_bar.js in jsdom with a fake visual viewport, for tests/PhoneBarScriptTest.php. The numbers are Safari's on
// an iPhone (695 px of page, 365 px left above the keyboard and its bar). Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');

async function browser({ app = null, bar = true } = {}) {
    const { window } = new JSDOM(`<body class="${bar ? 'has-phone-bar' : ''}"><input id="name"><input id="tick" type="checkbox"><textarea id="note"></textarea></body>`, { url: 'https://msp.test/' });
    const viewport = Object.assign(new window.EventTarget(), { height: 695, offsetTop: 0, scale: 1 });
    Object.defineProperties(window, { visualViewport: { value: viewport }, innerHeight: { value: 695, writable: true } });
    window.nativePlatform = app ?? 'web';
    window.isNativeApp = app !== null;
    globalThis.window = window;
    globalThis.document = window.document;
    const { installPhoneBar } = await import('../assets/phone_bar.js');
    installPhoneBar();

    return {
        window,
        focus: (id) => window.document.getElementById(id).focus(),
        see: (height, offsetTop = 0, scale = 1) => {
            Object.assign(viewport, { height, offsetTop, scale });
            viewport.dispatchEvent(new window.Event('resize'));
        },
        typing: () => window.document.documentElement.classList.contains('is-typing'),
        blur: async () => {
            window.document.activeElement.blur();
            await new Promise((done) => { setTimeout(done, 70); });
        },
    };
}

// The script behind the bar. What the browser measures is counted here as the styles have it: a place is as wide as its word or its
// mark of 30 px and 6 px beside it, the bar has 6 px of its own
const [, fitting] = readFileSync(new URL('../templates/phone_bar/_bar.html.twig', import.meta.url), 'utf8').match(/<script>([\s\S]*?)<\/script>/);

function fitted(width, { letters = 1, words = [30, 45, 66, 64, 17] } = {}) {
    const { window } = new JSDOM('<nav class="phone-bar"><a><span class="phone-bar-word"></span></a></nav><span class="phone-bar-letters"></span>');
    const bar = window.document.querySelector('.phone-bar');
    const share = (name) => Number(bar.style.getPropertyValue(name) || 1);
    const needs = () => words.reduce((sum, word) => sum + Math.max(word * share('--phone-bar-letters'), 30 * share('--phone-bar-marks')) + 6 * share('--phone-bar-marks'), 6);
    Object.defineProperties(bar, { offsetWidth: { value: width }, clientWidth: { configurable: true, value: width }, scrollWidth: { configurable: true, get: () => Math.max(width, Math.ceil(needs())) } });
    Object.defineProperty(bar.firstChild, 'clientWidth', { value: 1000 });
    window.document.querySelector('.phone-bar-letters').getBoundingClientRect = () => ({ height: 100 * letters });
    new Function('window', 'document', fitting)(window, window.document);

    return { style: bar.getAttribute('style') || '', letters: share('--phone-bar-letters'), marks: share('--phone-bar-marks'), fits: needs() <= width, again: () => window.fitPhoneBar(), bar };
}

const scenarios = {
    'all five fit at normal letters: nothing is touched'() {
        for (const width of [390, 320, 272]) {
            assert.equal(fitted(width).style, '', String(width));
        }
    },
    'large letters grow the words as before'() {
        assert.deepEqual([fitted(430, { letters: 1.3 }).letters, fitted(430, { letters: 2 }).letters], [1.3, 1.4]);
        assert.equal(fitted(320, { letters: 2 }).marks, 1);
    },
    'a page enlarged by the browser: smaller words, all five are there'() {
        for (const width of [260, 195, 156, 130, 107]) {
            const { fits, letters, marks } = fitted(width);
            assert.equal(fits, true, String(width));
            assert.ok(letters < 1, String(width));
            assert.equal(marks < 1, width < 186, String(width));
            assert.ok(66 * letters * 390 / width > 50, `the longest word stays about as large on the screen: ${width}`);
        }

        assert.equal(fitted(195, { letters: 2 }).fits, true, 'with large letters too');
    },
    'the normal size again once the page is as wide as before'() {
        const { bar, again } = fitted(130);
        Object.defineProperties(bar, { clientWidth: { value: 390 }, scrollWidth: { value: 390 } });
        again();
        assert.equal(bar.getAttribute('style') || '', '');
    },
    async 'away while the keyboard is up, back with it gone'() {
        const { focus, see, typing, blur } = await browser();
        focus('name');
        assert.equal(typing(), false, 'a keyboard of its own covers nothing');
        see(365);
        assert.equal(typing(), true);
        see(695);
        assert.equal(typing(), false, 'Done closes the keyboard, the field keeps the focus');
        see(365);
        await blur();
        assert.equal(typing(), false);
    },
    async 'also where Safari has moved its view to the end of the page'() {
        const { focus, see, typing } = await browser();
        focus('note');
        see(365, 330);
        assert.equal(typing(), true);
    },
    async 'also where the page itself becomes lower'() {
        const { window, focus, see, typing } = await browser();
        focus('name');
        window.innerHeight = 365;
        see(365);
        assert.equal(typing(), true);
    },
    async 'stays for a tick, the browser bar and a zoom'() {
        const { focus, see, typing } = await browser();
        focus('tick');
        see(365);
        assert.equal(typing(), false);
        focus('name');
        see(640);
        assert.equal(typing(), false);
        see(300, 0, 2);
        assert.equal(typing(), false);
    },
    async 'in the Android app without the bar, for the pills'() {
        const { window, focus, see, typing } = await browser({ app: 'android', bar: false });
        focus('note');
        assert.equal(typing(), false);
        window.innerHeight = 447;
        see(447);
        assert.equal(typing(), true, 'its web view becomes lower with the keyboard');
        window.innerHeight = 695;
        see(695);
        assert.equal(typing(), false, 'Back closes the keyboard, the field keeps the focus');
    },
    async 'nothing on a page without it, nothing in the iPhone app'() {
        for (const kind of [{ bar: false }, { app: 'ios' }]) {
            const { focus, see, typing } = await browser(kind);
            focus('name');
            see(365);
            assert.equal(typing(), false);
        }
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
