import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';
import { say } from '../floating_message.js';
import { compressedOrOriginal, shouldCompress } from '../image_compression.js';
import { isTextField, keepDelta, sheetDelta, visibleClientTop } from '../native_keyboard_keep.js';
import { createNotice } from '../notice.js';
import { PhotoUpload, reportPhotoUpload } from '../photo_upload.js';
import { readPhotoMetadata } from '../photo_metadata.js';
import { probePhoto } from '../photo_readability.js';
import { scrollBehavior } from '../reduced_motion.js';
import { goBackTo, goOn, headHeight } from '../search_to_top.js';
import { chooseTranslation } from '../translation_choice.js';

/** The notice's number arrives as text; the message is a browser_translation(). */
const counted = (message, count) => chooseTranslation(message.message, Number(count), message.locale);

/**
 * Bridge between the continuous barcode scanner and the MultiscanTray Live
 * Component (docs/features/multiscan/README.md §7):
 *  - every decoded code becomes a `scan` action, queued so fast scanning never drops one
 *  - a failed request is retried with backoff and never shown as "not found"
 *  - after each render the tray's outcome (found / duplicate / unknown …) drives
 *    feedback on the scanner and a mini-toast; the resolve sheet pauses the camera
 *  - unknown rows are rechecked when the tab comes back (the full add form opens in a new tab)
 *  - the tray is mirrored to localStorage (per player, 24 h) and restored on a page with an empty tray - on phones
 *    opening the camera for a box photo can make the browser drop the page, and players go to the search and back
 *  - quick-add photos are kept here (shrunk, one per code), never only in the file input: a failed
 *    upload or a re-render must not make anybody retake the photo
 *  - with an upload URL, a quick-add photo uploads in the background as soon as it is taken (assets/photo_upload.js,
 *    docs/features/photo-uploads/README.md) and "Add puzzle" sends only its token; a photo whose upload could not
 *    work goes with the action as a file, as before
 *  - a photo the phone hands over empty, or that the browser cannot read, is never kept nor sent: a note asks for
 *    another one (assets/photo_readability.js, docs/features/photo-uploads/README.md "A photo the phone cannot read")
 */
export default class extends Controller {
    static targets = ['tray', 'scanner', 'eanInput', 'typedRow', 'typedToggle'];

    static values = {
        checkFailedMessage: String,
        duplicateMessage: String,
        invalidMessage: String,
        fullMessage: String,
        recheckedMessage: Object,
        forbiddenMessage: String,
        connectionLostMessage: String,
        restoredMessage: Object,
        suggestedMessage: String,
        createFailedMessage: String,
        photoUnreadableMessage: { type: String, default: 'This photo could not be read from your device. Please pick it again.' },
        storageKey: String,
        uploadUrl: { type: String, default: '' },
        uploadCsrfToken: { type: String, default: '' },
        reportUrl: { type: String, default: '' },
        uploadTexts: { type: Object, default: {} },
    };

    static STALL_MS = 12000;
    static CREATE_STALL_MS = 60000;
    static STORAGE_MAX_AGE_MS = 24 * 60 * 60 * 1000;

    async initialize() {
        this.queue = [];
        this.draining = false;
        this.inflight = null;
        // Where the page behind the sheet stood when a field in it got the cursor
        this.behind = null;
        this.lastNoticeSeq = null;
        this.photos = new Map();
        this.creating = false;
        // The sheet's error line as last seen ("" = none, or the next one is news even with the same words)
        this.refusal = '';
        // What the sheet shows: a barcode, its search or its form ('' = closed)
        this.sheet = '';
        // This page has shown scanned rows (its own or restored) - only then may an empty tray clear the saved copy
        this.heldRows = false;

        this._boundScanned = (event) => this.onScanned(event);
        this._boundVisibility = () => this.onVisibilityChange();
        this._boundSheetField = (event) => this.onSheetField(event);

        this.component = await getComponent(this.trayTarget);

        this.component.on('render:finished', () => this.onRendered());
        this.component.on('response:error', (backendResponse, controls) => this.onResponseError(backendResponse, controls));

        this.restoreFromStorage();
    }

    connect() {
        this.element.addEventListener('barcode-scanner:scanned', this._boundScanned);
        document.addEventListener('visibilitychange', this._boundVisibility);
        this.element.addEventListener('focusin', this._boundSheetField);
        this.element.addEventListener('focusout', this._boundSheetField);
    }

    disconnect() {
        this.element.removeEventListener('barcode-scanner:scanned', this._boundScanned);
        document.removeEventListener('visibilitychange', this._boundVisibility);
        this.element.removeEventListener('focusin', this._boundSheetField);
        this.element.removeEventListener('focusout', this._boundSheetField);
        clearTimeout(this.leaving);
        this.behind = null;
    }

