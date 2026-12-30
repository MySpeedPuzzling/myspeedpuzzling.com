// "Go there" at the end of a refused form (templates/form/_end.html.twig): jump_link_controller.js `field` with the real
// Stimulus in jsdom, for tests/FormGoThereScriptTest.php. Every scenario taps the link and says "ok" or what was wrong; that
// the tap was taken from the browser (in the apps it would load the page again) is checked after each of them.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const turboUrl = 'data:text/javascript,export const session = {};';

registerHooks({
    resolve: (specifier, context, next) => ({
        '@hotwired/stimulus': { url: stimulusUrl, format: 'module', shortCircuit: true },
        '@hotwired/turbo': { url: turboUrl, format: 'module', shortCircuit: true },
    })[specifier] ?? next(specifier, context),
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// jsdom has no layout: what is hidden has no box, what was scrolled to is written down
const HIDDEN = '[hidden], .d-none, [type="hidden"], details:not([open]) > :not(summary)';
let scrolledTo = null;
let roomAbove = null;
let block = null;
let fieldEndsAt = 100;
window.Element.prototype.scrollIntoView = function (options) { scrolledTo = this.id; block = options.block; roomAbove = this.style.scrollMarginTop; };
window.Element.prototype.getClientRects = function () { return this.closest(HIDDEN) === null ? [{}] : []; };
window.Element.prototype.getBoundingClientRect = function () { return this.matches('input, select, textarea') ? { top: fieldEndsAt - 40, bottom: fieldEndsAt } : { top: 0, bottom: 100 }; };

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: JumpLink } = await import('../assets/controllers/jump_link_controller.js');
const application = new Application(document.documentElement);
application.register('jump-link', JumpLink);
await application.start();

const settle = () => clock.advance(50);
const byId = (id) => document.getElementById(id);
const link = (id) => `<p class="form-end-wrong invalid-feedback d-block">One field needs another look. <a id="go" href="#${id}" data-turbo="false" data-controller="jump-link" data-action="jump-link#field">Go there</a></p>`;
const typed = '<div class="field"><input id="typed"></div>';

// The form as it came back, something typed into it since, and the tap. Gives back where the focus is and what was scrolled to
async function tap(fields, id, { around = (form) => form, prepare = () => {} } = {}) {
    document.body.innerHTML = '';
    await settle();
    scrolledTo = roomAbove = null;
    document.body.innerHTML = around(`<form id="form">${typed}${fields}${link(id)}</form>`);
    await settle();
    byId('typed').value = 'Typed since';
    prepare();

    let taken = null;
    // jsdom would follow the link itself
    window.addEventListener('click', (event) => { taken = event.defaultPrevented; event.preventDefault(); }, { once: true });
    byId('go').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));

    assert.equal(taken, true, 'the tap became a visit');
    assert.equal(byId('typed').value, 'Typed since');
    assert.equal(window.location.hash, '', 'the address stays');

    return [document.activeElement.id, scrolledTo];
}

const field = (content, id = 'place') => `<div class="field" id="${id}"><label id="name">Name</label>${content}<p class="invalid-feedback">Enter it.</p></div>`;
const plain = field('<input id="wrong" class="is-invalid">');

