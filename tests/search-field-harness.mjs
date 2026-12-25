// Runs the real Stimulus controller of a list's search field (assets/controllers/search_field_controller.js) in jsdom for
// tests/SearchFieldScriptTest.php, over the HTML the server rendered with something searched for: presses the × and reports
// what the field, the form and the cursor do. Input on stdin: a JSON list of HTML pieces; one object per piece is printed.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// The package's "main" is its UMD build - the controller imports named exports, like the bundler gives it
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: SearchFieldController } = await import('../assets/controllers/search_field_controller.js');
const application = new Application(window.document.documentElement);
application.register('search-field', SearchFieldController);
await application.start();

const answers = [];

for (const html of JSON.parse(readFileSync(0, 'utf8'))) {
    window.document.body.innerHTML = html;
    await clock.advance(20);
    const field = window.document.querySelector('.search-field-input');
    const before = field.value;
    const startsInField = window.document.activeElement === field;
    const heard = [];
    let sent = 0;
    window.document.body.oninput = () => heard.push(field.value);
    field.form?.addEventListener('submit', (event) => {
        event.preventDefault();
        sent++;
    });
    window.document.querySelector('.search-field-clear').click();
    answers.push({ before, startsInField, value: field.value, heard, sent, inField: window.document.activeElement === field });
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
