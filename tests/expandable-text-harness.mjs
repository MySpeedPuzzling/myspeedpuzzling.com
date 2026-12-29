// "Show more" under a cut text (assets/controllers/expandable_text_controller.js, the real Stimulus in jsdom) for
// tests/ExpandableTextScriptTest.php. jsdom has no layout: every text's height comes from the input, and each reading of a
// height and each change of a toggle is written down in its order. Input on stdin: {texts: [{height, open}]}

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const { texts } = JSON.parse(readFileSync(0, 'utf8'));

registerHooks({ resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)) });

const dom = new JSDOM(`<!doctype html><body>${texts.map(({ open }) => `<div class="cut-text" data-controller="expandable-text"><em data-expandable-text-target="text"></em><div data-expandable-text-target="toggle"><details${open ? ' open' : ''}><summary>Show more</summary></details></div></div>`).join('')}</body>`, { pretendToBeVisual: true });
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? dom.window : dom.window[name];
}

const observers = [];
globalThis.ResizeObserver = class {
    constructor(callback) { this.callback = callback; this.targets = new Set(); observers.push(this); }
    observe(target) { this.targets.add(target); }
    unobserve(target) { this.targets.delete(target); }
    disconnect() { this.targets.clear(); }
};

const order = [];
const words = [...document.querySelectorAll('em')];
const toggles = [...document.querySelectorAll('[data-expandable-text-target="toggle"]')];
words.forEach((text, at) => {
    Object.defineProperty(text, 'scrollHeight', { get: () => { order.push('read'); return texts[at].height; } });
    Object.defineProperty(text, 'clientHeight', { get: () => 60 });
});
toggles.forEach((toggle) => {
    let hidden = false;
    Object.defineProperty(toggle, 'hidden', { get: () => hidden, set: (value) => { order.push('change'); hidden = value; } });
});

const { Application } = await import(stimulusUrl);
const { default: ExpandableText } = await import('../assets/controllers/expandable_text_controller.js');
const application = Application.start();
application.register('expandable-text', ExpandableText);
await new Promise((resolve) => setTimeout(resolve, 20));

const shown = () => toggles.map((toggle) => !toggle.hidden);
const deliver = () => observers.forEach((observer) => observer.callback([...observer.targets].map((target) => ({ target })), observer));
const first = order.splice(0);
const atFirst = shown();
deliver();
const observed = order.splice(0);

// Back: Turbo puts the page in at once and scrolls to its old place in the next steps, before any picture is drawn
const page = document.body;
const next = document.createElement('body');
next.append(...[...page.children].map((element) => element.cloneNode(true)));
const cloned = [...next.querySelectorAll('[data-expandable-text-target="toggle"]')];
next.querySelectorAll('em').forEach((text, at) => {
    Object.defineProperty(text, 'scrollHeight', { get: () => { order.push('read'); return texts[at].height; } });
    Object.defineProperty(text, 'clientHeight', { get: () => 60 });
});
cloned.forEach((toggle) => {
    toggle.hidden = false;
    new MutationObserver(() => order.push('change')).observe(toggle, { attributes: true });
});
page.replaceWith(next);
await null;
const whenThePlaceIsSet = cloned.map((toggle) => !toggle.hidden);
const readsOnBack = order.filter((step) => step === 'read').length;
await new Promise((resolve) => setTimeout(resolve, 20));

// The phone is turned: a text that fitted is cut now
order.splice(0);
texts[0].height = 90;
deliver();
const turned = cloned.map((toggle) => !toggle.hidden);
document.querySelector('[data-controller]').remove();
await new Promise((resolve) => setTimeout(resolve, 20));

process.stdout.write(JSON.stringify({ observers: observers.length, first, atFirst, observed, whenThePlaceIsSet, readsOnBack, turned, left: observers.reduce((sum, observer) => sum + observer.targets.size, 0) }));
process.exit(0);
