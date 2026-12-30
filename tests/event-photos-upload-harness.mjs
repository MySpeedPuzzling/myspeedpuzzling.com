// Runs the real Stimulus controller of an event's Official upload (assets/controllers/event_photos_upload_controller.js,
// with the real @hotwired/stimulus) in jsdom for tests/EventPhotosUploadScriptTest.php: many photos picked at once,
// uploaded three at a time, each attached the moment it is up; failures, Retry, a stopped queue and the leave warning.
// The scenarios' names come on stdin as a JSON list; one object of observed facts per scenario is printed.
//
// Faked: the background upload (assets/photo_upload.js - a PhotoUpload the scenario finishes or fails by hand), the
// shrinking / reading / probing of a photo (identity), fetch (recorded, answered when the scenario says) and
// @hotwired/turbo (`visit` recorded).
//
// By hand: echo '["queue"]' | node tests/event-photos-upload-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const fakes = {
    '@hotwired/turbo': `export function visit(url, options) {
        globalThis.world.visits.push({ url, action: options?.action ?? null });
        const asked = new window.CustomEvent('turbo:before-visit', { cancelable: true, detail: { url } });
        document.dispatchEvent(asked);
        globalThis.world.stopped += asked.defaultPrevented ? 1 : 0;
    }`,
    'photo_upload.js': `
        export function photoType(file) { return file.type || ''; }
        export function reportPhotoUpload(url, payload) { globalThis.world.reports.push(payload); }
        export class PhotoUpload {
            constructor(file, options) {
                Object.assign(this, { file, options, state: 'uploading', token: null, percent: 0, retryable: false, refusal: null, aborted: false });
                globalThis.world.uploads.push(this);
            }
            finish(token) { this.state = 'done'; this.token = token; this.percent = 100; this.options.onChange(this); }
            fail(retryable, refusal = null) { this.state = 'failed'; this.retryable = retryable; this.refusal = refusal; this.options.onChange(this); }
            progress(percent) { this.percent = percent; this.options.onChange(this); }
            abort() { this.aborted = true; }
        }`,
    'image_compression.js': `
        export function shouldCompress() { return false; }
        export async function compressedOrOriginal(file) { return file; }`,
    'photo_metadata.js': `export async function readPhotoMetadata() { return null; }`,
    'photo_readability.js': `export async function probePhoto(file) { return { unreadable: file.name.startsWith('empty') ? 'empty' : null, error: null }; }`,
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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/events/wjpc-2024/photos?view=official', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'File', 'Blob', 'AbortController', 'AbortSignal']) {
    globalThis[name] = window[name] ?? globalThis[name];
}

globalThis.window = window;
window.URL.createObjectURL = (file) => 'blob:' + file.name;
window.URL.revokeObjectURL = () => {};
globalThis.URL = window.URL;

const world = { uploads: [], reports: [], calls: [], visits: [], stopped: 0, confirms: [], confirmAnswer: false };
globalThis.world = world;
window.confirm = (text) => {
    world.confirms.push(text);

    return world.confirmAnswer;
};

const fields = (body) => {
    const out = {};

    for (const [key, value] of body.entries()) {
        out[key] = typeof value === 'string' ? value : 'file:' + value.name;
    }

    return out;
};

globalThis.fetch = (url, init = {}) => new Promise((resolve, reject) => {
    world.calls.push({ url: String(url), method: init.method ?? 'GET', headers: init.headers ?? {}, body: fields(init.body), resolve, reject });
});

const { Application } = await import(stimulusUrl);
const { default: UploadController } = await import('../assets/controllers/event_photos_upload_controller.js');
const application = Application.start(window.document.documentElement);
application.register('event-photos-upload', UploadController);

