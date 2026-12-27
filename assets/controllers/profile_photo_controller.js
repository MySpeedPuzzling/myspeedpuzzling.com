import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { disposeBootstrapInstance } from '../left_page_release.js';
import { START, draw, moved, outputSize, turned, zoomed } from '../photo_position.js';

/*
 * The photo on Edit profile (settings/edit_profile.html.twig, docs/features/settings.md "The photo"): a chosen photo opens
 * "Position your photo" - a round frame, drag to move, pinch / wheel / slider to zoom, a quarter turn - and is saved by its
 * own "Save photo" (ChangePlayerAvatarController), at once and alone: text typed on the page stays typed, so the choice
 * never reaches the form around (profile_form_controller.js, native_unsaved_work.js would call it a change).
 *
 * A photo this browser can not show (a HEIC outside Safari) is sent whole, after the window said so. Without a script the
 * file field belongs to the profile's form as ever.
 */
const SIZE = 800;
const QUALITY = 0.92;
const STEP = 0.04;
const ZOOM_STEP = 0.2;
// A whole photo on a slow phone line takes its time; a connection that went silent must not hold the window for ever
const SAVE_TIMEOUT = 120_000;

export default class extends Controller {
    static targets = ['input', 'dialog', 'stage', 'picture', 'tools', 'zoom', 'unreadable', 'hint', 'save', 'cancel', 'error', 'avatar', 'label', 'said'];
    static values = { url: String, token: String, failed: String, expired: String };

    connect() {
        this.file = null;
        this.image = null;
        this.position = START;
        this.saving = false;
        this.urls = [];
        this.fingers = new Map();
        this.keyed = false;

        this.onInput = (event) => event.stopPropagation();
        this.onChange = (event) => {
            event.stopPropagation();
            this.pick();
        };
        // Both tell the form around that something changed - the photo has its own Save
        this.inputTarget.addEventListener('input', this.onInput);
        this.inputTarget.addEventListener('change', this.onChange);

        this.onWheel = (event) => {
            event.preventDefault();
            this.place(zoomed(this.photo, this.position, this.position.zoom * Math.exp(-event.deltaY / 400), this.pointOf(event)));
        };
        this.stageTarget.addEventListener('wheel', this.onWheel, { passive: false });

        this.onHide = (event) => {
            if (this.saving) {
                event.preventDefault();
            }
        };
        this.onHidden = () => {
            this.forget();
            // Back where the photo was chosen, not at the top of the page; its ring only for who works with the keyboard
            this.inputTarget.focus({ preventScroll: true, focusVisible: this.keyed });
        };
        this.onKeyed = (event) => { this.keyed = event.type === 'keydown'; };
        this.dialogTarget.addEventListener('keydown', this.onKeyed);
        this.dialogTarget.addEventListener('pointerdown', this.onKeyed);
        this.dialogTarget.addEventListener('hide.bs.modal', this.onHide);
        this.dialogTarget.addEventListener('hidden.bs.modal', this.onHidden);
    }

    disconnect() {
        this.inputTarget.removeEventListener('input', this.onInput);
        this.inputTarget.removeEventListener('change', this.onChange);
        this.stageTarget.removeEventListener('wheel', this.onWheel);
        this.dialogTarget.removeEventListener('keydown', this.onKeyed);
        this.dialogTarget.removeEventListener('pointerdown', this.onKeyed);
        this.dialogTarget.removeEventListener('hide.bs.modal', this.onHide);
        this.dialogTarget.removeEventListener('hidden.bs.modal', this.onHidden);
        disposeBootstrapInstance(Modal.getInstance(this.dialogTarget));
        this.forget();
        this.abort?.abort();
        // A face still shown (the header outlives the page when only its middle is replaced) keeps its picture
        this.urls.filter((url) => document.querySelector(`img[src="${url}"]`) === null).forEach((url) => URL.revokeObjectURL(url));
        this.urls = [];
    }

    async pick() {
        const file = this.inputTarget.files?.[0] ?? null;
        // The same photo can be chosen again, and the profile's own Save does not send it once more
        this.inputTarget.value = '';

        if (file === null) {
            return;
        }

        this.forget();
        this.file = file;
        const url = URL.createObjectURL(file);
        const image = await loaded(url);

        // Another one was chosen meanwhile, or the page is gone
        if (this.file !== file || !this.element.isConnected) {
            URL.revokeObjectURL(url);

            return;
        }

        this.sourceUrl = url;
        this.image = image;
        this.photo = image === null ? null : { width: image.naturalWidth, height: image.naturalHeight };
        this.stageTarget.hidden = image === null;
        this.toolsTarget.hidden = image === null;
        this.hintTarget.hidden = image === null;
        this.unreadableTarget.hidden = image !== null;
        this.say('');
        this.saidTarget.hidden = true;

        if (image !== null) {
            this.pictureTarget.src = url;
            this.place(START);
        }

        Modal.getOrCreateInstance(this.dialogTarget).show();
    }

    place(position) {
        if (this.photo === null) {
            return;
        }

        this.position = position;
        const shorter = Math.min(this.photo.width, this.photo.height);
        const style = this.pictureTarget.style;
        style.width = `${(this.photo.width / shorter) * position.zoom * 100}%`;
        style.left = `${50 + position.x * 100}%`;
        style.top = `${50 + position.y * 100}%`;
        style.transform = `translate(-50%, -50%) rotate(${position.turn * 90}deg)`;
        this.zoomTarget.value = String(position.zoom);
    }

    // --- Moving ---------------------------------------------------------------------------------------------------

    /** A point of the frame in its sizes, the middle = 0, 0 */
    pointOf(event) {
        const box = this.stageTarget.getBoundingClientRect();

        return { x: (event.clientX - box.left) / box.width - 0.5, y: (event.clientY - box.top) / box.height - 0.5 };
    }

