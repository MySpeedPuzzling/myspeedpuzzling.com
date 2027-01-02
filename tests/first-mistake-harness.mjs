// A refused form shows its topmost mistake by itself (assets/refused_form.js) in jsdom, for tests/FirstMistakeScriptTest.php.
// Turbo's events are sent in the order it sends them; that its order is this one is seen in a browser.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/place', pretendToBeVisual: true });

for (const name of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// jsdom has no layout: `data-y` is where a part begins (else its parent's), each is 60 px high. The page's scroll takes it along
const HIDDEN = '[hidden], .d-none, [type="hidden"], details:not([open]) > :not(summary)';
let pageAt = 0;
let moved = [];
let given = [];
let finger = false;
let entry = 'navigate';
const yOf = (element) => Number(element.closest('[data-y]')?.dataset.y ?? 0);
window.Element.prototype.getClientRects = function () { return this.closest(HIDDEN) === null ? [{}] : []; };
window.Element.prototype.getBoundingClientRect = function () { const top = yOf(this) - pageAt; return { top, bottom: top + 60, height: 60 }; };
window.Element.prototype.scrollIntoView = function () {
    moved.push(this.id);
    glide = null;
    pageAt = this.closest('.modal') ? pageAt : Math.max(0, yOf(this) - 100);
};
// A scroll without `behavior` glides, as the site has it: any other scroll ends it on its way
let glide = null;
window.scrollTo = (to) => { glide = null; pageAt = to?.top ?? 0; };
Object.defineProperty(window, 'scrollY', { get: () => pageAt });
window.matchMedia = () => ({ matches: finger });
window.performance.getEntriesByType = () => [{ type: entry }];
document.addEventListener('focusin', ({ target }) => given.push(target.id));

// The picture is here once `isHere`. The page scrolls as a whole, the visible part gets lower with the keyboard
Object.defineProperty(window.HTMLImageElement.prototype, 'complete', { get() { return this.isHere === true; } });
window.visualViewport = { height: 800 };
Object.defineProperty(document, 'scrollingElement', { value: document.documentElement });
Object.defineProperty(document.documentElement, 'scrollTop', { get: () => pageAt, set: (top) => { pageAt = top; } });
document.documentElement.scrollTo = window.scrollTo;
let watching = 0;
window.ResizeObserver = class { observe() { watching++; } disconnect() { watching -= this.gone ? 0 : 1; this.gone = true; } };

const clock = createVirtualClock();
installVirtualClock(clock, [window]);
window.queueMicrotask = queueMicrotask;

const { installRefusedForms } = await import('../assets/refused_form.js');
const { holdStill } = await import('../assets/keep_place.js');
installRefusedForms(window);

const settle = () => clock.advance(100);
const byId = (id) => document.getElementById(id);
const tell = (target, name, detail = {}) => target.dispatchEvent(new window.CustomEvent(name, { bubbles: true, cancelable: true, detail }));
const wrong = (id, y) => `<div class="field" id="${id}-place" data-y="${y}"><input id="${id}" class="is-invalid"><p class="invalid-feedback">Enter it.</p></div>`;
const fine = '<div class="field" data-y="150"><input id="fine"></div>';
const end = '<p class="form-end-wrong invalid-feedback d-block" data-y="2000">Two fields need another look.</p>';
const form = (inside) => `<form id="form" method="post">${inside}</form>`;
const onPage = (inside) => `<main>${form(inside)}</main>`;

async function open(html, { asBefore = false } = {}) {
    document.body.innerHTML = '';
    document.body.className = asBefore ? 'links-as-before' : '';
    document.body.innerHTML = html;
    pageAt = 1500;
    await settle();
    moved = [];
    given = [];
}

function sent({ status = 422, frame = null, contentType = 'text/html', redirected = false } = {}) {
    tell(byId('form'), 'turbo:before-fetch-request', { fetchOptions: { headers: frame ? { 'Turbo-Frame': frame } : {} } });
    tell(byId('form'), 'turbo:before-fetch-response', { fetchResponse: { statusCode: status, redirected, contentType } });
}

// The whole page comes back: Turbo puts it at its top right after the event
async function pageBack(html, answer = {}) {
    sent(answer);
    document.body.innerHTML = html;
    tell(document, 'turbo:render');
    window.scrollTo(0, 0);
    await settle();
}

// The same as the site has it, `scroll-behavior: smooth`: the page is still where it was when it is looked at
async function glidesBack(html) {
    sent();
    document.body.innerHTML = html;
    tell(document, 'turbo:render');
    glide = window.setTimeout(() => { pageAt = glide === null ? pageAt : 0; }, 80);
    await settle();
}

async function frameBack(frame, html, answer = {}) {
    sent({ frame, ...answer });
    const element = byId(frame);
    const detail = { render: (current, next) => { current.innerHTML = next; } };
    tell(element, 'turbo:before-frame-render', detail);
    detail.render(element, html);
    await settle();
    tell(element, 'turbo:frame-render');
    tell(element, 'turbo:frame-load');
    await settle();
}

const picker = (id) => `<input id="${id}" data-y="150" data-controller="symfony--ux-autocomplete--autocomplete">`;
const picture = '<img id="picture" data-y="150">';

// A refused form with a mistake the page was moved to, and what stands above and under it
async function held(above, under = '') {
    await open(onPage(fine));
    await pageBack(onPage(above + wrong('high', 900) + under));
    const top = () => byId('high-place').getBoundingClientRect().top;
    const shown = top();
    let gone = 0;

    return {
        // `by` = how far the mistake moved because nobody held it, since the last time it was looked at
        stays: (why, by = 0) => { gone += by; assert.equal(top(), shown + gone, why); },
        grow: async (by) => { byId('high-place').dataset.y = Number(byId('high-place').dataset.y) + by; await settle(); },
    };
}

const inWindow = (inside, id = 'modal-frame') => `<main>${wrong('under', 10)}</main><div class="modal" id="window"><turbo-frame id="${id}">${form(inside)}</turbo-frame></div>`;

// Somebody is in this field: a tap or Tab, then the focus
const goInto = (id, by = new window.Event('pointerdown', { bubbles: true })) => { byId(id).dispatchEvent(by); byId(id).focus(); };
const tab = () => new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true });
const other = '<div class="field" data-y="150"><input id="other"></div>';

