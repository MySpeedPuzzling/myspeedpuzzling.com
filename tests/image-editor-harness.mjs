// Runs the real Stimulus controller of the crop window (assets/controllers/image_editor_controller.js, with the real
// @hotwired/stimulus) in jsdom, for tests/ImageEditorScriptTest.php: one opened window gives one photo, however often "Apply" is
// tapped, and only to the field that opened it.
//
// Faked: Bootstrap's window (its `hidden` comes when the scenario says so, that is the fade), cropperjs (its picture is ready when
// the scenario says so) and the reading of the photo's metadata.
//
// Output: one JSON object {scenario: facts}; `errors` = every error nobody caught.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const fakes = {
    bootstrap: `
        const all = new WeakMap();
        export class Modal {
            constructor(element) { this.element = element; this.shown = false; }
            static getOrCreateInstance(element) { if (!all.has(element)) { all.set(element, new Modal(element)); } return all.get(element); }
            show() { if (!this.shown) { this.shown = true; this.element.dispatchEvent(new Event('shown.bs.modal')); } }
            hide() { if (this.shown) { this.shown = false; world.fades.push(() => this.element.dispatchEvent(new Event('hidden.bs.modal'))); } }
        }`,
    cropperjs: `
        export default class {
            constructor() { world.croppers += 1; this.ready = false; world.cropper = this; }
            destroy() { world.cropper = null; }
            resize() { world.resized += 1; }
            getCroppedCanvas() { return world.notReady ? null : { toBlob: (done) => world.blobs.push(done) }; }
        }`,
    'cropperjs/dist/cropper.min.css': 'export default null;',
    '../photo_metadata.js': `
        export async function photoMetadataFor() { return null; }
        export function rememberPhotoMetadata() {}`,
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return specifier in fakes
            ? { url: 'data:text/javascript,' + encodeURIComponent(fakes[specifier]), format: 'module', shortCircuit: true }
            : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'File', 'Blob', 'FileReader']) {
    globalThis[name] = window[name] ?? globalThis[name];
}

globalThis.ResizeObserver = class {
    constructor(told) { this.told = told; }
    observe(box) { world.boxes.push({ name: box.className, told: this.told, observer: this }); }
    disconnect() { world.boxes = world.boxes.filter(({ observer }) => observer !== this); }
};
globalThis.DataTransfer = class {
    files = [];
    items = { add: (file) => this.files.push(file) };
};

const errors = [];
process.on('uncaughtException', (error) => errors.push(error.message));
process.on('unhandledRejection', (error) => errors.push(error.message));
window.addEventListener('error', (event) => { errors.push(event.message); event.preventDefault(); });

const { Application } = await import('@hotwired/stimulus');
const { default: ImageEditorController } = await import('../assets/controllers/image_editor_controller.js');

const settle = () => new Promise((resolve) => { setTimeout(resolve, 40); });
const photo = (name) => new File(['photo'], name, { type: 'image/jpeg' });
const applyButton = () => document.querySelector('#imageEditorModal .js-apply');
const facts = {};

async function scenario(name, fields, run) {
    globalThis.world = { croppers: 0, blobs: [], fades: [], notReady: false, cropper: null, resized: 0, boxes: [] };
    errors.length = 0;
    document.body.innerHTML = Array.from({ length: fields }, () => `
        <div data-controller="image-editor" data-image-editor-close-value="Zu" data-image-editor-rotate-left-value="Links"
             data-image-editor-rotate-right-value="Rechts"><div class="file-drop-area">
            <input type="text" class="file-drop-input"><button type="button" data-action="image-editor#openEditor">Edit</button>
        </div></div>`).join('');
    const inputs = [...document.querySelectorAll('.file-drop-input')];

    // jsdom refuses made-up files in a file input: the fields keep theirs in a plain property
    inputs.forEach((input, index) => Object.defineProperty(input, 'files', { writable: true, value: [photo(`field-${index}.png`)] }));

    const app = Application.start(document.documentElement);
    app.handleError = (error) => errors.push(error.message);
    app.register('image-editor', ImageEditorController);
    await settle();

    const taken = [];
    const page = {
        taken,
        inputs,
        tap: () => applyButton().click(),
        // The photo row of the add form hands its photo in
        async openFor(label) {
            document.querySelector('[data-controller]').dispatchEvent(new CustomEvent('image-editor:edit', {
                bubbles: true,
                detail: { file: photo(`${label}.png`), apply: (file) => taken.push(`${label}:${file.name}`) },
            }));
            await settle();
        },
        async openField(index) {
            document.querySelectorAll('[data-action]')[index].click();
            await settle();
        },
        async picture(blob = new Blob(['cut'])) {
            world.blobs.splice(0).forEach((done) => done(blob));
            await settle();
        },
        async faded() {
            world.fades.splice(0).forEach((end) => end());
            await settle();
        },
    };

    const seen = await run(page);
    await settle();
    facts[name] = { ...seen, taken, errors: [...errors] };
    app.stop();
    document.body.innerHTML = '';
    await settle();
}

