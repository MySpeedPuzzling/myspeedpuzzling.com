// Home's feed (assets/controllers/home_feed_controller.js, the real Stimulus in jsdom) for
// tests/HomeFeedNewItemsScriptTest.php:
// - "↑ N new": a tap puts the new cards on the very top, tints them briefly, takes off the cards a merged session card
//   replaces (X-Feed-Replaces) and never reorders the rest;
// - infinite scroll (`scroll`): the sentinel coming near the viewport loads the next page under the list, and the page's
//   own sentinel the one after; a page that failed, or has no answer after 15 seconds (`silentNext`), shows its "Show more".
// - shown again in the apps (`shownAgain`): visibilitychange, msp:shown-again and the morph's msp:page-refreshed arrive
//   together - one new-count ask (assets/refresh_coalesce.js);
// - "Show more" tapped (`tapped`): the ring, a second tap asks nothing, the words after ten seconds or when it fails;
// - another chip picked while the next page is on its way (`otherChip`): that request is dropped, the new list loads its own;
// Input on stdin: {replaces?: list<string>, reducedMotion?: bool, scroll?: bool, failNext?: bool, silentNext?: bool, tapped?: 'comes'|'fails'|'silent', otherChip?: bool, shownAgain?: bool};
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
const dom = new JSDOM('<!doctype html><html><head><style>.d-none { display: none }</style></head><body>'
    + '<div data-controller="home-feed" data-home-feed-page-url-value="/en/hub/feed" data-home-feed-count-url-value="/en/hub/feed/new-count"'
    + ' data-home-feed-new-url-value="/en/hub/feed/new" data-home-feed-seen-url-value="/en/hub/feed/seen" data-home-feed-chip-value="all"'
    + ' data-home-feed-top-value="TOP1" data-home-feed-seen-value="done" data-home-feed-signed-in-value="true" data-home-feed-web-value="true">'
    + '<div id="home-feed" data-live-ignore><div role="feed" data-home-feed-target="list">'
    + card('feed-card-followed', 'followed, lifted to the top')
    + card('feed-card-old-1', 'old one')
    + card('feed-card-old-2', 'old two')
    + '<div class="hf-next" data-home-feed-target="next" data-url="/en/hub/feed?chip=all&cursor=C2&page=2" data-manual="false"><div class="hf-skeleton"></div><a class="visually-hidden-focusable" href="/en/hub/feed?chip=all&cursor=C2&page=2" data-action="home-feed#loadNext"><span class="show-more-words">Show more<span class="btn-ring show-more-ring d-none" data-show-more-wheel></span></span></a></div>'
    + '</div></div>'
    + '<a class="hf-chip" href="/en/hub?chip=photos" data-chip="photos" data-action="home-feed#switchChip">Photos</a>'
    + '<button data-home-feed-target="pill" hidden><span data-home-feed-target="pillText"></span></button>'
    + '</div><div id="toast-container" data-lost-view="This did not load." data-slow-text="This takes longer than usual." data-again-text="Try again"></div></body></html>', { url: 'https://msp.test/en/hub', pretendToBeVisual: true });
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

        if (input.otherChip === true && fetched.length === 1) {
            return new Promise((resolve, reject) => signal.addEventListener('abort', () => {
                globalThis.isDropped = true;
                reject(signal.reason);
            }));
        }

        // From the second question on the scenario says how a tap is answered
        const answer = fetched.length > 1 ? input.tapped : null;

        if (input.silentNext === true && answer !== 'comes' && answer !== 'fails' || answer === 'silent' && fetched.length === 2) {
            return new Promise((resolve, reject) => signal.addEventListener('abort', () => reject(signal.reason)));
        }

        if (input.failNext === true && answer !== 'comes' && answer !== 'silent' || answer === 'fails') {
            return { ok: false, status: 500, text: async () => '' };
        }

        return {
            ok: true,
            text: async () => card(`feed-card-p${page}-1`, 'next page') + card(`feed-card-p${page}-2`, 'next page')
                + `<div class="hf-next" data-home-feed-target="next" data-url="/en/hub/feed?chip=all&cursor=C${page + 1}&page=${page + 1}" data-manual="false"><div class="hf-skeleton"></div><a class="visually-hidden-focusable" href="#"><span class="show-more-words">Show more<span class="btn-ring show-more-ring d-none" data-show-more-wheel></span></span></a></div>`,
            headers: { get: () => null },
        };
    }

    if (String(url).includes('/new-count')) {
        return { ok: true, json: async () => ({ count: 0 }), text: async () => '', headers: { get: () => null } };
    }

    // The list of another chip, with a next page of its own
    if (String(url).includes('chip=photos')) {
        return {
            ok: true,
            text: async () => card('feed-card-photo-1', 'a photo') + '<div class="hf-next" data-home-feed-target="next" data-url="/en/hub/feed?chip=photos&cursor=P2&page=2" data-manual="false"><div class="hf-skeleton"></div></div>',
            headers: { get: () => null },
        };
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
// What takes several turns of the clock takes longer on a busy machine: waited for, at most two seconds, then settled
const until = async (isThere) => {
    for (let turns = 0; turns < 100 && !isThere(); turns += 1) {
        await settle(20);
    }

    await settle();
};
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
    const isManual = () => window.document.querySelector('.hf-next')?.dataset.manual === 'true';
    globalThis.feedObserver.intersect();
    await until(() => (input.silentNext === true || input.otherChip === true ? fetched.length > 0 : ids().length > 3 || isManual()));
    scrolled.afterFirst = { ids: ids(), fetched: [...fetched], observed: observed.map((target) => target.dataset.url) };

    if (input.otherChip === true) {
        window.document.querySelector('.hf-chip').click();
        await until(() => ids().includes('feed-card-photo-1'));
        const other = { dropped: globalThis.isDropped === true, ids: ids(), observed: observed.map((target) => target.dataset.url) };
        globalThis.feedObserver.intersect();
        await until(() => ids().length > 1);
        process.stdout.write(JSON.stringify({ ...other, fetched, then: ids(), isBusy: element.querySelector('[role="feed"]').getAttribute('aria-busy') }));
        process.exit(0);
    }

    if (input.silentNext === true) {
        const waiting = window.document.querySelector('.hf-next');
        await until(() => waiting.classList.contains('is-loading'));
        scrolled.waiting = { manual: waiting.dataset.manual, skeleton: waiting.querySelector('.hf-skeleton') !== null, shown: waiting.classList.contains('is-loading') };
        limits.forEach((over) => over());
        await until(isManual);
    }

    if (input.failNext !== true && input.silentNext !== true) {
        const before = ids().length;
        globalThis.feedObserver.intersect();
        await until(() => ids().length > before);
        scrolled.afterSecond = { ids: ids(), fetched: [...fetched], sentinels: window.document.querySelectorAll('.hf-next').length };
    } else {
        const next = window.document.querySelector('.hf-next');
        scrolled.failed = { manual: next?.dataset.manual, button: next?.querySelector('a')?.className ?? null, skeleton: next?.querySelector('.hf-skeleton') !== null, room: next?.classList.contains('has-room') };

        if (input.tapped !== undefined) {
            // "Show more" is tapped, twice; `silent`: ten seconds later "Try again" lets the question go and asks once more
            const { installShowMoreLate } = await import('../assets/show_more_late.js');
            installShowMoreLate(window.document);
            const button = next.querySelector('a');
            const ring = button.querySelector('[data-show-more-wheel]');
            const tap = (element) => element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
            limits.length = 0;
            tap(button);
            tap(button);
            scrolled.tapped = { ring: !ring.classList.contains('d-none'), limits: limits.length };
            await until(() => (input.tapped === 'silent' ? fetched.length > 1 : ids().length > 3 || next.querySelector('.show-more-late') !== null));

            if (input.tapped === 'silent') {
                const over = new window.Event('animationend', { bubbles: true });
                over.animationName = 'show-more-late';
                ring.dispatchEvent(over);
            }

            const words = next.querySelector('.show-more-late');
            scrolled.tapped.says = words?.textContent ?? null;
            scrolled.tapped.asked = fetched.length;

            if (input.tapped === 'silent') {
                tap(words.querySelector('button'));
                await until(() => fetched.length > scrolled.tapped.asked);
            }

            scrolled.tapped.end = { ids: ids(), asked: fetched.length, words: window.document.querySelectorAll('.show-more-late').length, ring: window.document.querySelectorAll('.show-more-ring:not(.d-none)').length, room: next.isConnected && next.classList.contains('has-room') };
        }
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
