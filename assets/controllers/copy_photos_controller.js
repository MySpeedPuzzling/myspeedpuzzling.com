import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { compressedOrOriginal, shouldCompress } from '../image_compression.js';
import { PhotoUpload, photoType, reportPhotoUpload } from '../photo_upload.js';
import { readPhotoMetadata } from '../photo_metadata.js';
import { probePhoto } from '../photo_readability.js';

/**
 * Photos of the player's own copy (templates/copy_photos/_section.html.twig,
 * docs/features/collections/home-collection/README.md "Photos of your copy").
 *
 * Without this script every action is a plain form (POST → 303 back). With it:
 *
 * - **Adding**: several photos at once (up to the places left), each shrunk like every photo of the site
 *   (assets/image_compression.js - what its EXIF said read first, assets/photo_metadata.js) and uploaded in the
 *   background straight to object storage (assets/photo_upload.js - retries, stall watchdog), a tile with a progress
 *   bar for each. Once up, its token is POSTed to the attach route; the answer is a Turbo Stream that replaces the
 *   section (#copy-photos-<item>). Attaches go one after the other. Whatever cannot be uploaded in the background (the
 *   kill switch DIRECT_PHOTO_UPLOADS, a refused start, a store this browser cannot reach) is sent as a file to the
 *   upload route instead - the plain form's path; an upload that gave up on the connection offers "Try again".
 * - **Uploads outlive the section**: the stream replaces the section, not this element, and the uploads are kept per
 *   item outside the controller - a swapped section, or a sheet closed and opened again, gets the tiles of the uploads
 *   still running put back, and an upload that finishes after the sheet closed is still attached.
 * - **Lightbox**: a thumbnail opens the full photo in a <dialog> (prev / next, arrows, Esc - which never reaches the
 *   modal under it; on a touch screen a swipe left / right goes to the next / previous photo and a swipe down closes
 *   it, a pinch never counts). The URLs live 15 minutes: an old section, or a picture that fails, is read again first.
 * - **⋯ menu**: <details> (one open at a time, Esc and a tap outside close it); "Add / Edit caption" turns the caption
 *   into an inline field (Enter saves, Esc cancels); Move / Delete are Turbo form submits answered by the stream.
 * - **Focus**: a change that replaces the section puts focus back where it belongs (the moved photo, the next photo
 *   after a delete, the caption's photo).
 */

const STREAM = 'text/vnd.turbo-stream.html';
// PhotoUploadLimits::MIME_TYPES (a HEIC without a type is recognised by its extension - photoType())
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif', 'image/avif'];
// URLs older than this before their end are minted again before the full photo opens
const URL_MARGIN_MS = 3 * 60 * 1000;
// How far a finger travels before it counts as a swipe in the lightbox (down to close: 1.6× that)
const SWIPE_MIN_PX = 50;

/** itemId → Map(key → entry): the uploads of an item, whatever happens to the element that started them */
const uploadsByItem = new Map();
/** itemId → the attach chain: one attach after the other */
const attachChains = new Map();
let nextKey = 1;

function entriesOf(itemId) {
    if (!uploadsByItem.has(itemId)) {
        uploadsByItem.set(itemId, new Map());
    }

    return uploadsByItem.get(itemId);
}

function wrapperOf(itemId) {
    return [...document.querySelectorAll('[data-controller~="copy-photos"]')]
        .find((element) => element.getAttribute('data-copy-photos-item-value') === itemId) || null;
}

function sectionOf(itemId) {
    return document.getElementById(`copy-photos-${itemId}`);
}

function format(text, values) {
    return Object.entries(values).reduce((result, [name, value]) => result.split(`%${name}%`).join(String(value)), text || '');
}

/** Uploads that still take a place (not the ones that could not be read) */
function activeCount(itemId) {
    return [...entriesOf(itemId).values()].filter((entry) => entry.state !== 'unreadable').length;
}

function serverCount(itemId) {
    const section = sectionOf(itemId);

    return section ? parseInt(section.getAttribute('data-count') || '0', 10) : 0;
}

