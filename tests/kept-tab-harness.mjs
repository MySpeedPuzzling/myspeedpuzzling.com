// The open tab comes back with Back (assets/controllers/kept_tab_controller.js), for tests/KeptTabScriptTest.php: the real
// Turbo with its own browser adapter and jsdom's history, the real Stimulus and Bootstrap's own tabs, over the pages the
// server rendered. In the apps also their page cache and the refresh in place, installed like app.js does.
//
// Input on stdin: {app, switch, pages: {path: html}, walk: [{path, tab, dropped}]}. For every page of the walk: a link to
// it, a tap on the tab, a link away, Back (`dropped`: the app let go of its copies meanwhile), and the link to it again. Every answer of the server carries its number (`#inside`).
//
// Faked: fetch, matchMedia, IntersectionObserver, scrolling; a Live Component renders nothing.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const moduleUrl = (path) => pathToFileURL(fileURLToPath(new URL(path, import.meta.url))).href;
// One copy of each for the harness and for the app's modules, the builds a bundler takes
const LIBRARIES = {
    '@hotwired/stimulus': moduleUrl('../node_modules/@hotwired/stimulus/dist/stimulus.js'),
    '@hotwired/turbo': moduleUrl('../node_modules/@hotwired/turbo/dist/turbo.es2017-esm.js'),
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        return LIBRARIES[specifier] ? { url: LIBRARIES[specifier], format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const input = JSON.parse(readFileSync(0, 'utf8'));
// Another page of the site: the same <head> (Turbo loads a page with other tracked assets in full), never kept
const elsewhere = Object.values(input.pages)[0]
    .replace(/<body[\s\S]*$/, '<body><main>Elsewhere</main></body></html>')
    .replace(/<meta name="(turbo-cache-control|msp-page-cache)"[^>]*>/g, '')
    .replace('</head>', '<meta name="turbo-cache-control" content="no-cache"></head>');
const dom = new JSDOM(elsewhere, { url: 'https://msp.test/start', pretendToBeVisual: true });
const w = dom.window;

w.isNativeApp = input.app;
w.document.documentElement.toggleAttribute('data-back-in-place', input.switch);
w.scrollTo = () => {};
w.scrollBy = () => {};
w.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
w.IntersectionObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
};
w.Response = Response;

for (const key of Object.getOwnPropertyNames(w).filter((name) => !(name in globalThis))) {
    globalThis[key] = w[key];
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'MutationObserver']) {
    globalThis[key] = w[key];
}
globalThis.window = w;
globalThis.document = w.document;
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'getComputedStyle']) {
    globalThis[key] = w[key].bind(w);
}

let answers = 0;
globalThis.fetch = w.fetch = async (url) => {
    const { pathname } = new URL(String(url.url ?? url), 'https://msp.test');
    const page = input.pages[pathname];
    answers += page === undefined ? 0 : 1;
    // Longer than a frame: a copy is on the screen first
    await wait(40);

    return new Response(page === undefined ? elsewhere : page.replace('</main>', `<p id="inside">${answers}</p></main>`), {
        headers: { 'Content-Type': 'text/html; charset=utf-8' },
    });
};

const Turbo = await import('@hotwired/turbo');
const { Application } = await import('@hotwired/stimulus');
// Its tabs answer a tap by themselves
await import('bootstrap');
const { installBackOnTheWeb } = await import('../assets/back_in_place.js');
const { default: KeptTab } = await import('../assets/controllers/kept_tab_controller.js');

installBackOnTheWeb(Turbo.session.history);
if (input.app) {
    (await import('../assets/native_page_cache.js')).installNativePageCache(Turbo);
    (await import('../assets/native_page_refresh.js')).installNativePageRefresh(Turbo, w, async () => ({
        backendRequest: null, pendingActions: [], on() {}, off() {}, render: async () => {},
    }));
}
Application.start().register('kept-tab', KeptTab);

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const $ = (selector) => w.document.querySelector(selector);
const state = () => ({
    tab: [...w.document.querySelectorAll('[role="tab"].active')].map(({ id }) => id),
    selected: [...w.document.querySelectorAll('[role="tab"][aria-selected="true"]')].map(({ id }) => id),
    // The keyboard reaches the open tab only, the arrows the others
    outOfTabOrder: [...w.document.querySelectorAll('[role="tab"][tabindex="-1"]')].map(({ id }) => id),
    panels: [...w.document.querySelectorAll('[role="tabpanel"].show.active')].map(({ id }) => id),
    answer: Number($('#inside')?.textContent),
    copy: w.document.body.hasAttribute('data-msp-snapshot'),
});
// What the first picture of the new page shows, then the page at rest
const arrive = async (go) => {
    let first = null;
    w.document.addEventListener('turbo:render', () => w.requestAnimationFrame(() => {
        first = state();
    }), { once: true });
    const loaded = new Promise((resolve) => w.document.addEventListener('turbo:load', resolve, { once: true }));
    await go();
    await Promise.race([loaded, wait(5000).then(() => {
        throw new Error(`No page came: ${w.location.href}`);
    })]);
    await wait(150);

    return { first, rest: state() };
};
const link = (path) => arrive(() => {
    $('main').insertAdjacentHTML('beforeend', `<a id="to" href="${path}">there</a>`);
    $('#to').click();
});

// The first page's own load is over before anything is tapped
while (w.document.readyState !== 'complete') {
    await wait(5);
}
await wait(100);
const result = [];

for (const { path, tab, dropped = false } of input.walk) {
    const opened = (await link(path)).rest;
    $(`#${tab}`).click();
    await wait(50);
    const tapped = state();
    const kept = Object.keys(w.sessionStorage).filter((key) => key.startsWith('msp-kept:')).length;

    if (!input.app && !input.switch) {
        // Back is a full page load then, which jsdom has not
        result.push({ opened, tapped, kept });
        continue;
    }

    await link('/elsewhere');
    if (dropped) {
        Turbo.cache.clear();
    }
    const back = await arrive(() => w.history.back());
    // The tabs are Bootstrap's as before
    const first = $('[role="tab"]');
    first.click();
    await wait(50);
    const firstAgain = state();
    $(`#${tab}`).click();
    await wait(50);

    result.push({ opened, tapped, kept, back: back.first, atRest: back.rest, firstAgain, linked: (await link(path)).first });
}

process.stdout.write(JSON.stringify(result));
process.exit(0);
