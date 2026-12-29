// A link or a form inside the site that ends at an error page (assets/error_page.js): the real Turbo with its own history in
// jsdom, where the scripts of a page really run. tests/ErrorPageScriptTest.php reads the facts it prints.
// `node tests/error-page-harness.mjs <walk>`; a second word, `plain`, leaves our part out: what Turbo does alone. A walk that
// ends at a full load has a process of its own: the browser would be on another document then.

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const [, , walk = 'same', plain] = process.argv;
const OURS = plain !== 'plain';

// Our bundle as the site writes it, its text in place of an address so that jsdom runs it: every run counts. `build` is what
// a deploy changes
const bundle = (build) => `<link rel="stylesheet" href="/build/app.${build}.css" data-turbo-track="reload">
    <script data-turbo-track="reload"${OURS ? ' data-turbo-eval="false"' : ''}>window.runs = (window.runs ?? 0) + 1;</script>`;
const page = (title, { build = 'one', body = '' } = {}) => `<!DOCTYPE html><html><head><title>${title}</title>
    <style>@font-face{font-family:Letters;font-display:optional;src:url(/letters.woff2)}main{visibility:hidden}</style>
    <meta name="turbo-cache-control" content="no-cache">${build === null ? '' : bundle(build)}</head><body><h1>${title}</h1>${body}</body></html>`;
const FORM = '<form method="post" action="/save"><input name="words" value="typed"></form>';

const answers = {
    '/list': [200, page('List', { body: FORM })],
    '/gone': [404, page('Not found')],
    '/other': [200, page('Other')],
    '/deployed': [404, page('Not found', { build: 'two' })],
    '/gateway': [502, '<html><head><title>502</title></head><body><h1>Bad Gateway</h1></body></html>'],
    '/nothing': [502, ''],
};
let saved = [500, page('Broken')];
const asked = [];

let loads = 0;
// jsdom goes nowhere: a full load Turbo asks for is this message
const virtualConsole = new VirtualConsole().on('jsdomError', ({ message }) => { loads += message.includes('navigation') ? 1 : 0; });
const dom = new JSDOM(answers['/list'][1], { url: 'https://msp.test/list', pretendToBeVisual: true, runScripts: 'dangerously', virtualConsole });
const w = dom.window;
w.scrollTo = () => {};
w.Response = Response;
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
globalThis.fetch = w.fetch = async (request, options = {}) => {
    const { pathname } = new URL(String(request.url ?? request), w.location.href);
    const method = String(options.method ?? request.method ?? 'get').toUpperCase();
    const [status, html] = pathname === '/save' ? saved : answers[pathname];
    asked.push(`${method} ${pathname}`);

    return new Response(html, { status, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
};

const Turbo = await import('@hotwired/turbo');
const { installErrorPage } = await import('../assets/error_page.js');

if (OURS) {
    installErrorPage(w, () => { loads++; });
}

const wait = (ms) => new Promise((done) => setTimeout(done, ms));
const settled = () => wait(120);
let visits = [];
w.document.addEventListener('turbo:visit', ({ detail }) => visits.push(detail.action));

// What a part loaded later put into the head: a stylesheet and a style of its own
const late = () => w.document.head.insertAdjacentHTML('beforeend', '<link rel="stylesheet" href="/build/late.css"><style>.late{}</style>');
const facts = (more = {}) => ({
    title: w.document.title,
    at: w.location.pathname,
    runs: w.runs,
    late: w.document.head.querySelectorAll('link[href="/build/late.css"]').length + [...w.document.head.querySelectorAll('style')].filter((style) => style.textContent === '.late{}').length,
    // The site's own font: declared to wait, once, and nothing else of its style with it
    waits: [...w.document.head.querySelectorAll('style')].filter((style) => style.textContent === '@font-face{font-family:Letters;font-display:block;src:url(/letters.woff2)}').length,
    loads,
    ...more,
});
const visit = async (address) => {
    Turbo.visit(address);
    await settled();
};
const back = async () => {
    visits = [];
    w.history.back();
    await settled();
};
const send = async (answer) => {
    saved = answer;
    w.document.querySelector('form').requestSubmit();
    await settled();
};

const out = {};

if (walk === 'same') {
    late();
    await visit('/gone');
    out.link = facts();
    await back();
    out.back = facts({ visits: [...visits] });
    await visit('/gone');
    await visit('/other');
    out.on = facts();
    await visit('/list');
    await send([500, page('Broken', { body: FORM })]);
    out.form = facts({ sent: asked.filter((line) => line.startsWith('POST')).length });
    await send([422, page('Please look again', { body: FORM })]);
    out.mistakes = facts();
} else if (walk === 'form') {
    // A form that meets a deploy: its error page is shown, the next link loads in full
    await send([500, page('Broken', { build: 'two' })]);
    out.form = facts();
    await visit('/other');
    out.on = facts();
} else {
    // A link that ends at a page of another build (/deployed), at somebody else's (/gateway) or at nothing at all (/nothing)
    await visit(walk);
    out.link = facts();

    if (walk === '/gateway') {
        await visit('/other');
        out.on = facts();
    }
}

console.log(JSON.stringify(out));
process.exit(0);
