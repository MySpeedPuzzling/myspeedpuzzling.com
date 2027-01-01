// Runs the real Stimulus controller of the photos of a copy (assets/controllers/copy_photos_controller.js, with the
// real @hotwired/stimulus) in jsdom for tests/CopyPhotosScriptTest.php: photos are picked, uploaded in the background,
// attached and swapped in by the server's stream - and the caption and the lightbox are used by keyboard.
// The scenarios' names come on stdin as a JSON list; one object of observed facts per scenario is printed.
//
// Faked: the background upload (assets/photo_upload.js - a PhotoUpload the scenario finishes or fails by hand), the
// shrinking / reading / probing of a photo (identity), fetch and XMLHttpRequest (recorded, answered when the scenario
// says) and @hotwired/turbo (`renderStreamMessage` puts replace streams in place on the next frame, like Turbo).
//
// By hand: echo '["many"]' | node tests/copy-photos-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const fakes = {
    '@hotwired/turbo': `export function renderStreamMessage(html) { globalThis.world.renderStreams(html); }`,
    'photo_upload.js': `
        export function photoType(file) { return file.type || ''; }
        export function reportPhotoUpload(url, payload) { globalThis.world.reports.push(payload); }
        export class PhotoUpload {
            constructor(file, options) {
                Object.assign(this, { file, options, state: 'uploading', token: null, loaded: 0, percent: 0, retryable: false, refusal: null, waitingUntil: null, resumed: [], aborted: false });
                globalThis.world.uploads.push(this);
            }
            finish(token) { this.state = 'done'; this.token = token; this.percent = 100; this.options.onChange(this); }
            fail(retryable, refusal = null) { this.state = 'failed'; this.retryable = retryable; this.refusal = refusal; this.options.onChange(this); }
            progress(percent) { this.percent = percent; this.loaded = percent; this.options.onChange(this); }
            resumeForSubmit(extra) { this.resumed.push(extra); this.state = 'uploading'; this.options.onChange(this); }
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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/my-data?tab=puzzles', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'HTMLInputElement', 'HTMLDetailsElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'File', 'Blob', 'URLSearchParams']) {
    globalThis[name] = window[name] ?? globalThis[name];
}

globalThis.window = window;
window.URL.createObjectURL = (file) => 'blob:' + file.name;
window.URL.revokeObjectURL = () => {};
globalThis.URL = window.URL;

// jsdom has no modal dialogs: showModal() / close() set `open` and say `close`, like a browser
const dialogProto = (window.HTMLDialogElement ?? window.HTMLElement).prototype;
dialogProto.showModal = function showModal() {
    this.setAttribute('open', '');
};
dialogProto.close = function close() {
    if (this.hasAttribute('open')) {
        this.removeAttribute('open');
        this.dispatchEvent(new window.Event('close'));
    }
};
Object.defineProperty(dialogProto, 'open', { configurable: true, get() { return this.hasAttribute('open'); } });

const world = {
    uploads: [],
    reports: [],
    calls: [],
    xhrs: [],
    escapesSeenByThePage: 0,
    renderStreams(html) {
        window.requestAnimationFrame(() => {
            const holder = document.createElement('div');
            holder.innerHTML = html;

            holder.querySelectorAll('turbo-stream').forEach((stream) => {
                const target = document.getElementById(stream.getAttribute('target'));

                if (target !== null) {
                    target.outerHTML = stream.querySelector('template').innerHTML;
                }
            });
        });
    },
};
globalThis.world = world;

const fields = (body) => {
    if (!(body instanceof window.FormData)) {
        return null;
    }

    const out = {};

    for (const [key, value] of body.entries()) {
        out[key] = typeof value === 'string' ? value : 'file:' + value.name;
    }

    return out;
};

globalThis.fetch = (url, init = {}) => new Promise((resolve, reject) => {
    world.calls.push({ url: String(url), method: init.method ?? 'GET', accept: init.headers?.Accept ?? null, body: fields(init.body), resolve, reject });
});

globalThis.XMLHttpRequest = class {
    constructor() {
        this.upload = {};
        this.headers = {};
        world.xhrs.push(this);
    }

    open(method, url) {
        Object.assign(this, { method, url });
    }

    setRequestHeader(name, value) {
        this.headers[name] = value;
    }

    send(body) {
        this.body = fields(body);
    }

    getResponseHeader() {
        return this.contentType;
    }

    respond(status, contentType, text) {
        Object.assign(this, { status, contentType, responseText: text });
        this.upload.onload?.();
        this.onload();
    }

    abort() {
        this.onabort?.();
    }
};

const { Application } = await import(stimulusUrl);
const { default: CopyPhotosController } = await import('../assets/controllers/copy_photos_controller.js');
const application = Application.start(window.document.documentElement);
application.register('copy-photos', CopyPhotosController);

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        world.escapesSeenByThePage++;
    }
});

const settle = (ms = 60) => new Promise((resolve) => setTimeout(resolve, ms));
const texts = { uploading: 'Uploading… %percent% %', uploading_many: 'Uploading %count%… %percent% %', added: 'Photo added.', failed: 'Upload failed', not_saved: 'Not saved', unreadable: 'Unreadable', not_image: 'Only photos', too_many_forms: { message: '{1}Only 1 more fits|[0,Inf[Only %count% more fit', locale: 'en' }, retry: 'Try again', dismiss: 'Remove', photo_of: '%number% of %count%', retrying: 'Retrying', waiting: 'Waiting' };

/** The part every change replaces - as templates/copy_photos/_photos.html.twig renders it */
const section = (item, count, { expireAt = Date.now() + 900_000, error = null, url = 'u' } = {}) => {
    const photos = Array.from({ length: count }, (_, i) => `
        <li class="copy-photo" data-copy-photos-target="photo" data-photo-id="p${i}">
            <div class="copy-photo-frame">
                <a class="copy-photo-open" href="https://store.test/${url}${i}.jpg?X-Amz-Signature=x" data-action="copy-photos#open" data-full-url="https://store.test/${url}${i}.jpg?X-Amz-Signature=x" data-caption="${i === 0 ? 'Box' : ''}" aria-label="Photo ${i + 1}"><img src="https://store.test/${url}${i}-thumb.jpg"></a>
                <button type="button" data-action="copy-photos#editCaption">Edit caption</button>
            </div>
            <form class="copy-photo-caption-form" data-copy-photos-target="captionForm" data-copy-photos-focus="caption">
                <input type="text" name="caption" value="${i === 0 ? 'Box' : ''}" data-action="keydown->copy-photos#captionKeydown">
                <button type="button" data-copy-photos-js-only hidden data-action="copy-photos#cancelCaption">×</button>
            </form>
        </li>`).join('');
    const add = count < 6 ? `<li class="copy-photo copy-photo-add" data-copy-photos-target="addTile"><form data-copy-photos-target="addForm"><label for="add-${item}">Add photo</label><input type="file" id="add-${item}" accept="image/*" required data-copy-photos-target="input" data-action="change->copy-photos#picked"></form></li>` : '';

    return `<section id="copy-photos-${item}" data-copy-photos-target="section" data-count="${count}" data-urls-expire-at="${expireAt}">
        ${error ? `<div data-testid="copy-photos-error">${error}</div>` : ''}
        <ul data-copy-photos-target="grid">${photos}${add}</ul></section>`;
};

const mount = (item, count, options = {}) => {
    const wrapper = document.createElement('div');
    wrapper.innerHTML = `<div data-controller="copy-photos" data-copy-photos-item-value="${item}" data-copy-photos-max-value="6"
        data-copy-photos-attach-url-value="/en/your-copy/${item}/photos/attach" data-copy-photos-upload-url-value="/en/your-copy/${item}/photos/upload"
        data-copy-photos-section-url-value="/en/your-copy/${item}/photos" data-copy-photos-csrf-token-value="csrf"
        data-copy-photos-start-url-value="/en/photo-upload" data-copy-photos-start-csrf-token-value="start-csrf" data-copy-photos-report-url-value="/-/photo-upload-report"
        data-copy-photos-texts-value='${JSON.stringify(texts)}'>
        ${section(item, count, options)}
        <p data-copy-photos-target="status"></p>
        <dialog data-copy-photos-target="lightbox">
            <span data-copy-photos-target="lightboxCount"></span>
            <button type="button" data-action="copy-photos#closeLightbox">Close</button>
            <img src="data:," data-copy-photos-target="lightboxImage">
            <figcaption data-copy-photos-target="lightboxCaption" hidden></figcaption>
            <button type="button" data-copy-photos-target="lightboxPrevious" data-action="copy-photos#previous">Previous</button>
            <button type="button" data-copy-photos-target="lightboxNext" data-action="copy-photos#next">Next</button>
        </dialog></div>`;
    const element = wrapper.firstElementChild;
    document.body.appendChild(element);

    return element;
};

const stream = (item, count, options) => `<turbo-stream action="replace" target="copy-photos-${item}"><template>${section(item, count, options)}</template></turbo-stream>`;
const answer = (call, html, status = 200) => call.resolve({ ok: status < 300, status, headers: { get: () => 'text/vnd.turbo-stream.html; charset=UTF-8' }, text: async () => html });

const pick = (item, names) => {
    const input = document.querySelector(`#copy-photos-${item} [data-copy-photos-target="input"]`);
    const files = names.map((name) => new window.File(['x'.repeat(10)], name, { type: name.endsWith('.txt') ? 'text/plain' : 'image/jpeg' }));
    Object.defineProperty(input, 'files', { configurable: true, value: files });
    input.dispatchEvent(new window.Event('change', { bubbles: true }));
};