    onScanned(event) {
        const code = event.detail && event.detail.code;
        if (!code) {
            return;
        }

        this.enqueue(String(code));
    }

    /**
     * Safari moves the whole page for a field low in the sheet and leaves the page behind it there when the keyboard goes: once no
     * field of the sheet has the cursor the page stands where it was. Once more when the keyboard is gone, while the sheet is
     * still open: after that the page may go to the row that was added. The apps move their page back themselves
     */
    onSheetField(event) {
        if (window.isNativeApp === true || !window.matchMedia('(pointer: coarse)').matches || !event.target.closest('.multiscan-sheet')) {
            return;
        }

        if (event.type === 'focusin') {
            if (isTextField(event.target)) {
                clearTimeout(this.leaving);
                this.behind ??= window.scrollY;
            }

            return;
        }

        clearTimeout(this.leaving);

        const back = (last) => {
            if (this.behind === null || isTextField(document.activeElement)) {
                return;
            }

            if (!last || this.element.querySelector('.multiscan-sheet:not(.d-none)')) {
                goBackTo(this.behind);
            }

            if (last) {
                this.behind = null;
            } else {
                this.leaving = setTimeout(() => back(true), 400);
            }
        };
        this.leaving = setTimeout(() => back(false), 120);
    }

    toggleTyped(event) {
        if (event) {
            event.preventDefault();
        }

        if (!this.hasTypedRowTarget) {
            return;
        }

        const show = this.typedRowTarget.classList.contains('d-none');
        this.typedRowTarget.classList.toggle('d-none', !show);

        if (this.hasTypedToggleTarget) {
            this.typedToggleTarget.classList.toggle('active', show);
            this.typedToggleTarget.setAttribute('aria-expanded', show ? 'true' : 'false');
        }

        if (show && this.hasEanInputTarget) {
            this.eanInputTarget.focus();
        }
    }

    /**
     * Storage form of a code (leading zeros dropped, UPC-A / zero-indicator GTIN-14 folded into
     * EAN-13), mirroring Value\Ean::normalized() - enough to recognise a code already in the tray
     * without a round trip. Anything odd still goes to the server, which validates properly.
     */
    normalize(ean) {
        let digits = String(ean).replace(/\D+/g, '');
        if (digits.length === 12) {
            digits = '0' + digits;
        } else if (digits.length === 14 && digits.startsWith('0')) {
            digits = digits.substring(1);
        }

        return digits.replace(/^0+/, '');
    }

    /**
     * Codes currently in the tray, read from the last render (no request needed to know them)
     */
    trayCodes() {
        const raw = this.trayTarget.getAttribute('data-multiscan-eans') || '';

        return new Map(raw.split(' ').filter(Boolean).map((ean) => [this.normalize(ean), ean]));
    }

    alreadyInTray(ean) {
        const rowEan = this.trayCodes().get(this.normalize(ean));

        if (rowEan === undefined) {
            return false;
        }

        // A code several puzzles share (a multipack) with a puzzle not in the tray yet: scanning it
        // again adds the next one - the server decides
        const open = (this.trayTarget.getAttribute('data-multiscan-open-eans') || '').split(' ').filter(Boolean);
        if (open.some((code) => this.normalize(code) === this.normalize(ean))) {
            return false;
        }

        // Friendly, not an error: the row it already has pulses, a short buzz and note
        const row = this.trayTarget.querySelector(`[data-multiscan-row-ean="${rowEan}"]`);
        if (row) {
            this.pulse(row);
            const name = row.querySelector('.fw-medium');
            say(this.duplicateMessageValue.replace('%name%', name ? name.textContent.trim() : ean), 'info');
        } else {
            say(this.duplicateMessageValue.replace('%name%', ean), 'info');
        }

        this.scannerFeedback('duplicate');

        return true;
    }

    submitTyped(event) {
        if (event) {
            event.preventDefault();
        }

        if (!this.hasEanInputTarget) {
            return;
        }

        const value = this.eanInputTarget.value.trim();
        if (value === '') {
            return;
        }

        this.eanInputTarget.value = '';
        this.enqueue(value);
    }

    enqueue(ean) {
        // A code already in the tray, or already waiting in the queue, never costs a request
        if (this.alreadyInTray(ean)) {
            return;
        }

        const normalized = this.normalize(ean);
        if (this.queue.some((job) => this.normalize(job.ean) === normalized) || (this.inflight && this.normalize(this.inflight.ean) === normalized)) {
            this.scannerFeedback('duplicate');
            return;
        }

        this.queue.push({ ean, attempts: 0 });
        this.drain();
    }

