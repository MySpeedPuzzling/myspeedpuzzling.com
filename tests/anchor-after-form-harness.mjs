// A form that leads to a place on a page (assets/anchor_after_form.js): the real Turbo in jsdom, which has no layout - the
// page is a number `y` and two places on it. tests/AnchorAfterFormScriptTest.php reads the facts it prints.
// `node tests/anchor-after-form-harness.mjs <walk>`; a second word, `plain`, leaves our part out: what Turbo does alone.

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const [, , walk = 'web', plain] = process.argv;

// The app's bar is not on the page
const BAR = walk === 'app' ? 0 : 95;
// Where the places stand on their pages, and the scroll-margin they have
const PLACES = { place: { top: 1218, margin: 0 }, 'with-margin': { top: 2000, margin: 111 }, 'with-1rem': { top: 1700, margin: 16 }, 'místo': { top: 1500, margin: 111 }, folded: { top: 0, margin: 0, isHidden: true } };

const page = (title, { main = '', body = '' } = {}) => `<!DOCTYPE html><html style="--header-height: ${BAR}px"><head><title>${title}</title>
    <meta name="turbo-cache-control" content="no-cache"></head><body${body}><h1>${title}</h1><main>${main}
    <form method="post" action="/save"></form></main></body></html>`;
const everyPlace = Object.keys(PLACES).map((id) => `<section id="${id}"></section>`).join('');

const answers = {
    '/form': page('Form'),
    '/other': page('Other', { main: everyPlace }),
    '/profile': page('Profile', { main: everyPlace }),
    '/notice': page('Notice', { main: `<div data-flash="warning">Please read</div>${everyPlace}` }),
    '/long': page('Long', { main: `<div data-flash="success">Saved, in many words</div>${everyPlace}` }),
    '/online': page('Online', { main: everyPlace, body: ' class="links-as-before"' }),
};
// What the next form is answered with: the page it leads to and the place the server names
let saved = null;

