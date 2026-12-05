// Stage B of the apps' page cache (assets/native_page_refresh.js) on the real Turbo of node_modules (8.0.23) in jsdom,
// driven like both Hotwire Native adapters drive a visit (the same adapter as tests/native-page-cache-harness.mjs), with
// assets/native_page_cache.js installed too. tests/Controller/Native/NativePageRefreshScriptTest.php hands over one
// scenario on stdin and gets JSON back - each scenario runs in a process of its own (Turbo is a singleton).
//
// Input: {scenario, ...options}

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const input = JSON.parse(readFileSync(0, 'utf8'));

// A class B page: the refresh meta, <main> with what the scenarios look at
const bPage = (version, { viewer = 'p1', meta = true, rows = 1, extraMain = '', title = 'Puzzle' } = {}) => `<!DOCTYPE html><html><head>`
    + `<title>${title}</title>`
    + `<meta name="turbo-cache-control" content="no-preview">${meta ? '<meta name="msp-page-cache" content="refresh">' : ''}`
    + `<meta name="msp-rendered-at" content="${version}">`
    + `<meta name="msp-native-auth" content="in" data-msp-viewer="${viewer}"></head>`
    + `<body><div id="outside">outside ${version}</div><main>`
    + `<p id="text">puzzle ${version}</p>`
    + `<details id="more"><summary>More</summary>more ${version}</details>`
    + `<div id="bar" class="compact-bar" data-controller="compact-bar" inert>bar ${version}</div>`
    + `<div class="collapse" id="answer">answer ${version}</div>`
    + `<div id="times" data-controller="live" data-live-name-value="PuzzleTimes"><p id="times-text">times ${version}</p></div>`
    + `<div id="lazy" data-controller="live" data-live-name-value="MostSolvedPuzzles" data-action="live:appear->live#$render" loading="lazy">placeholder</div>`
    + `<div id="search" data-controller="live" data-live-name-value="GlobalSearch"><input id="search-q" name="q" value=""></div>`
    + `<form id="note"><input id="note-q" name="q" value=""></form>`
    + `<div class="field"><select id="pick" class="form-select"><option value="">Any</option><option value="a">A</option></select></div>`
    + `<ul id="rows">${Array.from({ length: rows }, (_, i) => `<li>row ${i + 1} ${version}</li>`).join('')}</ul>`
    + extraMain
    + `</main></body></html>`;

const otherPage = (text, cacheControl = 'no-cache') => `<!DOCTYPE html><html><head><meta name="turbo-cache-control" content="${cacheControl}">`
    + `<meta name="msp-native-auth" content="in" data-msp-viewer="p1"></head><body><main><p id="text">${text}</p></main></body></html>`;

