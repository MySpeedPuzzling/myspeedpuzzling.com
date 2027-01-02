// Runs the add/edit-time form's real Stimulus controller (assets/controllers/submit_prevention_controller.js, with the
// real @hotwired/stimulus and assets/photo_upload.js) in jsdom for tests/UnreadablePhotoFormScriptTest.php: a photo the
// phone cannot read is picked, refused by the upload's start, or still in the form at Save - and what the form then
// shows, sends and reports. The scenarios' names come on stdin as a JSON list; one object of observed facts per
// scenario is printed.
//
// Faked: the file inputs' `files` (jsdom cannot set them), fetch (the upload's start), XMLHttpRequest (the PUT to object
// storage), navigator (online, sendBeacon = the telemetry). A submit that reaches the document was not stopped by the
// controller - it is recorded as "sent" with what the request would carry. `ppm` scenarios mount the pace check's
// confirm dialog (assets/controllers/ppm_validator_controller.js, its Bootstrap modal stubbed) on the same form.
//
// By hand: echo '["pick-empty"]' | node tests/unreadable-photo-form-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// The package's "main" is its UMD build - the controller imports named exports, like the bundler gives it
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

const bootstrapStub = 'data:text/javascript,' + encodeURIComponent('const modal = { show() {}, hide() {} }; export const Modal = { getOrCreateInstance: () => modal, getInstance: () => modal };');

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        // ppm_validator_controller.js only shows and hides its modal
        if (specifier === 'bootstrap') {
            return { url: bootstrapStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });
const { window } = dom;

// jsdom draws nothing: no words with a place, so the ring of the button (assets/button_ring.js) stands in the middle
window.Range.prototype.getClientRects = () => [];

const world = { online: true, reports: [], starts: [], startAnswer: null, startDelayMs: 0, puts: 0, onPut: null, unsendable: null, givesAnother: false, readAgain: 0 };

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: {
        get onLine() {
            return world.online;
        },
        sendBeacon(url, blob) {
            blob.text().then((body) => world.reports.push(JSON.parse(body)));

            return true;
        },
    },
});

globalThis.fetch = async (url, init) => {
    world.starts.push(JSON.parse(init.body));

    if (world.startDelayMs > 0) {
        await new Promise((resolve) => setTimeout(resolve, world.startDelayMs));
    }

    if (world.startAnswer === 'network') {
        throw new TypeError('Failed to fetch');
    }

    const { status, body } = world.startAnswer;

    return { ok: status >= 200 && status < 300, status, json: async () => body };
};

globalThis.XMLHttpRequest = class {
    constructor() {
        this.upload = {};
        this.status = 0;
    }

    open() {}

    setRequestHeader() {}

    send(body) {
        world.puts += 1;
        world.put = body;

        // A file of the phone which the browser reads and still cannot send: over at once, not a byte went
        if (body === world.unsendable) {
            setTimeout(() => this.onerror?.(), 0);

            return;
        }

        // Held by the scenario: it says how far the photo is and when it is there
        if (world.onPut !== null) {
            world.onPut({
                loaded: (loaded, total) => this.upload.onprogress?.({ lengthComputable: true, loaded, total }),
                there: () => {
                    this.status = 200;
                    this.onload?.();
                },
            });

            return;
        }

        setTimeout(() => {
            this.status = 200;
            this.onload?.();
        }, 0);
    }

    abort() {
        this.onabort?.();
    }
};

// Some browsers hand out a new object for the same photo
const another = (file) => Object.assign(new File([file], file.name, { type: file.type, lastModified: file.lastModified }), {
    arrayBuffer() {
        world.readAgain += 1;

        return File.prototype.arrayBuffer.call(this);
    },
});

// jsdom has none: the field takes what the controller puts in (the photo read into memory)
globalThis.DataTransfer = class {
    files = [];
    items = { add: (file) => this.files.push(world.givesAnother ? another(file) : file) };
};

const { Application } = await import(stimulusUrl);
const { default: SubmitPreventionController } = await import('../assets/controllers/submit_prevention_controller.js');

const { default: FileDropAreaController } = await import('../assets/controllers/file_drop_area_controller.js');
const { default: KeptPhotoController } = await import('../assets/controllers/kept_photo_controller.js');
const { default: PpmValidatorController } = await import('../assets/controllers/ppm_validator_controller.js');

// As assets/app.js does, before the controllers. No event here is the browser's own: the scenarios mark theirs (`byBrowser`)
const { installChosenPhotoKept } = await import('../assets/chosen_photo_kept.js');
installChosenPhotoKept((event) => event.byBrowser === true);

const application = Application.start(window.document.documentElement);
application.register('submit-prevention', SubmitPreventionController);
application.register('ppm-validator', PpmValidatorController);
application.register('file-drop-area', FileDropAreaController);
application.register('kept-photo', KeptPhotoController);

// The preview of a chosen photo: its name instead of its bytes, `readMs` later
globalThis.FileReader = class {
    readAsDataURL(file) {
        setTimeout(() => this.onload({ target: { result: 'data:image/jpeg,' + file.name } }), file.readMs ?? 0);
    }
};
globalThis.Image = class {
    set src(value) {
        this.address = value;
        setTimeout(() => this.onload?.(), 0);
    }

    get src() {
        return this.address;
    }
};

const wait = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));

async function settle(rounds = 6) {
    for (let i = 0; i < rounds; i++) {
        await wait(0);
    }
}

async function until(predicate, timeoutMs = 4000) {
    const startedAt = Date.now();

    while (!predicate()) {
        if (Date.now() - startedAt > timeoutMs) {
            throw new Error('Waited in vain');
        }

        await wait(10);
    }

    await settle();
}

// ---------------------------------------------------------------------------------------------------------- files

