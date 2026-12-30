/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { compressedOrOriginal, shouldCompress } from '../image_compression.js';
import { PhotoUpload, photoType, reportPhotoUpload } from '../photo_upload.js';
import { readPhotoMetadata } from '../photo_metadata.js';
import { probePhoto } from '../photo_readability.js';
import { ask } from '../question.js';
import { uuidv7 } from '../uuid_v7.js';

/**
 * The event team's upload of Official photos (templates/event_photos/_upload.html.twig, docs/features/galleries.md §4.4).
 *
 * - Many photos at once (the file input with `multiple`, or dropped on the zone), each checked, shrunk like every photo
 *   of the site (assets/image_compression.js - what its EXIF said read first, assets/photo_metadata.js) and uploaded in
 *   the background straight to object storage (assets/photo_upload.js - retries, stall watchdog).
 * - A queue of CONCURRENCY: a place is taken from the start of a photo until its attach is answered, and the attach
 *   (POST of the token, AttachEventPhotoController) lets the server's copy of the upload go at once - so a 200-photo
 *   upload never holds more than CONCURRENCY tokens of the player's stash (PhotoStash::MAX_PER_PLAYER evicts the oldest).
 * - Each photo gets its id once, when it is picked (a UUIDv7, assets/uuid_v7.js), sent with every attach of it: an attach
 *   the server stored but whose answer got lost (a dropped connection) is answered "added" again on Retry - never a
 *   second copy of the photo (AddEventPhotoHandler).
 * - A tile per photo (Waiting, a progress, Added, Failed + why), one summary line "38 of 40 uploaded, 2 failed" and
 *   Retry for what can be tried again. The event's cap, a page that is too old or too many photos in an hour stop the
 *   queue: what is left waits for Retry.
 * - The rights box ("I may publish these photos…") is asked once per player and event - until ticked nothing starts.
 * - While anything runs, leaving the page asks first: a link with the site's own question (the visit is stopped and goes on
 *   after "Leave"), a reload or a closed tab with the browser's box, the only one it allows there.
 * - Once nothing runs: all went up = the page is read again in place (Turbo, `replace`) and shows them; else the summary
 *   stays with Retry and a link that shows what was added.
 *
 * No multipart fallback: without background uploads (DIRECT_PHOTO_UPLOADS off) the template shows a note instead.
 */

const CONCURRENCY = 3;
// PhotoUploadLimits::MIME_TYPES (a HEIC without a type is recognised by its extension - photoType())
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif', 'image/avif'];
// PhotoUploadRefused reasons of the start that are about the photo itself (`storage` is not: object storage is down)
const PERMANENT_REFUSALS = ['empty', 'too_large', 'type'];
// Answers that stop the whole queue - nothing after them could work either
const STOPPING = ['limit', 'expired', 'too_many'];
// Answers worth another try of the same photo
const RETRYABLE = ['not_saved', 'too_many', 'gone', 'upload', 'network', 'expired', 'limit'];

function format(text, values) {
    return Object.entries(values).reduce((result, [name, value]) => result.split(`%${name}%`).join(String(value)), text || '');
}

export default class extends Controller {
    static targets = ['input', 'rights', 'rightsError', 'dropzone', 'summary', 'retry', 'show', 'queue'];

    static values = {
        attachUrl: String,
        token: String,
        startUrl: String,
        startCsrfToken: String,
        reportUrl: { type: String, default: '' },
        rightsConfirmed: { type: Boolean, default: false },
        texts: { type: Object, default: {} },
    };

    connect() {
        this.entries = [];
        this.nextKey = 1;
        this.stoppedBy = null;
        this.leaving = false;
        // Said "Leave": the page that was chosen opens, nothing here loads another one
        this.left = false;
        // The link the open question is about: { url, over }
        this.asked = null;
        this.onBeforeUnload = (event) => {
            if (this.isBusy() && !this.leaving) {
                event.preventDefault();
                // Older browsers show the prompt only with a value
                event.returnValue = '';
            }
        };
        this.onBeforeVisit = (event) => {
            if (this.isBusy() && !this.leaving) {
                event.preventDefault();
                this.askBeforeLeaving(event.detail.url);
            }
        };
        window.addEventListener('beforeunload', this.onBeforeUnload);
        document.addEventListener('turbo:before-visit', this.onBeforeVisit);
        this.element.classList.add('is-enhanced');
    }

    disconnect() {
        window.removeEventListener('beforeunload', this.onBeforeUnload);
        document.removeEventListener('turbo:before-visit', this.onBeforeVisit);

        for (const entry of this.entries) {
            if (entry.upload) {
                entry.upload.abort();
            }

            if (entry.previewUrl) {
                URL.revokeObjectURL(entry.previewUrl);
            }
        }
    }

