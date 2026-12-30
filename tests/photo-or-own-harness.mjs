// Runs the real Stimulus controller of "Photo of the box" beside "Use my picture as this photo"
// (assets/controllers/photo_or_own_controller.js, real @hotwired/stimulus) in jsdom for tests/PhotoOrOwnScriptTest.php:
// what is seen is what is sent, and a photo put aside by the tick comes back without it. The scenarios' names come on
// stdin as a JSON list; one object of observed facts per scenario is printed.
//
// By hand: echo '["chosen"]' | node tests/photo-or-own-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// jsdom has no DataTransfer and takes no files from a script: a plain list stands in for both
globalThis.DataTransfer = class {
    files = [];
    items = { add: (file) => this.files.push(file) };
};

const { Application } = await import(stimulusUrl);
const { default: PhotoOrOwnController } = await import('../assets/controllers/photo_or_own_controller.js');

const application = new Application(window.document.documentElement);
application.handleError = (error) => { throw error; };
await application.start();
application.register('photo-or-own', PhotoOrOwnController);

// The two fields as unlisted_puzzles/_add_to_catalogue_form.html.twig renders them
async function mount(kept) {
    document.body.innerHTML = `
        <div data-controller="photo-or-own" data-action="change->photo-or-own#changed" data-photo-or-own-drop-text-value="Drop it here">
            <div class="file-drop-area">
                <div class="${kept ? 'file-drop-preview' : 'file-drop-icon'}" data-role="drop-icon">${kept ? '<img alt="kept">' : '<i></i>'}</div>
                <span class="file-drop-message">${kept ? 'kept.jpg' : 'Drop it here'}</span>
                <input type="file" class="file-drop-input">
                ${kept ? '<input type="hidden" value="the-token" data-kept-photo-target="token"><div data-kept-photo-target="note">Still here</div>' : ''}
            </div>
            <input type="checkbox" data-photo-or-own-target="tick">
        </div>`;

    let files = [];
    Object.defineProperty(input(), 'files', { get: () => files, set: (value) => { files = value; } });
    Object.defineProperty(input(), 'value', { get: () => '', set: () => { files = []; } });
    // MutationObserver answers in a microtask, the controller is connected after it
    await new Promise((resolve) => setImmediate(resolve));
}

const input = () => document.querySelector('.file-drop-input');
const tick = () => document.querySelector('[type="checkbox"]');
const state = () => ({
    files: [...input().files].map((file) => file.name),
    tick: tick().checked,
    token: document.querySelector('[data-kept-photo-target="token"]')?.value ?? null,
    note: document.querySelector('[data-kept-photo-target="note"]') !== null,
    preview: document.querySelector('.file-drop-preview img') !== null,
    words: document.querySelector('.file-drop-message').textContent,
});
const choose = (name) => {
    input().files = [{ name }];
    input().dispatchEvent(new Event('change', { bubbles: true }));
};

const scenarios = {
    // A photo chosen, the tick set and taken off again, another photo over the tick
    async chosen() {
        await mount(false);
        choose('box.jpg');
        tick().click();
        const ticked = state();
        let heard = 0;
        input().addEventListener('change', () => heard++);
        tick().click();
        const unticked = state();
        const heardOnce = heard;
        tick().click();
        choose('other.jpg');
        const other = state();
        tick().click();
        tick().click();

        return { ticked, unticked, heard: heardOnce, other, otherIsBack: state() };
    },

    // A photo kept from a refused form is a token with its preview and its note
    async kept() {
        await mount(true);
        tick().click();
        const ticked = state();
        tick().click();

        return { ticked, unticked: state() };
    },

    // Nothing to put aside, nothing to bring back
    async nothing() {
        await mount(false);
        tick().click();
        const ticked = state();
        tick().click();

        return { ticked, unticked: state() };
    },
};

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: `${error?.stack ?? error}` });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