const photo = (bytes) => new File([new Uint8Array(bytes)], 'IMG_20261114_101500.jpg', { type: 'image/jpeg' });

// Says it has bytes, and the browser cannot read a single one
const unreadablePhoto = () => ({
    name: 'IMG_20261114_101500.jpg',
    type: 'image/jpeg',
    size: 2_345_678,
    slice: () => ({
        arrayBuffer: () => Promise.reject(Object.assign(new Error('The requested file IMG_20261114_101500.jpg could not be read'), { name: 'NotReadableError' })),
    }),
});

// A file of the phone: `state.whole` says what reading it to its end does - 'ok', 'refused' (the first byte alone is given: the
// file changed, or is stuck) or 'no-memory' (only parts can be read) - and `state.ms` how long that takes
function phoneFile(bytes, state) {
    const file = new File([new Uint8Array(bytes).fill(7)], 'IMG_20261114_101500.jpg', { type: 'image/jpeg', lastModified: 1_763_110_000_000 });
    const refused = () => Promise.reject(Object.assign(new Error('The requested file IMG_20261114_101500.jpg could not be read'), { name: 'NotReadableError' }));
    const read = file.arrayBuffer.bind(file);
    const slice = file.slice.bind(file);
    file.arrayBuffer = () => (state.whole === 'ok' ? wait(state.ms ?? 0).then(read) : refused());
    file.slice = (start, end) => (state.whole === 'refused' && end - start > 1 ? { arrayBuffer: refused } : slice(start, end));

    return file;
}

// What took the picked file's place: another object, which says the same about itself
const asCopy = (held, picked) => ({ another: held !== picked, name: held.name === picked.name, type: held.type, date: held.lastModified === picked.lastModified, size: held.size });

// A read that never answers (a photo still coming from the cloud)
const slowPhoto = () => ({
    name: 'IMG_20261114_101500.jpg',
    type: 'image/jpeg',
    size: 2_345_678,
    slice: () => ({ arrayBuffer: () => new Promise(() => {}) }),
});

// ----------------------------------------------------------------------------------------------------------- form

const FIELDS = ['finishedPuzzlesPhoto', 'puzzlePhoto'];

// `newPuzzle`: the new-puzzle section (with the box photo) is on show, as time_form_autocomplete_controller.js opens it;
// `ppm`: the pace check with a time it asks about (1000 pieces in a minute)
function buildForm({ uploads = true, newPuzzle = false, ppm = false, mode = null, onlyMe = false } = {}) {
    const form = window.document.createElement('form');
    form.setAttribute('action', '/en/puzzle-add');
    form.setAttribute('method', 'post');
    form.setAttribute('data-controller', ppm ? 'submit-prevention ppm-validator' : 'submit-prevention');

    if (ppm) {
        form.setAttribute('data-ppm-validator-active-puzzle-pieces-value', '1000');
    }

    if (onlyMe) {
        form.setAttribute('data-puzzle-for', 'me');
    }

    const values = {
        'saving-text': 'SAVING',
        'drop-file-text': 'DROP A FILE',
        'save-failed-text': 'NETWORK',
        'photo-unreadable-text': 'UNREADABLE',
        'photo-unreadable-required-text': 'UNREADABLE REQUIRED',
        'save-failed-photo-text': 'PHOTO',
        'save-failed-either-text': 'EITHER',
        'save-failed-photo-required-text': 'PHOTO REQUIRED',
        'save-failed-either-required-text': 'EITHER REQUIRED',
        'save-without-photo-text': 'WITHOUT',
        'save-failed-box-photo-text': 'BOX PHOTO',
        'save-failed-box-either-text': 'BOX EITHER',
        'save-failed-box-photo-required-text': 'BOX PHOTO REQUIRED',
        'save-failed-box-either-required-text': 'BOX EITHER REQUIRED',
        'save-without-box-photo-text': 'WITHOUT THE BOX',
        'try-again-text': 'TRY AGAIN',
        ...(uploads ? {
            'upload-url': '/en/photo-upload',
            'upload-csrf-token': 'csrf',
            'report-url': '/-/photo-upload-report',
            'retrying-text': 'RETRYING',
            'uploading-text': 'PHOTOS %percent%%',
            'upload-texts': JSON.stringify({ preparing: 'PREPARING', uploading: 'UPLOADING %percent%', uploading_slow: 'SLOW %percent%', retrying: 'RETRY', waiting: 'WAITING', done: 'DONE', with_form: 'WITH FORM' }),
        } : {}),
    };

    for (const [name, value] of Object.entries(values)) {
        form.setAttribute(`data-submit-prevention-${name}-value`, value);
    }

    form.innerHTML = FIELDS.map((field) => `
        <div data-field="${field}" class="${field === 'puzzlePhoto' && !newPuzzle ? 'd-none' : ''}">
            <div class="file-drop-area">
                <div class="file-drop-icon"><div class="file-drop-preview"><img alt=""></div></div>
                <span class="file-drop-message">an-earlier-photo.jpg</span>
                <input type="file" class="file-drop-input" name="puzzle_add_form[${field}]">
                <button type="button" class="file-drop-btn">Choose</button>
            </div>
        </div>`).join('') + `
        <input type="text" name="puzzle_add_form[comment]" value="typed by the player">
        ${mode !== null ? `<select class="d-none" name="puzzle_add_form[mode]">${['speed_puzzling', 'relax', 'collection'].map((value) => `<option value="${value}"${value === mode ? ' selected' : ''}>${value}</option>`).join('')}</select>` : ''}
        ${ppm ? `
        <input type="text" value="0" data-ppm-validator-target="timeHours">
        <input type="text" value="1" data-ppm-validator-target="timeMinutes">
        <input type="text" value="0" data-ppm-validator-target="timeSeconds">
        <div data-ppm-validator-target="modal">
            <div data-ppm-validator-target="warningMessage"></div>
            <button type="button" data-ppm-confirm data-action="click->ppm-validator#confirmSubmit">Yes, time is correct</button>
        </div>` : ''}
        <p data-submit-prevention-target="progress"></p>
        <button type="submit" data-submit-prevention-target="submit">Save</button>`;

    const inputs = {};

    for (const field of FIELDS) {
        const input = form.querySelector(`input[name="puzzle_add_form[${field}]"]`);
        let files = [];

        Object.defineProperty(input, 'files', { configurable: true, get: () => files, set: (value) => { files = [...value]; } });
        Object.defineProperty(input, 'value', {
            configurable: true,
            get: () => (files[0] ? 'C:\\fakepath\\' + files[0].name : ''),
            set: (value) => {
                if (value === '') {
                    files = [];
                }
            },
        });

        inputs[field] = {
            input,
            // `silently`: the file is in the form without the page having noticed (an old page, another path)
            // The browser empties the field by itself and says so
            empty() {
                files = [];
                input.dispatchEvent(new window.Event('change', { bubbles: true }));
            },
            // The button of the area opens the window of files
            look() {
                input.click();
            },
            // ... and it is left without a choice, or with one: the WebView of the Android app says both events, one after the other
            leave(chosen = []) {
                files = chosen;

                for (const name of ['input', 'change']) {
                    input.dispatchEvent(Object.assign(new window.Event(name, { bubbles: true }), { byBrowser: true }));
                }
            },
            pick(file, silently = false) {
                files = [file];

                if (!silently) {
                    input.dispatchEvent(new window.Event('change', { bubbles: true }));
                }
            },
        };
    }

    window.document.body.append(form);

    return { form, inputs };
}