const grid = (item) => document.querySelector(`#copy-photos-${item} [data-copy-photos-target="grid"]`);
const pending = (item) => [...grid(item).querySelectorAll('.copy-photo-pending')];
const addTileHidden = (item) => grid(item).querySelector('[data-copy-photos-target="addTile"]')?.hidden ?? null;
const said = (element) => element.querySelector('[data-copy-photos-target="status"]').textContent;
const focused = () => {
    const element = document.activeElement;

    return element === null || element === document.body ? null : (element.getAttribute('aria-label') || element.textContent.trim() || element.tagName);
};
const tile = (element) => ({ failed: element.classList.contains('is-failed'), text: element.querySelector('.copy-photo-pending-text').textContent, retry: !element.querySelector('.copy-photo-pending-retry').hidden, busy: element.getAttribute('aria-busy') });
const callsTo = (suffix) => world.calls.filter((call) => call.url.endsWith(suffix));
const reset = () => {
    world.uploads = [];
    world.calls = [];
    world.xhrs = [];
    world.reports = [];
};

// Whether the browser asks before the tab closes or loads anew
const tabAsks = () => {
    const event = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);

    return event.defaultPrevented;
};

const scenarios = {
    // Room for 1, 2 and 5 more, and one photo too many each time
    async placesLeft() {
        const said = [];

        for (const left of [1, 2, 5]) {
            reset();
            const element = mount(`left${left}`, 6 - left);
            await settle();
            pick(`left${left}`, Array.from({ length: left + 1 }, (_, index) => `${index}.jpg`));
            await settle();
            said.push(element.querySelector('[data-copy-photos-note]')?.textContent ?? null);
        }

        return said;
    },

    // Four photos there, five picked (one is no photo): two fit - two tiles, "Add photo" gone, the rest said
    async many() {
        reset();
        const element = mount('many', 4);
        await settle();
        const enhanced = { multiple: element.querySelector('input[type="file"]').multiple, required: element.querySelector('input[type="file"]').required, wrapper: element.classList.contains('is-enhanced') };
        pick('many', ['a.jpg', 'b.jpg', 'c.jpg', 'notes.txt', 'd.jpg']);
        await settle();

        return {
            enhanced,
            uploads: world.uploads.map((upload) => ({ name: upload.file.name, startUrl: upload.options.startUrl, csrf: upload.options.csrfToken, field: upload.options.field })),
            tiles: pending('many').length,
            addTileHidden: addTileHidden('many'),
            note: element.querySelector('[data-copy-photos-note]')?.textContent ?? null,
            said: said(element),
            ring: pending('many').map(tile),
        };
    },

    // Two uploads finish: attached one after the other; a section swapped in meanwhile keeps the running tiles
    async attachAndSwap() {
        reset();
        const element = mount('swap', 1);
        await settle();
        pick('swap', ['a.jpg', 'b.jpg']);
        await settle();
        world.uploads[0].progress(40);
        const progress = pending('swap')[0].querySelector('[role="progressbar"]').getAttribute('aria-valuenow');
        const tabWaits = [tabAsks()];
        world.uploads[0].finish('tok-a');
        world.uploads[1].finish('tok-b');
        await settle();
        const first = { calls: callsTo('/attach').length, body: callsTo('/attach')[0]?.body ?? null, accept: callsTo('/attach')[0]?.accept ?? null, saving: pending('swap').map(tile) };

        // Another change (a caption) brings a new section while both wait
        world.renderStreams(stream('swap', 1));
        await settle();
        const afterSwap = { tiles: pending('swap').length, photos: grid('swap').querySelectorAll('[data-copy-photos-target="photo"]').length };

        answer(callsTo('/attach')[0], stream('swap', 2));
        await settle();
        const second = { calls: callsTo('/attach').length, token: callsTo('/attach')[1]?.body?.photo_token ?? null, tiles: pending('swap').length };

        answer(callsTo('/attach')[1], stream('swap', 3));
        await settle();
        tabWaits.push(tabAsks());

        return { tabWaits, progress, first, afterSwap, second, end: { tiles: pending('swap').length, photos: grid('swap').querySelectorAll('[data-copy-photos-target="photo"]').length, said: said(element), addTileHidden: addTileHidden('swap') } };
    },

    // The tab closes: a photo that failed is asked about where its "Try again" stands, not on a later page
    async failedAndLeft() {
        reset();
        const element = mount('left', 0);
        await settle();
        pick('left', ['a.jpg']);
        await settle();
        world.uploads[0].fail(true);
        const beside = tabAsks();
        element.remove();

        return { beside, later: tabAsks() };
    },

    // An upload that gave up on the connection offers "Try again"; one that can not go up in the background goes as a
    // file; an attach that got no answer is sent again with the same token; a refused one is said by the section
    async failures() {
        reset();
        mount('fail', 0);
        await settle();
        pick('fail', ['a.jpg', 'b.jpg', 'empty.jpg']);
        await settle();
        const unreadable = { tiles: pending('fail').length, last: tile(pending('fail')[2]), reported: world.reports.map((report) => report.reason) };

        world.uploads[0].fail(true);
        const gaveUp = tile(pending('fail')[0]);
        pending('fail')[0].querySelector('.copy-photo-pending-retry').click();
        const retried = { resumed: world.uploads[0].resumed, tile: tile(pending('fail')[0]) };

        world.uploads[1].fail(false);
        await settle();
        const xhr = world.xhrs[0] ?? null;
        const asFile = xhr === null ? null : { url: xhr.url, accept: xhr.headers.Accept, body: xhr.body };
        xhr?.respond(200, 'text/vnd.turbo-stream.html; charset=UTF-8', stream('fail', 1));
        await settle();
        const afterFile = { tiles: pending('fail').length, photos: grid('fail').querySelectorAll('[data-copy-photos-target="photo"]').length };

        world.uploads[0].finish('tok-c');
        await settle();
        callsTo('/attach')[0].reject(new TypeError('Failed to fetch'));
        await settle();
        const notSaved = tile(pending('fail')[0]);
        pending('fail')[0].querySelector('.copy-photo-pending-retry').click();
        await settle();
        const again = { calls: callsTo('/attach').length, token: callsTo('/attach')[1]?.body?.photo_token ?? null };
        // Not stored on the server (503): the tile stays "Not saved" and the next try sends the same token again
        answer(callsTo('/attach')[1], stream('fail', 1, { error: 'Could not be saved right now.' }), 503);
        await settle();
        const unavailable = { tile: tile(pending('fail')[0]), error: grid('fail').closest('section').querySelector('[data-testid="copy-photos-error"]')?.textContent ?? null };
        pending('fail')[0].querySelector('.copy-photo-pending-retry').click();
        await settle();
        const third = callsTo('/attach')[2]?.body?.photo_token ?? null;
        answer(callsTo('/attach')[2], stream('fail', 1, { error: 'This puzzle has 6 photos already.' }), 422);
        await settle();

        // The unreadable tile is dismissed by hand - focus goes to "Add photo"
        pending('fail')[0]?.querySelector('.copy-photo-pending-dismiss').click();
        const afterDismiss = document.activeElement?.getAttribute('data-copy-photos-target') ?? null;

        return { unreadable, gaveUp, retried, asFile, afterFile, notSaved, again, unavailable, third, afterDismiss, end: { tiles: pending('fail').length, error: grid('fail').closest('section').querySelector('[data-testid="copy-photos-error"]')?.textContent ?? null } };
    },

    // The sheet is closed while a photo uploads and opened again: its tile is there again, and it is still attached
    async closeAndReopen() {
        reset();
        const first = mount('reopen', 0);
        await settle();
        pick('reopen', ['a.jpg']);
        await settle();
        first.remove();
        await settle();
        const second = mount('reopen', 0);
        await settle();
        const reopened = { tiles: pending('reopen').length, addTileHidden: addTileHidden('reopen') };
        world.uploads[0].finish('tok-r');
        await settle();
        const attached = callsTo('/attach').map((call) => call.body.photo_token);
        answer(callsTo('/attach')[0], stream('reopen', 1));
        await settle();

        return { reopened, attached, end: { tiles: pending('reopen').length, said: said(second) } };
    },

    // Keyboard: Esc closes a caption / the lightbox and never reaches the page (the sheet's modal); arrows
    // walk the photos; focus comes back to the photo
    async keyboard() {
        reset();
        world.escapesSeenByThePage = 0;
        const element = mount('keys', 2);
        await settle();
        element.querySelector('[data-action="copy-photos#editCaption"]').click();
        const form = element.querySelector('[data-copy-photos-target="captionForm"]');
        const input = form.querySelector('input');
        const editing = { editing: form.classList.contains('is-editing'), focused: document.activeElement === input };
        input.value = 'Changed';
        input.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        const cancelled = { editing: form.classList.contains('is-editing'), value: input.value, focused: focused() };

        const link = element.querySelector('.copy-photo-open');
        link.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
        await settle();
        const dialog = element.querySelector('dialog');
        const image = element.querySelector('[data-copy-photos-target="lightboxImage"]');
        const opened = { open: dialog.open, src: image.getAttribute('src'), count: element.querySelector('[data-copy-photos-target="lightboxCount"]').textContent, caption: element.querySelector('figcaption').textContent, previousHidden: element.querySelector('[data-copy-photos-target="lightboxPrevious"]').hidden };
        dialog.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
        const next = { src: image.getAttribute('src'), count: element.querySelector('[data-copy-photos-target="lightboxCount"]').textContent, nextHidden: element.querySelector('[data-copy-photos-target="lightboxNext"]').hidden, captionHidden: element.querySelector('figcaption').hidden };
        dialog.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        element.querySelector('[data-action="copy-photos#closeLightbox"]').click();

        return { editing, cancelled, opened, next, closed: { open: dialog.open, focused: focused() }, escapesSeenByThePage: world.escapesSeenByThePage };
    },

    // Touch: a swipe left / right walks the photos (nothing past the ends), a swipe down closes; a pinch (two fingers),
    // a short or mostly vertical move and a mouse drag are nothing; the click a swipe ends with does not close it
    async swipe() {
        reset();
        const element = mount('swipe', 3);
        await settle();
        const dialog = element.querySelector('dialog');
        const count = () => element.querySelector('[data-copy-photos-target="lightboxCount"]').textContent;
        const pointer = (type, id, x, y, pointerType = 'touch') => {
            const event = new (window.PointerEvent || window.MouseEvent)(type, { bubbles: true, cancelable: true, clientX: x, clientY: y });
            Object.defineProperty(event, 'pointerId', { value: id });
            Object.defineProperty(event, 'pointerType', { value: pointerType });
            dialog.dispatchEvent(event);
        };
        const drag = (fromX, fromY, toX, toY, pointerType = 'touch') => {
            pointer('pointerdown', 1, fromX, fromY, pointerType);
            pointer('pointerup', 1, toX, toY, pointerType);
        };

        element.querySelector('.copy-photo-open').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
        await settle();
        const seen = [count()];
        drag(300, 400, 120, 410);
        seen.push(count());
        // The click the swipe ended with lands on the backdrop: the lightbox stays
        dialog.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
        const openAfterItsClick = dialog.open;
        drag(300, 400, 120, 420);
        seen.push(count());
        drag(300, 400, 120, 400);
        seen.push(count());
        drag(120, 400, 300, 400);
        seen.push(count());
        drag(300, 400, 270, 400);
        seen.push(count());
        drag(300, 400, 120, 400, 'mouse');
        seen.push(count());
        pointer('pointerdown', 1, 300, 400);
        pointer('pointerdown', 2, 340, 400);
        pointer('pointerup', 2, 500, 400);
        pointer('pointerup', 1, 100, 400);
        seen.push(count());
        drag(200, 300, 210, 340);
        const openAfterShortDown = dialog.open;
        drag(200, 300, 210, 450);

        return { seen, openAfterItsClick, openAfterShortDown, closed: dialog.open === false };
    },

    // The URLs are about to expire: the section is read again before the full photo opens - with the new URL
    async staleUrls() {
        reset();
        const element = mount('stale', 1, { expireAt: Date.now() + 60_000 });
        await settle();
        element.querySelector('.copy-photo-open').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
        await settle();
        const asked = callsTo('/en/your-copy/stale/photos').map((call) => ({ method: call.method, accept: call.accept }));
        answer(callsTo('/en/your-copy/stale/photos')[0], stream('stale', 1, { url: 'fresh' }));
        await settle(150);

        return { asked, open: element.querySelector('dialog').open, src: element.querySelector('[data-copy-photos-target="lightboxImage"]').getAttribute('src') };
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