await scenario('twoTapsAtOnce', 1, async ({ openFor, tap, picture, faded }) => {
    await openFor('row');
    tap();
    tap();
    await picture();
    await faded();
});

await scenario('tapWhileItFades', 1, async ({ openFor, tap, picture, faded }) => {
    await openFor('row');
    tap();
    await picture();
    tap();
    await picture();
    await faded();
});

await scenario('openedAgain', 1, async ({ openFor, tap, picture, faded }) => {
    for (const label of ['first', 'second']) {
        await openFor(label);
        tap();
        await picture();
        await faded();
    }
});

// A very large picture gives no blob, a picture still loading no canvas: nothing is handed over, the window stays and a tap tries again
await scenario('noPicture', 1, async ({ openFor, tap, picture, faded, taken }) => {
    await openFor('row');
    world.notReady = true;
    tap();
    await picture();
    world.notReady = false;
    tap();
    await picture(null);
    const before = { taken: [...taken], closing: world.fades.length };
    tap();
    await picture();
    await faded();

    return { before };
});

// Closed with "Cancel" while the picture was being made, and the next photo opened: only that one is taken
await scenario('cancelledMeanwhile', 1, async ({ openFor, tap, picture, faded }) => {
    await openFor('cancelled');
    tap();
    const late = world.blobs.splice(0);
    document.querySelector('#imageEditorModal').dispatchEvent(new Event('hidden.bs.modal'));
    (await import('bootstrap')).Modal.getOrCreateInstance(document.querySelector('#imageEditorModal')).shown = false;
    await openFor('next');
    late.forEach((done) => done(new Blob(['late'])));
    await settle();
    tap();
    await picture();
    await faded();
});

// What has only a sign says its name, in the page's language
await scenario('names', 1, async ({ openFor }) => {
    await openFor('row');

    return {
        names: ['.btn-close', '.js-rotate-left', '.js-rotate-right']
            .map((button) => document.querySelector(`#imageEditorModal ${button}`).getAttribute('aria-label')),
    };
});

// The phone is turned, the letters grow: the picture follows its box, once it is built and as long as the window is open
await scenario('boxGrows', 1, async ({ openFor, tap, picture, faded }) => {
    await openFor('row');
    const boxes = world.boxes.map(({ name }) => name);
    const told = () => world.boxes.forEach((box) => box.told());
    told();
    const beforeItIsBuilt = world.resized;
    world.cropper.ready = true;
    told();
    const after = world.resized;
    tap();
    await picture();
    await faded();

    return { boxes, beforeItIsBuilt, after, watchedWhenClosed: world.boxes.length };
});

// Two fields of one page share the window
await scenario('twoFields', 2, async ({ openField, tap, picture, faded, inputs }) => {
    const croppers = [];
    const cropped = [0, 0];
    inputs.forEach((input, index) => input.addEventListener('change', () => { cropped[index] += 1; }));

    for (const index of [0, 1]) {
        world.croppers = 0;
        await openField(index);
        croppers.push(world.croppers);
        tap();
        await picture();
        await faded();
    }

    return { croppers, cropped, names: inputs.map((input) => input.files[0].name) };
});

process.stdout.write(JSON.stringify(facts));
process.exit(0);