    async drain() {
        if (this.draining) {
            return;
        }

        this.draining = true;

        try {
            while (this.queue.length > 0) {
                const job = this.queue.shift();
                this.inflight = job;
                const component = this.component || await getComponent(this.trayTarget);

                try {
                    // A failed fetch (connection dropped) leaves the Live Component with a request
                    // pending forever and every later action silently queued behind it. Do not hang
                    // the queue on it: tell the person to reload instead of scanning into the void.
                    await Promise.race([
                        component.action('scan', { ean: job.ean }),
                        new Promise((_, reject) => window.setTimeout(() => reject(new Error('stall')), this.constructor.STALL_MS)),
                    ]);
                } catch (error) {
                    if (error && error.message === 'stall') {
                        this.queue = [];
                        say(this.connectionLostMessageValue, 'error');
                        this.scannerFeedback('error');
                    }
                    // HTTP errors are handled in onResponseError (retry); a rejection must not stop the queue
                }

                this.inflight = null;
            }
        } finally {
            this.draining = false;
        }
    }

    onResponseError(backendResponse, controls) {
        // Never render the framework's error modal on a scanning page
        controls.displayError = false;

        const status = backendResponse && backendResponse.response ? backendResponse.response.status : 0;

        if (this.creating) {
            // The tray and the photo are untouched - "Add puzzle" simply works again
            say(this.createFailedMessageValue, 'error');
            return;
        }

        if (status === 403) {
            say(this.forbiddenMessageValue, 'error');
            this.queue = [];
            return;
        }

        const job = this.inflight;

        if (job && job.attempts < 3) {
            job.attempts += 1;
            const delay = 500 * Math.pow(2, job.attempts - 1);
            // Put it back in front of the queue after a short backoff - the code is never lost
            window.setTimeout(() => {
                this.queue.unshift(job);
                this.drain();
            }, delay);
            return;
        }

        say(this.checkFailedMessageValue, 'error');
        this.scannerFeedback('error');
    }

    /**
     * The collection picker sits in data-live-ignore (Tom Select survives re-renders), so a target the server changes
     * (Move empties an inherited one, Add gets its default back) is put into it here - silently, no change event, so
     * the model is not sent back.
     */
    syncCollectionPicker(wanted) {
        const tomSelect = this.element.querySelector('#multiscan-collection')?.tomselect;

        if (!tomSelect || tomSelect.getValue() === wanted) {
            return;
        }

        if (wanted === '') {
            tomSelect.clear(true);
            return;
        }

        if (!tomSelect.options[wanted]) {
            tomSelect.addOption({ value: wanted, text: wanted, created: true });
        }

        tomSelect.setValue(wanted, true);
    }

    onRendered() {
        this.saveToStorage();
        this.syncPhotos();
        this.startSheet();
        this.showRefusal();

        if (this.trayTarget.querySelector('.multiscan-sheet:not(.d-none)') !== null) {
            this.leaveTypedCode();
        }

        const tray = this.trayTarget;
        this.syncCollectionPicker(tray.getAttribute('data-multiscan-collection-id') ?? '');
        const notice = tray.getAttribute('data-multiscan-notice') || '';
        const ean = tray.getAttribute('data-multiscan-notice-ean') || '';
        const name = tray.getAttribute('data-multiscan-notice-name') || '';
        const rowKey = tray.getAttribute('data-multiscan-notice-row') || '';
        const sheetOpen = tray.getAttribute('data-multiscan-sheet-open') === '1';

        if (sheetOpen) {
            this.scannerPause();
        } else {
            this.scannerResume();
        }

        // One of the tray's sheets may have opened or closed: the apps' Back (open_overlays.js)
        document.dispatchEvent(new CustomEvent('msp:overlay-changed'));

        if (notice === '') {
            return;
        }

        // Model updates re-render with the last notice still set: the server bumps a sequence
        // number for every new notice, so each one is reacted to exactly once
        const seq = tray.getAttribute('data-multiscan-notice-seq') || '';
        if (seq === this.lastNoticeSeq) {
            return;
        }
        this.lastNoticeSeq = seq;

        switch (notice) {
            case 'found':
            case 'chosen':
            case 'linked':
            case 'created':
                this.forgetPhoto(ean);
                this.scannerFeedback('found');
                this.highlightRow(rowKey);
                break;
            case 'suggested':
                this.scannerFeedback('found');
                this.highlightRow(rowKey);
                say(this.suggestedMessageValue, 'success');
                break;
            case 'duplicate':
                this.pulse(rowKey ? document.getElementById('multiscan-row-' + rowKey) : null);
                this.scannerFeedback('duplicate');
                say(this.duplicateMessageValue.replace('%name%', name || ean), 'info');
                break;
            case 'ambiguous':
                this.leaveTypedCode();
                this.scannerFeedback('unknown');
                break;
            case 'unknown':
                this.scannerFeedback('unknown');
                break;
            case 'invalid':
                this.scannerFeedback('invalid');
                say(this.invalidMessageValue.replace('%ean%', ean), 'error');
                break;
            case 'full':
                say(this.fullMessageValue, 'error');
                break;
            case 'rechecked':
                say(counted(this.recheckedMessageValue, name), 'success');
                break;
            case 'restored':
                say(counted(this.restoredMessageValue, name), 'success');
                break;
            default:
                break;
        }
    }

