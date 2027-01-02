import { Controller } from '@hotwired/stimulus';
import { photoToSend, shouldCompress } from '../image_compression.js';
import { PhotoUpload, photoType, reportPhotoUpload } from '../photo_upload.js';
import { readPhotoMetadata, rememberPhotoMetadata, photoMetadataOf } from '../photo_metadata.js';
import { chooseTranslation } from '../translation_choice.js';
import { progressLine } from '../progress_line.js';
import { onlySetAside } from '../form_set_aside.js';

// PhotoUploadLimits::MIME_TYPES - what the form's own field takes
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif', 'image/avif'];
const SLOW_UPLOAD_AFTER_MS = 10000;

/**
 * Up to 5 photos of a result in the add/edit-time form (templates/result_photos/_form_row.html.twig,
 * docs/features/result-photos.md). One row of tiles: the first photo is the cover, × takes a photo out, a tap on
 * another photo makes it the cover (on a computer the tiles are dragged into order and photos dropped on the row).
 *
 * Every photo is shrunk and uploaded in the background the moment it is picked (assets/photo_upload.js), with its own
 * progress / Waiting / "Tap to try again" on its tile. Nothing here may stop the form:
 *
 * - the form's own field (`finishedPuzzlesPhoto`) is the picker and keeps carrying the cover the way it always did - on
 *   the add form as its token (`photo_stash[finishedPuzzlesPhoto]`), or as the file itself when its upload could not
 *   work (the plain form is the floor);
 * - photos 2-5 travel only as tokens: one whose upload could not work is left out (`result_photos_left_out`) and the
 *   next page says so;
 * - right before the request the row writes `result_photos_present` + `result_photos[]` (ResultPhotoRef) - asked by
 *   submit_prevention_controller.js (`result-photos:commit`), which also waits for the row's uploads
 *   (`result-photos:collect`). Without this script there are no such inputs and the form saves one photo, as before.
 *
 * Photos are shrunk one at a time (`queue`): each one is decoded whole into a canvas, and five 24 MP photos decoded at
 * once can make a phone's web view (the apps) kill the page - and what was typed into the form with it. A freshly picked
 * photo can be cropped / turned like the form's single photo always could (image_editor_controller.js, not in the modal).
 */
export default class extends Controller {
    static targets = ['list', 'tile', 'addTile', 'cameraTile', 'cameraInput', 'input', 'dropzone', 'status', 'error', 'refs', 'coverToken', 'help', 'publicSwitch', 'photoIcon', 'emptyTile', 'partName'];

    static values = {
        max: { type: Number, default: 5 },
        editing: { type: Boolean, default: false },
        camera: { type: Boolean, default: false },
        maxFileBytes: { type: Number, default: 0 },
        uploadUrl: { type: String, default: '' },
        uploadCsrfToken: { type: String, default: '' },
        reportUrl: { type: String, default: '' },
        texts: { type: Object, default: {} },
    };

    /** What the upload's log calls these photos */
    get uploadField() {
        return 'resultPhotos';
    }

