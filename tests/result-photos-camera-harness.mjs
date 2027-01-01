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
// 'box' = "The box" beside the row (assets/controllers/box_photo_controller.js): shown for a puzzle without a picture of its
// box, gone for another one, never with a hidden result - and what the form then sends;
// 'computer' = with a mouse: drop photos, take them all out again (nothing picked: the wide place to drop, else the tile).
// One object of observed facts per entry is printed; `order` = the row's items left to right.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { asCopy, phonePhoto } from './phone-photo.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const fakes = {
    'photo_upload.js': `
        export function photoType(file) { return file.type || ''; }
        export function reportPhotoUpload(url, payload) { globalThis.world.reports.push(payload); }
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
    'photo_metadata.js': `
        export async function readPhotoMetadata() { return null; }
        export function rememberPhotoMetadata() {}
        export function photoMetadataOf() { return null; }`,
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

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'HTMLInputElement', 'Node', 'Event', 'AbortController', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'File', 'Blob']) {
    globalThis[name] = window[name] ?? globalThis[name];
}

let userAgent = '';
Object.defineProperty(window.navigator, 'userAgent', { configurable: true, get: () => userAgent });
Object.defineProperty(globalThis, 'navigator', { configurable: true, writable: true, value: window.navigator });

window.URL.createObjectURL = (file) => 'blob:' + file.name;
window.URL.revokeObjectURL = () => {};
globalThis.URL = window.URL;

const world = { uploads: [], reports: [], asked: [], answers: {} };
globalThis.world = world;

const { Application } = await import(stimulusUrl);
const { default: ResultPhotosController } = await import('../assets/controllers/result_photos_controller.js');
const application = Application.start(window.document.documentElement);
application.register('result-photos', ResultPhotosController);
const { default: BoxPhotoController } = await import('../assets/controllers/box_photo_controller.js');
application.register('box-photo', BoxPhotoController);

// box_photo_asked: the answers the scenario set, by puzzle; anything else is a lost connection
globalThis.fetch = async (url) => {
    world.asked.push(url);
    const puzzle = Object.keys(world.answers).find((id) => url.includes(id));

    if (puzzle === undefined) {
        throw new TypeError('Failed to fetch');
    }

    return { ok: true, json: async () => ({ ask: world.answers[puzzle] }) };
};

const settle = async (ms = 0) => {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, ms));
    }
};

// Photos 2-5 and the cover alike: a copy in memory goes up, one that cannot be read leaves the row at once
async function readFirst(row, gallery) {
    const picked = [phonePhoto('a.jpg', window), phonePhoto('stuck.jpg', window), phonePhoto('empty.jpg', window), phonePhoto('b.jpg', window)];
    const event = new window.Event('change', { bubbles: true });
    world.reports = [];
    Object.defineProperty(gallery, 'files', { configurable: true, value: picked });
    gallery.dispatchEvent(event);
    delete gallery.files;
    await settle(5);
    const form = row.closest('form');
    const leftOut = () => {
        form.dispatchEvent(new window.CustomEvent('result-photos:commit', { detail: {} }));

        return form.querySelector('input[name="result_photos_left_out"]').value;
    };
    world.uploads.forEach((upload, index) => upload.finish('tok-' + index));
    await settle();
    const said = leftOut();
    // Save waits for a photo that then cannot be read: the next page has to say it
    form.setAttribute('data-submit-prevention-is-submitting-value', 'true');
    Object.defineProperty(gallery, 'files', { configurable: true, value: [phonePhoto('stuck.jpg', window)] });
    gallery.dispatchEvent(new window.Event('change', { bubbles: true }));
    delete gallery.files;
    await settle(5);

    return {
        leftOut: [said, leftOut()],
        tiles: row.querySelectorAll('li.result-photos-tile').length,
        sent: world.uploads.map((upload, index) => asCopy(upload.file, [picked[0], picked[3]][index])),
        said: row.querySelector('[data-result-photos-target="error"]').textContent !== '',
        reports: world.reports.slice(0, 2).map(({ event, reason, detectedOn, bytes, error }) => ({ event, reason, detectedOn, bytes, error: error ?? null })),
    };
}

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

async function withTheBox(row, form) {
    const pair = row.closest('.photo-pair');
    const box = pair.querySelector('[data-controller="box-photo"]');
    const target = (field, name) => field.querySelector(`[data-${field.dataset.controller}-target="${name}"]`);
    const shown = (element) => element !== null && !element.classList.contains('d-none');
    const look = (field) => ['dropzone', 'emptyTile', 'partName', 'cameraTile', 'addTile'].filter((name) => shown(target(field, name)));
    const now = () => ({
        beside: pair.classList.contains('has-box'),
        finished: look(row),
        ...(pair.classList.contains('has-box') ? { box: look(box) } : {}),
        said: target(box, 'stays').textContent,
    });
    const sent = () => {
        form.dispatchEvent(new window.CustomEvent('result-photos:commit', { detail: {} }));

        return [...new window.FormData(form)].filter(([name]) => name.startsWith('box_photo')).map(([name, value]) => name === 'box_photo[id]' ? 'id' : `${name}=${value}`);
    };
    const waitedFor = () => {
        const detail = { pending: [], all: [] };
        form.dispatchEvent(new window.CustomEvent('result-photos:collect', { detail }));

        return detail.pending.length;
    };
    const changed = async (input, value) => {
        input.value = value;
        input.dispatchEvent(new window.Event('change', { bubbles: true }));
        await settle();
    };
    const puzzle = [...form.elements].find((element) => element.name?.endsWith('[puzzle]'));
    const own = puzzle.value;
    const [has, alsoWithout, unreachable] = ['1', '2', '3'].map((digit) => own.slice(0, -1) + 'abc'[digit - 1]);
    world.answers = { [has]: false, [alsoWithout]: true };
    world.asked = [];

    // The place of the words under the photos: the help and, in the same place, what an upload says - with room for each of it
    const place = (field) => target(field, 'status').closest('.photo-words');
    const room = () => [...place(box).querySelectorAll('.photo-words-room')].map((element) => element.textContent.replace(/\d+/, 'N'));
    const says = (name) => target(box, name).textContent.replace(/\d+/, 'N');

    const facts = { opened: now(), nothing: sent(), room: { opened: room(), withTheHelp: [row, box].map((field) => place(field).querySelector(':scope > .form-text') !== null) } };

    // One photo and no more, uploaded like the others; Save waits for it
    let formChanges = 0;
    const heard = () => formChanges++;
    form.addEventListener('change', heard);
    pick(target(box, 'input'), ['box.jpg', 'second.jpg']);
    await settle();
    form.removeEventListener('change', heard);
    facts.picked = { ...now(), uploads: world.uploads.map((upload) => upload.options.field), formChanges, waitedFor: waitedFor(), error: target(box, 'error').textContent, sentWithoutUpload: sent() };

    const upload = world.uploads.at(-1);
    const later = (state) => { Object.assign(upload, state); upload.options.onChange(upload); return says('status'); };
    const heardLater = [says('status'), later({ waitingUntil: Date.now() + 1000 }), later({ waitingUntil: null, elapsedMs: 11000 })];
    Object.assign(upload, { elapsedMs: 0 });

    // It could not be uploaded: what happens now is said once, and goes again when a tap tries it again
    const failed = (retryable) => { Object.assign(upload, { state: 'failed', retryable }); upload.options.onChange(upload); return target(box, 'failed').textContent; };
    const signed = () => target(box, 'failed').classList.contains('invalid-feedback');
    facts.failedSign = [signed()];
    facts.failed = [failed(false)];
    facts.failedSign.push(signed());
    facts.failed.push(failed(true));
    facts.failedSign.push(signed());
    facts.room.words = [...heardLater, facts.failed[0]];
    facts.room.missing = facts.room.words.filter((words) => !room().includes(words));
    upload.finish('tok-box');
    await settle();
    facts.room.uploaded = room().length;
    facts.failed.push(target(box, 'failed').textContent);
    facts.sent = sent();
    facts.finishedPhotos = [...form.querySelectorAll('input[name="result_photos[]"]')].length;

    // Another puzzle: the photo goes with it when its box is asked for too, else it is said that it does not
    await changed(puzzle, has);
    facts.hasOne = { ...now(), sent: sent(), waitedFor: waitedFor() };
    await changed(puzzle, alsoWithout);
    facts.another = { ...now(), sent: sent() };
    await changed(puzzle, unreachable);
    facts.noAnswer = { beside: now().beside, sent: sent() };
    await changed(puzzle, 'A new puzzle');
    facts.typed = { beside: now().beside, sent: sent() };
    await changed(puzzle, own);
    facts.back = { beside: now().beside, sent: sent() };
    facts.asked = world.asked.length;

    // "Don't show this result yet"
    const hidden = [...form.elements].find((element) => element.name === 'hidden_until[on]' && element.type === 'checkbox');
    hidden.checked = true;
    await changed(hidden, '1');
    facts.hiddenResult = { ...now(), sent: sent() };
    hidden.checked = false;
    await changed(hidden, '1');
    facts.shownAgain = { beside: now().beside, sent: sent() };

    box.querySelector('.result-photos-remove').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await settle();
    facts.removed = { ...now(), sent: sent() };
    facts.room.removed = room();

    // Save waits for a photo that then cannot be read: the next page has to say it
    form.setAttribute('data-submit-prevention-is-submitting-value', 'true');
    Object.defineProperty(target(box, 'input'), 'files', { configurable: true, value: [phonePhoto('stuck.jpg', window)] });
    target(box, 'input').dispatchEvent(new window.Event('change', { bubbles: true }));
    delete target(box, 'input').files;
    await settle(5);
    facts.lostWhileSaving = sent();

    return facts;
}

async function run({ html, userAgent: agent, flow }) {
    world.uploads = [];
    document.body.innerHTML = '';
    await settle();
    userAgent = agent;
    window.matchMedia = (query) => ({ matches: (flow === 'computer' || (flow === 'box' && !agent.includes('Android'))) && query === '(pointer: fine)' });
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

    if (flow === 'read') {
        return readFirst(row, gallery);
    }

    if (flow === 'box') {
        return withTheBox(row, form);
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