    grab(event) {
        if (event.pointerType === 'mouse' && event.button !== 0) {
            return;
        }

        this.fingers.set(event.pointerId, this.pointOf(event));
        this.stageTarget.setPointerCapture?.(event.pointerId);
    }

    drag(event) {
        const before = this.fingers.get(event.pointerId);

        if (before === undefined || this.saving) {
            return;
        }

        const now = this.pointOf(event);

        if (this.fingers.size === 1) {
            this.place(moved(this.photo, this.position, now.x - before.x, now.y - before.y));
        } else if (this.fingers.size === 2) {
            const other = [...this.fingers].find(([id]) => id !== event.pointerId)[1];
            const middle = (a, b) => ({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });
            const apart = (a, b) => Math.max(0.01, Math.hypot(a.x - b.x, a.y - b.y));
            const from = middle(before, other);
            const to = middle(now, other);
            const panned = moved(this.photo, this.position, to.x - from.x, to.y - from.y);

            this.place(zoomed(this.photo, panned, (panned.zoom * apart(now, other)) / apart(before, other), to));
        }

        this.fingers.set(event.pointerId, now);
    }

    drop(event) {
        this.fingers.delete(event.pointerId);
    }

    key(event) {
        const step = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] }[event.key];

        if (step) {
            event.preventDefault();
            this.place(moved(this.photo, this.position, ...step));
        } else if (event.key === '+' || event.key === '=') {
            this.zoomIn();
        } else if (event.key === '-') {
            this.zoomOut();
        }
    }

    slide() {
        this.place(zoomed(this.photo, this.position, Number(this.zoomTarget.value)));
    }

    zoomIn() {
        this.place(zoomed(this.photo, this.position, this.position.zoom + ZOOM_STEP));
    }

    zoomOut() {
        this.place(zoomed(this.photo, this.position, this.position.zoom - ZOOM_STEP));
    }

    turn() {
        this.place(turned(this.photo, this.position));
    }

    // --- Saving ---------------------------------------------------------------------------------------------------

    async save() {
        if (this.saving || this.file === null) {
            return;
        }

        this.busy(true);
        this.say('');
        let error = this.failedValue;
        let saved = false;
        let picture = null;
        let stored = null;
        this.abort = new AbortController();
        const timer = setTimeout(() => this.abort.abort(), SAVE_TIMEOUT);

        try {
            picture = this.image === null ? null : await this.cut();
            const body = new FormData();
            body.append('_token', this.tokenValue);
            body.append('photo', picture ?? this.file, picture === null ? this.file.name : 'photo.jpg');

            const response = await fetch(this.urlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body,
                signal: this.abort.signal,
            });

            if (response.redirected) {
                // Signed out meanwhile: the answer is the sign-in page
                error = this.expiredValue;
            } else {
                const answer = await response.json();
                saved = response.ok && answer?.saved === true;
                error = answer?.error || error;
                stored = answer?.picture ?? null;
            }
        } catch (exception) {
            saved = false;
        }

        clearTimeout(timer);
        this.busy(false);

        if (!this.element.isConnected) {
            return;
        }

        if (!saved) {
            this.say(error);

            return;
        }

        this.show(picture, stored);
        Modal.getInstance(this.dialogTarget)?.hide();
    }

    /** What the frame shows, as a JPEG; null when the browser gives no picture back (then the whole photo is sent) */
    cut() {
        const size = outputSize(this.photo, this.position, SIZE);
        const canvas = document.createElement('canvas');
        canvas.width = size;
        canvas.height = size;
        draw(canvas.getContext('2d'), this.image, this.photo, this.position, size);

        return new Promise((resolve) => {
            canvas.toBlob((blob) => resolve(blob !== null && blob.size > 0 ? blob : null), 'image/jpeg', QUALITY);
        });
    }

    /** The new face everywhere on this page at once: the picture just cut out, the stored one when there is none */
    show(picture, stored) {
        this.labelTarget.textContent = this.labelTarget.dataset.change;
        this.saidTarget.hidden = false;

        const url = picture === null ? stored : URL.createObjectURL(picture);

        if (url === null) {
            return;
        }

        if (picture !== null) {
            this.urls.push(url);
        }

        const places = this.avatarTargets.map((avatar) => avatar.querySelector('.lb-avatar'));
        [...places, ...document.querySelectorAll('.navbar-avatar-box .lb-avatar, .desk-face .lb-avatar')].forEach((avatar) => {
            const image = document.createElement('img');
            image.className = 'lb-avatar-img';
            image.alt = '';
            image.src = url;
            avatar?.replaceChildren(image);
        });
    }

    busy(saving) {
        this.saving = saving;
        this.saveTarget.disabled = saving;
        // Cancel and the × of the head
        this.cancelTargets.forEach((button) => { button.disabled = saving; });
        this.saveTarget.classList.toggle('is-busy', saving);
        this.saveTarget.setAttribute('aria-busy', String(saving));
    }

    say(words) {
        this.errorTarget.textContent = words;
        this.errorTarget.hidden = words === '';
    }

    forget() {
        this.file = null;
        this.image = null;
        this.photo = null;
        this.fingers.clear();
        this.pictureTarget.removeAttribute('src');

        if (this.sourceUrl) {
            URL.revokeObjectURL(this.sourceUrl);
            this.sourceUrl = null;
        }
    }
}

/** The photo as a picture, null when this browser can not read it */
function loaded(url) {
    return new Promise((resolve) => {
        const image = new Image();
        image.onload = () => resolve(image.naturalWidth > 0 ? image : null);
        image.onerror = () => resolve(null);
        image.src = url;
    });
}