const sent = [];

// Reached only by a submit the controllers let through: what the request would carry
window.document.addEventListener('submit', (event) => {
    const form = event.target;

    // Stopped by the pace check's dialog - not sent
    if (event.defaultPrevented) {
        return;
    }

    sent.push({
        files: Object.fromEntries(FIELDS.map((field) => {
            const input = form.querySelector(`input[name="puzzle_add_form[${field}]"]`);

            return [field, input.disabled || input.files.length === 0 ? null : input.files[0].size];
        })),
        tokens: Object.fromEntries([...form.querySelectorAll('input[type="hidden"]')].filter((hidden) => hidden.name.startsWith('photo_stash[') && hidden.value !== '').map((hidden) => [hidden.name, hidden.value])),
        // What the page says it took out while saving - the next page's flash (EmptyPhotoParts)
        dropped: Object.fromEntries([...form.querySelectorAll('input[type="hidden"]')].filter((hidden) => hidden.name.startsWith('photo_dropped[')).map((hidden) => [hidden.name, hidden.value])),
        comment: form.querySelector('input[name="puzzle_add_form[comment]"]').value,
    });
    event.preventDefault();
});

function look(form) {
    const text = (selector) => [...form.querySelectorAll(selector)].map((element) => element.textContent.trim());
    const alert = form.querySelector('[data-save-failed]');

    return {
        notes: Object.fromEntries(FIELDS.map((field) => [field, text(`[data-field="${field}"] [data-photo-unreadable]`)])),
        statuses: Object.fromEntries(FIELDS.map((field) => [field, text(`[data-field="${field}"] [data-photo-upload-status]`)])),
        areas: Object.fromEntries(FIELDS.map((field) => [field, form.querySelector(`[data-field="${field}"] .file-drop-message`).textContent])),
        previews: form.querySelectorAll('.file-drop-preview').length,
        alert: alert ? alert.querySelector('.notice-words').textContent : null,
        saveWithoutButton: alert ? (alert.querySelector('[data-save-without-photo]')?.textContent ?? null) : null,
        tryAgainButton: alert ? (alert.querySelector('[data-save-try-again]')?.textContent ?? null) : null,
        warning: form.querySelector('[data-ppm-validator-target="warningMessage"]')?.textContent ?? null,
        buttonDisabled: form.querySelector('button[type="submit"]').disabled,
        // What the button says and whether it works (assets/button_ring.js), the line above it, and what a screen reader heard
        button: form.querySelector('button[type="submit"]').textContent,
        working: form.querySelector('button[type="submit"]').hasAttribute('data-working'),
        progress: form.querySelector('[data-submit-prevention-target="progress"]').textContent,
        heard: window.document.getElementById('leaderboard-window-live')?.textContent ?? null,
        files: Object.fromEntries(FIELDS.map((field) => [field, form.querySelector(`input[name="puzzle_add_form[${field}]"]`).files.length])),
    };
}

// A tap on Save. A browser runs the promises that are ready before the tap's `submit` is over, and sends no form which is
// still being submitted: requestSubmit() does nothing then, without a word - jsdom would send it
const save = (form) => {
    form.requestSubmit = () => {};
    setTimeout(() => delete form.requestSubmit, 0);
    window.HTMLFormElement.prototype.requestSubmit.call(form);
};