const dom = new JSDOM(answers['/form'], { url: 'https://msp.test/form', pretendToBeVisual: true });
const w = dom.window;
let y = 0;
for (const name of ['scrollY', 'pageYOffset']) {
    Object.defineProperty(w, name, { configurable: true, get: () => y });
}
const scrolledTo = (place) => {
    y = Math.max(0, place);
    w.dispatchEvent(new w.Event('scroll'));
};
// Whatever would glide never gets there here: the site scrolls smoothly
const glides = (options) => options?.behavior !== 'instant';
w.scrollTo = (...where) => scrolledTo(where[0]?.top ?? where[1] ?? 0);
w.scrollBy = (options) => glides(options) || scrolledTo(y + options.top);
w.Element.prototype.scrollIntoView = function (options) {
    glides(options) || scrolledTo(PLACES[this.id].top - PLACES[this.id].margin);
};
w.Element.prototype.getBoundingClientRect = function () {
    return { top: (PLACES[this.id]?.top ?? 0) - y };
};
w.Element.prototype.getClientRects = function () {
    return PLACES[this.id]?.isHidden ? [] : [{}];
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
globalThis.fetch = w.fetch = async (request) => {
    const { pathname } = new URL(String(request.url ?? request), w.location.href);
    const answer = pathname === '/save' ? saved : { leadsTo: pathname };
    const response = new Response(answers[answer.leadsTo], {
        status: answer.status ?? 200,
        headers: { 'Content-Type': 'text/html; charset=utf-8', ...(answer.place ? { 'X-Page-Anchor': encodeURIComponent(answer.place) } : {}) },
    });
    // As fetch() answers after a redirect: the last address, without its #
    Object.defineProperty(response, 'redirected', { value: pathname === '/save' && answer.status !== 422 });
    Object.defineProperty(response, 'url', { value: new URL(answer.status === 422 ? '/save' : answer.leadsTo, w.location.href).href });

    return response;
};

const isIphone = walk.startsWith('ios');
w.isNativeApp = isIphone || walk === 'app';
w.nativePlatform = isIphone ? 'ios' : walk === 'app' ? 'android' : 'web';

const Turbo = await import('@hotwired/turbo');
const { installErrorPage } = await import('../assets/error_page.js');
const { installNativeNewPageAtTop } = await import('../assets/native_new_page_at_top.js');
const { installAnchorAfterForm } = await import('../assets/anchor_after_form.js');

// The order of app.js, and the other way round
const installs = [() => installErrorPage(w), () => plain !== 'plain' && installAnchorAfterForm(w), () => installNativeNewPageAtTop(Turbo, w)];
(walk === 'ios-other-order' ? installs.reverse() : installs).forEach((install) => install());

const wait = (ms) => new Promise((done) => setTimeout(done, ms));
const frame = () => new Promise((done) => w.requestAnimationFrame(done));

// Where the page that stands there now stood in its first painted frame, null = not painted yet
let painted = null;
let isAwaited = false;
w.document.addEventListener('turbo:render', () => {
    isAwaited = false;
    painted = null;
    w.requestAnimationFrame(() => { painted ??= y; });
});
/** Something was begun that brings a page */
const awaitPage = () => {
    isAwaited = true;
    painted = null;
};
const seen = async () => {
    while (isAwaited || painted === null) await frame();
};
/** The last page is there and painted, however slow the machine is - and a moment more, for what would still move it */
const settled = async () => {
    await seen();
    while (Turbo.session.navigator.currentVisit?.state === 'started') await frame();
    await wait(120);
};
const step = async (go) => {
    awaitPage();
    await go();
    await settled();

    return { title: w.document.title, at: w.location.pathname + w.location.hash, painted, y };
};
const visit = (address) => step(() => Turbo.visit(address));
const back = () => step(() => w.history.back());
/** From the form's page, scrolled down to its button */
const send = async (answer, meanwhile = () => {}) => {
    await visit('/form');
    scrolledTo(600);
    saved = answer;

    return step(async () => {
        w.document.querySelector('form').requestSubmit();
        await meanwhile();
    });
};
let backs = 0;
// Where the first of two pages stood
let first = null;
/**
 * The iPhone app goes back: a second visit, without the answer, `after` ms behind the first - from its start, or (`isSeen`) once
 * its page is painted. The page it goes to was left at 250
 */
const andBack = (after, { address = '/profile', isSeen = false } = {}) => async () => {
    await new Promise((begun) => w.document.addEventListener('turbo:visit', begun, { once: true }));
    if (isSeen) await seen();
    await wait(after);
    first = painted;
    awaitPage();
    Turbo.session.history.restorationData[`back-${++backs}`] = { scrollPosition: { x: 0, y: 250 } };
    Turbo.navigator.startVisit(new URL(address, w.location.href), `back-${backs}`, { action: 'restore' });
};

const out = {};
const toPlace = { leadsTo: '/profile', place: 'place' };

if (walk === 'web') {
    out.form = await send(toPlace);
    scrolledTo(300);
    out.on = await visit('/other');
    out.back = await back();
    out.link = await visit('/profile');
    out.margin = await send({ leadsTo: '/profile', place: 'with-margin' });
    out.letters = await send({ leadsTo: '/profile', place: 'místo' });
    out.long = await send({ leadsTo: '/long', place: 'place' });
    out.marks = w.document.documentElement.outerHTML.includes('X-Page-Anchor');
} else if (walk === 'nothing') {
    out.none = await send({ leadsTo: '/profile' });
    out.missing = await send({ leadsTo: '/profile', place: 'elsewhere' });
    out.folded = await send({ leadsTo: '/profile', place: 'folded' });
    out.notice = await send({ leadsTo: '/notice', place: 'place' });
    out.mistakes = await send({ leadsTo: '/other', place: 'place', status: 422 });
    out.toOnline = await send({ leadsTo: '/online', place: 'place' });
    saved = toPlace;
    out.fromOnline = await step(() => w.document.querySelector('form').requestSubmit());
} else if (walk === 'app') {
    out.form = await send(toPlace);
    out.margin = await send({ leadsTo: '/profile', place: 'with-1rem' });
} else if (isIphone) {
    let oldPlace = null;
    out.on = await send(toPlace, async () => {
        await seen();
        // iOS speaks of the old page's place (600) just after the new one came: undone in its own event, seen by nobody
        scrolledTo(600);
        oldPlace = y;
    });
    out.oldPlace = oldPlace;
    // A finger goes where it wants
    w.document.dispatchEvent(new w.Event('touchstart'));
    scrolledTo(600);
    out.finger = y;

    for (const after of [0, 3]) {
        out[`back${after}`] = await send(toPlace, andBack(after));
    }

    for (const [name, after] of [['back40', 40], ['back113', 113], ['late', 1500]]) {
        out[name] = { ...await send(toPlace, andBack(after, { isSeen: true })), first };
    }

    out.elsewhere = await send(toPlace, andBack(3, { address: '/other' }));
    out.notice = { ...await send({ leadsTo: '/notice', place: 'place' }, () => {
        // The page that comes back has no message in it yet
        const back = andBack(40, { address: '/notice', isSeen: true })();
        w.document.addEventListener('turbo:load', () => { answers['/notice'] = answers['/profile']; }, { once: true });

        return back;
    }), first };
}

console.log(JSON.stringify(out));
process.exit(0);
