// Runs the real Stimulus controller of a sheet's page (assets/controllers/data_import_columns_controller.js, with the
// real @hotwired/stimulus) in jsdom for tests/ImportColumnsScriptTest.php: which answer is picked after a year is typed
// beside "Another year" - with two questions that ask for one. Prints {what happened: [picked answers]} as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/import/1/sheets/1', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLSelectElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: ImportColumnsController } = await import('../assets/controllers/data_import_columns_controller.js');

const question = (number) => `
    <input type="radio" id="answer-${number}-1" name="answers[q${number}]" value="collection_only">
    <input type="radio" id="answer-${number}-other" name="answers[q${number}]" value="other">
    <input type="number" id="year-${number}" data-action="input->data-import-columns#pick" data-data-import-columns-answer-param="answer-${number}-other">`;

document.body.innerHTML = `<form data-controller="data-import-columns">${question(1)}${question(2)}</form>`;

const application = Application.start(document.documentElement);
application.register('data-import-columns', ImportColumnsController);

while (application.getControllerForElementAndIdentifier(document.querySelector('form'), 'data-import-columns') === null) {
    await new Promise((resolve) => setImmediate(resolve));
}

const picked = () => [...document.querySelectorAll('input:checked')].map((answer) => answer.id);
const type = (number, year) => {
    const box = document.getElementById(`year-${number}`);
    box.value = year;
    box.dispatchEvent(new window.Event('input', { bubbles: true }));

    return picked();
};

const emptied = type(2, '');
const typed = type(2, '2023');
document.getElementById('answer-2-1').checked = true;

process.stdout.write(JSON.stringify({ emptied, typed, another: picked(), again: type(2, '2024') }));
process.exit(0);
