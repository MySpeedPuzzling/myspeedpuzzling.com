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
async function open(fields, first = 'code', compares = false) {
    document.body.innerHTML = '';
    await clock.advance(10);
    document.body.innerHTML = `<div class="modal"><form data-controller="refused-field"${compares ? ' data-refused-field-compares-value="true"' : ''} data-action="input->refused-field#changed change->refused-field#changed">${fields}</form><div class="modal-footer"><p class="form-end-wrong invalid-feedback d-block">One field needs another look. <a href="#${first}">Go there</a></p></div></div>`;
    await clock.advance(10);
}

// The form of a result: its fields have names, a script may fill them
const sent = (id, inside) => `<div class="field"><div>${inside}</div><div class="invalid-feedback d-block" id="${id}_error1">Too many pieces.</div></div>`;
const pieces = sent('pieces', '<input id="pieces" name="pieces" value="99999" class="is-invalid" aria-invalid="true" aria-describedby="pieces_help pieces_error1">');
const puzzle = sent('puzzle', '<input id="puzzle" name="puzzle" value="Blue Harbour" class="is-invalid" aria-invalid="true" aria-describedby="puzzle_help puzzle_error1"><input id="puzzle-search">');
const fill = (id, value, type = 'input') => {
    byId(id).value = value;
    change(id, type);
};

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
    async 'the line counts along, with the sentences the page has for it'() {
        await open(wrong('code') + wrong('second') + wrong('third') + wrong('fourth'));
        line().dataset.fewer = JSON.stringify([['One field.', 'Go there'], ['2 fields.', 'Go to the first one'], ['3 fields.', 'Go to the first one']]);
        // Two sentences about one field
        byId('code_error1').insertAdjacentHTML('afterend', '<div class="invalid-feedback" id="code_error2">And too short.</div>');
        change('code');
        assert.equal(line().textContent, '3 fields. Go to the first one');
        change('code');
        assert.equal(line().textContent, '3 fields. Go to the first one');
        change('third');
        assert.equal(line().textContent, '2 fields. Go to the first one');
        change('second');
        assert.equal(line().textContent, 'One field. Go there');
        assert.equal(line().querySelector('a').getAttribute('href'), '#fourth');
        change('fourth');
        assert.equal(line(), null);
    },
    async 'more marks than the server counted: the line stays, never at none'() {
        await open(wrong('code') + wrong('second') + wrong('third'));
        line().dataset.fewer = JSON.stringify([['One field.', 'Go there']]);
        change('code');
        change('second');
        assert.equal(line().textContent, 'One field. Go there');
    },
    async 'form of a result: a script reports the value that was sent, the mark stays'() {
        await open(pieces + puzzle, 'pieces', true);
        change('puzzle', 'change');
        assert.deepEqual(marks('puzzle'), [true, 'true', 'puzzle_help puzzle_error1', true]);
        assert.notEqual(line(), null);
    },
    async 'form of a result: typing into the search of a list is no answer yet'() {
        await open(puzzle, 'puzzle', true);
        fill('puzzle-search', 'Red');
        assert.equal(marks('puzzle')[0], true);
        fill('puzzle', 'Red Mill', 'change');
        assert.deepEqual(marks('puzzle'), [false, null, 'puzzle_help', false]);
        assert.equal(line(), null);
    },
    async 'form of a result: another value takes the marks of that field only'() {
        await open(pieces + puzzle, 'pieces', true);
        fill('pieces', '500');
        assert.deepEqual(marks('pieces'), [false, null, 'pieces_help', false]);
        assert.equal(marks('puzzle')[0], true);
        assert.equal(line().querySelector('a').getAttribute('href'), '#puzzle');
    },
    async 'form of a result: one of several boxes, a tick and a photo count as another value'() {
        await open(sent('time', '<input id="time" name="hours" value="0" class="is-invalid"><input id="minutes" name="minutes" value="0" class="is-invalid">')
            + sent('tick', '<input type="checkbox" id="tick" name="tick" class="is-invalid">')
            + sent('photo', '<input type="file" id="photo" name="photo" class="is-invalid">'), 'time', true);
        fill('minutes', '5');
        assert.equal(marks('time')[3], false);
        byId('tick').checked = true;
        change('tick', 'change');
        assert.equal(marks('tick')[3], false);
        change('photo', 'change');
        assert.equal(marks('photo')[3], true);
        Object.defineProperty(byId('photo'), 'files', { value: [{ name: 'box.jpg', size: 10 }] });
        change('photo', 'change');
        assert.equal(marks('photo')[3], false);
    },
    async 'form of a result: what a script marks later is not taken off here'() {
        await open('<div class="field"><input id="brand" name="brand" value=""></div>', 'brand', true);
        byId('brand').classList.add('is-invalid');
        byId('brand').insertAdjacentHTML('afterend', '<div class="invalid-feedback" id="brand_error1">Missing</div>');
        fill('brand', 'Trefl');
        assert.equal(marks('brand')[3], true);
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
