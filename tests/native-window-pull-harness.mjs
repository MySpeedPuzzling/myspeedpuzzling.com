// Runs assets/native_window_pull.js in jsdom for tests/NativeWindowPullScriptTest.php: whether a finger that moves over an
// open window stays in the page (its moves are prevented) or is left to what scrolls there. jsdom has no layout: an
// element's scrollHeight / clientHeight / scrollWidth / clientWidth come from its data-sh / data-ch / data-sw / data-cw
// attributes. The scenarios come on stdin as a JSON list of {html, body (its class), touch (a selector), moves ([x, y] from
// where the finger landed), fingers, endsOn (what lies under the finger when it is lifted, else what it began on)}. Per
// scenario it prints which moves were prevented, whether the landing and the lifting were, and what our own tap clicked.
// jsdom makes no click of its own out of touches.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const moduleUrl = pathToFileURL(path.join(path.dirname(new URL(import.meta.url).pathname), '../assets/native_window_pull.js')).href;
const { installNativeWindowPull } = await import(moduleUrl);

const results = JSON.parse(readFileSync(0, 'utf8')).map((scenario) => {
    const dom = new JSDOM(`<!doctype html><html class="native-app"><body class="${scenario.body ?? ''}">${scenario.html}</body></html>`, { url: 'https://example.test/en/register' });
    const win = dom.window;
    const doc = win.document;

    for (const [property, attribute] of [['scrollHeight', 'data-sh'], ['clientHeight', 'data-ch'], ['scrollWidth', 'data-sw'], ['clientWidth', 'data-cw']]) {
        Object.defineProperty(win.Element.prototype, property, {
            get() {
                return Number(this.getAttribute(attribute) ?? 0);
            },
        });
    }

    installNativeWindowPull(win);

    // Opened twice: a window that comes again is not listened to twice
    for (const modal of doc.querySelectorAll('.modal')) {
        modal.dispatchEvent(new win.Event('show.bs.modal', { bubbles: true }));
        modal.dispatchEvent(new win.Event('show.bs.modal', { bubbles: true }));
    }

    const clicked = [];
    doc.addEventListener('click', ({ target }) => clicked.push(target.id));
    const target = doc.querySelector(scenario.touch);
    doc.elementFromPoint = () => doc.querySelector(scenario.endsOn ?? scenario.touch);
    const send = (type, x, y) => {
        const event = new win.Event(type, { bubbles: true, cancelable: true });
        const count = scenario.fingers ?? 1;
        const fingers = Array.from({ length: count }, () => ({ clientX: x, clientY: y }));
        event.touches = type === 'touchend' ? [] : fingers;
        event.changedTouches = fingers;
        target.dispatchEvent(event);

        return event.defaultPrevented;
    };

    const from = scenario.from ?? 200;
    const landing = send('touchstart', from, 300);
    const moves = scenario.moves.map(([x, y]) => send('touchmove', from + x, 300 + y));

    return { landing, moves, lifting: send('touchend', from, 300), clicked };
});

process.stdout.write(JSON.stringify(results));
