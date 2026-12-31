// Home's feed (assets/controllers/home_feed_controller.js, the real Stimulus in jsdom) for
// tests/HomeFeedNewItemsScriptTest.php:
// - "↑ N new": a tap puts the new cards on the very top, tints them briefly, takes off the cards a merged session card
//   replaces (X-Feed-Replaces) and never reorders the rest;
// - infinite scroll (`scroll`): the sentinel coming near the viewport loads the next page under the list, and the page's
//   own sentinel the one after; a page that failed, or has no answer after 15 seconds (`silentNext`), shows its "Show more".
// - shown again in the apps (`shownAgain`): visibilitychange, msp:shown-again and the morph's msp:page-refreshed arrive
//   together - one new-count ask (assets/refresh_coalesce.js);
// Input on stdin: {replaces?: list<string>, reducedMotion?: bool, scroll?: bool, failNext?: bool, silentNext?: bool, shownAgain?: bool};
// prints facts as JSON.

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
    + '<div class="hf-next" data-home-feed-target="next" data-url="/en/hub/feed?chip=all&cursor=C2&page=2" data-manual="false"><div class="hf-skeleton"></div><a class="visually-hidden-focusable" href="/en/hub/feed?chip=all&cursor=C2&page=2" data-action="home-feed#loadNext">Show more</a></div>'
    + '</div></div>'
    + '<button data-home-feed-target="pill" hidden><span data-home-feed-target="pillText"></span></button>'
    + '</div></body></html>', { url: 'https://msp.test/en/hub', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'FormData', 'getComputedStyle']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
globalThis.CSS = { escape: (value) => value };
window.CSS = globalThis.CSS;
// The observer of the next page's sentinel: the scenario says when it comes into the margin
const observed = [];
globalThis.IntersectionObserver = class {
    constructor(callback) {
        this.callback = callback;
        globalThis.feedObserver = this;
    }

    observe(element) {
        observed.push(element);
    }

    disconnect() {
        observed.length = 0;
    }

    intersect() {
        this.callback(observed.map((target) => ({ target, isIntersecting: true })));
    }
};
window.IntersectionObserver = globalThis.IntersectionObserver;
const scrolls = [];
window.scrollTo = (options) => scrolls.push(options.behavior);
window.matchMedia = (query) => ({ matches: input.reducedMotion === true && query.includes('reduce') });

const fetched = [];
globalThis.fetch = async (url, { signal } = {}) => {
    fetched.push(String(url));

    // A next page of the infinite scroll: its cards and its own sentinel
    if (String(url).includes('cursor=')) {
        const page = Number(new URL(String(url), 'https://msp.test').searchParams.get('page'));

        if (input.silentNext === true) {
            return new Promise((resolve, reject) => signal.addEventListener('abort', () => reject(signal.reason)));
        }

        if (input.failNext === true) {
            return { ok: false, status: 500, text: async () => '' };
        }

        return {
            ok: true,
            text: async () => card(`feed-card-p${page}-1`, 'next page') + card(`feed-card-p${page}-2`, 'next page')
                + `<div class="hf-next" data-home-feed-target="next" data-url="/en/hub/feed?chip=all&cursor=C${page + 1}&page=${page + 1}" data-manual="false"><div class="hf-skeleton"></div><a class="visually-hidden-focusable" href="#">Show more</a></div>`,
            headers: { get: () => null },
        };
    }

    if (String(url).includes('/new-count')) {
        return { ok: true, json: async () => ({ count: 0 }), text: async () => '', headers: { get: () => null } };
    }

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
const ids = () => [...window.document.querySelectorAll('[data-home-feed-target="list"] > article')].map((article) => article.id);

if (input.scroll === true) {
    // The 15 seconds are not waited for: the scenario says when they are over
    const limits = [];
    const timer = window.setTimeout.bind(window);
    window.setTimeout = (callback, ms) => (ms === 15000 ? limits.push(callback) : timer(callback, ms));
    const scrolled = { observedAtConnect: observed.map((target) => target.dataset.url) };
    globalThis.feedObserver.intersect();
    await settle();
    scrolled.afterFirst = { ids: ids(), fetched: [...fetched], observed: observed.map((target) => target.dataset.url) };

    if (input.silentNext === true) {
        await settle(320);
        const waiting = window.document.querySelector('.hf-next');
        scrolled.waiting = { manual: waiting.dataset.manual, skeleton: waiting.querySelector('.hf-skeleton') !== null, shown: waiting.classList.contains('is-loading') };
        limits.forEach((over) => over());
        await settle();
    }

    if (input.failNext !== true && input.silentNext !== true) {
        globalThis.feedObserver.intersect();
        await settle();
        scrolled.afterSecond = { ids: ids(), fetched: [...fetched], sentinels: window.document.querySelectorAll('.hf-next').length };
    } else {
        const next = window.document.querySelector('.hf-next');
        scrolled.failed = { manual: next?.dataset.manual, button: next?.querySelector('a')?.className ?? null, skeleton: next?.querySelector('.hf-skeleton') !== null };
    }

    process.stdout.write(JSON.stringify(scrolled));
    process.exit(0);
}

if (input.shownAgain === true) {
    const counts = () => fetched.filter((url) => url.includes('/new-count')).length;
    const before = counts();
    window.document.dispatchEvent(new window.Event('visibilitychange'));
    window.document.dispatchEvent(new window.Event('msp:shown-again'));
    await settle(300);
    window.document.dispatchEvent(new window.Event('msp:page-refreshed'));
    await settle();

    process.stdout.write(JSON.stringify({ visibility: window.document.visibilityState, asked: counts() - before }));
    process.exit(0);
}

await controller.showNew();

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