    connect() {
        this.form = this.element.closest('form');
        this.dragged = null;
        // Crop / turn, where the form's single photo had it: the page's image editor, never in the modal (no modal on a modal)
        this.editable = this.element.closest('[data-controller~="image-editor"]') !== null && this.element.closest('#modal-frame') === null;

        // A form that was only set aside (form_set_aside.js) goes on with the photos it has
        const setAside = this.setAside === true;
        this.setAside = false;

        if (!setAside) {
            this.tiles = [];
            this.committedFile = null;
            this.queue = Promise.resolve();
        }

        for (const element of setAside ? [] : this.tileTargets) {
            this.tiles.push({
                element,
                kind: element.dataset.path ? 'stored' : 'kept',
                path: element.dataset.path || null,
                token: element.dataset.token || null,
                file: null,
                source: null,
                upload: null,
                url: '',
                ready: Promise.resolve(),
                pending: null,
            });
        }

        // The kept cover's token is written again with every commit - kept where the commit writes it
        for (const hidden of this.coverTokenTargets) {
            this.refsTarget.append(hidden);
        }

        this.pointer = window.matchMedia ? window.matchMedia('(pointer: fine)').matches : false;
        this.element.classList.add(this.pointer ? 'result-photos-pointer' : 'result-photos-touch');
        this.inputTarget.classList.add('d-none');

        // "Take photo" where the picker has no camera (the template says where): the Android app's shell when its
        // camera works, and Chrome on Android, whose photo picker for image/* has none (docs/features/result-photos.md)
        this.camera = this.hasCameraTileTarget && this.hasCameraInputTarget
            && (this.cameraValue || /Android/i.test(navigator.userAgent || ''));

        this.onPicked = (event) => this.picked(event);
        this.onPhotoTaken = (event) => this.photoTaken(event);
        this.onCollect = (event) => this.collect(event);
        this.onCommit = (event) => this.commit(event);
        this.onSubmit = () => this.commit();
        this.onPairChanged = () => this.render();
        this.onDragOver = (event) => this.draggedOver(event);
        this.onDragLeave = (event) => this.draggedOut(event);
        this.onDrop = (event) => this.dropped(event);

        this.inputTarget.addEventListener('change', this.onPicked);
        if (this.hasCameraInputTarget) {
            this.cameraInputTarget.addEventListener('change', this.onPhotoTaken);
        }
        this.element.addEventListener('dragover', this.onDragOver);
        this.element.addEventListener('dragleave', this.onDragLeave);
        this.element.addEventListener('drop', this.onDrop);

        if (this.form) {
            this.form.addEventListener('result-photos:collect', this.onCollect);
            this.form.addEventListener('result-photos:commit', this.onCommit);
            this.form.addEventListener('submit', this.onSubmit);
            this.form.addEventListener('result-photos:pair-changed', this.onPairChanged);
        }

        this.render();
    }

    disconnect() {
        this.inputTarget.removeEventListener('change', this.onPicked);
        if (this.hasCameraInputTarget) {
            this.cameraInputTarget.removeEventListener('change', this.onPhotoTaken);
        }
        this.element.removeEventListener('dragover', this.onDragOver);
        this.element.removeEventListener('dragleave', this.onDragLeave);
        this.element.removeEventListener('drop', this.onDrop);

        if (this.form) {
            this.form.removeEventListener('result-photos:collect', this.onCollect);
            this.form.removeEventListener('result-photos:commit', this.onCommit);
            this.form.removeEventListener('submit', this.onSubmit);
            this.form.removeEventListener('result-photos:pair-changed', this.onPairChanged);
        }

        this.setAside = onlySetAside(this.element, () => this.forgetTiles());

        if (!this.setAside) {
            this.forgetTiles();
        }
    }

    /** The form is gone (saved, or replaced by the refused one - whose photos the server kept) */
    forgetTiles() {
        for (const tile of this.tiles) {
            tile.upload?.abort();

            if (tile.url) {
                URL.revokeObjectURL(tile.url);
            }
        }

        this.tiles = [];
    }

    // ------------------------------------------------------------------ picking

    choose(event) {
        event?.preventDefault();
        this.inputTarget.click();
    }

    takePhoto(event) {
        event?.preventDefault();

        if (this.hasCameraInputTarget) {
            this.cameraInputTarget.click();
        }
    }

    /** A photo from the camera joins the row like a picked one - the camera's input itself is never sent (no name) */
    photoTaken(event) {
        event.stopPropagation();

        const files = [...(this.cameraInputTarget.files || [])];

        try {
            this.cameraInputTarget.value = '';
        } catch (error) {
            // An old browser keeps the photo - the input has no name, nothing of it is sent
        }

        this.addFiles(files);
    }

    picked(event) {
        // The row uploads its photos itself - submit_prevention_controller.js must not start its own upload of them
        event.stopPropagation();

        const files = [...(this.inputTarget.files || [])];

        this.committedFile = null;

        try {
            this.inputTarget.value = '';
        } catch (error) {
            // An old browser keeps the files - the commit sets the field anyway
        }

        this.addFiles(files);
    }

    addFiles(files) {
        this.showError('');

        const room = this.maxValue - this.tiles.length;
        const images = files.filter((file) => IMAGE_TYPES.includes(photoType(file)));

        if (images.length < files.length) {
            this.showError(this.textsValue.not_image || '');
        }

        if (images.length > room) {
            this.showError(this.translate('too_many', images.length - Math.max(room, 0)).replace('%max%', String(this.maxValue)));
        }

        for (const file of images.slice(0, Math.max(room, 0))) {
            this.add(file);
        }

        this.render();
    }

