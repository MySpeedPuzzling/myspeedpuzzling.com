// Runs the real Stimulus controller of the add form's photo row (assets/controllers/result_photos_controller.js, with
// the real @hotwired/stimulus) in jsdom on the form the server rendered, for tests/ResultPhotosCameraScriptTest.php:
// where "Take photo" shows, and that its photo joins the row like a picked one (docs/features/result-photos.md
// "Camera on Android").
//
// Faked: the background upload (assets/photo_upload.js - a PhotoUpload the scenario finishes by hand), the shrinking,
// reading and probing of a photo (identity / nothing).
//
// Input on stdin: a JSON list of {html, userAgent, flow} - `html` the rendered <form>; `flow` 'add' = also take a photo,
// pick four more, save and take one out; 'edit' = take a photo beside the stored cover, make it the cover and save;
// 'computer' = with a mouse: drop photos, take them all out again (nothing picked: the wide place to drop, else the tile).
// One object of observed facts per entry is printed; `order` = the row's items left to right.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const fakes = {
    'photo_upload.js': `
        export function photoType(file) { return file.type || ''; }
        export function reportPhotoUpload() {}
        export class PhotoUpload {
            constructor(file, options) {
                Object.assign(this, { file, options, state: 'uploading', token: null, loaded: 0, total: file.size, percent: 0, retryable: false, refusal: null, waitingUntil: null, elapsedMs: 0, aborted: false });
                this.done = new Promise((resolve) => { this.resolveDone = resolve; });
                globalThis.world.uploads.push(this);
            }
            finish(token) { this.state = 'done'; this.token = token; this.percent = 100; this.options.onChange(this); this.resolveDone(this); }
            resumeForSubmit() {}
            abort() { this.aborted = true; }
        }`,
    'image_compression.js': `
        export function shouldCompress() { return false; }
        export async function compressImage(file) { return file; }
        export function smallerOrOriginal(compressed, file) { return file; }`,
    'photo_metadata.js': `
        export async function readPhotoMetadata() { return null; }
        export function rememberPhotoMetadata() {}
        export function photoMetadataOf() { return null; }`,
    'photo_readability.js': `export function isEmptyPhoto() { return false; }`,
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        const fake = Object.keys(fakes).find((name) => specifier === name || specifier.endsWith('/' + name));

        if (fake !== undefined) {
            return { url: 'data:text/javascript,' + encodeURIComponent(fakes[fake]), format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'File', 'Blob']) {
    globalThis[name] = window[name] ?? globalThis[name];
}

let userAgent = '';
Object.defineProperty(window.navigator, 'userAgent', { configurable: true, get: () => userAgent });
Object.defineProperty(globalThis, 'navigator', { configurable: true, writable: true, value: window.navigator });

window.URL.createObjectURL = (file) => 'blob:' + file.name;
window.URL.revokeObjectURL = () => {};
globalThis.URL = window.URL;

const world = { uploads: [] };
globalThis.world = world;

const { Application } = await import(stimulusUrl);
const { default: ResultPhotosController } = await import('../assets/controllers/result_photos_controller.js');
const application = Application.start(window.document.documentElement);
application.register('result-photos', ResultPhotosController);

const settle = async (ms = 0) => {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, ms));
    }
};

const pick = (input, names) => {
    Object.defineProperty(input, 'files', { configurable: true, value: names.map((name) => new window.File(['photo ' + name], name, { type: 'image/jpeg' })) });
    input.dispatchEvent(new window.Event('change', { bubbles: true }));
    delete input.files;
};

async function onAComputer(row, now) {
    const drop = async (names) => {
        const event = new window.Event('drop', { bubbles: true, cancelable: true });
        event.dataTransfer = { types: ['Files'], files: names.map((name) => new window.File(['photo ' + name], name, { type: 'image/jpeg' })) };
        row.querySelector('.result-photos-tiles').dispatchEvent(event);
        await settle();
    };
    const takeOut = async () => {
        row.querySelector('li.result-photos-tile .result-photos-remove').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
        await settle();
    };
    const facts = { empty: now() };

    // "choose them" had the keyboard: it stays where the next photo is added
    row.querySelector('[data-result-photos-target="dropzone"] button').focus();
    await drop(['a.jpg']);
    facts.one = { ...now(), focus: document.activeElement.closest('li')?.dataset.resultPhotosTarget ?? null };
    // Dropped on the row, the wide place is gone
    await drop(['b.jpg', 'c.jpg', 'd.jpg', 'e.jpg']);
    facts.five = now();
    await takeOut();
    facts.four = now();

    for (let i = 0; i < 4; i++) {
        await takeOut();
    }

    facts.none = now();

    return facts;
}

