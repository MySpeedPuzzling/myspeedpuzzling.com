// Runs the real Stimulus controller of the add form's "My fields" window (assets/controllers/my_fields_panel_controller.js)
// in jsdom for tests/MyFieldsPanelScriptTest.php, over the panels the server rendered. Turbo's part - which event comes
// when, the new frame moved in - is played here. Input on stdin: {area, panel, edit}; one object of facts is printed.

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

const { area, panel, edit } = JSON.parse(readFileSync(0, 'utf8'));
const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

window.HTMLDialogElement.prototype.showModal = function () {
    this.open = true;
};
window.HTMLDialogElement.prototype.close = function () {
    this.open = false;
    this.dispatchEvent(new window.Event('close'));
};
globalThis.fetch = async () => ({ ok: false });

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: MyFieldsPanelController } = await import('../assets/controllers/my_fields_panel_controller.js');
const application = new Application(window.document.documentElement);
application.register('my-fields-panel', MyFieldsPanelController);
await application.start();

const wait = () => clock.advance(20);
window.document.body.innerHTML = `<form id="result">${area}</form>`;
await wait();

const dialog = window.document.querySelector('.own-fields-dialog');
const frame = dialog.querySelector('[data-own-fields-frame]');
const field = (name) => frame.querySelector(`[name="custom_field_form[${name}]"]`);

function turboShows(html) {
    const newFrame = new window.DOMParser().parseFromString(html, 'text/html').querySelector('turbo-frame');
    frame.dispatchEvent(new window.CustomEvent('turbo:before-frame-render', { bubbles: true, detail: { newFrame } }));
    frame.replaceChildren(...newFrame.childNodes);
}

function openPanel() {
    window.document.querySelector('[data-action="my-fields-panel#open"]').click();
    turboShows(panel);
}

function type(name, value) {
    const input = field(name);
    input[typeof value === 'boolean' ? 'checked' : 'value'] = value;
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
}

const sent = (selector, success) => frame.querySelector(selector).dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success } }));
const facts = () => ({
    name: field('name').value,
    type: field('type').value,
    choices: field('choices').value,
    results: field('forResults').checked,
    collection: field('forCollectionItems').checked,
});

openPanel();
const empty = facts();
type('name', 'Mood');
type('type', 'choice');
type('choices', 'Good\nBad');
type('forCollectionItems', true);
type('forResults', false);

field('_token').value = 'the old form\'s';
type('name', 'Mood');

dialog.querySelector('[data-own-fields-close]').click();
const closed = dialog.open === false;
openPanel();
const reopened = facts();
const freshToken = field('_token').value !== 'the old form\'s';

sent('[data-testid="ready-made-field"]', true);
turboShows(panel);
const afterReadyMade = facts();

turboShows(edit);
const editing = field('name').value;
type('name', 'Renamed');
turboShows(panel);
const afterEdit = facts();

sent('form[data-own-fields-add]', false);
turboShows(panel);
const refused = facts();

sent('form[data-own-fields-add]', true);
turboShows(panel);
const added = facts();

process.stdout.write(JSON.stringify({ empty, closed, reopened, afterReadyMade, editing, afterEdit, refused, added, freshToken }));
process.exit(0);
