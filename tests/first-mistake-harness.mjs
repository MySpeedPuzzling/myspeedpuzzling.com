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
    pageAt = this.closest('.modal') ? pageAt : Math.max(0, yOf(this) - 100);
};
window.scrollTo = (to) => { pageAt = to?.top ?? 0; };
Object.defineProperty(window, 'scrollY', { get: () => pageAt });
window.matchMedia = () => ({ matches: finger });
window.performance.getEntriesByType = () => [{ type: entry }];
document.addEventListener('focusin', ({ target }) => given.push(target.id));

const clock = createVirtualClock();
installVirtualClock(clock, [window]);
window.queueMicrotask = queueMicrotask;

const { installRefusedForms } = await import('../assets/refused_form.js');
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

const inWindow = (inside, id = 'modal-frame') => `<main>${wrong('under', 10)}</main><div class="modal" id="window"><turbo-frame id="${id}">${form(inside)}</turbo-frame></div>`;

const scenarios = {
    async 'a page: the topmost mistake as it is seen, not the first in the code'() {
        await open(onPage(fine));
        await pageBack(onPage(`${wrong('low', 1800)}${wrong('high', 900)}${end}`));
        assert.deepEqual([moved, given], [['high-place'], ['high']], 'once moved, one focus');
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
    async 'what stands above it gets higher or lower: the mistake keeps its place, until somebody touches the page or it stands'() {
        const place = () => byId('high-place').getBoundingClientRect().top;
        const grow = async (by) => { byId('high-place').dataset.y = Number(byId('high-place').dataset.y) + by; await settle(); };
        await open(onPage(fine));
        await pageBack(onPage(wrong('high', 900)));
        const shown = place();
        await grow(-46);
        assert.equal(place(), shown, 'a picker is built empty');
        await grow(46);
        assert.equal(place(), shown, 'and gets its picture');
        assert.equal(document.documentElement.style.overflowAnchor, 'none', 'the browser keeps out of it');
        window.dispatchEvent(new window.Event('touchstart'));
        await grow(46);
        assert.equal(place(), shown + 46, 'touched');
        assert.equal(document.documentElement.style.overflowAnchor, '');

        await pageBack(onPage(wrong('high', 900)));
        await clock.advance(3500);
        await grow(46);
        assert.equal(place(), shown + 46, 'it stands');

        await pageBack(onPage(wrong('high', 200)));
        await grow(20);
        assert.equal(pageAt, 0, 'in sight at the top: the page was not moved, nothing is held');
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

for (const [name, run] of Object.entries(scenarios)) {
    finger = false;

    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = error.message;
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