/** The tiles of running uploads in the current grid (before "Add photo"), the add tile hidden when nothing more fits */
function placeTiles(itemId) {
    const section = sectionOf(itemId);
    const grid = section ? section.querySelector('[data-copy-photos-target="grid"]') : null;

    if (!grid) {
        return;
    }

    const addTile = grid.querySelector('[data-copy-photos-target="addTile"]');

    for (const entry of entriesOf(itemId).values()) {
        if (entry.tile.parentElement !== grid) {
            grid.insertBefore(entry.tile, addTile);
        }
    }

    if (addTile) {
        const max = parseInt(wrapperOf(itemId)?.getAttribute('data-copy-photos-max-value') || '6', 10);
        addTile.hidden = serverCount(itemId) + activeCount(itemId) >= max;
    }
}

/** One line for screen readers (and the tiles say the rest) */
function sayStatus(itemId, line) {
    const status = wrapperOf(itemId)?.querySelector('[data-copy-photos-target="status"]');

    if (status) {
        status.textContent = line;
    }
}

function renderStatus(itemId, texts) {
    const running = [...entriesOf(itemId).values()].filter((entry) => entry.state === 'uploading');

    if (running.length === 0) {
        return;
    }

    if (running.some((entry) => entry.upload && entry.upload.waitingUntil !== null)) {
        sayStatus(itemId, navigator.onLine === false ? texts.waiting : texts.retrying);
        return;
    }

    const loaded = running.reduce((sum, entry) => sum + (entry.upload ? entry.upload.loaded : entry.loaded || 0), 0);
    const total = running.reduce((sum, entry) => sum + (entry.file ? entry.file.size : 0), 0);
    const percent = total > 0 ? Math.min(99, Math.floor((loaded / total) * 100)) : 0;

    sayStatus(itemId, running.length > 1
        ? format(texts.uploading_many, { count: running.length, percent })
        : format(texts.uploading, { percent }));
}

function buildTile(entry) {
    const texts = entry.config.texts;
    const tile = document.createElement('li');
    tile.className = 'copy-photo copy-photo-pending';
    tile.setAttribute('data-copy-photos-pending', entry.key);

    tile.innerHTML = `
        <div class="copy-photo-frame">
            <img class="copy-photo-preview" alt="" width="480" height="480" hidden>
            <div class="copy-photo-progress">
                <span class="copy-photo-percent" aria-hidden="true"></span>
                <span class="progress-line progress-line--you progress-line--small">
                    <span class="progress-line__track" role="progressbar" aria-valuemin="0" aria-valuemax="100"><span class="progress-line__fill" style="width: 0%"></span></span>
                </span>
            </div>
            <div class="copy-photo-pending-note" hidden>
                <span class="copy-photo-pending-text"></span>
                <span class="copy-photo-pending-actions">
                    <button type="button" class="btn btn-light btn-sm copy-photo-pending-retry"></button>
                    <button type="button" class="btn btn-light btn-sm copy-photo-pending-dismiss"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                </span>
            </div>
        </div>`;

    tile.querySelector('.copy-photo-pending-retry').textContent = texts.retry || '';
    tile.querySelector('.copy-photo-pending-dismiss').setAttribute('aria-label', texts.dismiss || '');
    tile.querySelector('.copy-photo-pending-retry').addEventListener('click', () => retry(entry));
    tile.querySelector('.copy-photo-pending-dismiss').addEventListener('click', () => dismiss(entry));

    return tile;
}