const scenarios = {
    async 'a page: the topmost mistake as it is seen, not the first in the code'() {
        await open(onPage(fine));
        await pageBack(onPage(`${wrong('low', 1800)}${wrong('high', 900)}${end}`));
        assert.deepEqual([moved, given], [['high-place'], ['high']], 'once moved, one focus');
    },
    async 'Turbo glides to the top of a long page: a mistake that is in sight when it sets off stays there'() {
        await open(onPage(fine));
        await glidesBack(onPage(wrong('low', 1800)));
        assert.deepEqual([moved, given, pageAt], [[], ['low'], 1500]);

        await open(onPage(fine));
        await glidesBack(onPage(fine));
        assert.deepEqual([moved, given, pageAt], [[], [], 0], 'no mistake to see: it gets there');
    },
    async 'with a finger the focus is around the field: no keyboard over the other mistakes'() {
        finger = true;
        await open(onPage(fine));
        await pageBack(onPage(wrong('high', 900)));
        assert.deepEqual([moved, given], [['high-place'], ['high-place']]);
    },
    async 'in sight at the top of the page: nothing moves, the focus is in it'() {
        await open(onPage(fine));
        await pageBack(onPage(wrong('high', 200)));
        assert.deepEqual([moved, given], [[], ['high']]);
    },
    async 'no mistake to see: nothing moves, nothing takes the focus'() {
        await open(onPage(fine));
        await pageBack(onPage(`${fine}<div hidden>${wrong('hidden', 900)}</div>${end}`));
        assert.deepEqual([moved, given, pageAt], [[], [], 0]);
    },
    async 'a sentence about the whole form counts, the second time as well'() {
        const refusal = onPage(`<div id="about" role="alert" data-y="800">This link is no longer valid.</div>${wrong('low', 1500)}`);
        await open(onPage(fine));
        await pageBack(refusal);
        assert.deepEqual([moved, given], [['about'], ['about']]);
        moved = [];
        given = [];
        pageAt = 1500;
        await pageBack(refusal);
        assert.deepEqual([moved, given], [['about'], ['about']]);
    },
    async 'a sentence that stood there before the form was sent is no mistake'() {
        const always = '<div id="always" role="alert" data-y="700">Your profile is private.</div>';
        await open(onPage(always + fine));
        await pageBack(onPage(always + wrong('low', 1500)));
        assert.deepEqual(moved, ['low-place']);
        moved = [];
        await pageBack(onPage(always + fine));
        assert.deepEqual(moved, []);
    },
    async 'a field that reads its sentence out by itself is a field all the same'() {
        await open(onPage(fine));
        await pageBack(onPage('<div class="field" id="loud-place" data-y="900"><input id="loud" class="is-invalid"><p class="invalid-feedback" role="alert" id="sentence">Enter it.</p></div>'));
        assert.deepEqual([moved, given], [['loud-place'], ['loud']]);
        await open(onPage(fine));
        await pageBack(onPage('<div class="field" id="loud-place" data-y="900"><input id="loud"><p class="invalid-feedback" role="alert" id="sentence">Enter it.</p></div>'));
        assert.deepEqual([moved, given], [['loud-place'], ['loud']]);
    },
    async 'what stands above it gets higher or lower: the mistake keeps its place until the pickers and pictures are there'() {
        const { stays, grow } = await held(picker('brand') + picture);
        await grow(-46);
        stays('a picker is built empty');
        byId('brand').tomselect = {};
        await grow(46);
        stays('and gets its picture');
        assert.equal(document.documentElement.style.overflowAnchor, 'none', 'the browser keeps out of it');
        await clock.advance(500);
        await grow(20);
        stays('the picture is still on its way');
        byId('picture').isHere = true;
        await grow(-20);
        stays('it is here');
        await clock.advance(500);
        assert.equal(document.documentElement.style.overflowAnchor, '', 'finished: long before three seconds');
        await grow(46);
        stays('nobody holds it', 46);
    },
    async 'a list on its way is not finished, and three seconds are the limit'() {
        const { stays, grow } = await held('<div class="ts-wrapper loading" data-y="150"></div>');
        await clock.advance(2000);
        await grow(46);
        stays('still loading');
        await clock.advance(1500);
        await grow(46);
        stays('the limit', 46);
    },
    async 'a picker or a picture under the mistake is not waited for'() {
        const { stays, grow } = await held('', picker('later') + picture);
        await clock.advance(500);
        await grow(46);
        stays('nothing above it is open', 46);
    },
    async 'whoever touches, turns the wheel or presses a key has the page'() {
        for (const name of ['touchstart', 'pointerdown', 'wheel', 'keydown']) {
            const { stays, grow } = await held(picker('brand'));
            window.dispatchEvent(new window.Event(name));
            await grow(46);
            stays(name, 46);
            assert.equal(document.documentElement.style.overflowAnchor, '', name);
        }
    },
    async 'a page that scrolls by itself, still rolling on the iPhone, is never moved against it'() {
        const { grow } = await held(picker('brand'));
        pageAt += 120;
        const rolled = pageAt;
        await grow(46);
        assert.equal(pageAt, rolled);
    },
    async 'the focus goes to another field: let go. Within the mistake: held'() {
        const { stays, grow } = await held(picker('brand') + '<input id="other" data-y="150">');
        byId('high').blur();
        byId('high').focus();
        await grow(46);
        stays('its own field');
        byId('other').focus({ preventScroll: true });
        await grow(46);
        stays('another field', 46);
    },
    async 'the keyboard opens: let go. The bar of the browser that comes or goes: held'() {
        const { stays, grow } = await held(picker('brand'));
        window.visualViewport.height = 750;
        await grow(46);
        stays('a bar');
        window.visualViewport.height = 450;
        await grow(46);
        stays('the keyboard', 46);
    },
    async 'only one holds: the script that keeps the page still at a picker leaves it to this one, and takes over after it'() {
        const { stays, grow } = await held(picker('brand'));
        const change = (by) => () => { byId('high-place').dataset.y = Number(byId('high-place').dataset.y) + by; };
        const before = pageAt;
        holdStill(byId('brand'), change(46));
        assert.equal(pageAt, before, 'the older one moves nothing');
        assert.equal(watching, 0, 'and watches nothing');
        await settle();
        stays('this one does');
        assert.equal(pageAt, before + 46, 'once');
        assert.equal(document.documentElement.style.overflowAnchor, 'none', 'and the browser is still kept out');
        window.dispatchEvent(new window.Event('touchstart'));
        holdStill(byId('brand'), change(46));
        assert.equal(watching, 1, 'let go: the older one works again');
        await settle();
        await held(picker('brand'));
        assert.equal(watching, 0, 'and ends when a mistake is shown');
        assert.equal(document.documentElement.style.overflowAnchor, 'none');
    },
    async 'in sight at the top the page was not moved: nothing is held'() {
        await open(onPage(fine));
        await pageBack(onPage(picker('brand') + wrong('high', 200)));
        byId('high-place').dataset.y = 220;
        await settle();
        assert.equal(pageAt, 0);
    },
    async 'a closed fold with the topmost mistake opens, another one stays shut'() {
        await open(onPage(fine));
        await pageBack(onPage(`<details id="lower" data-y="1900"><summary>More</summary>${wrong('low', 1950)}</details><details id="upper" data-y="800"><summary>More</summary>${wrong('high', 850)}</details>`));
        assert.deepEqual([moved, byId('upper').open, byId('lower').open], [['high-place'], true, false]);
    },
    async 'the page has given the focus itself: it is not told twice'() {
        await open(onPage(fine));
        sent();
        document.body.innerHTML = onPage(`<div id="about" role="alert" tabindex="-1" autofocus data-y="900">The code is wrong.</div>${wrong('low', 1500)}`);
        byId('about').focus();
        tell(document, 'turbo:render');
        window.scrollTo(0, 0);
        await settle();
        assert.deepEqual([moved, given], [['about'], ['about']]);
    },
    async 'whoever is in another field before the script has its turn keeps it: nothing moves'() {
        for (const by of [undefined, tab()]) {
            await open(onPage(fine));
            sent();
            document.body.innerHTML = onPage(other + wrong('high', 900));
            tell(document, 'turbo:render');
            window.scrollTo(0, 0);
            goInto('other', by);
            await settle();
            assert.deepEqual([moved, given, document.activeElement.id, pageAt], [[], ['other'], 'other', 0]);
        }
    },
    async 'in another field between the page that moved and the focus: it keeps the focus'() {
        await open(onPage(fine));
        sent();
        document.body.innerHTML = onPage(other + wrong('high', 900));
        tell(document, 'turbo:render');
        window.scrollTo(0, 0);

        for (let ms = 0; ms < 100 && moved.length === 0; ms++) {
            await clock.advance(1);
        }

        assert.deepEqual([moved, given], [['high-place'], []], 'the first of the two frames');
        const at = pageAt;
        goInto('other');
        await settle();
        assert.deepEqual([moved, given, document.activeElement.id, pageAt], [['high-place'], ['other'], 'other', at]);
    },
    async 'in another field of a window or of what a stream brought: the same'() {
        await open(inWindow(fine));
        sent({ frame: 'modal-frame' });
        const detail = { render: (current, next) => { current.innerHTML = next; } };
        tell(byId('modal-frame'), 'turbo:before-frame-render', detail);
        detail.render(byId('modal-frame'), form(other + wrong('high', 900)));
        await settle();
        moved = [];
        goInto('other');
        tell(byId('modal-frame'), 'turbo:frame-render');
        tell(byId('modal-frame'), 'turbo:frame-load');
        await settle();
        assert.deepEqual([moved, given], [[], ['other']], 'a window');

        await open(onPage(fine));
        sent({ contentType: 'text/vnd.turbo-stream.html' });
        const stream = { render: async () => { byId('form').innerHTML = other + wrong('high', 900); } };
        tell(document.body, 'turbo:before-stream-render', stream);
        await stream.render();
        goInto('other');
        await settle();
        assert.deepEqual([moved, given], [[], ['other']], 'a stream');
    },
    async 'a focus nobody asked for since is no choice: the mistake gets it as ever'() {
        await open(onPage(other));
        sent();
        // Still on the old page, then Turbo gives the focus back to the field of the same id
        goInto('other');
        given = [];
        document.body.innerHTML = onPage(other + wrong('high', 900));
        tell(document, 'turbo:render');
        window.scrollTo(0, 0);
        byId('other').focus();
        await settle();
        assert.deepEqual([moved, given], [['high-place'], ['other', 'high']], 'given back');

        await open(onPage(fine));
        sent();
        document.body.innerHTML = onPage(other + wrong('high', 900));
        tell(document, 'turbo:render');
        window.scrollTo(0, 0);
        byId('form').dispatchEvent(new window.Event('pointerdown', { bubbles: true }));
        await settle();
        assert.deepEqual([moved, given], [['high-place'], ['high']], 'a tap beside every field');
    },
    async 'a window: its own form, never the page under it'() {
        await open(inWindow(fine));
        await frameBack('modal-frame', form(wrong('high', 900)));
        assert.deepEqual([new Set(moved), given, pageAt], [new Set(['high-place']), ['high'], 1500]);
    },
    async 'a window that answers 200 with a marked field was refused, without one it was not'() {
        await open(inWindow(fine));
        await frameBack('modal-frame', form(wrong('high', 900)), { status: 200 });
        assert.deepEqual(given, ['high']);
        moved = [];
        given = [];
        await frameBack('modal-frame', form('<p role="alert" id="new">Something new to read.</p>'), { status: 200 });
        assert.deepEqual([moved, given], [[], []]);
    },
    async 'a frame of the page, and another frame that comes meanwhile'() {
        await open(`<main><turbo-frame id="other"></turbo-frame><turbo-frame id="part">${form(fine)}</turbo-frame></main>`);
        sent({ frame: 'part' });
        byId('other').innerHTML = wrong('other-field', 50);
        tell(byId('other'), 'turbo:frame-render');
        tell(byId('other'), 'turbo:frame-load');
        await settle();
        assert.deepEqual([moved, given], [[], []], 'the other one');
        await frameBack('part', form(wrong('high', 900)));
        assert.deepEqual([moved, given], [['high-place'], ['high']]);
    },
    async 'parts of a page: after the last of them'() {
        await open(inWindow(fine));
        sent({ contentType: 'text/vnd.turbo-stream.html; charset=utf-8', frame: 'modal-frame' });

        for (const inside of [wrong('low', 1500), `${wrong('low', 1500)}${wrong('high', 900)}`]) {
            const detail = { render: async () => { byId('form').innerHTML = inside; } };
            tell(document.body, 'turbo:before-stream-render', detail);
            await detail.render();
        }

        await settle();
        assert.deepEqual([new Set(moved), given], [new Set(['high-place']), ['high']]);
    },
    async 'a sentence that is the first thing in its window: the window at its very top, name and all'() {
        const about = '<div id="about" role="alert" data-y="60">Too many requests in the last hour.</div>';
        const sheet = (above, sentence) => `<div class="modal" id="window"><div class="modal-content" id="content"><div class="modal-header" id="name">Ask</div>
            <div class="modal-body" id="body">${above}<div id="refused">${sentence}</div>${form('<input id="note" value="Hello">')}</div></div></div>`;

        for (const [above, movedTo, at] of [['<p hidden>Not seen</p>', [], 0], ['<p>Seen above it</p>', ['about', 'about'], 300]]) {
            await open(sheet(above, ''));
            ['window', 'content', 'body'].forEach((id) => { byId(id).scrollTop = 300; });
            sent({ contentType: 'text/vnd.turbo-stream.html', frame: 'modal-frame' });
            const detail = { render: async () => { byId('refused').innerHTML = about; } };
            tell(document.body, 'turbo:before-stream-render', detail);
            await detail.render();
            await settle();
            assert.deepEqual([moved, ['window', 'content', 'body'].map((id) => byId(id).scrollTop)], [movedTo, [at, at, at]], above);
            assert.equal(document.activeElement.id, 'about', 'the focus is on the sentence');
        }
    },
    async 'only opened, Back, saved, or a check while somebody types: nothing'() {
        await open(onPage(fine));
        document.body.innerHTML = onPage(wrong('high', 900));
        tell(document, 'turbo:render');
        await settle();
        await pageBack(onPage(wrong('high', 900)), { status: 200, redirected: true });
        sent();
        tell(document, 'turbo:visit', { url: '/en/other' });
        document.body.innerHTML = onPage(wrong('high', 900));
        tell(document, 'turbo:render');
        await settle();
        const component = document.querySelector('main');
        tell(component, 'turbo:before-fetch-response', { fetchResponse: { statusCode: 422, redirected: false, contentType: 'text/html' } });
        tell(document, 'turbo:render');
        await settle();
        assert.deepEqual([moved, given], [[], []]);
    },
    async 'an organiser page and a step of the wizard know their own way'() {
        for (const own of ['<div data-controller="organizer-landing"><p data-organizer-refused></p></div>', '<div data-controller="wizard-step"></div>']) {
            await open(onPage(fine));
            await pageBack(onPage(own + wrong('high', 900)));
            assert.deepEqual([moved, given], [[], []]);
        }
    },
    async 'the browser refuses a form itself: it goes to the first field at once, everything else glides as before'() {
        const { style } = document.documentElement;
        const two = '<input id="one" required><input id="two" required>';

        for (const before of ['', 'smooth']) {
            await open(onPage(two));
            style.scrollBehavior = before;
            // Says no to both, one after the other
            assert.equal(byId('form').checkValidity(), false);
            assert.equal(style.scrollBehavior, 'auto', 'when the browser moves the page');
            await settle();
            assert.equal(style.scrollBehavior, before, 'and after it');
            assert.deepEqual([moved, given], [[], []], 'the way there is the browser\'s own');
        }

        style.scrollBehavior = '';
        await open(onPage(two), { asBefore: true });
        byId('form').checkValidity();
        assert.equal(style.scrollBehavior, '', 'an online event');
    },
    async 'the pages of online events stay as they are'() {
        await open(onPage(fine), { asBefore: true });
        await pageBack(onPage(wrong('high', 900)));
        assert.deepEqual([moved, given], [[], []]);
    },
};