    add(file) {
        const element = document.createElement('li');
        element.className = 'result-photos-tile is-preparing';
        element.setAttribute(`data-${this.identifier}-target`, 'tile');

        // Not a <button>: Firefox starts no drag on one (the tiles are dragged into order with a mouse)
        const body = document.createElement('div');
        body.className = 'result-photos-tile-body';
        body.setAttribute('role', 'button');
        body.tabIndex = 0;
        body.setAttribute('data-action', `click->${this.identifier}#tapped keydown->${this.identifier}#keyed`);

        const cover = document.createElement('span');
        cover.className = 'label-pill result-photos-cover';
        const coverWord = document.createElement('span');
        coverWord.textContent = this.textsValue.cover || '';
        cover.append(coverWord);

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'result-photos-remove btn-close';
        remove.setAttribute('aria-label', this.textsValue.remove || '');
        remove.setAttribute('data-action', `${this.identifier}#remove`);

        const state = document.createElement('span');
        state.className = 'result-photos-state';

        element.append(body, cover, remove, state, progressLine('progress-line--photo result-photos-progress').element);

        if (this.editable) {
            const edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'result-photos-edit';
            edit.setAttribute('aria-label', this.textsValue.edit || '');
            edit.setAttribute('title', this.textsValue.edit || '');
            edit.setAttribute('data-action', `${this.identifier}#edit`);
            edit.append(Object.assign(document.createElement('i'), { className: 'bi bi-crop' }));
            edit.firstChild.setAttribute('aria-hidden', 'true');
            element.append(edit);
        }

        this.listTarget.insertBefore(element, this.firstAddTile());

        const tile = { element, kind: 'new', path: null, token: null, file: null, source: file, upload: null, url: '', ready: null, pending: null };
        this.tiles.push(tile);
        this.lostWhileSaving = 0;

        this.enqueue(tile, file);
    }

    /**
     * One photo after another (see the class): `tile.ready` settles when this tile's photo is shrunk and its upload
     * started - never rejects, and a failure never stops the photos after it
     */
    enqueue(tile, file) {
        tile.ready = this.queue.then(() => this.prepare(tile, file)).catch(() => {
            // Never in the way of the form: the tile goes
            try {
                this.drop(tile);
            } catch (error) {
                // nothing more to do
            }
        });

        this.queue = tile.ready;
    }

    /** The tile's picture - made again when a HEIC outside Safari had none */
    previewOf(tile) {
        const body = tile.element.querySelector('.result-photos-tile-body');
        let image = body.querySelector('img');

        if (!image) {
            image = document.createElement('img');
            image.alt = '';
            body.replaceChildren(image);
        }

        image.addEventListener('error', () => {
            // A HEIC outside Safari has no preview - the photo is still there
            image.replaceWith(...(this.hasPhotoIconTarget ? [this.photoIconTarget.content.cloneNode(true)] : []));
        }, { once: true });

        return image;
    }

    /** Shrunk like every photo (2000 px, JPEG 0.85) with what its EXIF said kept aside, then uploaded */
    async prepare(tile, file) {
        // Taken off the row (or the form gone) while waiting its turn - nothing to shrink
        if (!this.tiles.includes(tile)) {
            return;
        }

        // A cropped photo carries what its original said (image_editor_controller.js) - read only for a fresh one
        const reading = photoMetadataOf(file) ?? (shouldCompress(file) ? readPhotoMetadata(file) : null);
        const sending = await photoToSend(file);
        const prepared = sending.file;

        if (sending.shrunk) {
            rememberPhotoMetadata(prepared, await reading);
        }

        if (!this.tiles.includes(tile)) {
            return;
        }

        // Empty, or the phone cannot read it: said now, not at Save
        if (sending.unreadable !== null) {
            // Save waits for it: the note here goes with the form, the next page says it (commit)
            this.lostWhileSaving = (this.lostWhileSaving ?? 0) + (this.saving() ? 1 : 0);
            this.drop(tile, this.textsValue.left_out ? this.translate('left_out', 1) : '', { reason: sending.unreadable, bytes: file.size, error: sending.error });
            return;
        }

        if (!sending.shrunk) {
            // The editor too takes the copy, not the phone's file
            tile.source = prepared;
        }

        tile.file = prepared;
        tile.url = URL.createObjectURL(prepared);
        this.previewOf(tile).src = tile.url;

        if (this.maxFileBytesValue > 0 && prepared.size > this.maxFileBytesValue) {
            this.drop(tile, this.textsValue.too_large || '', { reason: 'too_large', bytes: prepared.size });
            return;
        }

        tile.upload = new PhotoUpload(prepared, {
            startUrl: this.uploadUrlValue,
            csrfToken: this.uploadCsrfTokenValue,
            reportUrl: this.reportUrlValue,
            field: this.uploadField,
            metadata: photoMetadataOf(prepared),
            onChange: () => this.uploadChanged(tile),
        });

        this.renderTile(tile, this.tiles.indexOf(tile));
        this.renderStatus();
    }