function renderTile(entry) {
    const texts = entry.config.texts;
    const tile = entry.tile;
    const preview = tile.querySelector('.copy-photo-preview');
    const progress = tile.querySelector('.copy-photo-progress');
    const bar = tile.querySelector('.progress-line__track');
    const number = tile.querySelector('.copy-photo-percent');
    const note = tile.querySelector('.copy-photo-pending-note');
    const text = tile.querySelector('.copy-photo-pending-text');
    const retryButton = tile.querySelector('.copy-photo-pending-retry');

    if (entry.previewUrl && preview.getAttribute('src') !== entry.previewUrl) {
        preview.src = entry.previewUrl;
        preview.hidden = false;
    }

    const busy = ['preparing', 'uploading', 'saving'].includes(entry.state);
    const determinate = entry.state === 'uploading' && !(entry.upload && entry.upload.waitingUntil !== null);
    const percent = entry.upload ? entry.upload.percent : (entry.percent || 0);

    progress.hidden = !busy;
    // No number yet (the photo is prepared, waits for the connection or is being saved): the bar moves
    progress.querySelector('.progress-line').classList.toggle('progress-line--moving', busy && !determinate);
    number.textContent = determinate ? `${percent} %` : '';
    tile.setAttribute('aria-busy', busy ? 'true' : 'false');

    if (determinate) {
        bar.setAttribute('aria-valuenow', String(percent));
        bar.firstElementChild.style.width = `${percent}%`;
    } else {
        bar.removeAttribute('aria-valuenow');
    }

    const failures = { failed: texts.failed, notsaved: texts.not_saved, unreadable: texts.unreadable };
    note.hidden = !(entry.state in failures);
    text.textContent = failures[entry.state] || '';
    retryButton.hidden = entry.state === 'unreadable';
    tile.classList.toggle('is-failed', entry.state in failures);
}

function changed(entry) {
    renderTile(entry);
    renderStatus(entry.itemId, entry.config.texts);
}

function forget(entry) {
    entriesOf(entry.itemId).delete(entry.key);
    entry.tile.remove();

    if (entry.previewUrl) {
        URL.revokeObjectURL(entry.previewUrl);
    }

    placeTiles(entry.itemId);
}

function dismiss(entry) {
    entry.upload?.abort();
    entry.xhr?.abort();
    entry.dismissed = true;
    forget(entry);
    // The file input (visually hidden, still focusable - its tile shows the focus)
    wrapperOf(entry.itemId)?.querySelector('[data-copy-photos-target="input"]')?.focus();
}

function retry(entry) {
    if (entry.state === 'failed' && entry.upload) {
        entry.state = 'uploading';
        entry.upload.resumeForSubmit(3);
        changed(entry);
        return;
    }

    if (entry.state === 'notsaved' || entry.state === 'failed') {
        if (entry.upload && entry.upload.state === 'done') {
            attach(entry);
        } else {
            sendFile(entry);
        }
    }
}

/** Puts the answer's stream in place - true when it was one */
async function applyAnswer(response) {
    const type = response.headers.get('Content-Type') || '';

    if (!type.includes(STREAM)) {
        return false;
    }

    Turbo.renderStreamMessage(await response.text());

    return true;
}

function chain(itemId, step) {
    const next = (attachChains.get(itemId) || Promise.resolve()).then(step, step);
    attachChains.set(itemId, next.catch(() => {}));

    return next;
}

function formFor(entry) {
    const body = new FormData();
    body.append('_token', entry.config.csrfToken);

    if (entry.metadata) {
        body.append('photo_metadata', JSON.stringify(entry.metadata));
    }

    return body;
}

function attach(entry) {
    if (entry.dismissed) {
        return;
    }

    entry.state = 'saving';
    changed(entry);

    chain(entry.itemId, async () => {
        if (entry.dismissed) {
            return;
        }

        const body = formFor(entry);
        body.append('photo_token', entry.upload.token);

        try {
            const response = await fetch(entry.config.attachUrl, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { Accept: `${STREAM}, text/html` },
            });

            // 5xx: not stored (the server keeps the uploaded photo) - "Try again" sends the same token
            if (response.status < 500 && await applyAnswer(response)) {
                saved(entry, response.ok);
                return;
            }
        } catch (error) {
            // No connection - "Try again" sends the same token
        }

        entry.state = 'notsaved';
        changed(entry);
    });
}