// The drop area as the page has it, with the scripts that draw it. `picture`: of a result saved before; `kept`: a photo kept
// from a refused submit (photo_stash/); `finger`: with words of their own for a device without a mouse
function liveArea(form, { picture = false, kept = false, finger = false } = {}) {
    const area = form.querySelector('[data-field="finishedPuzzlesPhoto"] .file-drop-area');
    const shown = kept ? '<img alt="" data-kept-photo-target="preview" src="kept.jpg">' : (picture ? '<img alt="" src="stored.jpg">' : '') + '<i class="bi bi-cloud-arrow-up"></i>';
    area.querySelector('.file-drop-icon').innerHTML = shown;
    area.querySelector('.file-drop-message').textContent = kept ? 'kept.jpg' : 'FIRST WORDS';

    if (finger) {
        const message = area.querySelector('.file-drop-message');
        message.dataset.touchWords = 'FINGER WORDS';
        message.innerHTML = kept ? 'kept.jpg' : '<span class="drop-words-mouse">FIRST WORDS</span><span class="drop-words-touch">FINGER WORDS</span>';
    }

    if (kept) {
        area.querySelector('.file-drop-message').setAttribute('data-kept-photo-target', 'message');
        area.insertAdjacentHTML('beforeend', '<input type="hidden" name="photo_stash[finishedPuzzlesPhoto]" value="kept-token" data-kept-photo-target="token"><div data-kept-photo-target="note">KEPT</div>');
        area.setAttribute('data-kept-photo-drop-text-value', 'FIRST WORDS');
        area.setAttribute('data-controller', 'kept-photo');
    }

    area.parentElement.setAttribute('data-controller', 'file-drop-area');

    return () => ({
        pictures: [...area.querySelectorAll('.file-drop-icon img, .file-drop-preview img')].map((image) => image.getAttribute('src').replace('data:image/jpeg,', '')),
        cloud: area.querySelector('.bi-cloud-arrow-up') !== null,
        words: area.querySelector('.file-drop-message').textContent,
        ...(finger ? { spans: [...area.querySelectorAll('.file-drop-message > span')].map((span) => [span.className, span.textContent]) } : {}),
        tools: area.querySelectorAll('.file-drop-edit-btn').length,
        keptNote: area.querySelector('[data-kept-photo-target="note"]') !== null,
        status: look(form).statuses.finishedPuzzlesPhoto,
    });
}

const named = (name, readMs = 0) => Object.assign(new File([new Uint8Array(1000)], name, { type: 'image/jpeg' }), { readMs });

function answered(form, detail) {
    form.dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail }));
}

const lostAtOnce = () => ({ success: false, error: Object.assign(new TypeError('Failed to fetch'), {}) });
const saved = () => ({ success: true, fetchResponse: { statusCode: 200, redirected: true, isHTML: true } });

function facts(form, more = {}) {
    return { ...look(form), sent: [...sent], reports: [...world.reports], starts: [...world.starts], puts: world.puts, ...more };
}

// ------------------------------------------------------------------------------------------------------ scenarios

const startOk = { status: 200, body: { token: 'a'.repeat(32), url: 'https://store.test/tmp-uploads/x', headers: { 'Content-Type': 'image/jpeg' }, expiresAtMs: Date.now() + 900000 } };

