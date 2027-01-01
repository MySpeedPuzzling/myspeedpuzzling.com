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
// - a list that does not come (`lostList`): every question waits until the scenario answers it, so nothing is waited for by the clock;
// Input on stdin: {lostList?: bool, replaces?: list<string>, reducedMotion?: bool, scroll?: bool, failNext?: bool, silentNext?: bool, tapped?: 'comes'|'fails'|'silent', otherChip?: bool, shownAgain?: bool};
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
    + '<a class="hf-chip is-selected" href="/en/hub" data-chip="all" data-action="home-feed#switchChip">All</a>'
    + '<button data-home-feed-target="pill" hidden><span data-home-feed-target="pillText"></span></button>'
    + '</div><div id="toast-container" data-lost-view="This did not load." data-slow-text="This takes longer than usual." data-again-text="Try again" data-lost-action="Check if it worked."></div><template id="floating-message-template"><div data-kind="trouble" class="floating-message"><p data-floating-message-text></p></div></template></body></html>', { url: 'https://msp.test/en/hub', pretendToBeVisual: true });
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
const asked = [];
globalThis.fetch = async (url, { signal } = {}) => {
    fetched.push(String(url));

    if (input.lostList === true) {
        return new Promise((resolve, reject) => {
            signal?.addEventListener('abort', () => reject(signal.reason));
            asked.push({
                url: new URL(String(url), 'https://msp.test'),
                comes: (rows) => resolve({ ok: true, text: async () => rows, headers: { get: (name) => (name === 'X-Feed-Top' ? 'TOP9' : null) } }),
                refused: (status) => resolve({ ok: false, status, text: async () => '<h1>Error</h1>', headers: { get: () => null } }),
                lost: () => reject(new TypeError('Failed to fetch')),
                breaks: () => resolve({ ok: true, text: async () => '', headers: { get: () => undefined.broken } }),
            });
        });
    }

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

if (input.lostList === true) {
    const errors = [];
    // The limit of an answer: over when the scenario says so
    const limits = [];
    const timer = globalThis.setTimeout;
    globalThis.setTimeout = (callback, ms, ...more) => (ms === 15000 ? limits.push(callback) : timer(callback, ms, ...more));
    process.on('unhandledRejection', (error) => errors.push(error.message));
    // Every promise that can go on has gone on: no clock
    const rest = async () => {
        for (let turns = 0; turns < 10; turns += 1) {
            await new Promise((resolve) => setImmediate(resolve));
        }
    };
    const { document } = window;
    const $ = (selector) => document.querySelector(selector);
    const last = () => asked[asked.length - 1];
    const tap = async (selector) => {
        $(selector).click();
        await rest();
    };
    const answer = async (question, how, ...what) => {
        question[how](...what);
        await rest();
    };
    const state = () => ({
        rows: ids(),
        words: $('[role="feed"] > .ls-words')?.textContent ?? null,
        chip: $('.hf-chip.is-selected').dataset.chip,
        said: [...document.querySelectorAll('#toast-container [data-floating-message-text]')].map((text) => text.textContent),
        errors: errors.splice(0),
        busy: $('[role="feed"]').getAttribute('aria-busy') === 'true' || $('[role="feed"]').classList.contains('is-dimmed'),
    });
    const quiet = () => $('#toast-container').replaceChildren();
    const facts = {};
    const photos = card('photo-1', 'a photo');

    await tap('[data-chip="photos"]');
    await answer(last(), 'lost');
    facts.lost = { ...state(), address: window.location.search, watched: observed.length };

    const before = asked.length;
    controller.lastPollAt = 0;
    await controller.poll();
    facts.lost.polled = asked.length - before;

    const line = $('.ls-words');
    $('.ls-again').focus();
    await tap('.ls-again');
    facts.askedAgain = { ...state(), asked: [last().url.searchParams.get('chip')] };
    await answer(last(), 'refused', 503);
    facts.again503 = { ...state(), sameLine: $('.ls-words') === line, focus: document.activeElement.className };
    await tap('.ls-again');
    await answer(last(), 'comes', photos);
    facts.comes = { ...state(), focus: document.activeElement.getAttribute('role') };

    // The older question fails after the newer one was answered, and before it
    await tap('[data-chip="all"]');
    const older = last();
    await tap('[data-chip="photos"]');
    await answer(last(), 'comes', photos);
    await answer(older, 'lost');
    facts.olderFails = state();

    // Its answer was on its way already when the next chip was tapped: nothing to stop any more
    await tap('[data-chip="all"]');
    last().refused(500);
    $('[data-chip="photos"]').click();
    await rest();
    facts.olderRefused = state();
    await answer(last(), 'comes', photos);

    // Undo and the chip that is open already: the rows are right, they stay
    await tap('[data-chip="photos"]');
    await answer(last(), 'refused', 502);
    facts.sameChip = state();
    quiet();

    controller.showPill(2, '2 new');
    controller.showNew();
    await rest();
    await answer(last(), 'lost');
    facts.pill = { ...state(), pill: !$('[data-home-feed-target="pill"]').hidden };
    quiet();

    // No answer at all: the pill, then a chip
    controller.showNew();
    await rest();
    limits.pop()();
    await rest();
    facts.silentPill = { ...state(), pill: !$('[data-home-feed-target="pill"]').hidden };
    quiet();
    await tap('[data-chip="all"]');
    limits.pop()();
    await rest();
    facts.silentChip = state();
    await tap('[data-chip="photos"]');
    await answer(last(), 'comes', photos);

    // A card's menu and Undo without a connection, then with a server that is being changed
    $('[data-controller="home-feed"]').insertAdjacentHTML('beforeend', '<form id="card" action="/fewer" method="post" data-action="submit->home-feed#cardAction"><button type="submit">Fewer</button></form>'
        + '<div class="floating-message" id="message"><form id="undo" action="/undo" method="post" data-action="submit->home-feed#undo"><button type="submit">Undo</button></form></div>');
    await rest();

    for (const [name, how, ...what] of [['Lost', 'lost'], ['503', 'refused', 503]]) {
        for (const form of ['card', 'undo']) {
            const before = asked.length;
            $(`#${form} button`).click();
            await rest();
            await answer(last(), how, ...what);
            facts[form + name] = { ...state(), asked: asked.slice(before).map(({ url }) => url.pathname), works: !$(`#${form} button`).disabled, stays: $('#message') !== null };
            quiet();
        }
    }

    await tap('[data-chip="all"]');
    await answer(last(), 'refused', 404);
    facts.notFound = state();
    await tap('[data-chip="photos"]');
    await answer(last(), 'comes', photos);
    await tap('[data-chip="all"]');
    await answer(last(), 'breaks');
    facts.scriptError = state();

    // The page is left and comes back from Turbo's copy of it
    const comesBack = async (isPreview = false) => {
        const layout = $('[data-controller="home-feed"]');
        const copy = layout.cloneNode(true);
        document.documentElement.toggleAttribute('data-turbo-preview', isPreview);
        const questions = asked.length;
        layout.replaceWith(copy);
        await rest();

        return { ...state(), asked: asked.slice(questions).map(({ url }) => url.searchParams.get('chip')) };
    };
    await tap('[data-chip="photos"]');
    await answer(last(), 'comes', photos);
    facts.backToAGoodList = await comesBack();
    await tap('[data-chip="all"]');
    await answer(last(), 'lost');
    facts.preview = await comesBack(true);
    facts.backToTheWords = await comesBack();
    await answer(last(), 'comes', card('all-1', 'everything'));
    facts.backAndThere = state();
    await tap('[data-chip="photos"]');
    const left = last();
    facts.backInBetween = await comesBack();
    await answer(left, 'lost');
    await answer(last(), 'comes', photos);
    facts.backInBetweenThere = state();

    process.stdout.write(JSON.stringify(facts), () => process.exit(0));
    await new Promise(() => {});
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
