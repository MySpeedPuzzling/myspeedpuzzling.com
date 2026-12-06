// Runs assets/native_add_form_scroll.js in jsdom for tests/NativeAddFormScrollScriptTest.php: which loads after a time
// form's submission put the page at the top. Turbo is not loaded - its events are dispatched the way Turbo does
// (`turbo:submit-end` on the form with `detail.success`, `turbo:load` on the document). The scenarios come on stdin as a
// JSON list of steps; one list of facts per scenario is printed: every scrollTo the module made.
//
// By hand: echo '[{"steps":[["submit",true],["load","form"]]}]' | node tests/native-add-form-scroll-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const moduleUrl = pathToFileURL(path.join(path.dirname(new URL(import.meta.url).pathname), '../assets/native_add_form_scroll.js')).href;
const { installNativeAddFormScroll } = await import(moduleUrl);

const pages = {
    form: '<div data-native-add-form><form data-first-try-check-url-value="/en/first-try-check"><button>Save</button></form></div>',
    // The edit page, the edit modal, My data's row form: the same time form without the add page's mark
    edit: '<form data-first-try-check-url-value="/en/first-try-check"><button>Save</button></form>',
    other: '<form action="/en/search"><button>Go</button></form>',
    recap: '<h1>Added</h1>',
};

const scenarios = JSON.parse(readFileSync(0, 'utf8'));
const results = [];

for (const scenario of scenarios) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });
    const win = dom.window;
    const doc = win.document;
    const scrolls = [];
    win.scrollTo = (x, y) => scrolls.push([x, y]);

    if (scenario.storageThrows) {
        Object.defineProperty(win, 'sessionStorage', { get() { throw new win.DOMException('denied', 'SecurityError'); } });
    }
    if (scenario.storageWriteThrows) {
        // jsdom's Storage takes an assigned property as an item: the method is replaced on the prototype
        Object.defineProperty(win.Storage.prototype, 'setItem', { value() { throw new win.DOMException('full', 'QuotaExceededError'); } });
    }

    let error = null;
    try {
        installNativeAddFormScroll(doc, win);
        for (const [step, value] of scenario.steps) {
            if (step === 'load') {
                doc.body.innerHTML = pages[value];
                doc.dispatchEvent(new win.Event('turbo:load', { bubbles: true }));
            } else if (step === 'submit') {
                const form = doc.querySelector('form');
                form.dispatchEvent(new win.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: value } }));
            } else if (step === 'scroll') {
                scrolls.push('player');
            }
        }
    } catch (e) {
        error = String(e);
    }

    results.push({ scrolls, error });
}

process.stdout.write(JSON.stringify(results));