const scenarios = {
    // The incident: the phone hands over a photo of 0 bytes
    async 'pick-empty'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(0));
        await settle();
        const afterPick = look(form);
        save(form);
        await settle();
        answered(form, saved());
        await settle();

        return facts(form, { afterPick });
    },

    // The box photo of a new puzzle is required: another wording, same handling
    async 'pick-empty-box'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.puzzlePhoto.pick(photo(0));
        await settle();

        return facts(form);
    },

    async 'pick-unreadable'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(unreadablePhoto());
        await settle();
        const afterPick = look(form);
        save(form);
        await settle();

        return facts(form, { afterPick });
    },

    // Nothing changes for a photo that can be read: uploaded in the background, sent as its token
    async 'pick-normal'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
        const afterPick = look(form);
        save(form);
        await settle();

        return facts(form, { afterPick });
    },

    // The phone's file changes after it was picked: what went up, and what goes with the form, is the copy read at the pick
    async 'picked-file-breaks-later'() {
        const seen = {};

        for (const kind of ['uploaded', 'in-form', 'without-uploads']) {
            world.startAnswer = kind === 'in-form' ? { status: 422, body: { error: 'too_large' } } : startOk;
            const state = { whole: 'ok' };
            const picked = phoneFile(1000, state);
            const { form, inputs } = buildForm({ uploads: kind !== 'without-uploads' });
            await settle();
            inputs.finishedPuzzlesPhoto.pick(picked);
            await until(() => (kind === 'without-uploads' ? inputs.finishedPuzzlesPhoto.input.files[0] !== picked : ['DONE', 'WITH FORM'].includes(look(form).statuses.finishedPuzzlesPhoto[0])));
            const held = inputs.finishedPuzzlesPhoto.input.files[0];
            state.whole = 'refused';
            picked.slice = () => ({ arrayBuffer: picked.arrayBuffer });
            const before = sent.length;
            save(form);
            await until(() => sent.length === before + 1);
            seen[kind] = { held: asCopy(held, picked), putIsTheCopy: kind === 'uploaded' ? world.put === held : null, notes: look(form).notes.finishedPuzzlesPhoto, sent: sent.at(-1) };
        }

        return { seen };
    },

    // The browser reads the photo and draws it, its shrunk copy comes out larger - and a request with the phone's file itself
    // is over at once, every time. With the copy in memory the upload and the save go through
    async 'reads-well-cannot-be-sent'() {
        const seen = {};
        globalThis.Image = class {
            naturalWidth = 1000;
            naturalHeight = 1000;
            set src(url) { setTimeout(() => this.onload(), 0); }
        };
        window.HTMLCanvasElement.prototype.getContext = () => ({ drawImage() {} });
        window.HTMLCanvasElement.prototype.toBlob = (give) => { seen.drawn = (seen.drawn ?? 0) + 1; give(new Blob([new Uint8Array(700_000)])); };

        for (const kind of ['uploaded', 'in-form', 'without-uploads']) {
            world.startAnswer = kind === 'in-form' ? { status: 422, body: { error: 'too_large' } } : startOk;
            world.puts = 0;
            const picked = phoneFile(600_000, { whole: 'ok' });
            world.unsendable = picked;
            const { form, inputs } = buildForm({ uploads: kind !== 'without-uploads', newPuzzle: true, mode: 'speed_puzzling' });
            form.setAttribute('data-submit-prevention-compress-images-value', 'true');
            await settle();
            inputs.puzzlePhoto.pick(picked);
            await until(() => (kind === 'without-uploads' ? inputs.puzzlePhoto.input.files[0] !== picked : ['DONE', 'WITH FORM'].includes(look(form).statuses.puzzlePhoto[0])));
            const before = sent.length;
            save(form);
            await until(() => sent.length === before + 1);
            const held = inputs.puzzlePhoto.input.files[0];
            answered(form, sent.at(-1).files.puzzlePhoto !== null && held === picked ? lostAtOnce() : { success: true });
            await settle();
            seen[kind] = { status: look(form).statuses.puzzlePhoto[0] ?? null, puts: world.puts, alert: look(form).alert, notes: look(form).notes.puzzlePhoto, held: asCopy(held, picked), sent: sent.at(-1) };
        }

        return { seen };
    },

    // The first byte can be read, the whole photo cannot: said at the pick, not after many saves that died
    async 'pick-stuck-after-the-first-byte'() {
        const { form, inputs } = buildForm({ newPuzzle: true });
        await settle();
        inputs.puzzlePhoto.pick(phoneFile(700_000, { whole: 'refused' }));
        await until(() => look(form).notes.puzzlePhoto.length > 0);

        return facts(form);
    },

    // Too little memory for the whole photo is no broken photo: it goes up as it was picked
    async 'pick-without-memory'() {
        const { form, inputs } = buildForm();
        const picked = phoneFile(1000, { whole: 'no-memory' });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(picked);
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');

        return facts(form, { putIsThePicked: world.put === picked });
    },

    // Save right after the pick of two photos still being read: it waits and says so, then both go once, as their copies
    async 'save-while-photos-are-read'() {
        const { form, inputs } = buildForm({ uploads: false });
        form.setAttribute('data-submit-prevention-upload-texts-value', JSON.stringify({ preparing: 'PREPARING' }));
        await settle();
        const picked = ['puzzlePhoto', 'finishedPuzzlesPhoto'].map((field) => {
            const file = phoneFile(1000, { whole: 'ok', ms: 400 });
            inputs[field].pick(file);

            return [field, file];
        });
        save(form);
        await settle();
        const atOnce = look(form);
        await wait(500);
        const waiting = look(form);
        await until(() => sent.length > 0);
        await wait(100);

        return facts(form, { atOnce, waiting, copies: picked.map(([field, file]) => asCopy(inputs[field].input.files[0], file)) });
    },

    // Older browsers empty the field when its window is opened again and cancelled
    async 'field-emptied'() {
        const { form, inputs } = buildForm();
        const area = liveArea(form);
        await settle();
        const seen = [area()];
        const { finishedPuzzlesPhoto: field } = inputs;
        field.pick(named('first.jpg'));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE' && area().tools === 1);
        seen.push(area());
        field.empty();
        await settle();
        seen.push(area());
        save(form);
        await settle();
        answered(form, lostAtOnce());
        field.pick(named('second.jpg'));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE' && area().tools === 1);
        seen.push(area());
        await until(() => sent.length === 2);

        return facts(form, { seen });
    },

    // The window of files opened again and left with Back: the photo stays, its one upload too, however often somebody looks
    async 'looked-and-left'() {
        const { form, inputs } = buildForm();
        const area = liveArea(form);
        await settle();
        const { finishedPuzzlesPhoto: field } = inputs;
        field.pick(named('first.jpg'));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE' && area().tools === 1);
        const held = field.input.files[0];
        const heard = [];
        form.addEventListener('input', (event) => heard.push(event.type));
        form.addEventListener('change', (event) => heard.push(event.type));
        const before = area();

        for (let i = 0; i < 2; i++) {
            field.look();
            field.leave();
            await settle();
        }

        const after = area();
        const theSame = field.input.files[0] === held;
        save(form);
        await settle();

        return facts(form, { before, after, theSame, heard });
    },

    // Opened again while the photo is still being read: its copy takes the place behind the open window, and is the one that stays
    async 'looked-while-the-photo-is-read'() {
        const { form, inputs } = buildForm();
        await settle();
        const { finishedPuzzlesPhoto: field } = inputs;
        const picked = phoneFile(1000, { whole: 'ok', ms: 30 });
        field.pick(picked);
        field.look();
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
        field.leave();
        await settle();
        const held = asCopy(field.input.files[0], picked);
        save(form);
        await settle();

        return facts(form, { held });
    },

    // What still wins over the photo of before: another choice, a script that took it out, a field whose window nobody opened -
    // and a form that is on its way
    async 'looked-and-decided'() {
        const seen = {};

        for (const kind of ['another', 'taken-out', 'unreadable', 'not-opened', 'other-field', 'sent', 'refuses-files']) {
            const { form, inputs } = buildForm({ newPuzzle: true });
            await settle();
            const { finishedPuzzlesPhoto: field } = inputs;
            field.pick(kind === 'unreadable' ? unreadablePhoto() : named('first.jpg'));

            if (kind !== 'unreadable') {
                await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
            }

            if (kind !== 'not-opened') {
                field.look();
            }

            if (kind === 'unreadable') {
                // Found out behind the open window
                await until(() => look(form).notes.finishedPuzzlesPhoto.length === 1);
            } else if (kind === 'taken-out') {
                field.empty();
            } else if (kind === 'other-field') {
                inputs.puzzlePhoto.look();
            } else if (kind === 'sent') {
                form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
            } else if (kind === 'refuses-files') {
                Object.defineProperty(field.input, 'files', { get: () => [], set: () => { throw new TypeError('read only'); } });
            }

            field.leave(kind === 'another' ? [named('second.jpg')] : []);
            await settle();
            seen[kind] = [field.input.files[0]?.name ?? null, look(form).statuses.finishedPuzzlesPhoto.length];
        }

        return { seen };
    },

    // A photo the phone could only lend, not read whole (no memory): put back, and gone by the time of Save
    async 'looked-and-the-file-is-gone'() {
        world.startAnswer = { status: 422, body: { error: 'too_large' } };
        const { form, inputs } = buildForm();
        await settle();
        const { finishedPuzzlesPhoto: field } = inputs;
        const state = { whole: 'no-memory' };
        const picked = phoneFile(1000, state);
        field.pick(picked);
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'WITH FORM');
        field.look();
        field.leave();
        await settle();
        const stays = field.input.files[0] === picked;
        picked.slice = () => ({ arrayBuffer: picked.arrayBuffer });
        save(form);
        await until(() => sent.length === 1);

        return facts(form, { stays });
    },

    // A browser that hands out another object for the same photo: heard like a photo just picked, so the form knows it
    async 'looked-and-got-another-object'() {
        const { form, inputs } = buildForm();
        await settle();
        const { finishedPuzzlesPhoto: field } = inputs;
        field.pick(named('first.jpg'));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
        world.givesAnother = true;
        field.look();
        field.leave();
        await until(() => world.puts === 2 && look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
        save(form);
        await settle();

        return facts(form);
    },

    // The photo is uploaded, the save dies, the field is emptied: the token of that save must not bring the photo along
    async 'field-emptied-after-a-save-that-died'() {
        const { form, inputs } = buildForm();
        const area = liveArea(form);
        await settle();
        inputs.finishedPuzzlesPhoto.pick(named('first.jpg'));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
        save(form);
        await settle();
        answered(form, lostAtOnce());
        await settle();
        inputs.finishedPuzzlesPhoto.empty();
        await settle();
        const seen = area();
        // The lost save is tried again by itself
        await until(() => sent.length === 2);

        return facts(form, { seen });
    },

    // The edit form shows the result's photo, which stays when no new one is sent
    async 'field-emptied-over-a-stored-picture'() {
        const { form, inputs } = buildForm();
        const area = liveArea(form, { picture: true });
        await settle();
        const seen = [area()];
        inputs.finishedPuzzlesPhoto.pick(named('first.jpg'));
        await until(() => area().tools === 1);
        seen.push(area());
        inputs.finishedPuzzlesPhoto.empty();
        await settle();
        seen.push(area());

        return facts(form, { seen });
    },

    // Another photo chosen over a kept one, then the field emptied: neither is sent, so neither is shown
    async 'field-emptied-over-a-kept-photo'() {
        const { form, inputs } = buildForm();
        const area = liveArea(form, { kept: true });
        await settle();
        const seen = [area()];
        inputs.finishedPuzzlesPhoto.pick(named('first.jpg'));
        await until(() => area().tools === 1);
        inputs.finishedPuzzlesPhoto.empty();
        await settle();
        seen.push(area());
        save(form);
        await settle();

        return facts(form, { seen });
    },

    // Two words stand in the area, one of them shows: a chosen photo takes both away, the emptied field has both again
    async 'field-emptied-with-words-for-a-finger'() {
        const seen = [];

        for (const kept of [false, true]) {
            const { form, inputs } = buildForm();
            const area = liveArea(form, { kept, finger: true });
            await settle();
            inputs.finishedPuzzlesPhoto.pick(named('first.jpg'));
            await until(() => area().tools === 1);
            seen.push([area().words, area().spans]);
            inputs.finishedPuzzlesPhoto.empty();
            await settle();
            seen.push(area().spans);
        }

        return { seen };
    },

    async 'second-photo-read-faster'() {
        const { form, inputs } = buildForm();
        const area = liveArea(form);
        await settle();
        inputs.finishedPuzzlesPhoto.pick(named('large.jpg', 60));
        inputs.finishedPuzzlesPhoto.pick(named('small.jpg'));
        await wait(120);

        return facts(form, { seen: area() });
    },

    // A device that does not answer the one-byte read in time is not judged: the upload starts as it always did
    async 'pick-slow-read'() {
        const { form, inputs } = buildForm();
        await settle();
        const startedAt = Date.now();
        inputs.finishedPuzzlesPhoto.pick(slowPhoto());
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');

        return facts(form, { tookMs: Date.now() - startedAt });
    },

    // The server's word: `empty` no longer means "send it with the form"
    async 'start-says-empty'() {
        world.startAnswer = { status: 422, body: { error: 'empty' } };
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000));
        await until(() => world.reports.some((report) => report.event === 'photo_dropped'));
        const afterPick = look(form);
        save(form);
        await settle();

        return facts(form, { afterPick });
    },

    // Every other refusal keeps the fallback: the photo goes with the form
    async 'start-says-too-large'() {
        world.startAnswer = { status: 422, body: { error: 'too_large' } };
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'WITH FORM');
        const afterPick = look(form);
        save(form);
        await until(() => sent.length === 1);

        return facts(form, { afterPick });
    },

    // The defence at Save: an empty photo the page never noticed - out, and the same tap saves
    async 'save-with-empty-photo-in-form'() {
        const { form, inputs } = buildForm({ uploads: false });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(0), true);
        save(form);
        await settle();

        return facts(form);
    },

    async 'save-with-unreadable-photo-in-form'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(unreadablePhoto(), true);
        inputs.puzzlePhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);

        return facts(form);
    },

    // The check cannot tell (the read hangs): the photo goes with the form, as before - after the check's own timeout
    async 'save-with-slow-read-in-form'() {
        const { form, inputs } = buildForm({ uploads: false });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(slowPhoto(), true);
        const startedAt = Date.now();
        save(form);
        await settle();
        const whileChecking = look(form);
        await until(() => sent.length === 1);

        return facts(form, { whileChecking, tookMs: Date.now() - startedAt });
    },

    // A save that dies at once with a photo inside the request may be the connection or the photo: both are said the
    // first time ("Try again" + "Save without the photo"), the photo is named when it happens again at once
    async 'save-dies-at-once-with-photo'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        const afterFirst = look(form);
        form.querySelector('[data-save-try-again]').click();
        await until(() => sent.length === 2);
        answered(form, lostAtOnce());
        await settle();
        const afterSecond = look(form);
        form.querySelector('[data-save-without-photo]').click();
        await settle();
        const afterWithout = look(form);
        answered(form, saved());
        await settle();

        return facts(form, { afterFirst, afterSecond, afterWithout });
    },

    // "Save without the photo" right after the first failure
    async 'save-without-after-first-failure'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        form.querySelector('[data-save-without-photo]').click();
        await settle();

        return facts(form);
    },

    // A failure in between (the form refused, then sent again) starts the count anew: not "the photo" at once
    async 'instant-failures-not-in-a-row'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        save(form);
        await until(() => sent.length === 2);
        answered(form, { success: false, fetchResponse: { statusCode: 422, redirected: false, isHTML: true } });
        await settle();
        save(form);
        await until(() => sent.length === 3);
        answered(form, lostAtOnce());
        await settle();

        return facts(form);
    },

    // A NEW puzzle needs its box photo: when that is the photo in the request, nothing can be left out
    async 'new-puzzle-box-photo-in-form'() {
        const { form, inputs } = buildForm({ newPuzzle: true });
        await settle();
        inputs.puzzlePhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        const afterFirst = look(form);
        form.querySelector('[data-save-try-again]').click();
        await until(() => sent.length === 2);
        answered(form, lostAtOnce());
        await settle();

        return facts(form, { afterFirst });
    },

    // ...unless the finished photo is on the server already and the mode takes it instead: then the box photo may go. Not in
    // a collection, which has no such rule - and "Only me" needs no photo at all
    async 'new-puzzle-box-photo-stuck'() {
        const seen = {};

        for (const [name, options] of Object.entries({ speed: { mode: 'speed_puzzling' }, relax: { mode: 'relax' }, collection: { mode: 'collection' }, onlyMe: { mode: 'collection', onlyMe: true } })) {
            const { form, inputs } = buildForm({ newPuzzle: true, ...options });
            await settle();

            if (name !== 'onlyMe') {
                inputs.finishedPuzzlesPhoto.pick(photo(2000));
                await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
            }

            inputs.puzzlePhoto.pick(photo(1000), true);
            sent.length = 0;
            save(form);
            await until(() => sent.length === 1);
            answered(form, lostAtOnce());
            await settle();
            const first = look(form);
            form.querySelector('[data-save-try-again]').click();
            await until(() => sent.length === 2);
            answered(form, lostAtOnce());
            await settle();
            const second = look(form);
            form.querySelector('[data-save-without-photo]')?.click();
            await settle();
            seen[name] = { first: [first.alert, first.tryAgainButton, first.saveWithoutButton], second: [second.alert, second.tryAgainButton, second.saveWithoutButton], sent: sent[2] ?? null };
        }

        return { seen };
    },

    // Both travel as files and only the box photo is still the phone's own: that is the one to leave out
    async 'new-puzzle-only-the-box-photo-is-the-phones'() {
        const { form, inputs } = buildForm({ newPuzzle: true, mode: 'speed_puzzling' });
        await settle();
        inputs.puzzlePhoto.pick(phoneFile(1000, { whole: 'no-memory' }), true);
        inputs.finishedPuzzlesPhoto.pick(photo(2000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        const afterFirst = look(form);
        form.querySelector('[data-save-without-photo]').click();
        await until(() => sent.length === 2);

        return facts(form, { afterFirst });
    },

    // The field gives back another object than the copy put into it: still in memory, not read again and no suspect
    async 'field-gives-another-object'() {
        world.givesAnother = true;
        world.startAnswer = { status: 422, body: { error: 'too_large' } };
        const { form, inputs } = buildForm({ newPuzzle: true, mode: 'speed_puzzling' });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(phoneFile(2000, { whole: 'ok' }));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'WITH FORM');
        inputs.puzzlePhoto.pick(phoneFile(1000, { whole: 'no-memory' }), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();

        return facts(form, { readAgain: world.readAgain });
    },

    // ...with a finished photo next to it: only that one goes, the box photo stays
    async 'new-puzzle-both-photos-in-form'() {
        const { form, inputs } = buildForm({ newPuzzle: true });
        await settle();
        inputs.puzzlePhoto.pick(photo(1000), true);
        inputs.finishedPuzzlesPhoto.pick(photo(2000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        const afterFirst = look(form);
        form.querySelector('[data-save-without-photo]').click();
        await until(() => sent.length === 2);

        return facts(form, { afterFirst });
    },

    // ...and with the finished photo as its only photo (it stands in for the box photo): nothing can be left out
    async 'new-puzzle-finished-photo-only'() {
        const { form, inputs } = buildForm({ newPuzzle: true });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();

        return facts(form);
    },

    // The box photo went up in the background, the finished photo travels in the form: that one may go
    async 'new-puzzle-box-photo-uploaded'() {
        const { form, inputs } = buildForm({ newPuzzle: true });
        await settle();
        inputs.puzzlePhoto.pick(photo(1000));
        await until(() => look(form).statuses.puzzlePhoto[0] === 'DONE');
        inputs.finishedPuzzlesPhoto.pick(photo(2000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        const afterFirst = look(form);
        form.querySelector('[data-save-without-photo]').click();
        await until(() => sent.length === 2);

        return facts(form, { afterFirst });
    },

    // Without background uploads (the kill switch) a picked photo is checked all the same
    async 'pick-empty-without-uploads'() {
        const { form, inputs } = buildForm({ uploads: false });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(0));
        await settle();
        const afterEmpty = look(form);
        inputs.finishedPuzzlesPhoto.pick(unreadablePhoto());
        await settle();
        const afterUnreadable = look(form);
        inputs.finishedPuzzlesPhoto.pick(photo(1000));
        await settle();
        const afterNormal = look(form);
        save(form);
        await until(() => sent.length === 1);

        return facts(form, { afterEmpty, afterUnreadable, afterNormal });
    },

    // Save tapped while the photo still uploads, then the start calls it empty: out, and the next page is told
    async 'start-says-empty-while-saving'() {
        world.startAnswer = { status: 422, body: { error: 'empty' } };
        world.startDelayMs = 150;
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000));
        await settle();
        save(form);
        await until(() => sent.length === 1);

        return facts(form);
    },

    // A marker is only for a photo that stays out: another photo picked for the field takes it away
    async 'photo-picked-again-after-save-without'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        answered(form, lostAtOnce());
        await settle();
        form.querySelector('[data-save-without-photo]').click();
        await until(() => sent.length === 2);
        // Refused by the server (in the browser the form would be rendered again) - the player picks another photo
        answered(form, { success: false, fetchResponse: { statusCode: 422, redirected: false, isHTML: true } });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(3000));
        await until(() => look(form).statuses.finishedPuzzlesPhoto[0] === 'DONE');
        save(form);
        await until(() => sent.length === 3);

        return facts(form);
    },

    // The pace check's dialog with a photo in the form: Save detours for the one-byte read before AND after "Yes, time
    // is correct" - the form must still be sent exactly once
    async 'ppm-confirm-with-photo-in-form'() {
        const { form, inputs } = buildForm({ ppm: true });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => look(form).warning !== '');
        const whileAsked = { ...look(form), sent: sent.length };
        form.querySelector('[data-ppm-confirm]').click();
        await until(() => sent.length >= 1);
        await wait(300);

        return facts(form, { whileAsked });
    },

    async 'ppm-confirm-without-photo'() {
        const { form } = buildForm({ ppm: true });
        await settle();
        save(form);
        await until(() => look(form).warning !== '');
        const whileAsked = { ...look(form), sent: sent.length };
        form.querySelector('[data-ppm-confirm]').click();
        await until(() => sent.length >= 1);
        await wait(300);

        return facts(form, { whileAsked });
    },

    async 'ppm-confirm-with-empty-photo-in-form'() {
        const { form, inputs } = buildForm({ ppm: true, uploads: false });
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(0), true);
        save(form);
        await until(() => look(form).warning !== '');
        form.querySelector('[data-ppm-confirm]').click();
        await until(() => sent.length >= 1);
        await wait(300);

        return facts(form);
    },

    // The same failure after a long wait is what the old message was written for
    async 'save-dies-slowly-with-photo'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        const realNow = Date.now;
        Date.now = () => realNow() + 45000;
        answered(form, lostAtOnce());
        Date.now = realNow;
        await settle();

        return facts(form);
    },

    async 'save-dies-after-seconds-with-photo'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        const realNow = Date.now;
        Date.now = () => realNow() + 4000;
        answered(form, lostAtOnce());
        Date.now = realNow;
        await settle();

        return facts(form);
    },

    async 'save-dies-offline-with-photo'() {
        const { form, inputs } = buildForm();
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000), true);
        save(form);
        await until(() => sent.length === 1);
        world.online = false;
        answered(form, lostAtOnce());
        await settle();

        return facts(form);
    },

    // No photo in the request: the automatic resend, as before
    async 'save-dies-without-photo'() {
        const { form } = buildForm();
        await settle();
        save(form);
        await settle();
        answered(form, lostAtOnce());
        await wait(450);
        const lostOnce = look(form);
        // It goes out once more by itself, and that is lost too
        await until(() => sent.length === 2);
        const again = look(form);
        answered(form, lostAtOnce());
        await settle();

        return facts(form, { lostOnce, again });
    },

    // Save tapped while the photo is on its way: the button keeps its word, the line above it counts
    async 'save-waits-for-the-photo'() {
        const { form, inputs } = buildForm();
        let put = null;
        world.onPut = (held) => {
            put = held;
        };
        await settle();
        inputs.finishedPuzzlesPhoto.pick(photo(1000));
        await until(() => put !== null);
        put.loaded(100, 1000);
        save(form);
        await wait(450);
        const waiting = look(form);
        put.loaded(600, 1000);
        await wait(450);
        const further = look(form);
        // A second tap while it waits
        save(form);
        await settle();
        put.there();
        await until(() => sent.length === 1);
        await wait(150);

        return facts(form, { waiting, further, sentWith: look(form) });
    },
};

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    world.online = true;
    world.reports = [];
    world.starts = [];
    world.puts = 0;
    world.startDelayMs = 0;
    world.startAnswer = startOk;
    world.onPut = null;
    world.unsendable = null;
    world.givesAnother = false;
    world.readAgain = 0;
    sent.length = 0;
    window.document.body.innerHTML = '';
    await settle();

    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: String(error?.stack ?? error) });
    }
}

process.stdout.write(JSON.stringify(answers));
// Timers of the forms left behind (the "still saving" note, a resend) must not keep the run alive
process.exit(0);