    uploadChanged(tile) {
        if (!this.tiles.includes(tile)) {
            return;
        }

        // The server called it empty: a phone that cannot read the photo - it goes, said like everywhere else
        if (tile.upload.state === 'failed' && tile.upload.refusal === 'empty') {
            this.drop(tile, this.translate('left_out', 1), { reason: 'empty', detectedOn: 'start' });
            return;
        }

        this.renderTile(tile, this.tiles.indexOf(tile));
        this.renderStatus();

        this.form?.dispatchEvent(new CustomEvent('result-photos:changed'));
    }

    // ------------------------------------------------------------------ the row

    keyed(event) {
        if (event.key === 'Enter' || event.key === ' ') {
            this.tapped(event);
        }
    }

    tapped(event) {
        event.preventDefault();
        const tile = this.tileOf(event.currentTarget);

        if (!tile) {
            return;
        }

        // A photo whose upload gave up on the connection: tap = try again
        if (tile.upload && tile.upload.state === 'failed' && tile.upload.retryable) {
            tile.upload.resumeForSubmit();
            return;
        }

        const index = this.tiles.indexOf(tile);

        if (index > 0) {
            this.move(tile, 0);
        }
    }

    remove(event) {
        event.preventDefault();
        const tile = this.tileOf(event.currentTarget);

        if (tile) {
            this.drop(tile);
        }

        this.showError('');
    }

    /** Crop / turn a photo picked here: the page's image editor hands back the edited photo, which is uploaded instead */
    edit(event) {
        event.preventDefault();
        const tile = this.tileOf(event.currentTarget);

        if (!tile || tile.kind !== 'new' || !tile.source || this.saving()) {
            return;
        }

        this.element.dispatchEvent(new CustomEvent('image-editor:edit', {
            bubbles: true,
            detail: { file: tile.source, apply: (edited) => this.replaceFile(tile, edited) },
        }));
    }

    replaceFile(tile, file) {
        // Save is waiting for this photo's upload meanwhile: the photo goes as it was (never one without its upload)
        if (!this.tiles.includes(tile) || this.saving()) {
            return;
        }

        tile.upload?.abort();

        if (tile.url) {
            URL.revokeObjectURL(tile.url);
        }

        if (tile.file !== null && tile.file === this.committedFile) {
            this.committedFile = null;
        }

        tile.upload = null;
        tile.pending = null;
        tile.url = '';
        tile.file = null;
        tile.source = file;

        this.renderTile(tile, this.tiles.indexOf(tile));
        this.renderStatus();
        this.enqueue(tile, file);
    }

    /** The form is being saved (submit_prevention_controller.js) - a photo is not swapped under it */
    saving() {
        return this.form?.getAttribute('data-submit-prevention-is-submitting-value') === 'true';
    }

    /** Takes a photo off the row - with a reason shown when it is not the player's own × */
    drop(tile, reason = '', report = { reason: 'empty' }) {
        const index = this.tiles.indexOf(tile);

        if (index === -1) {
            return;
        }

        tile.upload?.abort();

        if (tile.url) {
            URL.revokeObjectURL(tile.url);
        }

        this.tiles.splice(index, 1);
        tile.element.remove();

        if (tile.file !== null && tile.file === this.committedFile) {
            this.committedFile = null;
        }

        if (reason !== '') {
            this.showError(reason);
            reportPhotoUpload(this.reportUrlValue, { event: 'photo_dropped', detectedOn: 'pick', field: this.uploadField, ...report, error: report.error || undefined });
        }

        this.render();
    }