/** The photo as a file to the upload route - the plain form's path, with a bar */
function sendFile(entry) {
    if (entry.dismissed || !entry.file) {
        return;
    }

    entry.state = 'uploading';
    entry.upload = null;
    entry.loaded = 0;
    entry.percent = 0;
    changed(entry);

    chain(entry.itemId, () => new Promise((resolve) => {
        if (entry.dismissed) {
            resolve();
            return;
        }

        const body = formFor(entry);
        body.append('photo', entry.file, entry.file.name || 'photo.jpg');

        const xhr = new XMLHttpRequest();
        entry.xhr = xhr;
        xhr.open('POST', entry.config.uploadUrl);
        xhr.setRequestHeader('Accept', `${STREAM}, text/html`);

        xhr.upload.onprogress = (event) => {
            if (event.lengthComputable && event.total > 0) {
                entry.loaded = event.loaded;
                entry.percent = Math.min(99, Math.floor((event.loaded / event.total) * 100));
                changed(entry);
            }
        };

        xhr.upload.onload = () => {
            entry.state = 'saving';
            changed(entry);
        };

        xhr.onload = () => {
            entry.xhr = null;
            const type = xhr.getResponseHeader('Content-Type') || '';

            if (xhr.status < 500 && type.includes(STREAM)) {
                Turbo.renderStreamMessage(xhr.responseText);
                saved(entry, xhr.status >= 200 && xhr.status < 300);
            } else {
                entry.state = 'failed';
                changed(entry);
            }

            resolve();
        };

        xhr.onerror = () => {
            entry.xhr = null;
            entry.state = 'failed';
            changed(entry);
            resolve();
        };

        xhr.onabort = () => {
            entry.xhr = null;
            resolve();
        };

        xhr.send(body);
    }));
}

function saved(entry, added) {
    if (added) {
        sayStatus(entry.itemId, entry.config.texts.added);
    }

    // A refusal (the 7th, a file that is no photo) is said inside the section the stream brought
    forget(entry);
}

function uploadChanged(entry) {
    const upload = entry.upload;

    if (!upload || entry.dismissed || upload !== entry.upload) {
        return;
    }

    if (upload.state === 'done') {
        if (!entry.attaching) {
            entry.attaching = true;
            attach(entry);
        }
        return;
    }

    if (upload.state === 'failed') {
        if (upload.refusal === 'empty') {
            entry.state = 'unreadable';
        } else if (upload.retryable) {
            entry.state = 'failed';
        } else {
            // It cannot go up in the background - it goes as a file, as a form would send it
            entry.upload = null;
            sendFile(entry);
            return;
        }

        changed(entry);
        placeTiles(entry.itemId);
        return;
    }

    if (upload.state === 'uploading') {
        entry.state = 'uploading';
        changed(entry);
    }
}

async function start(entry, file) {
    try {
        const probe = await probePhoto(file);

        if (probe && probe.unreadable !== null) {
            entry.state = 'unreadable';
            changed(entry);
            placeTiles(entry.itemId);
            reportPhotoUpload(entry.config.reportUrl, { event: 'photo_dropped', reason: probe.unreadable, detectedOn: 'pick', field: 'copy_photo', bytes: file.size, error: probe.error || undefined });
            return;
        }
    } catch (error) {
        // A check that cannot tell = readable
    }

    // What its EXIF says is read before shrinking - the canvas drops it (docs/features/upload-image-metadata.md)
    const [prepared, read] = await Promise.all([
        compressedOrOriginal(file),
        shouldCompress(file) ? readPhotoMetadata(file).catch(() => null) : Promise.resolve(null),
    ]);

    if (entry.dismissed) {
        return;
    }

    entry.file = prepared;
    // Only for a shrunk photo - one sent as picked has its own EXIF, the server reads it
    entry.metadata = prepared !== file ? read : null;
    entry.previewUrl = URL.createObjectURL(prepared);

    if (entry.config.startUrl === '') {
        sendFile(entry);
        return;
    }

    entry.state = 'uploading';
    changed(entry);
    entry.upload = new PhotoUpload(prepared, {
        startUrl: entry.config.startUrl,
        csrfToken: entry.config.startCsrfToken,
        reportUrl: entry.config.reportUrl,
        field: 'copy_photo',
        metadata: entry.metadata,
        onChange: () => uploadChanged(entry),
    });
}

