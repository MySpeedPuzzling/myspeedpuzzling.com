// What the page on the screen says of its sheets and scripts (assets/tracked_parts.js): the real Turbo in jsdom, before a
// server that keeps one message and gives it away once. tests/TrackedPartsScriptTest.php reads the facts it prints.
// `node tests/tracked-parts-harness.mjs walk`; `plain` leaves our part out: what Turbo does alone.
// `node tests/tracked-parts-harness.mjs signature < page.html`: what the browser says of this page.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const [, , walk = 'walk'] = process.argv;

const HEADER = 'X-Tracked-Parts';
const sheet = (name) => `<link rel="stylesheet" href="/${name}.css" data-turbo-track="reload">`;
const page = (title, sheets, message = null) => `<!DOCTYPE html><html><head><title>${title}</title>${sheets.map(sheet).join('')}</head>
    <body><h1>${title}</h1>${message === null ? '' : `<p id="message">${message}</p>`}<form method="post" action="/save"></form>
    <turbo-frame id="window"></turbo-frame></body></html>`;
const LOAD_AGAIN = '<!DOCTYPE html><html><head><meta name="turbo-visit-control" content="reload"></head><body></body></html>';
const PAGES = { '/light': ['Light', ['app']], '/dark': ['Dark', ['app', 'dark']], '/other-dark': ['Other', ['app', 'dark']] };

const first = walk === 'signature' ? readFileSync(0, 'utf8') : page('Light', ['app']);
// jsdom cannot load another page and says so
const dom = new JSDOM(first, { url: 'https://msp.test/light', pretendToBeVisual: true, virtualConsole: new VirtualConsole() });
const w = dom.window;
w.Response = Response;
w.CSS = { escape: String };
w.scrollTo = () => {};
w.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };

for (const key of Object.getOwnPropertyNames(w).filter((name) => !(name in globalThis))) {
    globalThis[key] = w[key];
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'MutationObserver', 'FormData']) {
    globalThis[key] = w[key];
}
globalThis.window = w;
globalThis.document = w.document;
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'getComputedStyle']) {
    globalThis[key] = w[key].bind(w);
}

const { crc32, installTrackedParts } = await import('../assets/tracked_parts.js');
let message = null;
let requests = [];

/** As PageLoadedAgainSubscriber: a page with other sheets gives no message away */
const pageAt = (path, said) => {
    const [title, sheets] = PAGES[path];

    if (message !== null && said !== null && said !== crc32(sheets.map(sheet).join(''))) return LOAD_AGAIN;

    const answer = page(title, sheets, message);
    message = null;

    return answer;
};

globalThis.fetch = w.fetch = async (request, options = {}) => {
    const { pathname } = new URL(String(request.url ?? request), w.location.href);
    const headers = new Headers(options.headers ?? request.headers);
    requests.push({ to: pathname, says: headers.has(HEADER) });
    const isForm = pathname === '/save';

    if (isForm) message = 'Saved';

    if (headers.has('Turbo-Frame')) {
        return Object.defineProperty(new Response('<turbo-frame id="window">In it</turbo-frame>', { headers: { 'Content-Type': 'text/html' } }), 'url', { value: `https://msp.test${pathname}` });
    }

    // fetch() follows a redirect with the headers of the form
    const at = isForm ? w.leadsTo : pathname;
    const response = new Response(pageAt(at, headers.get(HEADER)), { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    Object.defineProperty(response, 'redirected', { value: isForm });
    Object.defineProperty(response, 'url', { value: `https://msp.test${at}` });

    return response;
};

const Turbo = await import('@hotwired/turbo');

if (walk !== 'plain') installTrackedParts(Turbo.session, w.document);

const wait = (ms) => new Promise((done) => setTimeout(done, ms));
let reloads = 0;
let shown = null;
// The whole page again, as the browser asks: without a header
w.document.addEventListener('turbo:reload', () => {
    reloads++;
    shown = new JSDOM(pageAt(new URL(w.goesTo, w.location.href).pathname, null)).window.document;
});
const step = async (goesTo, go) => {
    [requests, reloads, shown] = [[], 0, null];
    w.goesTo = goesTo;
    go();
    await wait(150);
    const doc = shown ?? w.document;

    return { title: doc.title, message: doc.querySelector('#message')?.textContent ?? null, reloads, requests: requests.map(({ to, says }) => says ? `${to} says` : to) };
};
const send = (leadsTo) => step(leadsTo, () => {
    w.leadsTo = leadsTo;
    w.document.querySelector('form').requestSubmit();
});

const out = {};

if (walk === 'signature') {
    out.said = null;
    w.document.addEventListener('turbo:before-fetch-request', (event) => {
        out.said = event.detail.fetchOptions.headers[HEADER] ?? null;
        out.turbo = Turbo.session.view.snapshot.headSnapshot.trackedElementSignature;
    });
    Turbo.visit('/dark');
    await wait(50);
} else {
    // jsdom stays on the light page whenever Turbo loads the page again
    out.formToOtherSheets = await send('/dark');
    out.formToSameSheets = await send('/light');
    message = 'Kept';
    out.linkToOtherSheets = await step('/dark', () => Turbo.visit('/dark'));
    out.linkWithoutMessage = await step('/dark', () => Turbo.visit('/dark'));
    out.frame = await step('/light', () => { w.document.querySelector('turbo-frame').src = '/window'; });
    out.crc = crc32('Příliš 123456789');
}

process.stdout.write(JSON.stringify(out), () => process.exit(0));
