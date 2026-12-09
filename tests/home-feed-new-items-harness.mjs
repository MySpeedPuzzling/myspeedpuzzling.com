// "↑ N new" of Home's feed (assets/controllers/home_feed_controller.js, the real Stimulus in jsdom) for
// tests/HomeFeedNewItemsScriptTest.php: a tap puts the new cards on the very top - above a followed card that the
// ranking lifted to the list's top - tints them briefly, takes off the cards a merged session card replaces
// (X-Feed-Replaces) and never reorders the rest. Input on stdin: {replaces?: list<string>}; prints the facts as JSON.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const input = JSON.parse(readFileSync(0, 'utf8'));
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'bootstrap') {
            return { url: 'data:text/javascript,export const Dropdown = { getOrCreateInstance: () => ({ show() {} }), getInstance: () => null }; export const Offcanvas = { getOrCreateInstance: () => ({ show() {}, hide() {} }) };', format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/turbo') {
            return { url: 'data:text/javascript,export const renderStreamMessage = () => {};', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const card = (id, text) => `<article class="hf-card" id="${id}">${text}</article>`;
const dom = new JSDOM('<!doctype html><html><body>'
    + '<div data-controller="home-feed" data-home-feed-page-url-value="/en/hub/feed" data-home-feed-count-url-value="/en/hub/feed/new-count"'
    + ' data-home-feed-new-url-value="/en/hub/feed/new" data-home-feed-seen-url-value="/en/hub/feed/seen" data-home-feed-chip-value="all"'
    + ' data-home-feed-top-value="TOP1" data-home-feed-seen-value="done" data-home-feed-signed-in-value="true" data-home-feed-web-value="true">'
    + '<div id="home-feed" data-live-ignore><div role="feed" data-home-feed-target="list">'
    + card('feed-card-followed', 'followed, lifted to the top')
    + card('feed-card-old-1', 'old one')
    + card('feed-card-old-2', 'old two')
    + '</div></div>'
    + '<button data-home-feed-target="pill" hidden><span data-home-feed-target="pillText"></span></button>'
    + '</div></body></html>', { url: 'https://msp.test/en/hub', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'FormData', 'getComputedStyle']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
globalThis.CSS = { escape: (value) => value };
window.CSS = globalThis.CSS;
globalThis.IntersectionObserver = class {
    observe() {}
    disconnect() {}
};
window.IntersectionObserver = globalThis.IntersectionObserver;
const scrolls = [];
window.scrollTo = (options) => scrolls.push(options.behavior);
window.matchMedia = (query) => ({ matches: input.reducedMotion === true && query.includes('reduce') });

const fetched = [];
globalThis.fetch = async (url) => {
    fetched.push(String(url));
    const headers = { 'X-Feed-Top': 'TOP2', 'X-Feed-Replaces': (input.replaces ?? []).join(' ') };

    return {
        ok: true,
        text: async () => card('feed-card-new-1', 'new one') + card('feed-busy-new-2', 'a session that grew'),
        headers: { get: (name) => headers[name] ?? null },
    };
};

const { Application } = await import('@hotwired/stimulus');
const { default: HomeFeed } = await import('../assets/controllers/home_feed_controller.js');
const application = Application.start(window.document.documentElement);
application.register('home-feed', HomeFeed);
const settle = (ms = 50) => new Promise((resolve) => setTimeout(resolve, ms));
await settle();

const element = window.document.querySelector('[data-controller="home-feed"]');
const controller = application.getControllerForElementAndIdentifier(element, 'home-feed');
await controller.showNew();

const ids = () => [...window.document.querySelectorAll('[data-home-feed-target="list"] > article')].map((article) => article.id);
const out = {
    fetched,
    ids: ids(),
    highlighted: [...window.document.querySelectorAll('.hf-card-new')].map((article) => article.id),
    top: window.document.getElementById('home-feed').dataset.hfTop,
    scrolls,
};
await settle(1700);
out.highlightedLater = [...window.document.querySelectorAll('.hf-card-new')].map((article) => article.id);

process.stdout.write(JSON.stringify(out));
process.exit(0);