const settle = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
const texts = {
    waiting: 'Waiting', uploading: 'Uploading', progress_one: 'Uploading %percent% %', added: 'Added', failed: 'Not uploaded',
    summary: '%done% of %total% uploaded', summary_failed: '%done% of %total% uploaded, %failed% failed',
    error_unreadable: 'Not a photo', error_upload: 'Upload failed', error_not_saved: 'Not saved', error_gone: 'Expired',
    error_limit: 'The event is full', stopped_limit: 'The event is full.', leave: 'Leave the page? Still uploading.', leave_stay: 'Stay here', leave_go: 'Leave',
};

const mount = (rightsConfirmed = false) => {
    document.body.innerHTML = `<div data-controller="event-photos-upload"
        data-event-photos-upload-attach-url-value="/en/event-photos/e1/attach" data-event-photos-upload-token-value="page-csrf"
        data-event-photos-upload-start-url-value="/en/photo-upload" data-event-photos-upload-start-csrf-token-value="start-csrf"
        data-event-photos-upload-report-url-value="/-/photo-upload-report" data-event-photos-upload-rights-confirmed-value="${rightsConfirmed}"
        data-event-photos-upload-texts-value='${JSON.stringify(texts)}'>
        ${rightsConfirmed ? '' : '<input type="checkbox" data-event-photos-upload-target="rights" data-action="change->event-photos-upload#rightsChanged"><p data-event-photos-upload-target="rightsError" hidden>Tick it</p>'}
        <label data-event-photos-upload-target="dropzone"><input type="file" multiple data-event-photos-upload-target="input" data-action="change->event-photos-upload#pick"></label>
        <p data-event-photos-upload-target="summary" hidden></p>
        <button type="button" data-event-photos-upload-target="retry" data-action="event-photos-upload#retry" hidden>Retry</button>
        <a data-event-photos-upload-target="show" hidden>Show</a>
        <ul data-event-photos-upload-target="queue"></ul></div>`;

    return document.body.firstElementChild;
};

const pick = (element, names) => {
    const input = element.querySelector('input[type="file"]');
    const files = names.map((name) => new window.File(['x'.repeat(10)], name, { type: name.endsWith('.txt') ? 'text/plain' : 'image/jpeg' }));
    Object.defineProperty(input, 'files', { configurable: true, value: files });
    input.dispatchEvent(new window.Event('change', { bubbles: true }));
};

const attaches = () => world.calls.filter((call) => call.url === '/en/event-photos/e1/attach');
const answer = (call, status, json = {}) => call.resolve({ ok: status < 300, status, json: async () => json });
const tiles = (element) => [...element.querySelectorAll('[data-event-photos-upload-entry]')].map((tile) => ({ state: tile.getAttribute('data-state'), text: tile.querySelector('.ep-upload-state').textContent }));
const summary = (element) => {
    const line = element.querySelector('[data-event-photos-upload-target="summary"]');

    return line.hidden ? null : line.textContent;
};
const shown = (element, target) => !element.querySelector(`[data-event-photos-upload-target="${target}"]`).hidden;
// Tokens the server holds for this player: uploaded, not attached yet (the attach lets them go)
const tokensHeld = () => world.uploads.filter((upload) => upload.state === 'done').length - attaches().filter((call) => call.answered).length;
const reset = () => {
    world.uploads = [];
    world.reports = [];
    world.calls = [];
    world.visits = [];
    world.stopped = 0;
    world.confirms = [];
};

// A link: Turbo tells of the visit before it goes
const clickLink = (url = 'https://example.test/en/next') => {
    const visit = new window.CustomEvent('turbo:before-visit', { cancelable: true, detail: { url } });
    document.dispatchEvent(visit);

    return visit;
};
const unloadPrevented = () => {
    const unload = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(unload);

    return unload.defaultPrevented;
};
// The site's own question as templates/_question.html.twig prints it
const withQuestion = () => {
    document.body.insertAdjacentHTML('beforeend', `<dialog id="question"><h2 data-question-title></h2><p data-question-text></p><p data-question-failed hidden></p>
        <button type="button" class="btn btn-outline-secondary question-no" data-question-no="Cancel" data-question-close="Close">Cancel</button><button type="button" class="btn btn-primary question-yes" data-question-yes></button></dialog>`);
    const box = document.getElementById('question');
    box.showModal = () => box.setAttribute('open', '');
    box.close = () => { box.removeAttribute('open'); box.dispatchEvent(new window.Event('close')); };

    return box;
};