export default class extends Controller {
    static targets = ['section', 'grid', 'photo', 'menu', 'captionForm', 'addTile', 'addForm', 'input', 'status', 'lightbox', 'lightboxImage', 'lightboxCaption', 'lightboxCount', 'lightboxPrevious', 'lightboxNext'];

    static values = {
        item: String,
        max: { type: Number, default: 6 },
        attachUrl: String,
        uploadUrl: String,
        sectionUrl: String,
        csrfToken: String,
        startUrl: { type: String, default: '' },
        startCsrfToken: { type: String, default: '' },
        reportUrl: { type: String, default: '' },
        texts: { type: Object, default: {} },
    };

    connect() {
        this.connected = true;
        this.lightboxIndex = 0;
        this.lightboxOpener = null;
        this.focusIntent = null;
        this.element.classList.add('is-enhanced');

        this.onKeydown = (event) => this.keydown(event);
        this.onToggle = (event) => this.menuToggled(event);
        this.onDocumentClick = (event) => this.outsideClick(event);
        this.onSubmitStart = (event) => this.rememberFocus(event);
        this.onLightboxKeydown = (event) => this.lightboxKeydown(event);
        this.onLightboxClick = (event) => {
            // The click a swipe ends with is not a tap on the backdrop
            if (this.swipedAt > 0 && Date.now() - this.swipedAt < 400) {
                return;
            }

            if (event.target === this.lightboxTarget) {
                this.closeLightbox();
            }
        };
        this.swipe = null;
        this.swipedAt = 0;
        this.touchPointers = new Set();
        this.onLightboxPointerDown = (event) => this.swipeStart(event);
        this.onLightboxPointerUp = (event) => this.swipeEnd(event);
        this.onLightboxPointerCancel = (event) => this.swipeCancel(event);
        this.onLightboxClose = () => this.lightboxClosed();

        this.element.addEventListener('keydown', this.onKeydown);
        // `toggle` does not bubble - caught on the way down
        this.element.addEventListener('toggle', this.onToggle, true);
        this.element.addEventListener('turbo:submit-start', this.onSubmitStart);
        document.addEventListener('click', this.onDocumentClick);

        if (this.hasLightboxTarget) {
            this.lightboxTarget.addEventListener('keydown', this.onLightboxKeydown);
            this.lightboxTarget.addEventListener('click', this.onLightboxClick);
            this.lightboxTarget.addEventListener('close', this.onLightboxClose);
            this.lightboxTarget.addEventListener('pointerdown', this.onLightboxPointerDown);
            this.lightboxTarget.addEventListener('pointerup', this.onLightboxPointerUp);
            this.lightboxTarget.addEventListener('pointercancel', this.onLightboxPointerCancel);
        }

        this.sectionReady();
    }

    disconnect() {
        this.connected = false;
        this.element.removeEventListener('keydown', this.onKeydown);
        this.element.removeEventListener('toggle', this.onToggle, true);
        this.element.removeEventListener('turbo:submit-start', this.onSubmitStart);
        document.removeEventListener('click', this.onDocumentClick);

        if (this.hasLightboxTarget) {
            this.lightboxTarget.removeEventListener('keydown', this.onLightboxKeydown);
            this.lightboxTarget.removeEventListener('click', this.onLightboxClick);
            this.lightboxTarget.removeEventListener('close', this.onLightboxClose);
            this.lightboxTarget.removeEventListener('pointerdown', this.onLightboxPointerDown);
            this.lightboxTarget.removeEventListener('pointerup', this.onLightboxPointerUp);
            this.lightboxTarget.removeEventListener('pointercancel', this.onLightboxPointerCancel);

            if (this.lightboxTarget.open) {
                this.lightboxTarget.close();
            }
        }

        // The uploads go on (uploadsByItem): their tiles come back with the section, and they are attached anyway
    }

    /** A new section (the first one, or one a stream brought) */
    sectionTargetConnected() {
        if (!this.connected) {
            return;
        }

        this.sectionReady();
        this.restoreFocus();
        this.waitingForSection?.();
        this.waitingForSection = null;
    }

