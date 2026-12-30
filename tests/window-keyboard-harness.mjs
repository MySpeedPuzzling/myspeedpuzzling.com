// Runs assets/window_keyboard.js in jsdom with a fake visual viewport, for tests/WindowKeyboardScriptTest.php. The numbers
// are Safari's on an iPhone (695 px of page, 365 px left above the keyboard and its bar). Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const PAGE = `<div class="modal"><div class="modal-dialog"><div class="modal-body"><textarea id="tall"></textarea></div></div></div>
    <div class="modal"><div class="modal-dialog modal-dialog-scrollable"><div class="modal-body"><textarea id="low"></textarea></div></div></div>
    <ul id="list" class="action-list"><li><input id="country"></li></ul>`;

async function browser({ app = false } = {}) {
    const { window } = new JSDOM(PAGE, { url: 'https://msp.test/' });
    const viewport = Object.assign(new window.EventTarget(), { height: 695, offsetTop: 0, scale: 1 });
    Object.defineProperties(window, { visualViewport: { value: viewport }, innerHeight: { value: 695 } });
    window.isNativeApp = app;
    globalThis.window = window;
    globalThis.document = window.document;
    globalThis.getComputedStyle = window.getComputedStyle;
    const { installWindowKeyboard } = await import('../assets/window_keyboard.js');
    installWindowKeyboard();
    const see = (height, offsetTop, scale = 1) => {
        Object.assign(viewport, { height, offsetTop, scale });
        viewport.dispatchEvent(new window.Event('resize'));
    };
    const box = (element, top, bottom) => { element.getBoundingClientRect = () => ({ top, bottom }); };

    return {
        window, see, box,
        room: () => window.document.documentElement.style.getPropertyValue('--window-keyboard-room'),
        open: (id) => {
            const field = window.document.getElementById(id);
            field.closest('.modal').classList.add('show');
            field.focus();

            return field;
        },
    };
}

const scenarios = {
    async 'as much room as the keyboard still covers, gone with it'() {
        const { open, see, room } = await browser();
        open('tall');
        see(365, 0);
        assert.equal(room(), '330px');
        see(365, 212);
        assert.equal(room(), '118px', 'Safari has moved its view up by 212');
        see(365, 330);
        assert.equal(room(), '', 'the end is above the keyboard already');
        see(365, 212);
        see(695, 0);
        assert.equal(room(), '');
    },
    async 'none without a window, for the browser bar, or zoomed in'() {
        const { open, see, room } = await browser();
        see(365, 0);
        assert.equal(room(), '');
        open('tall');
        see(640, 0);
        assert.equal(room(), '');
        see(365, 0, 1.6);
        assert.equal(room(), '');
    },
    async 'gone when the window closes with the keyboard still up'() {
        const { window, open, see, room } = await browser();
        const modal = open('tall').closest('.modal');
        see(365, 0);
        modal.classList.remove('show');
        modal.dispatchEvent(new window.Event('hidden.bs.modal', { bubbles: true }));
        assert.equal(room(), '');
    },
    async 'a window in a <dialog> gets the same room, gone when it closes with the keyboard still up'() {
        const { window, see, box, room } = await browser();
        const dialog = window.document.createElement('dialog');
        dialog.className = 'modal';
        dialog.innerHTML = '<div class="modal-dialog modal-dialog-scrollable"><div class="modal-body"><input id="name"></div></div>';
        window.document.body.append(dialog);
        see(365, 0);
        assert.equal(room(), '', 'not open yet');
        dialog.setAttribute('open', '');
        const field = window.document.getElementById('name');
        const body = field.closest('.modal-body');
        field.focus();
        box(field, 300, 396);
        box(body, 60, 310);
        see(365, 212);
        assert.equal(room(), '118px');
        assert.equal(body.scrollTop, 94);
        dialog.removeAttribute('open');
        dialog.dispatchEvent(new window.Event('close'));
        assert.equal(room(), '');
    },
    async 'where only the body scrolls, the field stays in sight in the lower body'() {
        const { open, see, box } = await browser();
        const field = open('low');
        const body = field.closest('.modal-body');
        box(field, 300, 396);
        box(body, 60, 310);
        see(365, 212);
        assert.equal(body.scrollTop, 94, 'its end 8 px above the end of the body');
    },
    async 'a field that is wrong takes the sentence under it with it'() {
        const { open, see, box } = await browser();
        const field = open('low');
        const body = field.closest('.modal-body');
        field.style.scrollMarginBottom = '46px';
        box(field, 260, 300);
        box(body, 60, 310);
        see(365, 212);
        assert.equal(body.scrollTop, 44, 'its end and 46 px more, 8 px above the end of the body');
    },
    async 'a list from the bottom stands on the keyboard, its field in sight'() {
        const { window, see, box, room } = await browser();
        const list = window.document.getElementById('list');
        see(365, 0);
        assert.equal(room(), '', 'beside its button it does not lie at the end of the page');
        list.setAttribute('popover', 'manual');
        const field = window.document.getElementById('country');
        field.focus();
        box(field, 300, 396);
        box(list, 60, 310);
        see(365, 212);
        assert.equal(room(), '118px');
        assert.equal(list.scrollTop, 94);
    },
    async 'the apps have rules of their own'() {
        const { open, see, room } = await browser({ app: true });
        open('tall');
        see(365, 0);
        assert.equal(room(), '');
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