const START = input.start ?? 'b';
const dom = new JSDOM(START === 'a' ? otherPage('faq v1', 'no-preview') : bPage('v1', { extraMain: input.extraMain ?? '' }), { url: 'https://msp.test/en/puzzle/1', pretendToBeVisual: true });
const w = dom.window;
for (const key of Object.getOwnPropertyNames(w)) {
    if (!(key in globalThis)) {
        try {
            globalThis[key] = w[key];
        } catch {
            // read-only in node
        }
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException']) {
    globalThis[key] = w[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle', 'scrollTo']) {
    globalThis[key] = w[key].bind(w);
}
w.scrollTo = () => {};
globalThis.scrollTo = () => {};
w.scrollBy = () => {};
globalThis.window = w;
globalThis.document = w.document;

// Every request: the path, how (a Turbo visit asks for turbo-stream too, the refresh only for HTML), and the answer
const requests = [];
// The Live Components' own requests (as the library sends them: with the page's URL in `X-Live-Url`)
const componentRequests = [];
let answer = (path) => ({ status: 200, body: path === '/en/puzzle/1' ? bPage('v2', { rows: 2 }) : otherPage(`${path} fetched`) });
const fetchStub = async (url, options = {}) => {
    const target = new URL(String(url.url ?? url));
    const headers = url.headers ?? options.headers ?? {};
    const accept = typeof headers.get === 'function' ? headers.get('Accept') : headers.Accept;
    if (target.pathname.startsWith('/en/_components/')) {
        componentRequests.push({ path: target.pathname, liveUrl: headers['X-Live-Url'] ?? null });
        return new Response('', { status: 200, headers: { 'Content-Type': 'application/vnd.live-component+html' } });
    }
    requests.push({ path: target.pathname, accept: String(accept ?? '') });
    const { status, body, redirected = false } = answer(target.pathname);
    const response = new Response(body, { status, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    if (redirected) {
        Object.defineProperty(response, 'redirected', { value: true });
    }

    return response;
};
globalThis.fetch = fetchStub;
w.fetch = fetchStub;

const Turbo = await import('../node_modules/@hotwired/turbo/dist/turbo.es2017-esm.js');

const log = [];
const text = (id = 'text') => w.document.getElementById(id)?.textContent ?? null;
let restoration = 0;
Turbo.registerAdapter({
    visitProposedToLocation(location, options) {
        log.push({ event: 'proposed', path: location.pathname, action: options && options.action });
        setTimeout(() => Turbo.navigator.startVisit(location, `r${++restoration}`, options), 0);
    },
    visitStarted(visit) {
        log.push({ event: 'started', path: visit.location.pathname, action: visit.action, hasCachedSnapshot: visit.hasCachedSnapshot() });
        visit.issueRequest();
        visit.changeHistory();
        visit.loadCachedSnapshot();
    },
    visitRequestStarted() {},
    visitRequestCompleted(visit) {
        visit.loadResponse();
    },
    visitRequestFailedWithStatusCode(visit, statusCode) {
        log.push({ event: 'failed', path: visit.location.pathname, statusCode });
    },
    visitRequestFinished() {},
    visitRendered(visit) {
        log.push({ event: 'rendered', path: visit.location.pathname, text: text(), restored: w.document.body.hasAttribute('data-msp-snapshot') });
    },
    visitCompleted(visit) {
        log.push({ event: 'completed', path: visit.location.pathname, text: text() });
    },
    visitFailed() {},
    formSubmissionStarted() {},
    formSubmissionFinished() {},
    pageInvalidated() {},
    linkPrefetchingIsEnabledForLocation() {
        return false;
    },
});

const cache = await import('../assets/native_page_cache.js');
cache.installNativePageCache(Turbo, w);
const refresh = await import('../assets/native_page_refresh.js');

// Live Components: each re-render is recorded and sends the request the library sends (window.fetch, `X-Live-Url`)
const rendered = [];
const liveComponentOf = (element) => Promise.resolve({
    backendRequest: null,
    on() {},
    off() {},
    render() {
        const name = element.getAttribute('data-live-name-value');
        rendered.push(name);
        return w.fetch(`https://msp.test/en/_components/${name}`, {
            method: 'POST',
            headers: { Accept: 'application/vnd.live-component+html', 'X-Live-Url': w.location.pathname },
        });
    },
});
const installed = refresh.installNativePageRefresh(Turbo, w, liveComponentOf);

const settle = (ms = 120) => new Promise((resolve) => setTimeout(resolve, ms));
const until = async (done, cap = 3000) => {
    const start = Date.now();
    while (!done() && Date.now() - start < cap) {
        await settle(10);
    }
    await settle(80);
};
const ended = (from) => () => log.slice(from).some((entry) => entry.event === 'completed' || entry.event === 'failed');
const visit = async (path, options = {}) => {
    const from = log.length;
    Turbo.navigator.startVisit(new URL(path, 'https://msp.test'), `r${++restoration}`, { action: 'advance', ...options });
    await until(ended(from));
};
const response = (html) => ({ statusCode: 200, responseHTML: html, redirected: false });
const leave = () => visit('/en/faq', { response: response(otherPage('faq')) });
const back = async () => {
    await visit(START === 'a' ? '/en/puzzle/1' : '/en/puzzle/1', { action: 'restore' });
    // The refresh's own fetch and morph
    await settle(250);
};
const $ = (selector) => w.document.querySelector(selector);
const state = () => ({
    text: text(),
    rows: w.document.querySelectorAll('#rows li').length,
    times: text('times-text'),
    outside: text('outside'),
    detailsOpen: $('#more')?.hasAttribute('open') ?? null,
    more: text('more'),
    barVisible: $('#bar')?.classList.contains('is-visible') ?? null,
    barInert: $('#bar')?.hasAttribute('inert') ?? null,
    answerShown: $('#answer')?.classList.contains('show') ?? null,
    note: $('#note-q')?.value ?? null,
    restored: w.document.body.hasAttribute('data-msp-snapshot'),
    fetchedAt: w.document.body.getAttribute('data-msp-fetched-at'),
    renderedAt: w.document.querySelector('meta[name="msp-rendered-at"]')?.getAttribute('content') ?? null,
    title: w.document.title,
});

const out = { installed, log, requests, rendered, componentRequests };

await settle();

// The player opened things on the page before leaving it
const openThings = () => {
    $('#more').setAttribute('open', '');
    $('#bar').classList.add('is-visible');
    $('#bar').removeAttribute('inert');
    $('#answer').classList.add('show');
};

switch (input.scenario) {
    // Back to a class B page: the copy at once, then the fresh <main> morphed in with what the player opened kept
    case 'back': {
        openThings();
        const fetchedBefore = w.document.body.getAttribute('data-msp-fetched-at');
        await leave();
        log.length = 0;
        requests.length = 0;
        // What the copy showed when Back rendered it
        let atRender = null;
        w.document.addEventListener('turbo:load', () => {
            atRender = atRender ?? state();
        });
        await back();
        out.atRender = atRender;
        out.after = state();
        out.fetchedBefore = fetchedBefore;
        break;
    }
    // A class A page (no refresh meta) restored: nothing is fetched
    case 'class-a': {
        await leave();
        requests.length = 0;
        log.length = 0;
        await back();
        out.after = state();
        break;
    }
    // The fresh answer is not what the copy can be morphed with: Turbo's own same-URL replace visit instead
    case 'fallback': {
        const kinds = {
            status: () => ({ status: 404, body: otherPage('gone') }),
            redirect: () => ({ status: 200, body: bPage('v2'), redirected: true }),
            viewer: () => ({ status: 200, body: bPage('v2', { viewer: 'p2' }) }),
            'not-b': () => ({ status: 200, body: bPage('v2', { meta: false }) }),
        };
        await leave();
        answer = (path) => (path === '/en/puzzle/1' ? kinds[input.kind]() : { status: 200, body: otherPage(`${path} fetched`) });
        log.length = 0;
        requests.length = 0;
        await back();
        await until(() => log.some((entry) => entry.event === 'proposed') && ended(0)());
        out.after = state();
        break;
    }
    // Offline: the copy stays as it is
    case 'offline': {
        await leave();
        const failing = async () => {
            throw new TypeError('Failed to fetch');
        };
        globalThis.fetch = failing;
        w.fetch = failing;
        log.length = 0;
        await back();
        out.after = state();
        break;
    }
    // Something typed into a field after Back (or the field in focus): that form keeps what was typed
    case 'typing': {
        await leave();
        log.length = 0;
        requests.length = 0;
        // Typed while the refresh is on its way
        const original = answer;
        answer = (path) => {
            if (path === '/en/puzzle/1') {
                w.document.getElementById('note-q').value = 'typed';
            }
            return original(path);
        };
        await back();
        out.after = state();
        break;
    }
    // The player went on before the fresh page came: it is not morphed into the next page
    case 'left-before-answer': {
        await leave();
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        const original = w.fetch;
        const slow = async (url, options) => {
            if (new URL(String(url.url ?? url)).pathname === '/en/puzzle/1' && !(url instanceof Request)) {
                await gate;
            }
            return original(url, options);
        };
        globalThis.fetch = slow;
        w.fetch = slow;
        await visit('/en/puzzle/1', { action: 'restore' });
        await settle(50);
        await visit('/en/guides', { response: response(otherPage('guides')) });
        release();
        await settle(250);
        out.after = state();
        break;
    }
    // A TomSelect picker on the page left: the copy keeps the plain field (the controller builds the picker again)
    case 'tomselect-copy': {
        // The shells also ask for a copy when the screen only disappears (a tab switch): the live page keeps its picker
        Turbo.session.view.cacheSnapshot();
        await settle();
        out.livePageWrappers = w.document.querySelectorAll('.ts-wrapper').length;
        out.livePageTomselected = w.document.querySelectorAll('.tomselected').length;
        const copy = Turbo.session.view.snapshotCache.entries['https://msp.test/en/puzzle/1'];
        out.cached = copy !== undefined;
        if (copy) {
            out.wrappers = copy.element.querySelectorAll('.ts-wrapper').length;
            out.tomselected = copy.element.querySelectorAll('.tomselected').length;
            out.selectTabindex = copy.element.querySelector('#ts').getAttribute('tabindex');
            out.calendars = copy.element.querySelectorAll('.flatpickr-calendar').length;
        }
        break;
    }
    // A field a Live Component's model changed (the filters it keeps) does not keep a class B page from being kept - the
    // component re-renders from its props at once; a field outside a component that the player changed does
    case 'changed-field': {
        if (input.where === 'live') {
            $('#times').insertAdjacentHTML('beforeend', '<input type="radio" name="r" id="r1" value="a" checked><input type="radio" name="r" id="r2" value="b">');
            $('#r2').checked = true;
        } else {
            $('#note-q').value = 'typed';
        }
        await leave();
        out.cached = Turbo.session.view.snapshotCache.entries['https://msp.test/en/puzzle/1'] !== undefined;
        break;
    }
    default:
        throw new Error(`unknown scenario ${input.scenario}`);
}

await settle();
process.stdout.write(JSON.stringify(out));
process.exit(0);