    /**
     * The sheet opens at its top, the search and the form in turn too: the same element stays, scrolled as it was. No
     * `autofocus` on the search - the browser scrolled the words above it away. A phone gets no cursor, it brought no keyboard
     */
    startSheet() {
        const { multiscanSheetOpen, multiscanSheetEan, multiscanQuickAddOpen } = this.trayTarget.dataset;
        const sheet = multiscanSheetOpen === '1' ? `${multiscanSheetEan} ${multiscanQuickAddOpen}` : '';

        if (sheet === this.sheet) {
            return;
        }

        this.sheet = sheet;
        // The tray draws its hidden list of actions first, that one scrolls in a part of the same class
        const body = this.trayTarget.querySelector('[data-multiscan-resolve]');

        if (sheet === '' || body === null) {
            return;
        }

        body.scrollTop = 0;

        if (window.matchMedia('(hover: hover)').matches) {
            body.querySelector('#multiscan-resolve-query')?.focus({ preventScroll: true });
        }
    }

    /**
     * A phone's keyboard, up for the typed code, stood over the sheet or the question that code brought and wrote on into the
     * field behind: the cursor leaves that field. Nothing gives it back - the keyboard would jump up by itself. A code that
     * is found asks nothing and keeps the keyboard for the next one. With a mouse the cursor stays or goes to the search
     */
    leaveTypedCode() {
        if (this.typesOnPhone()) {
            this.eanInputTarget.blur();
        }
    }

    /** The code's field has the cursor, and so the keyboard is up */
    typesOnPhone() {
        return this.hasEanInputTarget
            && document.activeElement === this.eanInputTarget
            && !window.matchMedia('(hover: hover)').matches;
    }

    /**
     * An iPhone's number keyboard has no Enter: the button beside the field sends the code, and its press would take the
     * cursor and the keyboard away before the answer says whether they stay (leaveTypedCode())
     */
    keepTyping(event) {
        if (this.typesOnPhone()) {
            event.preventDefault();
        }
    }

    /**
     * "Not found" sheet: its error line stands on top of a part that scrolls, and whoever filled in the form is at the photo
     * below - without this a refused "Add puzzle" looks as if nothing had happened. Once for every error: a field changed
     * later renders the same line again and must not take the player away from it
     */
    showRefusal() {
        const line = this.trayTarget.querySelector('[data-multiscan-refusal]');
        const words = line ? line.textContent.trim() : '';

        if (words !== '' && words !== this.refusal) {
            this.showInSheet(line);
        }

        this.refusal = words;
    }

    /** Only the sheet's own part scrolls, never the page behind it */
    showInSheet(element) {
        const body = element ? element.closest('.multiscan-sheet-body') : null;

        if (!body) {
            return;
        }

        const by = sheetDelta(element.getBoundingClientRect(), body.getBoundingClientRect());

        if (by !== 0) {
            body.scrollBy({ top: by, behavior: scrollBehavior() });
        }
    }

    /**
     * The freshly added row is the success signal: green sweep, and on screen even on a phone
     */
    highlightRow(rowKey) {
        const row = rowKey ? document.getElementById('multiscan-row-' + rowKey) : null;
        if (!row) {
            return;
        }

        row.classList.remove('is-added');
        void row.offsetWidth;
        row.classList.add('is-added');
        window.setTimeout(() => row.classList.remove('is-added'), 1700);

        if (this.typesOnPhone()) {
            this.showAboveKeyboard(row);
            return;
        }

        const rect = row.getBoundingClientRect();
        if (rect.top < 0 || rect.bottom > window.innerHeight - 120) {
            row.scrollIntoView({ block: 'nearest', behavior: scrollBehavior() });
        }
    }

