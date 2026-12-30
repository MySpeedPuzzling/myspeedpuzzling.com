// Runs assets/phone_bar.js in jsdom with a fake visual viewport, for tests/PhoneBarScriptTest.php. The numbers are Safari's on
// an iPhone (695 px of page, 365 px left above the keyboard and its bar). Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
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

const scenarios = {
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