    async askBeforeLeaving(url) {
        if (this.asked !== null) {
            return;
        }

        const { leave = '', leave_go: yes = null, leave_stay: no = null } = this.textsValue;
        const over = new AbortController();
        this.asked = { url, over };
        const sure = await ask(leave, { yes, no, leaving: true, until: over.signal });
        this.asked = null;

        if (!sure) {
            return;
        }

        // Asked once: neither this visit nor the browser asks again, should the next page load whole
        this.leaving = true;
        this.left = true;
        Turbo.visit(url);
        // In the apps the next page is a screen of its own and this one stays under it, still uploading
        this.leaving = !window.isNativeApp;
    }

    pick() {
        const files = [...this.inputTarget.files];
        this.inputTarget.value = '';
        this.add(files);
    }

    dragOver(event) {
        event.preventDefault();
        this.dropzoneTarget.classList.add('is-dragging');
    }

    dragLeave() {
        this.dropzoneTarget.classList.remove('is-dragging');
    }

    drop(event) {
        event.preventDefault();
        this.dropzoneTarget.classList.remove('is-dragging');
        this.add([...(event.dataTransfer ? event.dataTransfer.files : [])]);
    }

    rightsChanged() {
        if (this.hasRightsErrorTarget && this.rightsAccepted()) {
            this.rightsErrorTarget.hidden = true;
        }
    }

    /** Retry: everything that failed and can be tried again - also what a stop set aside */
    retry() {
        this.stoppedBy = null;

        for (const entry of this.entries) {
            if (entry.state === 'failed' && entry.retryable) {
                entry.state = 'waiting';
                entry.error = null;
                this.renderTile(entry);
            }
        }

        this.pump();
    }

    add(files) {
        const photos = files.filter((file) => IMAGE_TYPES.includes(photoType(file)));

        if (photos.length === 0) {
            return;
        }

        if (!this.rightsAccepted()) {
            if (this.hasRightsErrorTarget) {
                this.rightsErrorTarget.hidden = false;
            }

            if (this.hasRightsTarget) {
                this.rightsTarget.focus();
            }

            return;
        }

        this.stoppedBy = null;
        // Came back to it: asked again
        this.leaving = false;
        this.left = false;

        for (const file of photos) {
            const entry = { key: this.nextKey++, photoId: uuidv7(), file, original: file, state: 'waiting', error: null, retryable: false, upload: null, token: null, metadata: null, previewUrl: null, tile: null };
            entry.tile = this.buildTile(entry);
            this.queueTarget.append(entry.tile);
            this.entries.push(entry);
        }

        this.pump();
    }

    rightsAccepted() {
        return this.rightsConfirmedValue || (this.hasRightsTarget && this.rightsTarget.checked);
    }

    isBusy() {
        return this.entries.some((entry) => entry.state !== 'added' && entry.state !== 'failed');
    }

    running() {
        return this.entries.filter((entry) => ['preparing', 'uploading', 'attaching'].includes(entry.state)).length;
    }

    pump() {
        while (this.stoppedBy === null && this.running() < CONCURRENCY) {
            const next = this.entries.find((entry) => entry.state === 'waiting');

            if (!next) {
                break;
            }

            this.start(next);
        }

        this.renderSummary();

        if (!this.isBusy() && this.entries.length > 0) {
            this.finished();
        }
    }

    async start(entry) {
        entry.state = 'preparing';
        this.renderTile(entry);

        if (entry.token !== null) {
            // The photo is up already - only its attach failed
            this.attach(entry);
            return;
        }

        if (entry.file === entry.original) {
            try {
                const probe = await probePhoto(entry.original);

                if (probe && probe.unreadable !== null) {
                    reportPhotoUpload(this.reportUrlValue, { event: 'photo_dropped', reason: probe.unreadable, detectedOn: 'pick', field: 'event_official', bytes: entry.original.size, error: probe.error || undefined });
                    this.fail(entry, 'unreadable');
                    return;
                }
            } catch (error) {
                // A check that cannot tell = readable
            }

            // What its EXIF says is read before shrinking - the canvas drops it (docs/features/upload-image-metadata.md)
            const [prepared, read] = await Promise.all([
                compressedOrOriginal(entry.original),
                shouldCompress(entry.original) ? readPhotoMetadata(entry.original).catch(() => null) : Promise.resolve(null),
            ]);
            entry.file = prepared;
            entry.metadata = prepared !== entry.original ? read : null;
        }

        if (!entry.previewUrl) {
            entry.previewUrl = URL.createObjectURL(entry.file);
            this.renderTile(entry);
        }

        entry.state = 'uploading';
        this.renderTile(entry);
        entry.upload = new PhotoUpload(entry.file, {
            startUrl: this.startUrlValue,
            csrfToken: this.startCsrfTokenValue,
            reportUrl: this.reportUrlValue,
            field: 'event_official',
            metadata: entry.metadata,
            onChange: (upload) => this.uploadChanged(entry, upload),
        });
    }