    /**
     * The keyboard stays for the next code: the page moves only as far as the row is behind it, or behind the bar of actions,
     * and never so far that the code's field goes under the head
     */
    showAboveKeyboard(row) {
        const viewport = window.visualViewport;
        const top = viewport ? visibleClientTop(viewport, window.scrollY) : 0;
        const bar = this.trayTarget.querySelector('.multiscan-action-bar')?.getBoundingClientRect().top ?? Infinity;
        const end = Math.min(top + (viewport?.height ?? window.innerHeight), bar);
        const box = row.getBoundingClientRect();

        if (box.bottom > end) {
            goOn(this.eanInputTarget, keepDelta(this.eanInputTarget.getBoundingClientRect(), box, Math.max(top, headHeight()), end));
        }
    }

    /**
     * The row a repeated scan points at pulses
     */
    pulse(row) {
        if (!row) {
            return;
        }

        row.classList.remove('is-pulse');
        void row.offsetWidth;
        row.classList.add('is-pulse');
        window.setTimeout(() => row.classList.remove('is-pulse'), 1200);
    }

    onVisibilityChange() {
        if (document.visibilityState !== 'visible' || !this.component) {
            return;
        }

        const unknown = parseInt(this.trayTarget.getAttribute('data-multiscan-unknown-count') || '0', 10);
        if (unknown > 0) {
            this.component.action('recheckUnknown');
        }
    }

    // ------------------------------------------------------------------ quick-add photo

    async photoPicked(event) {
        const input = event.currentTarget;
        const file = input.files && input.files[0];
        const box = input.closest('.multiscan-photo');
        const ean = box ? box.getAttribute('data-multiscan-photo-for') : '';

        if (!file || !ean) {
            return;
        }

        this.renderPhoto(box, null, true);

        // A photo of 0 bytes, or one the browser cannot read: not kept - the photo taken before (if any) stays
        const unreadable = await this.unreadable(file);

        if (unreadable !== null) {
            input.value = '';
            this.renderPhoto(box, this.photos.get(ean) || null, false);
            this.photoUnreadable(ean, unreadable.unreadable, 'pick', unreadable.error, file);
            return;
        }

        this.clearPhotoUnreadable(box);
        // What its EXIF says is read before shrinking - the canvas drops it (docs/features/upload-image-metadata.md)
        const [prepared, read] = await Promise.all([
            compressedOrOriginal(file),
            shouldCompress(file) ? readPhotoMetadata(file) : Promise.resolve(null),
        ]);
        // Only for a shrunk photo - one sent as picked has its own EXIF, the server reads it
        const metadata = prepared !== file ? read : null;
        input.value = '';

        this.keepPhoto(box, ean, prepared, metadata);
    }

    /** A sideways photo turned by a quarter: kept and uploaded like one taken again */
    async turnPhoto(event) {
        const button = event.currentTarget;
        const box = button.closest('.multiscan-photo');
        const ean = box ? box.getAttribute('data-multiscan-photo-for') : '';
        const photo = ean ? this.photos.get(ean) : null;

        if (!photo || this.creating) {
            return;
        }

        button.disabled = true;

        try {
            const { turnedPhoto } = await import('../photo_turn.js');
            // Read before the turn: the canvas drops the EXIF
            const metadata = photo.metadata || await readPhotoMetadata(photo.file);
            const turned = await turnedPhoto(photo.file);

            // Taken again, saved or gone meanwhile
            if (this.photos.get(ean) === photo && !this.creating) {
                this.keepPhoto(box, ean, turned, metadata);
            }
        } catch (error) {
            // It stays as it is
            console.warn('The photo could not be turned', error);
        } finally {
            button.disabled = false;
        }
    }

    keepPhoto(box, ean, prepared, metadata) {
        const previousToken = this.photos.get(ean)?.upload?.token || null;
        this.forgetPhoto(ean);

        const photo = { file: prepared, url: URL.createObjectURL(prepared), upload: null, withFile: false, metadata };

        if (this.uploadUrlValue !== '') {
            photo.upload = new PhotoUpload(prepared, {
                startUrl: this.uploadUrlValue,
                csrfToken: this.uploadCsrfTokenValue,
                reportUrl: this.reportUrlValue,
                field: 'multiscan',
                replaces: previousToken,
                metadata,
                onChange: (changed) => {
                    // The server called it empty: sending it with the action instead would never arrive
                    if (!this.dropPhotoCalledEmpty(ean, changed)) {
                        this.renderUploadStatus(ean);
                    }
                },
            });
        }

        this.photos.set(ean, photo);
        this.renderPhoto(box, photo, false);
    }

    // ------------------------------------------------------------------ a photo the phone cannot read