    sectionReady() {
        this.element.querySelectorAll('[data-copy-photos-js-only]').forEach((element) => {
            element.hidden = false;
        });

        if (this.hasInputTarget) {
            this.inputTarget.multiple = true;
            this.inputTarget.required = false;
        }

        placeTiles(this.itemValue);
    }

    config() {
        return {
            attachUrl: this.attachUrlValue,
            uploadUrl: this.uploadUrlValue,
            csrfToken: this.csrfTokenValue,
            startUrl: this.startUrlValue,
            startCsrfToken: this.startCsrfTokenValue,
            reportUrl: this.reportUrlValue,
            texts: this.textsValue,
        };
    }

    // ------------------------------------------------------------------ adding

    picked(event) {
        const input = event.currentTarget;
        const files = [...(input.files || [])];

        input.value = '';
        this.addFiles(files);
    }

    addFiles(files) {
        const itemId = this.itemValue;
        const images = files.filter((file) => IMAGE_TYPES.includes(photoType(file)));
        const left = Math.max(0, this.maxValue - serverCount(itemId) - activeCount(itemId));
        const taken = images.slice(0, left);
        let line = '';

        if (images.length < files.length) {
            line = this.textsValue.not_image || '';
        }

        if (taken.length < images.length) {
            line = format(this.textsValue.too_many, { count: left });
        }

        const config = this.config();

        for (const file of taken) {
            const entry = { key: `u${nextKey++}`, itemId, state: 'preparing', file: null, metadata: null, previewUrl: null, upload: null, xhr: null, config };
            entry.tile = buildTile(entry);
            entriesOf(itemId).set(entry.key, entry);
            changed(entry);
            start(entry, file).catch(() => {
                entry.state = 'failed';
                changed(entry);
            });
        }

        placeTiles(itemId);

        if (line !== '') {
            sayStatus(itemId, line);
            this.showNote(line);
        }
    }

    /** A short note above the grid for what was not taken (not a photo, no place left) */
    showNote(line) {
        if (!this.hasSectionTarget) {
            return;
        }

        let note = this.sectionTarget.querySelector('[data-copy-photos-note]');

        if (!note) {
            note = document.createElement('div');
            note.className = 'alert alert-info fs-sm py-2 px-3 mb-2';
            note.setAttribute('data-copy-photos-note', '');
            this.gridTarget.before(note);
        }

        note.textContent = line;
    }

    // ------------------------------------------------------------------ lightbox

    photoLinks() {
        return this.photoTargets.map((photo) => photo.querySelector('.copy-photo-open')).filter(Boolean);
    }

    async open(event) {
        // Ctrl / Cmd / Shift / middle click: the browser's own new tab
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.button > 0 || !this.hasLightboxTarget || typeof this.lightboxTarget.showModal !== 'function') {
            return;
        }

        event.preventDefault();
        const link = event.currentTarget;
        const photoId = link.closest('[data-photo-id]')?.getAttribute('data-photo-id');
        this.lightboxOpener = photoId;

        if (this.urlsOld()) {
            await this.refresh();
        }