const results = {};

// The form the browser sent itself is the first page of a document: heard once
document.body.innerHTML = onPage(wrong('high', 900) + end);
tell(document, 'turbo:load');
await settle();
results['a form the browser sent itself'] = JSON.stringify([moved, given]) === '[["high-place"],["high"]]' ? 'ok' : JSON.stringify([moved, given]);
document.body.innerHTML = onPage(wrong('high', 900) + end);
moved = [];
tell(document, 'turbo:load');
await settle();
results['a later page that is only opened'] = moved.length === 0 ? 'ok' : JSON.stringify(moved);

// The same first page on a slow phone: somebody is in a field before the scripts are there. A second installation that only hears of this load
const through = (target, own) => new Proxy({}, { get: (_, name) => own[name] ?? (typeof target[name] === 'function' ? target[name].bind(target) : target[name]) });
const heard = {};
installRefusedForms(through(window, { document: through(document, { addEventListener: (name, listener) => { heard[name] = listener; } }) }));
document.body.innerHTML = onPage(other + wrong('high', 900) + end);
byId('other').focus();
moved = [];
given = [];
heard['turbo:load']();
await settle();
results['a form the browser sent itself, a field tapped while the page was loading'] = JSON.stringify([moved, given, document.activeElement.id]) === '[[],[],"other"]' ? 'ok' : JSON.stringify([moved, given]);

for (const [name, run] of Object.entries(scenarios)) {
    finger = false;
    window.visualViewport.height = 800;

    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = error.message;
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