async function run({ html, userAgent: agent, flow }) {
    world.uploads = [];
    document.body.innerHTML = '';
    await settle();
    userAgent = agent;
    window.matchMedia = (query) => ({ matches: flow === 'computer' && query === '(pointer: fine)' });
    document.body.innerHTML = html;
    await settle();

    const row = document.querySelector('[data-controller="result-photos"]');
    const form = row.closest('form');
    const cameraTile = row.querySelector('[data-result-photos-target="cameraTile"]');
    const cameraInput = row.querySelector('[data-result-photos-target="cameraInput"]');
    const addTile = row.querySelector('[data-result-photos-target="addTile"]');
    const gallery = row.querySelector('[data-result-photos-target="input"]');
    const shown = (element) => element !== null && !element.classList.contains('d-none');
    // cover / photo (stored: with its path) / camera ("Take photo") / add ("Add photo"), hidden ones left out
    const order = () => [...row.querySelector('[data-result-photos-target="list"]').children]
        .filter((item) => shown(item))
        .map((item) => {
            if (item === cameraTile) {
                return 'camera';
            }

            if (item === addTile) {
                return 'add';
            }

            return (item.classList.contains('is-cover') ? 'cover' : 'photo') + (item.dataset.path ? ':stored' : '');
        });
    const facts = { cameraTile: shown(cameraTile), addTile: shown(addTile), galleryHidden: gallery.classList.contains('d-none'), order: order() };

    if (!flow) {
        return facts;
    }

    if (flow === 'computer') {
        return { ...facts, ...await onAComputer(row, () => ({ wide: shown(row.querySelector('[data-result-photos-target="dropzone"]')), order: order() })) };
    }

    let formChanges = 0;
    form.addEventListener('change', () => formChanges++);
    let cameraOpened = 0;
    cameraInput.click = () => cameraOpened++;
    let galleryOpened = 0;
    gallery.click = () => galleryOpened++;

    // The tile opens the camera's input, never the gallery's
    cameraTile.querySelector('button').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    facts.opened = { camera: cameraOpened, gallery: galleryOpened };

    // The camera hands back one photo: a tile, its upload, nothing heard by the form (submit_prevention & co.)
    pick(cameraInput, ['camera.jpg']);
    await settle();
    facts.afterPhoto = {
        tiles: row.querySelectorAll('li.result-photos-tile').length,
        uploads: world.uploads.map((upload) => upload.file.name),
        formChanges,
        cameraValue: cameraInput.value,
        cameraTile: shown(cameraTile),
        order: order(),
    };

    if (flow === 'edit') {
        // A tap on the new photo makes it the cover: it moves in front of the stored one, the tiles stay last
        [...row.querySelectorAll('li.result-photos-tile .result-photos-tile-body')].pop().dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
        await settle();
        facts.afterCover = order();
        world.uploads.forEach((upload, index) => upload.finish('tok-' + index));
        await settle();
        form.dispatchEvent(new window.CustomEvent('result-photos:commit', { detail: {} }));
        facts.committed = [...form.querySelectorAll('input[name="result_photos[]"]')].map((input) => input.value);

        return facts;
    }

    // Four more from the gallery: five, both tiles go
    pick(gallery, ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg']);
    await settle();
    facts.atFive = { tiles: row.querySelectorAll('li.result-photos-tile').length, cameraTile: shown(cameraTile), addTile: shown(addTile), order: order() };

    // Save: every upload done, the row writes its inputs - the camera's photo is the cover, travelling as its token
    world.uploads.forEach((upload, index) => upload.finish('tok-' + index));
    await settle();
    form.dispatchEvent(new window.CustomEvent('result-photos:commit', { detail: {} }));
    facts.committed = {
        refs: [...form.querySelectorAll('input[name="result_photos[]"]')].map((input) => input.value),
        cover: form.querySelector('input[name="photo_stash[finishedPuzzlesPhoto]"]')?.value ?? null,
        cameraName: cameraInput.getAttribute('name'),
    };

    // One taken out: "Take photo" is back
    [...row.querySelectorAll('li.result-photos-tile .result-photos-remove')].pop().dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await settle();
    facts.afterRemove = { tiles: row.querySelectorAll('li.result-photos-tile').length, cameraTile: shown(cameraTile), addTile: shown(addTile), order: order() };

    return facts;
}

let input = '';

for await (const chunk of process.stdin) {
    input += chunk;
}

const results = [];

for (const entry of JSON.parse(input)) {
    try {
        results.push(await run(entry));
    } catch (crash) {
        results.push({ crashed: String(crash?.stack ?? crash) });
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
