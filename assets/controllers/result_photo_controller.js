import { Controller } from '@hotwired/stimulus';
import { compressImage } from '../image_compression.js';
import { onPhotoJoined } from '../result_picture/joined.js';
import { say } from '../floating_message.js';

const keyOf = (file) => [file.name, file.size, file.lastModified].join('|');

/**
 * "Add your photo" on the result page (templates/result_page/_hero.html.twig, docs/features/result-page.md): the phone's
 * own picker opens right there, the photo is on the page at once and joins the result behind it. The button is a link to
 * the edit form, so without this script the photo is added there as before. The result detail's "Photo" is the same button;
 * there the photo joins the row of photos (`strip`).
 */
export default class extends Controller {
    static targets = ['button', 'label', 'file', 'camera', 'take', 'picture', 'strip'];

    static values = {
        url: String,
        token: String,
        // Photos the result can still take
        room: Number,
        // It had one already when the page was made
        hasPhoto: Boolean,
        texts: Object,
    };

    connect() {
        this.alive = true;
        // Photos of this page by file: one that joined is not sent again, one that may have keeps its token
        this.joined = new Set();
        this.tokens = new Map();

        // Chrome's picker on Android has no camera (docs/features/result-photos.md "Camera on Android")
        if (this.hasTakeTarget && /Android/i.test(navigator.userAgent)) {
            this.takeTarget.hidden = false;
        }

        // Added in the picture editor over this page
        this.stopWaiting = onPhotoJoined(this.urlValue, () => this.refresh());
    }

    disconnect() {
        this.alive = false;
        this.stopWaiting?.();
    }

    /**
     * Only this part of the page, never a visit: the page stays where the player scrolled it and whatever is open over it stays
     * open. The time is simply there (a script in a fetched page does not run), and any failure leaves the page as it is.
     */
    async refresh() {
        // One more joined while this is on its way: fetched again instead
        let newer = false;
        this.stopWaiting = onPhotoJoined(this.urlValue, () => { newer = true; });
        window.Turbo?.cache?.clear();

        try {
            const response = await fetch(window.location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
            const fresh = response.ok && !response.redirected
                ? new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-testid="result-hero"]') : null;
            const photo = fresh?.querySelector('.rp-picture__image')?.src;

            if (photo) {
                // Loaded first, so nothing blinks
                const image = new Image();
                image.src = photo;
                await Promise.race([image.decode(), new Promise((resolve) => { setTimeout(resolve, 5000); })]).catch(() => {});
            }

            if (newer && this.alive) {
                await this.refresh();

                return;
            }

            // Its own photo picker is open or a photo on its way: not under the player's hands
            if (fresh && this.alive && !this.sending && !this.picking) {
                fresh.dataset.resultHeroCelebrateValue = 'false';
                this.element.replaceWith(document.adoptNode(fresh));
            }
        } catch {
            // The photo is there on the next visit
        }
    }

    choose(event) {
        event.preventDefault();

        if (!this.sending) {
            this.pick(this.fileTarget);
        }
    }

    pick(input) {
        this.picking = true;
        input.addEventListener('cancel', () => { this.picking = false; }, { once: true });
        input.click();
    }

    take() {
        if (!this.sending) {
            this.pick(this.cameraTarget);
        }
    }

    async add(event) {
        const input = event.currentTarget;
        this.picking = false;
        const chosen = [...(input.files ?? [])].filter((file) => !this.joined.has(keyOf(file)));
        const files = chosen.slice(0, this.roomValue);

        if (files.length === 0 || this.sending) {
            input.value = '';

            return;
        }

        this.busy(true);
        let added = 0;
        let problem = null;

        for (const file of files) {
            let photo;

            try {
                // Drawn again: smaller, upright, and without where and when it was taken
                photo = await compressImage(file);
            } catch {
                problem = this.textsValue.unreadable;
                continue;
            }

            if (await this.send(photo, this.tokenOf(file))) {
                added += 1;
                this.joined.add(keyOf(file));
                this.show(photo);
            } else {
                problem = this.textsValue.failed;
            }
        }

        input.value = '';

        if (added > 0) {
            // Pages kept by Turbo still show the result without it
            window.Turbo?.cache?.clear();
        }

        if (this.alive) {
            this.roomValue -= added;
            this.busy(false);
        } else if (problem === null) {
            return;
        }

        const counted = (text) => text.replace('%added%', added).replace('%count%', chosen.length);

        if (problem !== null) {
            say(added > 0 ? counted(this.textsValue.partial) : problem, 'danger');
        } else if (files.length < chosen.length) {
            say(counted(this.textsValue.full), 'info');
        } else {
            say(this.textsValue.added);
        }
    }