        const index = this.photoLinks().findIndex((one) => one.closest('[data-photo-id]')?.getAttribute('data-photo-id') === photoId);
        this.showPhoto(Math.max(0, index));
    }

    urlsOld() {
        const expireAt = parseInt(this.hasSectionTarget ? (this.sectionTarget.getAttribute('data-urls-expire-at') || '0') : '0', 10);

        return expireAt > 0 && Date.now() > expireAt - URL_MARGIN_MS;
    }

    showPhoto(index) {
        const links = this.photoLinks();

        if (links.length === 0) {
            this.closeLightbox();
            return;
        }

        this.lightboxIndex = Math.min(Math.max(0, index), links.length - 1);
        const link = links[this.lightboxIndex];
        const caption = link.getAttribute('data-caption') || '';

        this.lightboxImageTarget.retried = false;
        this.lightboxImageTarget.src = link.getAttribute('data-full-url') || link.href;
        this.lightboxImageTarget.alt = caption || link.getAttribute('aria-label') || '';
        this.lightboxCaptionTarget.textContent = caption;
        this.lightboxCaptionTarget.hidden = caption === '';
        this.lightboxCountTarget.textContent = format(this.textsValue.photo_of, { number: this.lightboxIndex + 1, count: links.length });
        this.lightboxPreviousTarget.hidden = this.lightboxIndex === 0;
        this.lightboxNextTarget.hidden = this.lightboxIndex === links.length - 1;

        if (!this.lightboxTarget.open) {
            this.lightboxTarget.showModal();
        }

        // Focus stays on a button that is still there
        const focused = document.activeElement;

        if (!this.lightboxTarget.contains(focused) || focused.hidden) {
            this.lightboxTarget.querySelector('[data-action~="copy-photos#closeLightbox"]')?.focus();
        }
    }

    previous() {
        this.showPhoto(this.lightboxIndex - 1);
    }

    next() {
        this.showPhoto(this.lightboxIndex + 1);
    }

    // A touch swipe: left / right = next / previous, down = close. A second finger (a pinch to zoom) cancels it, and a
    // move that is mostly the other way, or short, is nothing - the buttons and taps work as before.
    swipeStart(event) {
        if (event.pointerType !== 'touch') {
            return;
        }

        this.touchPointers.add(event.pointerId);
        this.swipe = this.touchPointers.size === 1 ? { id: event.pointerId, x: event.clientX, y: event.clientY } : null;
    }

    swipeEnd(event) {
        if (event.pointerType !== 'touch') {
            return;
        }

        this.touchPointers.delete(event.pointerId);
        const swipe = this.swipe;

        if (swipe === null || swipe.id !== event.pointerId) {
            return;
        }

        this.swipe = null;
        const dx = event.clientX - swipe.x;
        const dy = event.clientY - swipe.y;

        if (Math.abs(dx) >= SWIPE_MIN_PX && Math.abs(dx) > Math.abs(dy) * 1.5) {
            this.swipedAt = Date.now();
            const target = this.lightboxIndex + (dx < 0 ? 1 : -1);

            // Past the first or the last photo a swipe does nothing (the buttons are hidden there too)
            if (target >= 0 && target < this.photoLinks().length) {
                this.showPhoto(target);
            }
        } else if (dy >= SWIPE_MIN_PX * 1.6 && dy > Math.abs(dx) * 1.5) {
            this.swipedAt = Date.now();
            this.closeLightbox();
        }
    }

    swipeCancel(event) {
        this.touchPointers.delete(event.pointerId);
        this.swipe = null;
    }

    closeLightbox() {
        if (this.hasLightboxTarget && this.lightboxTarget.open) {
            this.lightboxTarget.close();
        }
    }

    lightboxClosed() {
        this.lightboxImageTarget.src = 'data:,';
        const link = this.element.querySelector(`[data-photo-id="${this.lightboxOpener}"] .copy-photo-open`);
        link?.focus();
    }

    lightboxKeydown(event) {
        if (event.key === 'Escape') {
            // The dialog closes itself - the sheet's modal under it must not hear it
            event.stopPropagation();
            return;
        }

        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            this.previous();
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            this.next();
        }

        event.stopPropagation();
    }

    /** The full photo did not load (its URL grew old): read the section again once, then show it */
    async lightboxImageFailed() {
        const image = this.lightboxImageTarget;

        if (!this.lightboxTarget.open || image.retried || image.getAttribute('src') === 'data:,') {
            return;
        }

        image.retried = true;
        const index = this.lightboxIndex;
        await this.refresh();
        this.showPhoto(index);
        image.retried = true;
    }

    /** A thumbnail did not load (old URLs after a long while on the page): the section is read again - once */
    thumbnailFailed() {
        if (!this.hasSectionTarget || this.sectionTarget.hasAttribute('data-refreshed')) {
            return;
        }

        this.sectionTarget.setAttribute('data-refreshed', '');
        this.refresh();
    }

    /** The section read again (new URLs) - resolves once it is in place */
    async refresh() {
        try {
            const response = await fetch(this.sectionUrlValue, { credentials: 'same-origin', headers: { Accept: STREAM } });
            const waiting = new Promise((resolve) => {
                this.waitingForSection = resolve;
                window.setTimeout(resolve, 2000);
            });

            if (response.ok && await applyAnswer(response)) {
                await waiting;
            }
        } catch (error) {
            // The old picture stays - nothing else changes
        }
    }

    // ------------------------------------------------------------------ menus and captions

    menuToggled(event) {
        const opened = event.target;

        if (!(opened instanceof HTMLDetailsElement) || !opened.open || !opened.classList.contains('copy-photo-menu')) {
            return;
        }

        this.menuTargets.forEach((menu) => {
            if (menu !== opened) {
                menu.open = false;
            }
        });
    }

    outsideClick(event) {
        this.menuTargets.forEach((menu) => {
            if (menu.open && !menu.contains(event.target)) {
                this.closeMenu(menu);
            }
        });
    }

    closeMenu(menu) {
        menu.open = false;
        menu.querySelectorAll('details[open]').forEach((inner) => {
            inner.open = false;
        });
    }

    closeMenus(event) {
        const menu = event?.currentTarget?.closest('.copy-photo-menu');
        this.menuTargets.forEach((one) => this.closeMenu(one));
        menu?.querySelector('summary')?.focus();
    }

    keydown(event) {
        if (event.key !== 'Escape') {
            return;
        }

        const open = this.menuTargets.find((menu) => menu.open);

        if (open) {
            event.stopPropagation();
            this.closeMenu(open);
            open.querySelector('summary')?.focus();
        }
    }

    editCaption(event) {
        const photo = event.currentTarget.closest('[data-photo-id]');
        const form = photo?.querySelector('[data-copy-photos-target="captionForm"]');

        this.menuTargets.forEach((menu) => this.closeMenu(menu));

        if (!form) {
            return;
        }

        form.classList.add('is-editing');
        const input = form.querySelector('input[name="caption"]');
        input?.focus();
        input?.select();
    }

    cancelCaption(event) {
        const form = event.currentTarget.closest('form');
        this.stopEditing(form);
    }

    stopEditing(form) {
        if (!form) {
            return;
        }

        const input = form.querySelector('input[name="caption"]');

        if (input) {
            input.value = input.defaultValue;
            input.classList.remove('is-invalid');
        }

        form.querySelector('.invalid-feedback')?.remove();
        form.classList.remove('is-editing');
        form.closest('[data-photo-id]')?.querySelector('.copy-photo-open')?.focus();
    }

    captionKeydown(event) {
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            this.stopEditing(event.currentTarget.closest('form'));
        }
    }

    // ------------------------------------------------------------------ focus across a swap

    rememberFocus(event) {
        const form = event.target;

        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const photo = form.closest('[data-photo-id]');
        const photoIds = this.photoTargets.map((one) => one.getAttribute('data-photo-id'));

        this.focusIntent = {
            action: form.getAttribute('data-copy-photos-focus'),
            photoId: photo?.getAttribute('data-photo-id') || null,
            index: photo ? photoIds.indexOf(photo.getAttribute('data-photo-id')) : -1,
        };
    }

    restoreFocus() {
        const intent = this.focusIntent;
        this.focusIntent = null;

        if (!intent || (document.activeElement && document.activeElement !== document.body && document.contains(document.activeElement))) {
            return;
        }

        const linkOf = (photo) => photo?.querySelector('.copy-photo-open');
        const byId = this.photoTargets.find((one) => one.getAttribute('data-photo-id') === intent.photoId);
        let target = null;

        if (intent.action === 'delete') {
            const photos = this.photoTargets;
            target = linkOf(photos[Math.min(intent.index, photos.length - 1)]) || (this.hasInputTarget ? this.inputTarget : null);
        } else if (intent.action === 'caption' && byId?.querySelector('.copy-photo-caption-form.is-editing')) {
            target = byId.querySelector('input[name="caption"]');
        } else {
            target = linkOf(byId);
        }

        target?.focus();
    }
}