    move(tile, toIndex) {
        const from = this.tiles.indexOf(tile);

        if (from === -1 || from === toIndex) {
            return;
        }

        this.tiles.splice(from, 1);
        this.tiles.splice(toIndex, 0, tile);

        // The DOM follows the order (the Take photo / Add tiles stay last)
        const next = this.tiles[toIndex + 1]?.element ?? this.firstAddTile();
        this.listTarget.insertBefore(tile.element, next);

        this.render();
    }

    /** Whether "The box" shows beside the finished puzzle (box_photo_controller.js) */
    beside() {
        return this.element.closest('.photo-pair')?.classList.contains('has-box') === true;
    }

    /** The photos end where "Take photo" (when there is one) and "Add photo" begin */
    firstAddTile() {
        return this.hasCameraTileTarget ? this.cameraTileTarget : this.addTileTarget;
    }

    tileOf(element) {
        const li = element.closest('li');

        return this.tiles.find((tile) => tile.element === li) || null;
    }

    // ------------------------------------------------------------------ dragging (a computer)

    draggedOver(event) {
        const types = event.dataTransfer ? [...event.dataTransfer.types] : [];

        if (types.includes('Files') || this.dragged) {
            event.preventDefault();
            this.element.classList.add('is-drop-target');
        }

        if (this.dragged) {
            const over = event.target.closest?.('.result-photos-tile');
            const tile = over ? this.tileOf(over) : null;

            if (tile && tile !== this.dragged) {
                this.move(this.dragged, this.tiles.indexOf(tile));
            }
        }
    }

    draggedOut(event) {
        if (!this.element.contains(event.relatedTarget)) {
            this.element.classList.remove('is-drop-target');
        }
    }

    dropped(event) {
        this.element.classList.remove('is-drop-target');

        if (this.dragged) {
            event.preventDefault();
            return;
        }

        if (!event.dataTransfer || event.dataTransfer.files.length === 0) {
            return;
        }

        event.preventDefault();
        this.addFiles([...event.dataTransfer.files]);
    }

    // ------------------------------------------------------------------ saving (submit_prevention_controller.js)

    /** The row's uploads Save has to wait for - entries shaped like the form's own (`upload`, `resumed`) */
    collect(event) {
        try {
            for (const tile of this.tiles) {
                if (tile.kind !== 'new') {
                    continue;
                }

                tile.pending ??= this.pendingEntry(tile);
                const upload = tile.upload;
                const waiting = upload === null
                    || upload.state === 'uploading'
                    || (upload.state === 'failed' && upload.retryable && !tile.pending.resumed);

                if (waiting) {
                    event.detail.pending.push(tile.pending);
                }

                event.detail.all.push(tile.pending);
            }
        } catch (error) {
            // Save goes on without waiting for them
        }
    }

    pendingEntry(tile) {
        return {
            resumed: false,
            upload: {
                resumeForSubmit: () => tile.upload?.resumeForSubmit(),
                get done() {
                    return Promise.resolve(tile.ready).then(() => (tile.upload ? tile.upload.done : null));
                },
                get state() {
                    return tile.upload ? tile.upload.state : 'uploading';
                },
                get total() {
                    return tile.upload ? tile.upload.total : 0;
                },
                get loaded() {
                    return tile.upload ? tile.upload.loaded : 0;
                },
            },
        };
    }

    tokenOf(tile) {
        if (tile.kind === 'kept') {
            return tile.token;
        }

        return tile.upload && tile.upload.state === 'done' ? tile.upload.token : null;
    }

