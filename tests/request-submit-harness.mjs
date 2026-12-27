// What Safari before 16 lacks, for tests/RequestSubmitScriptTest.php. assets/request_submit.js in jsdom: a scenario runs twice,
// with jsdom's own requestSubmit() and with the one of the script after the own one was deleted, and both must tell the same.
// And the rounded box of a drawn picture (assets/result_picture/engine.js) without the canvas's roundRect().
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { addRequestSubmit } from '../assets/request_submit.js';

const { JSDOM } = createRequire(import.meta.url)('jsdom');

const FORM = `<form id="form" action="/save">
    <input name="time" value="1:23" required>
    <button id="save" name="how" value="now">Save</button>
    <button id="other" name="how" value="later" formaction="/later" formmethod="post" formnovalidate>Later</button>
    <button id="off" name="how" value="off" formaction="/off" disabled>Off</button>
    <button id="plain" type="button">Plain</button>
    <input id="picture" type="image" name="picture">
</form>
<button id="outside" form="form" name="how" value="outside">Outside</button>
<form id="second"><button id="foreign">Foreign</button></form>`;

/** What a page sees: every event of the form and its buttons, and what would be sent */
function page({ without }) {
    const { window } = new JSDOM(FORM, { url: 'https://msp.test/', pretendToBeVisual: true });
    const { document } = window;
    const $ = (id) => document.getElementById(id);
    const seen = [];

    if (without) {
        delete window.HTMLFormElement.prototype.requestSubmit;
        assert.equal(typeof $('form').requestSubmit, 'undefined');
        assert.equal(addRequestSubmit(window), true);
    }

    document.addEventListener('click', (event) => seen.push(`click ${event.target.id}`), true);
    document.addEventListener('invalid', (event) => seen.push(`invalid ${event.target.name}`), true);
    document.addEventListener('submit', (event) => {
        const by = event.submitter;
        seen.push(['submit', event.target.id, event instanceof window.SubmitEvent, event.bubbles, event.cancelable, by === null ? 'no button' : `${by.id} ${by.name}=${by.value} ${by.getAttribute('formaction') ?? '-'}`].join(' '));
        event.preventDefault();
    });

    return { window, document, $, seen, form: $('form') };
}

/** The same steps with the browser's own function and without it */
function both(steps) {
    const [own, ours] = [false, true].map((without) => {
        const shown = page({ without });
        const markup = shown.document.body.innerHTML;
        steps(shown);
        assert.equal(shown.document.body.innerHTML, markup, 'nothing is left behind in the page');

        return shown.seen;
    });

    assert.deepEqual(ours, own);

    return ours;
}

const scenarios = {
    'where the browser has it, nothing runs'() {
        const { window } = new JSDOM(FORM, { url: 'https://msp.test/' });
        const before = Object.getOwnPropertyDescriptor(window.HTMLFormElement.prototype, 'requestSubmit');
        const listeners = [];
        window.addEventListener = (type) => listeners.push(type);
        assert.equal(addRequestSubmit(window), false);
        assert.deepEqual(listeners, []);
        assert.deepEqual(Object.getOwnPropertyDescriptor(window.HTMLFormElement.prototype, 'requestSubmit'), before);
    },
    'without a button'() {
        assert.deepEqual(both(({ form }) => form.requestSubmit()), ['submit form true true true no button']);
        assert.deepEqual(both(({ form }) => form.requestSubmit(undefined)), ['submit form true true true no button']);
        // Browsers take null as "no button" too, jsdom refuses it
        const { form, seen } = page({ without: true });
        form.requestSubmit(null);
        assert.deepEqual(seen, ['submit form true true true no button']);
    },
    'with a button: its name, value and address, and no click for anybody'() {
        assert.deepEqual(both(({ form, $ }) => form.requestSubmit($('save'))), ['submit form true true true save how=now -']);
        assert.deepEqual(both(({ form, $ }) => form.requestSubmit($('other'))), ['submit form true true true other how=later /later']);
        assert.deepEqual(both(({ form, $ }) => form.requestSubmit($('outside'))), ['submit form true true true outside how=outside -']);
        assert.equal(both(({ form, $ }) => form.requestSubmit($('picture'))).length, 1);
    },
    'an empty required field: the browser says so and nothing is sent'() {
        const empty = ({ document }) => { document.querySelector('[name="time"]').value = ''; };
        assert.deepEqual(both((shown) => { empty(shown); shown.form.requestSubmit(); }), ['invalid time']);
        assert.deepEqual(both((shown) => { empty(shown); shown.form.requestSubmit(shown.$('save')); }), ['invalid time']);
    },
    'a button of another form, or none that sends, is refused'() {
        for (const [id, name] of [['foreign', 'NotFoundError'], ['plain', 'TypeError'], ['form', 'TypeError']]) {
            assert.deepEqual(both(({ form, $, seen }) => {
                try {
                    form.requestSubmit($(id));
                } catch (error) {
                    seen.push(error.name);
                }
            }), [name]);
        }
    },
    'a button that is switched off'() {
        const { form, $, seen } = page({ without: true });
        form.requestSubmit($('off'));
        assert.deepEqual(seen, ['submit form true true true off how=off /off']);
    },
    'asked again while the form is being sent, and once more after it'() {
        both(({ form, $, document }) => {
            document.addEventListener('submit', () => { if (form.dataset.again !== 'yes') { form.dataset.again = 'yes'; $('second').requestSubmit($('foreign')); } });
            form.requestSubmit($('save'));
            form.requestSubmit();
            delete form.dataset.again;
        });
    },
    async 'a rounded box of a picture'() {
        // The drawing engine measures on a canvas of its own as soon as it is loaded
        globalThis.document = { createElement: () => ({ getContext: () => ({}) }) };
        const { rr } = await import('../assets/result_picture/engine.js');
        delete globalThis.document;
        const drawn = (methods, ...box) => {
            const calls = [];
            rr(Object.fromEntries(methods.map((name) => [name, (...at) => calls.push([name, ...at])])), ...box);

            return calls;
        };
        const path = ['beginPath', 'moveTo', 'arcTo', 'closePath'];

        assert.deepEqual(drawn([...path, 'roundRect'], 10, 20, 100, 60, 8), [['beginPath'], ['roundRect', 10, 20, 100, 60, 8]]);
        assert.deepEqual(drawn(path, 10, 20, 100, 60, 8), [
            ['beginPath'],
            ['moveTo', 18, 20],
            ['arcTo', 110, 20, 110, 80, 8],
            ['arcTo', 110, 80, 10, 80, 8],
            ['arcTo', 10, 80, 10, 20, 8],
            ['arcTo', 10, 20, 110, 20, 8],
            ['closePath'],
        ]);
        // No corner is larger than half a side
        assert.deepEqual(drawn(path, 0, 0, 100, 20, 28)[2], ['arcTo', 100, 0, 100, 20, 10]);
    },
    'a real press is still heard'() {
        const { form, $, seen } = page({ without: true });
        form.requestSubmit($('save'));
        $('save').click();
        assert.deepEqual(seen, ['submit form true true true save how=now -', 'click save', 'submit form true true true save how=now -']);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
