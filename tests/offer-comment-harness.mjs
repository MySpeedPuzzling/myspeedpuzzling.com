// "Show more" of a short comment on an offer's card (assets/controllers/offer_comment_controller.js, the real Stimulus in
// jsdom) for tests/OfferCommentScriptTest.php. jsdom has no layout: the widths come from here, and a reading after a change
// counts as one round, because the browser then works out the whole page again.
//
// By hand: node tests/offer-comment-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({ resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)) });

const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.test/en/marketplace', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const observers = [];
globalThis.ResizeObserver = class {
    constructor(callback) { this.callback = callback; this.targets = new Set(); this.fresh = new Set(); observers.push(this); }
    observe(target) { this.targets.add(target); this.fresh.add(target); }
    unobserve(target) { this.targets.delete(target); this.fresh.delete(target); }
    disconnect() { this.targets.clear(); this.fresh.clear(); }
};

const fonts = new window.EventTarget();
fonts.ready = Promise.resolve();
Object.defineProperty(document, 'fonts', { value: fonts });

let wide = true;
let line = 200;
let letter = 5;
window.matchMedia = () => ({ matches: wide });

let reads = 0;
let rounds = 0;
let changed = true;
window.Element.prototype.getBoundingClientRect = function () {
    const isText = this.localName === 'q';
    // Cut to the line unless the script lets it be as wide as it wants
    const width = isText && this.style.flex !== '' ? this.textContent.length * letter : line;
    reads++;
    rounds += changed ? 1 : 0;
    changed = false;

    return { width };
};
const watch = (prototype, name) => {
    const { get, set } = Object.getOwnPropertyDescriptor(prototype, name);
    Object.defineProperty(prototype, name, { get, set(value) { changed = true; set.call(this, value); }, configurable: true });
};
watch(window.HTMLElement.prototype, 'hidden');
const append = window.Element.prototype.append;
window.Element.prototype.append = function (...nodes) { changed = true; append.apply(this, nodes); };
const styleOf = Object.getOwnPropertyDescriptor(window.HTMLElement.prototype, 'style').get;
Object.defineProperty(window.HTMLElement.prototype, 'style', {
    get() {
        const style = styleOf.call(this);

        return new Proxy(style, { get: (target, name) => target[name], set: (target, name, value) => { changed = true; target[name] = value; return true; } });
    },
});

const { Application } = await import(stimulusUrl);
const { default: OfferComment } = await import('../assets/controllers/offer_comment_controller.js');
Application.start().register('offer-comment', OfferComment);

const turn = () => new Promise((resolve) => setImmediate(resolve));
const card = (letters) => `<div class="offer-comment offer-comment-line" data-controller="offer-comment" data-offer-comment-more-value="Show more" data-offer-comment-less-value="Show less"><q>${'a'.repeat(letters)}</q></div>`;
const links = () => [...document.querySelectorAll('.offer-comment')].map((comment) => {
    const link = comment.querySelector('a');

    return link === null || link.hidden ? null : link.textContent;
});
const facts = {};
// What the browser delivers: the new ones after their first layout, all of them after the width changed
const deliver = (all = false) => observers.forEach((observer) => {
    const targets = [...(all ? observer.targets : observer.fresh)];
    observer.fresh.clear();
    if (targets.length > 0) {
        observer.callback(targets.map((target) => ({ target })), observer);
    }
});
const note = (name) => {
    facts[name] = { links: links(), reads, rounds };
    reads = 0;
    rounds = 0;
    changed = true;
};
const press = (at) => document.querySelectorAll('.offer-comment')[at].querySelector('a').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));

document.body.innerHTML = card(20) + card(60) + card(70);
await turn();
deliver();
note('first');

const more = document.createElement('div');
more.innerHTML = card(30) + card(80);
document.body.append(more);
await turn();
deliver();
note('nextCards');

press(1);
await turn();
note('opened');

line = 320;
deliver(true);
note('widerLine');

letter = 9;
fonts.dispatchEvent(new window.Event('loadingdone'));
note('lateFont');

wide = false;
deliver(true);
fonts.dispatchEvent(new window.Event('loadingdone'));
note('onAPhone');

wide = true;
deliver(true);
note('wideAgain');

// The same cards put in anew from their markup: the links come along, the old cards are let go
const copy = document.body.cloneNode(true);
document.body.replaceWith(copy);
await turn();
deliver();
press(2);
await turn();
note('putInAnew');

facts.observers = observers.length;
facts.observed = observers.reduce((sum, observer) => sum + observer.targets.size, 0);
facts.styleLeft = document.querySelectorAll('q[style*="flex"]').length;

process.stdout.write(JSON.stringify(facts));
process.exit(0);