const scenarios = {
    // A link while photos go up, on the website: the visit waits for the site's own question. "Stay here" leaves everything as it
    // is, "Leave" goes on and nothing asks a second time
    async leaving() {
        reset();
        mount(true);
        const box = withQuestion();
        await settle();
        pick(document.body.firstElementChild, ['a.jpg']);
        await settle();

        const first = { prevented: clickLink().defaultPrevented };
        await settle(400);
        const words = [...box.querySelectorAll('h2, p:not([data-question-failed]), button')].map((part) => part.textContent);
        const looks = [...box.querySelectorAll('button')].map((button) => button.className);
        box.querySelector('[data-question-yes]').click();
        await settle();
        const stayed = { ...first, open: box.hasAttribute('open'), visits: world.visits.length, uploading: world.uploads[0].state, browserAsks: unloadPrevented() };

        // Escape stays too
        clickLink();
        await settle(400);
        box.dispatchEvent(new window.Event('cancel', { cancelable: true }));
        await settle();
        stayed.afterEscape = { open: box.hasAttribute('open'), visits: world.visits.length };

        clickLink();
        await settle(400);
        box.querySelector('[data-question-no]').click();
        await settle();

        return { words, looks, stayed, left: { visits: world.visits, stopped: world.stopped, browserAsks: unloadPrevented() }, confirms: world.confirms.length };
    },

    // In the apps the system's box asks and the next page is a screen above this one, which goes on uploading: it asks again
    async leavingInTheApp() {
        reset();
        window.isNativeApp = true;
        const element = mount(true);
        withQuestion();
        await settle();
        pick(element, ['a.jpg']);
        await settle();
        world.confirmAnswer = true;
        clickLink();
        await settle();
        const left = { visits: world.visits.length, stopped: world.stopped, confirms: [...world.confirms] };
        world.confirmAnswer = false;
        clickLink();
        await settle();
        window.isNativeApp = false;

        return { left, again: { visits: world.visits.length, confirms: world.confirms.length } };
    },

    // The last photo is up while the question is open: nothing left to ask, so it closes and the tapped page opens
    async upWhileAsked() {
        reset();
        const element = mount(true);
        const box = withQuestion();
        await settle();
        pick(element, ['a.jpg', 'b.jpg']);
        await settle();
        clickLink();
        await settle();
        world.uploads[0].finish('tok-a');
        await settle();
        answer(attaches()[0], 201);
        await settle();
        const oneLeft = { open: box.hasAttribute('open'), visits: world.visits.length };
        world.uploads[1].finish('tok-b');
        await settle();
        answer(attaches()[1], 201);
        await settle();

        return { oneLeft, end: { open: box.hasAttribute('open'), visits: world.visits, stopped: world.stopped } };
    },

    // The same, but the last one failed: it closes and the page stays, with what failed and Retry
    async failedWhileAsked() {
        reset();
        const element = mount(true);
        const box = withQuestion();
        await settle();
        pick(element, ['a.jpg']);
        await settle();
        clickLink();
        await settle();
        world.uploads[0].fail(true);
        await settle();
        const failed = { open: box.hasAttribute('open'), visits: world.visits.length, summary: summary(element), retry: shown(element, 'retry') };

        // Nothing goes up now: the next link is not asked about
        return { failed, nextLinkStopped: clickLink().defaultPrevented };
    },

    // The last photo is up after "Leave", before the chosen page is there: nothing takes that page's place
    async upAfterLeave() {
        const facts = {};

        for (const app of [false, true]) {
            reset();
            window.isNativeApp = app;
            const element = mount(true);
            const box = withQuestion();
            await settle();
            pick(element, ['a.jpg']);
            await settle();
            world.confirmAnswer = true;
            clickLink();
            await settle(400);

            if (!app) {
                box.querySelector('[data-question-no]').click();
            }

            await settle();
            world.uploads[0].finish('tok-a');
            await settle();
            answer(attaches()[0], 201);
            await settle();
            facts[app ? 'app' : 'web'] = { visits: world.visits.map((visit) => visit.url), summary: summary(element), show: shown(element, 'show') };
            world.confirmAnswer = false;
        }

        window.isNativeApp = false;

        return facts;
    },

    // Seven photos (one no photo): nothing before the rights; three at a time; a place is free only once its attach is
    // answered; never more than three tokens held; all added = the page is read again in place
    async queue() {
        reset();
        const element = mount(false);
        await settle();

        pick(element, ['a.jpg', 'b.jpg']);
        await settle();
        const beforeRights = { uploads: world.uploads.length, tiles: tiles(element).length, rightsError: shown(element, 'rightsError') };

        const rights = element.querySelector('[data-event-photos-upload-target="rights"]');
        rights.checked = true;
        rights.dispatchEvent(new window.Event('change', { bubbles: true }));
        pick(element, ['a.jpg', 'b.jpg', 'c.jpg', 'notes.txt', 'd.jpg', 'e.jpg', 'f.jpg']);
        await settle();
        const started = { uploads: world.uploads.length, field: world.uploads[0].options.field, startUrl: world.uploads[0].options.startUrl, tiles: tiles(element).length, waiting: tiles(element).filter((tile) => tile.state === 'waiting').length };

        let maxHeld = 0;
        world.uploads[0].finish('tok-a');
        world.uploads[1].finish('tok-b');
        await settle();
        maxHeld = Math.max(maxHeld, tokensHeld());
        const whileAttaching = { uploads: world.uploads.length, attaches: attaches().length, first: { body: attaches()[0].body, csrf: attaches()[0].headers['X-CSRF-Token'] } };

        // One attach answered: its place goes to the next photo
        answer(attaches()[0], 201, { photoId: 'p1' });
        attaches()[0].answered = true;
        await settle();
        const afterFirst = { uploads: world.uploads.length, busyLeave: null };

        // Leaving while it runs asks first
        const unload = new window.Event('beforeunload', { cancelable: true });
        window.dispatchEvent(unload);
        world.confirmAnswer = false;
        const visit = clickLink();
        await settle();
        afterFirst.busyLeave = { unloadPrevented: unload.defaultPrevented, visitPrevented: visit.defaultPrevented, asked: world.confirms.length, visits: world.visits.length };

        // Everything else goes up and is attached
        let guard = 0;
        while (guard++ < 40) {
            const running = world.uploads.find((upload) => upload.state === 'uploading');
            const open = attaches().find((call) => !call.answered);

            if (open) {
                answer(open, 201, { photoId: 'p' + guard });
                open.answered = true;
            } else if (running) {
                running.finish('tok-' + guard);
            } else {
                break;
            }

            await settle();
            maxHeld = Math.max(maxHeld, tokensHeld());
        }

        const done = new window.Event('beforeunload', { cancelable: true });
        window.dispatchEvent(done);

        return {
            beforeRights,
            started,
            whileAttaching,
            afterFirst,
            maxHeld,
            uploads: world.uploads.length,
            attached: attaches().length,
            summary: summary(element),
            visits: world.visits,
            leaveAfter: done.defaultPrevented,
        };
    },

    // An attach not saved → Retry sends the same token again; an upload that gave up → Retry uploads the photo anew; a
    // photo the phone cannot read is said at once and never retried
    async failures() {
        reset();
        const element = mount(true);
        await settle();
        pick(element, ['a.jpg', 'b.jpg', 'empty.jpg']);
        await settle();

        world.uploads[0].finish('tok-a');
        world.uploads[1].fail(true);
        await settle();
        answer(attaches()[0], 503, { error: 'not_saved' });
        await settle();

        const afterFailures = { tiles: tiles(element), summary: summary(element), retry: shown(element, 'retry'), visits: world.visits.length };

        element.querySelector('[data-event-photos-upload-target="retry"]').click();
        await settle();
        const retried = { attaches: attaches().map((call) => call.body.photo_token), uploads: world.uploads.length };

        answer(attaches()[1], 201, { photoId: 'p1' });
        world.uploads[2].finish('tok-b2');
        await settle();
        answer(attaches()[2], 201, { photoId: 'p2' });
        await settle();

        return { afterFailures, retried, end: { tiles: tiles(element), summary: summary(element), retry: shown(element, 'retry'), show: shown(element, 'show'), visits: world.visits } };
    },

    // The attach was stored, but its answer never came (the connection dropped): Retry sends the same token with the
    // same photo id, the server answers "added" (AddEventPhotoHandler) - one upload, one photo
    async lostAnswer() {
        reset();
        const element = mount(true);
        await settle();
        pick(element, ['a.jpg']);
        await settle();
        world.uploads[0].finish('tok-a');
        await settle();
        attaches()[0].reject(new Error('connection reset'));
        await settle();
        const afterLost = { tiles: tiles(element), retry: shown(element, 'retry') };

        element.querySelector('[data-event-photos-upload-target="retry"]').click();
        await settle();
        answer(attaches()[1], 201, { photoId: attaches()[1].body.photo_id });
        await settle();

        return {
            afterLost,
            bodies: attaches().map((call) => call.body),
            uploads: world.uploads.length,
            tiles: tiles(element),
            summary: summary(element),
            visits: world.visits.length,
        };
    },

    // The upload expired before its attach: Retry uploads the photo anew - and attaches it with the same photo id, so a
    // photo is never two even when an answer got lost on the way
    async goneReupload() {
        reset();
        const element = mount(true);
        await settle();
        pick(element, ['a.jpg', 'b.jpg']);
        await settle();
        world.uploads[0].finish('tok-a');
        world.uploads[1].finish('tok-b');
        await settle();
        answer(attaches()[0], 422, { error: 'gone' });
        answer(attaches()[1], 201, { photoId: attaches()[1].body.photo_id });
        await settle();

        element.querySelector('[data-event-photos-upload-target="retry"]').click();
        await settle();
        world.uploads[2].finish('tok-a2');
        await settle();

        return { uploads: world.uploads.length, bodies: attaches().map((call) => call.body) };
    },

    // The server refuses to start a photo that is too large: said, never retried; storage down: Retry offered
    async refused() {
        reset();
        const element = mount(true);
        await settle();
        pick(element, ['big.jpg', 'later.jpg']);
        await settle();
        world.uploads[0].fail(false, 'too_large');
        world.uploads[1].fail(false, 'storage');
        await settle();

        return { tiles: tiles(element), retry: shown(element, 'retry') };
    },

    // The event is full: the queue stops, what waited is set aside for Retry, nothing more starts
    async stopped() {
        reset();
        const element = mount(true);
        await settle();
        pick(element, ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg', 'e.jpg']);
        await settle();
        world.uploads[0].finish('tok-a');
        await settle();
        answer(attaches()[0], 422, { error: 'limit' });
        await settle();

        const stopped = { uploads: world.uploads.length, tiles: tiles(element) };
        world.uploads[1].finish('tok-b');
        await settle();

        return { stopped, afterRunning: { attaches: attaches().length, uploads: world.uploads.length, summary: summary(element) } };
    },
};

let input = '';

for await (const chunk of process.stdin) {
    input += chunk;
}

const results = [];

for (const name of JSON.parse(input)) {
    try {
        results.push(await scenarios[name]());
    } catch (crash) {
        results.push({ crashed: String(crash?.stack ?? crash) });
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
