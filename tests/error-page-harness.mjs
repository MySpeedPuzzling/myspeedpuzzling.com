// A link or a form inside the site that ends at an error page (assets/error_page.js): the real Turbo with its own history in
// jsdom, where the scripts of a page really run. tests/ErrorPageScriptTest.php reads the facts it prints.
// `node tests/error-page-harness.mjs <walk>`; a second word, `plain`, leaves our part out: what Turbo does alone. A walk that
// ends at a full load has a process of its own: the browser would be on another document then.
//
// No step ends by the clock alone: it waits for what it is about, the first frame after `turbo:render` or a full load Turbo asks
// for, and the next one starts after it. On a busy machine a frame that came late was read as none, and counted for the next step.

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const [, , walk = 'same', plain] = process.argv;
const OURS = plain !== 'plain';

// Our bundle as the site writes it, its text in place of an address so that jsdom runs it: every run counts. `build` is what
// a deploy changes
const bundle = (build) => `<link rel="stylesheet" href="/build/app.${build}.css" data-turbo-track="reload">
    <script data-turbo-track="reload"${OURS ? ' data-turbo-eval="false"' : ''}>window.runs = (window.runs ?? 0) + 1;</script>`;
const page = (title, { build = 'one', body = '', cache = 'no-cache' } = {}) => `<!DOCTYPE html><html><head><title>${title}</title>
    <style>@font-face{font-family:Letters;font-display:optional;src:url(/letters.woff2)}main{visibility:hidden}</style>
    <meta name="turbo-cache-control" content="${cache}">${build === null ? '' : bundle(build)}</head><body><h1>${title}</h1>${body}</body></html>`;
const FORM = '<form method="post" action="/save"><input name="words" value="typed"></form>';
const box = (inside) => `<turbo-frame id="box">${inside}</turbo-frame>`;

const answers = {
    '/list': [200, page('List', { body: FORM })],
    '/gone': [404, page('Not found')],
    '/other': [200, page('Other')],
    '/deployed': [404, page('Not found', { build: 'two' })],
    '/gateway': [502, '<html><head><title>502</title></head><body><h1>Bad Gateway</h1></body></html>'],
    '/nothing': [502, ''],
    // An app keeps a copy of the page for Back
    '/kept': [404, page('Kept', { cache: '' })],
    '/boxed': [200, page('Boxed', { body: box(FORM) })],
    '/broken-box': [500, page('Broken box', { body: box('broken') })],
};
let saved = [500, page('Broken')];
const asked = [];

// What the going step waits for: `page` or `box`. Nothing for LIMIT_MS, and the walk ends with an error that names the step
const LIMIT_MS = 10000;
let waiting = null;
const heard = (what) => {
    if (waiting?.what === what) {
        waiting.done();
        waiting = null;
    }
};
const step = async (what, name, go) => {
    let limit;
    const came = new Promise((done, failed) => {
        waiting = { what, done };
        limit = setTimeout(() => failed(new Error(`Walk "${walk}", ${name}: no new ${what} after ${LIMIT_MS} ms`)), LIMIT_MS);
    });
    // Never shorter than this: what must not come has the time to come
    const quiet = wait(120);
    go();
    await came;
    clearTimeout(limit);
    await quiet;
};
const wait = (ms) => new Promise((done) => setTimeout(done, ms));

let loads = 0;
const loadedInFull = () => {
    loads++;
    heard('page');
};
// jsdom goes nowhere: a full load Turbo asks for is this message
const virtualConsole = new VirtualConsole().on('jsdomError', ({ message }) => message.includes('navigation') && loadedInFull());
const dom = new JSDOM(answers['/list'][1], { url: 'https://msp.test/list', pretendToBeVisual: true, runScripts: 'dangerously', virtualConsole });
const w = dom.window;
// jsdom has no layout: a page is as long as anybody asks. `ours`: the calls that do not glide - Turbo's own are plain numbers
let y = 0;
let ours = 0;
for (const name of ['scrollY', 'pageYOffset']) {
    Object.defineProperty(w, name, { configurable: true, get: () => y });
}
const scrolledTo = (place) => {
    y = place;
    w.dispatchEvent(new w.Event('scroll'));
};
w.scrollTo = (...where) => {
    ours += where[0]?.behavior === 'instant' ? 1 : 0;
    scrolledTo(where[0]?.top ?? where[1] ?? 0);
};
Object.defineProperty(w.document.documentElement, 'scrollHeight', { get: () => 5000 });
w.Response = Response;
w.CSS = { escape: String };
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
const { installNativeNewPageAtTop } = await import('../assets/native_new_page_at_top.js');

if (walk.startsWith('ios')) {
    w.nativePlatform = 'ios';
}
// The order of app.js, and the other way round
const installs = [() => OURS && installErrorPage(w, loadedInFull), () => installNativeNewPageAtTop(Turbo, w)];
(walk === 'ios-watch-first' ? installs.reverse() : installs).forEach((install) => install());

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
const visit = (address) => step('page', `a link to ${address}`, () => Turbo.visit(address));
const back = () => step('page', `Back from ${w.location.pathname}`, () => {
    visits = [];
    w.history.back();
});
const send = (answer, what = 'page') => step(what, `a form answered ${answer[0]}`, () => {
    saved = answer;
    w.document.querySelector('form').requestSubmit();
});

// Where a page stands in the first frame that is painted after it came, and at the end
let painted = null;
w.document.addEventListener('turbo:render', () => w.requestAnimationFrame(() => {
    painted ??= y;
    heard('page');
}));
// A new page that came with it would be painted by then
w.document.addEventListener('turbo:frame-load', () => w.requestAnimationFrame(() => heard('box')));
const from = async (place, go) => {
    scrolledTo(place);
    painted = null;
    ours = 0;
    await go();

    return { title: w.document.title, painted, y, ours };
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
} else if (walk === 'places') {
    out.link = await from(600, () => visit('/gone'));
    out.back = await from(0, back);
    out.good = await from(600, () => visit('/other'));
    await visit('/gone');
    await visit('/list');
    out.backToError = await from(500, back);
    await visit('/kept');
    scrolledTo(300);
    await visit('/other');
    out.keptCopy = await from(500, back);
    out.askedForKept = asked.filter((line) => line.endsWith('/kept')).length;
    await visit('/list');
    out.mistakes = await from(600, () => send([422, page('Please look again', { body: FORM })]));
    out.form = await from(600, () => send([500, page('Broken')]));
    await visit('/boxed');
    out.boxForm = await from(600, () => send([500, page('Broken box', { body: box('broken') })], 'box'));
    out.boxSays = w.document.querySelector('#box').textContent;
    out.box = await from(600, () => step('box', 'a box with an error', () => {
        w.document.querySelector('#box').src = '/broken-box';
    }));
    out.asked = asked.filter((line) => line.endsWith('/broken-box')).length;
} else if (walk.startsWith('ios')) {
    // The old page's place is heard of once more after the error page came (native_new_page_at_top.js)
    out.link = await from(600, () => visit('/gone'));
    out.late = await from(600, () => wait(120));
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