    /** The token tells the server that a photo whose answer was lost is the same one, also when it is chosen again */
    tokenOf(file) {
        const key = keyOf(file);

        if (!this.tokens.has(key)) {
            this.tokens.set(key, [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join(''));
        }

        return this.tokens.get(key);
    }

    /** Twice at most */
    async send(photo, token) {
        for (let attempt = 0; attempt < 2; attempt += 1) {
            const body = new FormData();
            body.append('_token', this.tokenValue);
            body.append('photo_token', token);
            body.append('photo', photo, 'photo.jpg');

            try {
                const response = await fetch(this.urlValue, { method: 'POST', body, credentials: 'same-origin', signal: AbortSignal.timeout?.(90000) });

                if (response.ok) {
                    return true;
                }

                if (response.status < 500) {
                    return false;
                }
            } catch {
                // The connection went - once more
            }
        }

        return false;
    }

    /** The result's first photo takes the place of the puzzle's box, as it will on the next visit */
    show(photo) {
        if (this.alive && this.hasStripTarget) {
            this.addToStrip(photo);

            return;
        }

        if (!this.alive || this.hasPhotoValue || !this.hasPictureTarget) {
            return;
        }

        this.hasPhotoValue = true;
        const image = document.createElement('img');
        image.className = 'rp-picture__image';
        image.alt = this.textsValue.alt;
        image.src = URL.createObjectURL(photo);
        this.pictureTarget.querySelectorAll('.rp-picture__image, .rp-piece').forEach((old) => old.remove());
        this.pictureTarget.prepend(image);
        this.pictureTarget.classList.remove('is-empty');
        // The box's shape is not the photo's
        this.pictureTarget.style.removeProperty('--ratio');
        this.element.classList.remove('is-wide');
        // The glow and the small previews of the picture to share
        this.element.classList.remove('is-plain');
        this.element.querySelectorAll('[data-result-hero-target="copy"]').forEach((copy) => { copy.src = image.src; });
        this.element.querySelectorAll('.rp-print').forEach((print) => print.classList.add('is-photo'));
    }

    /** On the result detail: one more small photo in the row, which the photo viewer opens like the others */
    addToStrip(photo) {
        this.hasPhotoValue = true;
        const url = URL.createObjectURL(photo);
        const link = document.createElement('a');
        link.className = 'gallery-item gallery-item-inline-block rounded-2 pr-photo';
        link.href = url;
        Object.assign(link.dataset, { photoViewerTarget: 'item', action: 'photo-viewer#open', thumb: url, alt: this.textsValue.alt });
        const image = document.createElement('img');
        image.className = 'rounded-2';
        image.alt = this.textsValue.alt;
        image.src = url;
        link.append(image);
        this.stripTarget.append(link);
    }

    busy(sending) {
        this.sending = sending;
        this.buttonTarget.classList.toggle('is-busy', sending);
        this.buttonTarget.setAttribute('aria-busy', String(sending));
        this.labelTarget.textContent = sending ? this.textsValue.adding : (this.hasPhotoValue ? this.textsValue.more : this.textsValue.first);

        if (this.hasTakeTarget) {
            this.takeTarget.disabled = sending;
        }

        if (!sending && this.roomValue <= 0) {
            this.buttonTarget.hidden = true;
            this.hasTakeTarget && (this.takeTarget.hidden = true);
        }
    }
}
