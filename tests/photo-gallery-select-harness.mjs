// Runs the real Stimulus controller of the bulk picker (assets/controllers/photo_gallery_select_controller.js, with the
// real @hotwired/stimulus) in jsdom for tests/PhotoGallerySelectScriptTest.php: ticking tiles counts them in the bar,
// the bar's button is on from the first pick, and the form carries the picked results (`results[]`) to "Add to
// gallery". The scenarios' names come on stdin as a JSON list; one object of observed facts per scenario is printed.
//
// By hand: echo '["select"]' | node tests/photo-gallery-select-harness.mjs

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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/my-photos/select', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: SelectController } = await import('../assets/controllers/photo_gallery_select_controller.js');

const application = Application.start(window.document.documentElement);
application.register('photo-gallery-select', SelectController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

// As templates/gallery/select.html.twig renders `photos_select` (b is already in the target gallery on `gallery_pick`)
async function mount() {
    document.body.innerHTML = `
        <form method="get" action="/en/add-to-gallery" data-turbo-frame="modal-frame" data-controller="photo-gallery-select">
            <label><input type="checkbox" name="results[]" value="a" data-photo-gallery-select-target="checkbox" data-action="photo-gallery-select#count"></label>
            <label><input type="checkbox" name="results[]" value="b" disabled data-photo-gallery-select-target="checkbox" data-action="photo-gallery-select#count"></label>
            <label><input type="checkbox" name="results[]" value="c" data-photo-gallery-select-target="checkbox" data-action="photo-gallery-select#count"></label>
            <div><span data-photo-gallery-select-target="count">0</span> selected
                <button type="submit" data-photo-gallery-select-target="submit">Add to gallery</button></div>
        </form>`;
    await settle();
}

const box = (value) => document.querySelector(`input[value="${value}"]`);
const tick = (value) => box(value).click();
const state = () => ({
    count: document.querySelector('[data-photo-gallery-select-target="count"]').textContent,
    disabled: document.querySelector('[data-photo-gallery-select-target="submit"]').disabled,
    selecting: document.querySelector('form').classList.contains('is-selecting'),
});
const formData = () => new window.FormData(document.querySelector('form')).getAll('results[]');
const query = () => new window.URLSearchParams(new window.FormData(document.querySelector('form'))).toString();

const scenarios = {
    async select() {
        await mount();
        const start = state();
        tick('a');
        tick('c');
        const two = state();
        const picked = formData();
        const url = query();
        tick('a');
        const one = state();
        tick('c');
        const none = state();

        return { start, two, picked, url, one, none };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const answers = [];

for (const name of names) {
    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: String(error && error.stack ? error.stack : error) });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
