// refused_field_controller.js with the real Stimulus in jsdom, for tests/RefusedFieldScriptTest.php: the marks of a mistake in
// the windows of lending go when that field is changed, and only then. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: RefusedField } = await import('../assets/controllers/refused_field_controller.js');
const application = new Application(document.documentElement);
application.register('refused-field', RefusedField);
await application.start();

const byId = (id) => document.getElementById(id);
const wrong = (id) => `<div class="field"><div><input id="${id}" class="form-control is-invalid" aria-invalid="true" aria-describedby="${id}_help ${id}_error1"><select id="${id}-people"><option value="">Choose</option><option>A</option></select></div><div class="invalid-feedback d-block" id="${id}_error1">Player not found.</div></div>`;
const right = '<div class="field"><textarea id="note"></textarea></div>';

// The line at the end stands in the foot of the window, outside the form (lend-borrow/lend_modal.html.twig)
async function open(fields, first = 'code') {
    document.body.innerHTML = '';
    await clock.advance(10);
    document.body.innerHTML = `<div class="modal"><form data-controller="refused-field" data-action="input->refused-field#changed change->refused-field#changed">${fields}</form><div class="modal-footer"><p class="form-end-wrong invalid-feedback d-block">One field needs another look. <a href="#${first}">Go there</a></p></div></div>`;
    await clock.advance(10);
}

const change = (id, type = 'input') => byId(id).dispatchEvent(new window.Event(type, { bubbles: true }));
const marks = (id) => [byId(id).classList.contains('is-invalid'), byId(id).getAttribute('aria-invalid'), byId(id).getAttribute('aria-describedby'), byId(`${id}_error1`) !== null];
const line = () => document.querySelector('.form-end-wrong');

const scenarios = {
    async 'another field is changed: everything stays'() {
        await open(wrong('code') + right);
        change('note');
        change('note', 'change');
        assert.deepEqual(marks('code'), [true, 'true', 'code_help code_error1', true]);
        assert.notEqual(line(), null);
    },
    async 'the wrong one is changed: the frame, the sentence and the line at the end go together'() {
        await open(wrong('code') + right);
        change('code');
        assert.deepEqual(marks('code'), [false, null, 'code_help', false]);
        assert.equal(line(), null);
    },
    async 'somebody is chosen from the list below it'() {
        await open(wrong('code') + right);
        change('code-people', 'change');
        assert.deepEqual(marks('code'), [false, null, 'code_help', false]);
        assert.equal(line(), null);
    },
    async 'a second mistake keeps the line, which leads to it now'() {
        await open(wrong('code') + wrong('second'));
        change('code');
        assert.deepEqual(marks('second'), [true, 'true', 'second_help second_error1', true]);
        assert.equal(line().querySelector('a').getAttribute('href'), '#second');
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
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