    uploadChanged(entry, upload) {
        if (upload !== entry.upload || entry.state !== 'uploading') {
            return;
        }

        if (upload.state === 'done') {
            entry.token = upload.token;
            entry.upload = null;
            this.attach(entry);
            return;
        }

        if (upload.state === 'failed') {
            entry.upload = null;
            // The server refused the photo itself (no bytes, too large, a type it does not take): Retry would not help
            this.fail(entry, PERMANENT_REFUSALS.includes(upload.refusal) ? 'unreadable' : 'upload');
            return;
        }

        this.renderTile(entry);
        this.renderSummary();
    }

    async attach(entry) {
        entry.state = 'attaching';
        this.renderTile(entry);

        const body = new FormData();
        body.append('photo_id', entry.photoId);
        body.append('photo_token', entry.token);
        body.append('rights', this.rightsAccepted() ? '1' : '0');

        if (entry.metadata) {
            body.append('photo_metadata', JSON.stringify(entry.metadata));
        }

        let error = null;

        try {
            const response = await fetch(this.attachUrlValue, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-Token': this.tokenValue },
            });

            if (!response.ok) {
                const answer = await response.json().catch(() => ({}));
                error = answer.error || (response.status === 404 ? 'gone' : 'not_saved');
            }
        } catch (networkError) {
            error = 'network';
        }

        if (error === null) {
            entry.state = 'added';
            entry.token = null;
            this.rightsConfirmedValue = true;
            this.renderTile(entry);
            this.pump();
            return;
        }

        // Taken by the server or gone for good: only a new upload of the photo can help
        if (['gone', 'unreadable', 'rights', 'limit'].includes(error)) {
            entry.token = null;
        }

        this.fail(entry, error);
    }

    fail(entry, error) {
        entry.state = 'failed';
        entry.error = error;
        entry.retryable = RETRYABLE.includes(error);
        this.renderTile(entry);

        if (STOPPING.includes(error)) {
            this.stoppedBy = this.stoppedBy || error;

            // What waits would meet the same answer: it waits for Retry instead
            for (const waiting of this.entries.filter((other) => other.state === 'waiting')) {
                waiting.state = 'failed';
                waiting.error = error;
                waiting.retryable = true;
                this.renderTile(waiting);
            }
        }

        this.pump();
    }

    finished() {
        const added = this.entries.filter((entry) => entry.state === 'added').length;
        const failed = this.entries.filter((entry) => entry.state === 'failed').length;
        // Nothing goes up any more, so there is nothing left to ask
        const asked = this.asked;
        asked?.over.abort();

        if (failed > 0 || added === 0 || this.left) {
            return;
        }

        if (asked !== null) {
            Turbo.visit(asked.url);
        } else {
            Turbo.visit(window.location.href, { action: 'replace' });
        }
    }

    buildTile(entry) {
        const tile = document.createElement('li');
        tile.className = 'ep-upload-tile';
        tile.setAttribute('data-event-photos-upload-entry', String(entry.key));
        tile.innerHTML = '<span class="ep-upload-thumb"><img alt="" hidden></span><span class="ep-upload-state small"></span>';
        this.renderTile(entry, tile);

        return tile;
    }

    renderTile(entry, tile = entry.tile) {
        if (!tile) {
            return;
        }

        const texts = this.textsValue;
        const image = tile.querySelector('img');

        if (entry.previewUrl && image.hidden) {
            image.src = entry.previewUrl;
            image.hidden = false;
        }

        let line = texts.waiting || '';

        if (entry.state === 'preparing' || entry.state === 'attaching') {
            line = texts.uploading || '';
        } else if (entry.state === 'uploading') {
            line = format(texts.progress_one, { percent: entry.upload ? entry.upload.percent || 0 : 0 });
        } else if (entry.state === 'added') {
            line = texts.added || '';
        } else if (entry.state === 'failed') {
            line = texts['error_' + entry.error] || texts.failed || '';
        }

        tile.setAttribute('data-state', entry.state);
        tile.classList.toggle('is-failed', entry.state === 'failed');
        tile.querySelector('.ep-upload-state').textContent = line;
    }

    renderSummary() {
        if (!this.hasSummaryTarget) {
            return;
        }

        const total = this.entries.length;
        const added = this.entries.filter((entry) => entry.state === 'added').length;
        const failed = this.entries.filter((entry) => entry.state === 'failed').length;
        const texts = this.textsValue;
        let line = failed > 0
            ? format(texts.summary_failed, { done: added, total, failed })
            : format(texts.summary, { done: added, total });

        if (this.stoppedBy !== null && texts['stopped_' + this.stoppedBy]) {
            line += ' ' + texts['stopped_' + this.stoppedBy];
        }

        this.summaryTarget.hidden = total === 0;
        this.summaryTarget.textContent = line;

        if (this.hasRetryTarget) {
            this.retryTarget.hidden = this.isBusy() || !this.entries.some((entry) => entry.state === 'failed' && entry.retryable);
        }

        if (this.hasShowTarget) {
            this.showTarget.hidden = this.isBusy() || added === 0;
        }
    }
}