    /** {unreadable, error} of a photo that is empty or cannot be read, else null - also when the check itself fails */
    async unreadable(file) {
        try {
            const probe = await probePhoto(file);

            return probe && probe.unreadable !== null ? probe : null;
        } catch (error) {
            return null;
        }
    }

    photoBox(ean) {
        const box = this.trayTarget.querySelector('.multiscan-photo');

        return box && box.getAttribute('data-multiscan-photo-for') === ean ? box : null;
    }

    /** The note under the photo button (its box is data-live-ignore) and the report - never throws */
    photoUnreadable(ean, reason, detectedOn, errorText, file) {
        try {
            const box = this.photoBox(ean);

            if (box && this.photoUnreadableMessageValue !== '') {
                let note = box.querySelector('[data-multiscan-photo-unreadable]');

                if (!note) {
                    note = createNotice('problem', '');
                    note.classList.add('mt-2');
                    note.setAttribute('role', 'alert');
                    box.append(note);
                }

                note.setAttribute('data-multiscan-photo-unreadable', ean);
                note.querySelector('.notice-words > p').textContent = this.photoUnreadableMessageValue;
                this.showInSheet(note);
            }

            reportPhotoUpload(this.reportUrlValue, {
                event: 'photo_dropped',
                reason,
                detectedOn,
                field: 'multiscan',
                bytes: file && typeof file.size === 'number' ? file.size : undefined,
                error: errorText || undefined,
            });
        } catch (error) {
            // The photo is not kept - that is what matters
        }
    }

    /** @param {string|null} keepFor the code whose note stays (null = none) */
    clearPhotoUnreadable(box, keepFor = null) {
        try {
            box.querySelectorAll('[data-multiscan-photo-unreadable]').forEach((note) => {
                if (keepFor === null || note.getAttribute('data-multiscan-photo-unreadable') !== keepFor) {
                    note.remove();
                }
            });
        } catch (error) {
            // A stale note is no reason to stop
        }
    }

    /** true when the photo was let go: its background upload was refused as `empty` */
    dropPhotoCalledEmpty(ean, upload) {
        try {
            const photo = this.photos.get(ean);

            if (!photo || photo.upload !== upload || upload.state !== 'failed' || upload.refusal !== 'empty') {
                return false;
            }

            this.letGoOfUnreadablePhoto(ean, photo, 'empty', 'start', null);

            return true;
        } catch (error) {
            return false;
        }
    }

    /** true when the photo was let go: about to travel with the action as a file, and the browser cannot read it */
    async dropPhotoIfUnreadable(ean, photo) {
        try {
            // Let go while "Add puzzle" waited for its upload (refused as empty)
            if (photo.unreadable) {
                return true;
            }

            const unreadable = await this.unreadable(photo.file);

            if (photo.unreadable) {
                return true;
            }

            if (unreadable === null) {
                return false;
            }

            if (this.photos.get(ean) === photo) {
                this.letGoOfUnreadablePhoto(ean, photo, unreadable.unreadable, 'save', unreadable.error);
            }

            return true;
        } catch (error) {
            return false;
        }
    }

    letGoOfUnreadablePhoto(ean, photo, reason, detectedOn, errorText) {
        photo.unreadable = true;
        this.forgetPhoto(ean);

        const box = this.photoBox(ean);
        if (box) {
            this.renderPhoto(box, null, false);
        }

        this.renderUploadStatus(ean);
        this.photoUnreadable(ean, reason, detectedOn, errorText, photo.file);
    }

    /** The background upload's line under the quick-add photo - its box is data-live-ignore, so it survives re-renders */
    renderUploadStatus(ean) {
        const box = this.trayTarget.querySelector('.multiscan-photo');
        const status = box ? box.querySelector('.multiscan-photo-upload') : null;

        if (!status || box.getAttribute('data-multiscan-photo-for') !== ean) {
            return;
        }

        const photo = this.photos.get(ean);
        const upload = photo ? photo.upload : null;
        const texts = this.uploadTextsValue;

        if (!upload || photo.withFile) {
            status.textContent = '';
            return;
        }

        let line;

        if (upload.state === 'done') {
            line = texts.done || '';
        } else if (upload.state === 'failed') {
            line = texts.with_form || '';
        } else if (upload.waitingUntil !== null) {
            line = navigator.onLine === false ? (texts.waiting || '') : (texts.retrying || '');
        } else {
            line = ((upload.elapsedMs > 10000 ? texts.uploading_slow : texts.uploading) || '').replace('%percent%', String(upload.percent));
        }

        status.textContent = line;
    }