    /**
     * Writes what the form sends: the photos in order as refs, the add form's cover in its own field (its token, or
     * the file itself when its upload could not work), how many photos are left out. Asked several times while saving
     * (the same answer each time) - never throws.
     */
    commit(event = null) {
        try {
            // The form took the cover's file out meanwhile (a photo the phone cannot read, one too large): it goes
            if (this.committedFile !== null && !(this.inputTarget.files && this.inputTarget.files.length > 0)) {
                const takenOut = this.tiles.find((tile) => tile.file === this.committedFile);
                this.committedFile = null;

                if (takenOut) {
                    this.drop(takenOut);
                }
            }

            const refs = [];
            let leftOut = this.lostWhileSaving ?? 0;
            let coverToken = '';
            let coverFile = null;

            this.tiles.forEach((tile, index) => {
                const token = this.tokenOf(tile);

                if (index === 0) {
                    if (tile.kind === 'stored') {
                        refs.push('stored:' + tile.path);
                    } else if (this.editingValue && token) {
                        refs.push('upload:' + token);
                    } else if (token) {
                        refs.push('form');
                        coverToken = token;
                    } else if (tile.file) {
                        refs.push('form');
                        coverFile = tile.file;
                    }

                    return;
                }

                if (tile.kind === 'stored') {
                    refs.push('stored:' + tile.path);
                } else if (token) {
                    refs.push('upload:' + token);
                } else {
                    leftOut += 1;
                }
            });

            this.setCoverFile(coverFile);

            if (coverFile && event?.detail?.markProcessed) {
                event.detail.markProcessed(coverFile);
            }

            this.refsTarget.replaceChildren(
                this.hidden('result_photos_present', '1'),
                ...refs.map((ref) => this.hidden('result_photos[]', ref)),
                this.hidden('result_photos_left_out', String(leftOut)),
            );

            if (coverToken !== '') {
                this.refsTarget.append(this.hidden('photo_stash[finishedPuzzlesPhoto]', coverToken));
            }
        } catch (error) {
            // Without the row's inputs the form saves its one photo, as before
            try {
                this.refsTarget.replaceChildren();
            } catch (ignored) {
                // nothing more to do
            }
        }
    }

    setCoverFile(file) {
        if (typeof DataTransfer === 'undefined') {
            return;
        }

        const current = this.inputTarget.files && this.inputTarget.files[0];

        if (file === null) {
            if (current) {
                this.inputTarget.value = '';
            }

            this.committedFile = null;
            return;
        }

        if (current !== file) {
            const transfer = new DataTransfer();
            transfer.items.add(file);
            this.inputTarget.files = transfer.files;
        }

        this.committedFile = file;
    }

    hidden(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;

        return input;
    }

    // ------------------------------------------------------------------ showing

    render() {
        this.tiles.forEach((tile, index) => this.renderTile(tile, index));
        // One way to add: a computer's wide place to drop while there is no photo, the tile from the first photo on
        // (photos are dropped anywhere on the row all the same)
        // Beside another photo field (_photo_pair.html.twig) an empty one is a tile with its name in it - with a camera of
        // its own ("Take photo") the name stands above both ways, as it does above photos
        const empty = this.tiles.length === 0;
        const beside = this.beside();
        const named = beside && empty && !this.camera;
        const wide = !beside && this.pointer && empty && this.hasDropzoneTarget;
        const ways = [...this.dropzoneTargets, ...this.emptyTileTargets, this.addTileTarget];
        const focused = ways.some((way) => way.contains(document.activeElement));
        this.dropzoneTargets.forEach((dropzone) => dropzone.classList.toggle('d-none', !wide));
        this.emptyTileTargets.forEach((tile) => tile.classList.toggle('d-none', !named));
        this.partNameTargets.forEach((name) => name.classList.toggle('d-none', !beside || named));
        this.addTileTarget.classList.toggle('d-none', wide || named || this.tiles.length >= this.maxValue);

        if (focused) {
            // The keyboard stays where photos are added when one way gives place to the other
            const way = ways.find((one) => !one.classList.contains('d-none'));
            (way?.matches('button') ? way : way?.querySelector('button'))?.focus({ preventScroll: true });
        }

        if (this.hasCameraTileTarget) {
            this.cameraTileTarget.classList.toggle('d-none', !this.camera || this.tiles.length >= this.maxValue);
        }

        // "Show to others" only once a photo is in (smart forms) - its value goes with the form either way
        if (this.hasPublicSwitchTarget) {
            this.publicSwitchTarget.hidden = this.tiles.length === 0;
        }

        this.renderStatus();
    }

