// The height of the puzzle page's small bar, for tests/CompactBarScriptTest.php: compact_bar_controller.js in jsdom with the real
// Stimulus. jsdom has no layout, so the bar's height and who sees the head are told by hand.
//
// By hand: node tests/compact-bar-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
        ? { url: stimulus, format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/puzzle/1' });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}
globalThis.getComputedStyle = window.getComputedStyle.bind(window);

let barHeight = 57.4;
window.HTMLElement.prototype.getBoundingClientRect = function rect() {
    return { top: 0, height: this.classList.contains('compact-bar') ? barHeight : 0 };
};

// The newest of each: the page has one bar
let resized;
let seen;
globalThis.ResizeObserver = class {
    constructor(tell) { resized = tell; }
    observe() {}
    disconnect() {}
};
globalThis.IntersectionObserver = class {
    constructor(tell) { seen = tell; }
    observe() {}
    disconnect() {}
};
const headGone = (gone) => seen([{ isIntersecting: !gone, boundingClientRect: { top: gone ? -300 : 300 } }]);

const { Application } = await import(stimulus);
const { default: CompactBar } = await import('../assets/controllers/compact_bar_controller.js');
Application.start(document.documentElement).register('compact-bar', CompactBar);

// Stimulus connects and leaves a moment after the page changed: until it has, never a fixed time; what never comes is an error
const until = async (done, what) => {
    const start = Date.now();
    while (!done()) {
        if (Date.now() - start > 10000) {
            throw new Error(`Waited 10 seconds for ${what}`);
        }
        await new Promise((resolve) => setTimeout(resolve, 5));
    }
};
const root = document.documentElement;
const layout = () => document.querySelector('.puzzle-layout');
const look = () => ({
    html: root.style.getPropertyValue('--compact-bar-height'),
    page: layout()?.style.getPropertyValue('--bar-in-page') ?? null,
    shown: layout()?.querySelector('.compact-bar').classList.contains('is-visible') ?? null,
});

document.body.innerHTML = `<div class="puzzle-layout" data-controller="compact-bar">
    <div class="compact-bar" data-compact-bar-target="bar" inert></div><div data-compact-bar-target="head"></div></div>`;
// The last thing connect() does is to watch the head
await until(() => seen !== undefined, 'the bar to start');
const hidden = look();

// From here every write of a style is counted
const writes = new MutationObserver(() => {});
[root, layout()].forEach((element) => writes.observe(element, { attributes: true, attributeFilter: ['style'] }));
headGone(true);
const shown = look();
resized();
resized();
const sameHeight = writes.takeRecords().length;
barHeight = 76;
resized();
const twoLines = look();
writes.disconnect();

// Turbo keeps a copy of the page and leaves it; Back puts the copy in
const copy = layout().cloneNode(true);
document.body.innerHTML = '';
await until(() => root.style.getPropertyValue('--compact-bar-height') === '', 'the bar to leave');
const left = look();
document.body.append(copy);
const back = look();
await until(() => root.style.getPropertyValue('--compact-bar-height') !== '', 'the bar to start again');
const backAgain = look();

process.stdout.write(JSON.stringify({ hidden, shown, sameHeight, twoLines, left, back, backAgain }));
process.exit(0);