    async createPuzzle(event) {
        event.preventDefault();

        if (this.creating || !this.component) {
            return;
        }

        const ean = this.trayTarget.getAttribute('data-multiscan-sheet-ean') || '';
        const photo = this.photos.get(ean);

        if (!photo) {
            // No photo yet: the button takes it - the camera opens, nothing is sent. Its field may be below the sheet's
            // edge: who closes the camera without a photo sees what is missing
            this.showInSheet(this.photoBox(ean));
            const input = this.trayTarget.querySelector('.multiscan-photo input[type="file"]');
            if (input) {
                input.click();
            }
            return;
        }

        this.creating = true;
        this.refusal = '';
        const button = event.currentTarget;
        button.disabled = true;

        // Uploaded in the background: wait for it (its line shows the progress), resumed if it gave up on the connection
        let token = '';

        if (photo.upload && !photo.withFile) {
            photo.upload.resumeForSubmit();
            await photo.upload.done;
            token = photo.upload.state === 'done' && photo.upload.token ? photo.upload.token : '';
        }

        // About to travel with the action as a file: a photo the browser cannot read would never arrive - another one
        // is asked for instead (a new puzzle needs its box photo)
        if (token === '' && await this.dropPhotoIfUnreadable(ean, photo)) {
            this.creating = false;

            if (button.isConnected) {
                button.disabled = false;
            }

            return;
        }

        if (token === '') {
            // A throw-away input per attempt: the Live Component empties the input it uploaded from after
            // every answer, even a failed one - the photo itself stays here for the next try
            const upload = document.createElement('input');
            upload.type = 'file';
            const transfer = new DataTransfer();
            transfer.items.add(photo.file);
            upload.files = transfer.files;
            this.component.files('photo', upload);
        }

        try {
            await Promise.race([
                this.component.action('createPuzzle', {
                    ...(token !== '' ? { photoToken: token } : {}),
                    ...(photo.metadata ? { photoMetadata: JSON.stringify(photo.metadata) } : {}),
                }),
                new Promise((_, reject) => window.setTimeout(() => reject(new Error('stall')), this.constructor.CREATE_STALL_MS)),
            ]);

            // Still open for this code = refused; should the server not have found the uploaded photo, the next try
            // sends the file itself
            if (token !== '' && this.trayTarget.getAttribute('data-multiscan-sheet-ean') === ean) {
                photo.withFile = true;
                this.renderUploadStatus(ean);
            }
        } catch (error) {
            if (error && error.message === 'stall') {
                // The request hangs (connection dropped): after a reload the tray comes back from storage
                say(this.connectionLostMessageValue, 'error');
            }
        } finally {
            this.creating = false;
            // After a success the sheet is gone; after a failure the button must work again
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    /**
     * Re-renders replace the quick-add markup; put the kept photo back into it, and let go of
     * photos whose row is gone
     */
    syncPhotos() {
        const inTray = new Set((this.trayTarget.getAttribute('data-multiscan-eans') || '').split(' ').filter(Boolean));

        for (const ean of Array.from(this.photos.keys())) {
            if (!inTray.has(ean)) {
                this.forgetPhoto(ean);
            }
        }

        const box = this.trayTarget.querySelector('.multiscan-photo');
        if (box) {
            const ean = box.getAttribute('data-multiscan-photo-for') || '';
            this.renderPhoto(box, this.photos.get(ean) || null, false);
            this.renderUploadStatus(ean);
            // The note of another code's photo
            this.clearPhotoUnreadable(box, ean);
        }
    }

    renderPhoto(box, photo, working) {
        const empty = box.querySelector('.multiscan-photo-empty');
        const taken = box.querySelector('.multiscan-photo-taken');
        const spinner = box.querySelector('.multiscan-photo-working');
        const preview = box.querySelector('.multiscan-photo-preview');

        if (spinner) {
            spinner.classList.toggle('d-none', !working);
        }
        if (empty) {
            empty.classList.toggle('d-none', Boolean(photo) || working);
        }
        if (taken) {
            taken.classList.toggle('d-none', !photo || working);
            taken.classList.toggle('d-flex', Boolean(photo) && !working);
        }
        if (preview && photo && preview.getAttribute('src') !== photo.url) {
            preview.setAttribute('src', photo.url);
        }
    }

    forgetPhoto(ean) {
        const photo = this.photos.get(ean);
        if (photo) {
            if (photo.upload && photo.upload.state === 'uploading') {
                photo.upload.abort();
            }
            URL.revokeObjectURL(photo.url);
            this.photos.delete(ean);
        }
    }

    // ------------------------------------------------------------------ tray persistence

    // localStorage, not sessionStorage (2026-12-09, a player lost her pile going to the search and back): it outlives
    // the tab, another tab or app screen, and a page the phone dropped while the camera had it
    storage() {
        try {
            return this.hasStorageKeyValue && this.storageKeyValue !== '' ? window.localStorage : null;
        } catch (error) {
            return null;
        }
    }

    // A tray kept by the earlier sessionStorage mirror (pages open across the deploy) - read once, then moved
    legacyStorage() {
        try {
            return this.hasStorageKeyValue && this.storageKeyValue !== '' ? window.sessionStorage : null;
        } catch (error) {
            return null;
        }
    }

    saveToStorage() {
        const storage = this.storage();
        if (!storage || !this.component) {
            return;
        }

        try {
            const doneKeys = this.component.getData('doneKeys') || [];
            const allRows = this.component.getData('rows') || [];
            const rows = allRows.map((row) => ({ ean: row.ean, puzzleId: row.puzzleId, done: doneKeys.includes(row.key),
                // A scanned box: which one, and whether this puzzle was unticked in it
                ...(row.boxId ? { box: row.boxId, leftOut: row.state === 'left_out' } : {}),
                // What the code can still bring in - without what was taken out
                ...(row.puzzleId ? { offers: [...(row.candidateIds || []), ...(row.boxIds || [])] } : {}) }));

            // The older per-tab copy is never read again once this one is written
            const legacy = this.legacyStorage();
            if (legacy) {
                legacy.removeItem(this.storageKeyValue);
            }

            if (rows.length === 0) {
                // Only a tray this page held was emptied here (Clear all, the last row removed) - an empty tray in
                // another tab must never wipe the pile kept for the player
                if (this.heldRows) {
                    storage.removeItem(this.storageKeyValue);
                    this.heldRows = false;
                }
                return;
            }

            this.heldRows = true;

            const tray = this.trayTarget;
            const sheetEan = tray.getAttribute('data-multiscan-sheet-ean') || '';
            const sheetRowKey = this.component.getData('resolvingRow');
            const sheetRow = sheetRowKey ? allRows.find((row) => row.key === sheetRowKey) : null;

            storage.setItem(this.storageKeyValue, JSON.stringify({
                savedAt: Date.now(),
                rows,
                action: this.component.getData('action'),
                collectionId: this.component.getData('collectionId'),
                collectionPicked: this.component.getData('collectionPicked'),
                sheet: sheetEan === '' ? null : {
                    ean: sheetEan,
                    quickAddOpen: tray.getAttribute('data-multiscan-quick-add-open') === '1',
                    quickAddId: tray.getAttribute('data-multiscan-quick-add-id') || null,
                    name: this.component.getData('newName'),
                    pieces: this.component.getData('newPiecesCount'),
                    brand: this.component.getData('newBrand'),
                    brandName: this.component.getData('newBrandName'),
                    // "Not this puzzle?": the puzzles ruled out and the row it was opened for
                    rejected: this.component.getData('rejectedIds') || [],
                    rowPuzzleId: sheetRow ? sheetRow.puzzleId : null,
                },
            }));
        } catch (error) {
            // Storage full or blocked: the tray still works, it just cannot survive a reload
        }
    }

    restoreFromStorage() {
        const storage = this.storage();
        if (!storage || !this.component || (this.trayTarget.getAttribute('data-multiscan-eans') || '') !== '') {
            return;
        }

        try {
            let raw = storage.getItem(this.storageKeyValue);
            const legacy = this.legacyStorage();
            if (!raw && legacy) {
                raw = legacy.getItem(this.storageKeyValue);
            }
            if (!raw) {
                return;
            }

            const saved = JSON.parse(raw);
            if (!saved || !Array.isArray(saved.rows) || saved.rows.length === 0
                || Date.now() - (saved.savedAt || 0) > this.constructor.STORAGE_MAX_AGE_MS) {
                storage.removeItem(this.storageKeyValue);
                return;
            }

            this.component.action('restore', { state: raw });
        } catch (error) {
            // Unreadable leftovers: start with an empty tray
        }
    }

    scannerController() {
        if (!this.hasScannerTarget) {
            return null;
        }

        return this.application.getControllerForElementAndIdentifier(this.scannerTarget, 'barcode-scanner');
    }

    scannerFeedback(kind) {
        const scanner = this.scannerController();
        if (scanner && typeof scanner.feedback === 'function') {
            scanner.feedback(kind);
        }
    }

    scannerPause() {
        window.dispatchEvent(new CustomEvent('barcode-scan:pause'));
    }

    scannerResume() {
        window.dispatchEvent(new CustomEvent('barcode-scan:resume'));
    }
}