    renderTile(tile, index) {
        const element = tile.element;
        const upload = tile.upload;
        const texts = this.textsValue;
        let state = 'done';
        let label = '';

        if (tile.kind === 'new') {
            if (upload === null) {
                state = 'preparing';
            } else if (upload.state === 'done') {
                state = 'done';
            } else if (upload.state === 'failed') {
                state = upload.retryable ? 'retry' : 'failed';
                label = upload.retryable ? (texts.retry || '') : (index === 0 ? (texts.with_form || '') : (texts.not_uploaded || ''));
            } else if (upload.waitingUntil !== null) {
                state = 'waiting';
                label = texts.waiting || '';
            } else {
                state = 'uploading';
            }
        }

        element.classList.toggle('is-cover', index === 0);
        element.classList.toggle('is-editable', tile.kind === 'new' && tile.source !== null && state !== 'preparing');
        element.classList.remove('is-preparing', 'is-uploading', 'is-waiting', 'is-retry', 'is-failed', 'is-done');
        element.classList.add('is-' + state);
        element.draggable = this.pointer && state !== 'preparing';

        if (element.draggable && !element.dataset.dragWired) {
            element.dataset.dragWired = '';
            element.addEventListener('dragstart', (event) => {
                this.dragged = this.tileOf(element);
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', '');
            });
            element.addEventListener('dragend', () => {
                this.dragged = null;
                this.element.classList.remove('is-drop-target');
            });
        }

        const stateElement = element.querySelector('.result-photos-state');
        if (stateElement) {
            stateElement.textContent = label;
        }

        const progress = element.querySelector('.result-photos-progress .progress-line__fill');
        if (progress) {
            progress.style.width = state === 'uploading' ? upload.percent + '%' : '0';
        }

        const body = element.querySelector('.result-photos-tile-body');
        if (body) {
            body.setAttribute('aria-label', state === 'retry' ? (texts.retry || '') : (index === 0 ? (texts.cover || '') : (texts.make_cover || '')));
        }
    }

    /** One line in the place of the help - a tile is too small for words */
    renderStatus() {
        const texts = this.textsValue;
        const uploads = this.tiles.map((tile) => tile.upload).filter(Boolean);
        const running = uploads.filter((upload) => upload.state === 'uploading');
        const preparing = this.tiles.some((tile) => tile.kind === 'new' && tile.upload === null);
        let line = '';

        if (running.some((upload) => upload.waitingUntil !== null)) {
            line = navigator.onLine === false ? (texts.photo_waiting || '') : (texts.retrying || '');
        } else if (running.length > 0) {
            const loaded = running.reduce((sum, upload) => sum + upload.loaded, 0);
            const total = running.reduce((sum, upload) => sum + upload.total, 0);
            const percent = total > 0 ? Math.min(99, Math.floor((loaded / total) * 100)) : 0;
            const slow = running.some((upload) => upload.elapsedMs > SLOW_UPLOAD_AFTER_MS);

            line = ((slow ? texts.uploading_slow : texts.uploading) || '').replace('%percent%', String(percent));
        } else if (preparing) {
            line = texts.preparing || '';
        }

        this.statusTarget.textContent = line;
        this.keepRoom();
    }

    /** What may come to stand in the place of the help while a photo is uploaded: the element, its text and more classes */
    wordsToCome() {
        const texts = this.textsValue;

        return [texts.preparing, texts.uploading, texts.uploading_slow, texts.retrying, texts.photo_waiting]
            .map((text) => [this.statusTarget, (text || '').replace('%percent%', '99'), '']);
    }

    /** From the choice of a photo on there is room for all of them, so nothing below moves, whatever the upload does */
    keepRoom() {
        const words = this.statusTarget.closest('.photo-words');
        const chosen = this.tiles.some((tile) => tile.kind === 'new');

        if (words === null || chosen === (words.querySelector('.photo-words-room') !== null)) {
            return;
        }

        words.querySelectorAll('.photo-words-room').forEach((room) => room.remove());

        if (chosen) {
            words.append(...this.wordsToCome().map(([element, text, classes]) => {
                const room = document.createElement('div');
                room.className = `${element.className} ${classes} photo-words-room`;
                room.setAttribute('aria-hidden', 'true');
                room.textContent = text;

                return room;
            }));
        }
    }

    showError(message) {
        this.errorTarget.textContent = message;
        this.errorTarget.hidden = message === '';
    }

    translate(key, count) {
        const text = this.textsValue[key];

        if (!text || typeof text !== 'object') {
            return '';
        }

        return chooseTranslation(text.message, count, text.locale) ?? '';
    }
}