const scenarios = {
    async 'a plain field: the focus in it, its name in sight under the header of the page'() {
        assert.deepEqual(await tap(plain, 'wrong'), ['wrong', 'place']);
        assert.match(roomAbove, /--header-height/);
        assert.equal(block, 'start', 'above the keyboard');
        assert.equal(byId('place').getAttribute('style') || null, null, 'nothing is left on the page');
    },
    async 'in a window: its own scroller has no header'() {
        assert.deepEqual(await tap(plain, 'wrong', { around: (form) => `<div class="modal">${form}</div>` }), ['wrong', 'place']);
        assert.doesNotMatch(roomAbove, /--header-height/);
    },
    async 'the page under the window has a field of the same name'() {
        await tap(plain, 'wrong', { around: (form) => `<input id="wrong" data-under><div class="modal">${form}</div>` });
        assert.equal(document.activeElement.hasAttribute('data-under'), false);
        assert.equal(document.activeElement.id, 'wrong');
    },
    async 'the buttons of a window stand outside its form'() {
        const outside = (form) => `<div class="modal">${form.replace(link('wrong'), '')}<div class="modal-footer">${link('wrong')}</div></div>`;
        assert.deepEqual(await tap(plain, 'wrong', { around: outside }), ['wrong', 'place']);
    },
    async 'a field far below the top of its place: the field itself, not the place'() {
        fieldEndsAt = 5000;
        assert.deepEqual(await tap(plain, 'wrong'), ['wrong', 'wrong']);
    },
    async 'a picker: its own box, the list stays shut until the next focus'() {
        const settings = { openOnFocus: true };
        let opened = null;
        const place = await tap(field('<select id="pick" class="is-invalid d-none"></select><div id="wrapper"><input id="control"></div>'), 'pick', {
            prepare() {
                byId('control').addEventListener('focus', () => { opened = settings.openOnFocus; });
                byId('pick').tomselect = { settings, control_input: byId('control'), wrapper: byId('wrapper') };
            },
        });
        assert.deepEqual(place, ['control', 'place']);
        assert.deepEqual([opened, settings.openOnFocus], [false, true]);
    },
    async 'a group of choices: the chosen one, else the first'() {
        const group = (checked) => `<fieldset class="field" id="place"><legend>Kind</legend><div id="kind"><input type="radio" id="a"><input type="radio" id="b"${checked}></div><p class="invalid-feedback">Choose.</p></fieldset>`;
        assert.deepEqual(await tap(group(''), 'kind'), ['a', 'place']);
        assert.deepEqual(await tap(group(' checked'), 'kind'), ['b', 'place']);
    },
    async 'the time: the box that is named, with the name over all three'() {
        assert.deepEqual(await tap(field('<div class="d-flex"><input id="hours"><input id="minutes"><input id="seconds"></div>'), 'minutes'), ['minutes', 'place']);
    },
    async 'a photo: its field'() {
        assert.deepEqual(await tap(field('<div class="file-drop-area"><input type="file" id="photo"></div>'), 'photo'), ['photo', 'place']);
    },
    async 'a photo whose own field is hidden: the place, never nothing'() {
        assert.deepEqual(await tap(field('<input type="file" id="photo" class="d-none">'), 'photo'), ['place', 'place']);
    },
    async 'a day: the focus is in the field and no calendar opens over the words'() {
        let opened = 0;
        const day = field('<input type="hidden" id="day"><input id="day-shown" class="date-picker flatpickr-alt">');
        const listen = () => byId('day-shown').addEventListener('focus', () => { opened++; });
        assert.deepEqual(await tap(day, 'day-shown', { prepare: listen }), ['day-shown', 'place']);
        assert.equal(opened, 0);
        document.activeElement.blur();
        byId('day-shown').focus();
        assert.equal(opened, 1, 'the next focus opens it as ever');
    },
    async 'a day the link still names by its hidden field'() {
        assert.deepEqual(await tap(field('<input type="hidden" id="day" class="date-picker"><input id="day-shown" class="date-picker flatpickr-alt">'), 'day'), ['day-shown', 'place']);
    },
    async 'the device\'s own day picker stays shut: its place has the focus'() {
        assert.deepEqual(await tap(field('<input type="hidden" id="day"><input type="date" id="day-native" class="date-picker flatpickr-mobile">'), 'day-native'), ['place', 'place']);
    },
    async 'a photo in a part without a name of its own: the part with its title'() {
        assert.deepEqual(await tap('<div class="field-group" id="part"><h2>Photos</h2><div><input type="file" id="photo" class="d-none"></div></div>', 'photo'), ['part', 'part']);
    },
    async 'a locked field cannot take the focus: its place does, with what stands above it in sight'() {
        assert.deepEqual(await tap(field('<input id="wrong" disabled>'), 'wrong'), ['place', 'place']);
        assert.equal(block, 'center');
    },
    async 'closed folds open'() {
        const place = await tap(`<details id="outer"><summary>More</summary><details id="inner"><summary>More</summary>${plain}</details></details>`, 'wrong');
        assert.deepEqual([place, byId('outer').open, byId('inner').open], [['wrong', 'place'], true, true]);
    },
    async 'a field in a part that is not shown: the first mistake that is seen'() {
        assert.deepEqual(await tap(`<div class="d-none">${field('<input id="unseen" class="is-invalid">', 'gone')}</div>${plain}`, 'unseen'), ['wrong', 'place']);
    },
    async 'a field that is not there: the first mistake, without one the first field'() {
        assert.deepEqual(await tap(plain, 'nowhere'), ['wrong', 'place']);
        assert.equal((await tap('<div class="field"><input id="other"></div>', 'nowhere'))[0], 'typed');
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    fieldEndsAt = 100;

    try {
        await scenario();
        assert.deepEqual(clock.errors, []);
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
