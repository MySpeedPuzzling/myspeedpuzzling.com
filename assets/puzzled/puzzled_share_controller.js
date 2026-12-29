import { Controller } from '@hotwired/stimulus';
import { SHARING_MS } from '../button_ring.js';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';

/**
 * Puzzled 2026: sharing the Story card from the share slide (templates/puzzled/_share_buttons.html.twig, PLAN §6.4).
 * Registered by the story's own entry (assets/puzzled_story.js) - a plain module, not a lazy controller of the site.
 *
 * - The preview: the chosen style's Story card itself (the very image the buttons share). Once the default card is
 *   there, the other offered styles' cards are fetched one after another (warmOthers(): sequential, aborted when the
 *   slide goes away), so picking one is an instant cross-fade. A card not here yet when tapped: the shown card stays
 *   as it is (no dimming, no grey) and only the tapped chip shows a small ring in its swatch (after 150 ms), then the
 *   cross-fade. The card's box keeps its 9:16 size - no layout jump.
 * - The style picker (radio chips in one row, scrolled sideways on a narrow screen): each style is its own signed URL;
 *   picking one makes it the URL every way of sharing below uses, forgets the file fetched for the previous style and
 *   fetches the new one at once.
 *
 * - Apps: the shell's `share` bridge component gets the signed image URL and opens the native share sheet (the shell
 *   downloads the image itself, without cookies - the URL carries its own signature).
 * - Web with file sharing: the image is fetched as a file as soon as the slide is on screen (IntersectionObserver),
 *   BEFORE any tap - Safari drops the tap's user activation across a slow await, so navigator.share() gets a file
 *   that is already there.
 * - Otherwise (no file sharing, or the share failed): Save image (download link).
 * - Under the primary button, in every case: Copy image (ClipboardItem with a Promise - what Safari needs; browsers
 *   write PNG only, so a JPEG card is turned into a PNG first; only where the browser can) and Copy link.
 *   Copy link copies the public page's address while it is open, else the site's address only: the story's URL is
 *   personal.
 * - The public page switch (the owner's only - docs/features/puzzled-2026.md "The public page"): sent by fetch to
 *   PuzzledPublicPageSwitchController (the story has no Turbo and keeps its place), answered with the page's address
 *   and the card URLs as they are now (applyCards(): a private owner's card shows their name only while it is open).
 *   A private owner turning it on first sees the warning step inside the slide (a 409 shows it too) and confirms it
 *   there; a failure puts the switch back and says so.
 */
export default class PuzzledShareController extends Controller {
    static targets = [
        'share', 'save', 'copyImage', 'copyLink', 'status', 'preview', 'styles',
        'publicForm', 'publicEnabled', 'publicConfirmed', 'publicSwitch', 'publicLine', 'publicWarning',
    ];

    // A load quicker than this shows no progress at all (the first card's shimmer, a tapped chip's ring)
    static SHIMMER_DELAY = 150;

    static values = {
        imageUrl: String,
        fileName: String,
        text: String,
        siteUrl: String,
        publicUrl: String,
        publicFailed: String,
        nativeShare: Boolean,
        copiedImage: String,
        copiedLink: String,
        preparing: String,
        failed: String,
    };

    connect() {
        // The story page runs its own bundle, without assets/app.js which sets window.isNativeApp; the server read
        // from the user agent that this shell has the `share` component (native_bridge_component('share'))
        if (this.nativeShareValue && window.isNativeApp === undefined) {
            window.isNativeApp = true;
        }

        this.file = null;
        this.blob = null;
        this.loading = null;
        // The cards fetched so far and those on the way, by URL: each card is fetched once (warmOthers(), a pick and the
        // buttons share it)
        this.cards = new Map();
        this.pending = new Map();
        this.aborter = new AbortController();
        this.native = hasNativeBridgeComponent('share');
        this.mode = this.native || this.canShareFiles() ? 'share' : 'fallback';
        this.objectUrl = null;
        this.render();
        this.watchFirstPreview();
        this.showCheckedStyle();

        // Prefetch once the share slide is shown, not when the story loads
        if ('IntersectionObserver' in window) {
            this.observer = new IntersectionObserver((entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    this.observer.disconnect();
                    this.prefetch().then(() => this.warmOthers(), () => {});
                }
            });
            this.observer.observe(this.element);
        } else {
            this.prefetch().then(() => this.warmOthers(), () => {});
        }
    }

    disconnect() {
        this.observer?.disconnect();
        this.aborter.abort();
        clearTimeout(this.shimmerTimer);
        clearTimeout(this.chipTimer);
        this.cards.clear();
        this.pending.clear();

        if (this.objectUrl !== null) {
            URL.revokeObjectURL(this.objectUrl);
            this.objectUrl = null;
        }
    }

    pick(event) {
        const url = event.target.dataset.storyUrl;

        if (!url || url === this.imageUrlValue) {
            return;
        }

        this.imageUrlValue = url;
        // An admin's preview has no buttons (_share_buttons.html.twig): the chips still switch the card
        if (this.hasSaveTarget) {
            this.saveTarget.href = url;
        }
        this.file = null;
        this.blob = null;
        this.loading = null;
        this.say('');
        this.swapPreview(url, event.target.dataset.previewAlt ?? '', event.target.closest('.pz-style'));
    }

    /**
     * The other offered styles' Story cards, one after another, once the shown one is here: a switch is then an
     * instant cross-fade. Sequential (never four big images at once on a phone's connection), stopped on disconnect.
     */
    async warmOthers() {
        if (!this.hasStylesTarget) {
            return;
        }

        const urls = [...this.stylesTarget.querySelectorAll('input[data-story-url]')].map((input) => input.dataset.storyUrl);

        for (const url of urls) {
            if (this.aborter.signal.aborted) {
                return;
            }

            try {
                await this.card(url);
            } catch {
                return; // offline or failing: a pick fetches it again
            }
        }
    }

    /**
     * The card of that URL as a Blob - fetched once: a card already here, or one on the way, is shared
     */
    card(url) {
        if (this.cards.has(url)) {
            return Promise.resolve(this.cards.get(url));
        }

        if (!this.pending.has(url)) {
            const fetching = fetch(url, { credentials: 'same-origin', signal: this.aborter.signal })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error(`The card answered ${response.status}`);
                    }

                    return response.blob();
                })
                .then((blob) => {
                    this.cards.set(url, blob);

                    return blob;
                })
                .finally(() => this.pending.delete(url));
            this.pending.set(url, fetching);
        }

        return this.pending.get(url);
    }

    /**
     * The new style's card replaces the shown one only once it is fetched and decoded (the old one stays meanwhile):
     * the fetched file itself is shown (an object URL), so the preview and the buttons never load the card twice
     */
    async swapPreview(url, alt, chip = null) {
        if (!this.hasPreviewTarget) {
            this.prefetch().catch(() => {});

            return;
        }

        // Not here yet: the shown card stays as it is; the tapped chip shows a ring in its swatch after a moment
        this.chipLoading(null);

        if (!this.cards.has(url) && chip !== null) {
            this.chipTimer = setTimeout(() => this.chipLoading(chip), PuzzledShareController.SHIMMER_DELAY);
        }

        const next = document.createElement('img');
        next.className = 'pz-preview-img pz-preview-img--next';
        next.alt = alt;
        next.width = 1080;
        next.height = 1920;
        next.draggable = false;
        let objectUrl = null;

        try {
            await this.prefetch();

            if (url !== this.imageUrlValue) {
                return; // another style was picked meanwhile - its own swap shows it
            }

            objectUrl = URL.createObjectURL(this.blob);
            next.src = objectUrl;
        } catch {
            if (url !== this.imageUrlValue) {
                return;
            }

            next.src = url; // the fetch failed: the browser's own image load may still get it
        }

        try {
            await next.decode();
        } catch {
            // Not decodable (or the image failed): keep the card shown, the buttons say so when used
            if (url === this.imageUrlValue) {
                this.chipLoading(null);
            }

            if (objectUrl !== null) {
                URL.revokeObjectURL(objectUrl);
            }

            return;
        }

        if (url !== this.imageUrlValue) {
            if (objectUrl !== null) {
                URL.revokeObjectURL(objectUrl);
            }

            return;
        }

        const shown = [...this.previewTarget.querySelectorAll('.pz-preview-img')];
        this.previewTarget.append(next);
        // Next frame: the new card is in place at opacity 0 - now it fades in over the old one
        requestAnimationFrame(() => requestAnimationFrame(() => next.classList.add('pz-preview-img--in')));
        this.chipLoading(null);
        const previousObjectUrl = this.objectUrl;
        this.objectUrl = objectUrl;
        const done = () => {
            shown.forEach((image) => image.remove());

            next.classList.remove('pz-preview-img--next', 'pz-preview-img--in');

            if (previousObjectUrl !== null) {
                URL.revokeObjectURL(previousObjectUrl);
            }
        };
        next.addEventListener('transitionend', done, { once: true });
        // No transition (reduced motion, a hidden tab): clean up anyway
        setTimeout(() => next.isConnected && next.classList.contains('pz-preview-img--next') && done(), 600);
    }

    // The card's first load: the box (already 9:16) shimmers until the picture is there
    watchFirstPreview() {
        if (!this.hasPreviewTarget) {
            return;
        }

        const image = this.previewTarget.querySelector('img');

        if (image === null || (image.complete && image.naturalWidth > 0)) {
            return;
        }

        this.shimmer(true);
        const loaded = () => {
            if (this.previewTarget.querySelector('.pz-preview-img--next') === null) {
                this.shimmer(false);
            }
        };
        image.addEventListener('load', loaded, { once: true });
        image.addEventListener('error', loaded, { once: true });
    }

    // A ring in the tapped chip's swatch while its card is on the way (null: none anywhere)
    chipLoading(chip) {
        clearTimeout(this.chipTimer);

        if (!this.hasStylesTarget) {
            return;
        }

        this.stylesTarget.querySelectorAll('.pz-style--loading').forEach((other) => other.classList.remove('pz-style--loading'));
        chip?.classList.add('pz-style--loading');
    }

    shimmer(on) {
        clearTimeout(this.shimmerTimer);

        if (on) {
            this.shimmerTimer = setTimeout(() => this.previewTarget.classList.add('pz-preview-card--loading'), PuzzledShareController.SHIMMER_DELAY);
        } else {
            this.previewTarget.classList.remove('pz-preview-card--loading');
        }
    }

    // The default style (From my puzzles) is the last chip: on a narrow screen the row starts scrolled to it
    showCheckedStyle() {
        if (!this.hasStylesTarget) {
            return;
        }

        const chip = this.stylesTarget.querySelector('input:checked')?.closest('label');

        if (!chip) {
            return;
        }

        const row = this.stylesTarget;

        if (chip.offsetLeft + chip.offsetWidth > row.scrollLeft + row.clientWidth) {
            row.scrollLeft = chip.offsetLeft + chip.offsetWidth - row.clientWidth + parseFloat(getComputedStyle(row).paddingRight || '0');
        }
    }

    async share(event) {
        event?.preventDefault();

        if (this.native) {
            // Warms the server's copy, so the shell's own download is quick
            this.prefetch().catch(() => {});
            // The app loads the picture first and does not say when it is done
            this.say(this.preparingValue);
            clearTimeout(this.preparing);
            this.preparing = setTimeout(() => this.say(''), SHARING_MS);
            let sent = false;

            try {
                sent = await sendToNative('share', 'share', { imageUrl: this.imageUrlValue, title: this.textValue });
            } catch {
                sent = false;
            }

            // The bridge could not be reached (its chunk did not load…): the web's buttons instead, never a dead tap
            if (sent === false) {
                clearTimeout(this.preparing);
                this.native = false;
                this.fallBack(true);
            }

            return;
        }

        let file = this.file;

        if (file === null) {
            this.say(this.preparingValue);

            try {
                file = await this.prefetch();
            } catch {
                this.fallBack(true);

                return;
            }
        }

        const data = { files: [file], text: this.textValue };

        if (!(typeof navigator.canShare === 'function' && navigator.canShare(data))) {
            this.fallBack(false);

            return;
        }

        try {
            await navigator.share(data);
            this.say('');
        } catch (error) {
            // Closing the share sheet is no failure
            if (error?.name === 'AbortError') {
                this.say('');

                return;
            }

            this.fallBack(false);
        }
    }

    async copyImage(event) {
        event?.preventDefault();

        try {
            // Safari: the ClipboardItem is made right in the tap, its data a Promise
            const png = this.prefetch().then(() => this.asPng(this.blob));
            // Handled below through write(); this only keeps an early failure from being an unhandled rejection
            png.catch(() => {});
            await navigator.clipboard.write([new ClipboardItem({ 'image/png': png })]);
            this.say(this.copiedImageValue);
        } catch {
            this.say(this.failedValue);
        }
    }

    async copyLink(event) {
        event?.preventDefault();

        try {
            await navigator.clipboard.writeText(this.publicUrlValue || this.siteUrlValue);
            this.say(this.copiedLinkValue);
        } catch {
            this.say(this.failedValue);
        }
    }

    // The public page switch: on for a private owner opens the warning first, everything else is sent at once
    switchPublic(event) {
        const wanted = event.target.checked;

        if (wanted && this.hasPublicWarningTarget) {
            this.publicSwitchTarget.checked = false;
            this.showWarning(true);

            return;
        }

        this.sendPublic(wanted, false);
    }

    // Enter in the form (and the no-JavaScript button's form): the same as flipping the switch
    submitPublic(event) {
        event.preventDefault();
    }

    confirmPublic(event) {
        event?.preventDefault();
        this.showWarning(false);
        this.sendPublic(true, true);
    }

    cancelPublic(event) {
        event?.preventDefault();
        this.showWarning(false);
        this.publicSwitchTarget.focus();
    }

    showWarning(visible) {
        if (!this.hasPublicWarningTarget) {
            return;
        }

        this.publicWarningTarget.hidden = !visible;

        if (visible) {
            this.publicWarningTarget.focus();
        }
    }

    async sendPublic(enabled, confirmed) {
        const form = this.publicFormTarget;
        const body = new FormData(form);
        body.set('enabled', enabled ? '1' : '0');
        body.set('privateOwnerConfirmed', confirmed ? '1' : '0');
        this.publicSwitchTarget.disabled = true;
        this.say('');

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (response.status === 409 && this.hasPublicWarningTarget) {
                this.applyPublic(false, '');
                this.showWarning(true);

                return;
            }

            if (!response.ok) {
                throw new Error(`The switch answered ${response.status}`);
            }

            const answer = await response.json();
            this.applyPublic(answer.open === true, typeof answer.url === 'string' ? answer.url : '');
            this.applyCards(answer.cards);
        } catch {
            this.applyPublic(!enabled, this.publicUrlValue);
            this.say(this.publicFailedValue);
        } finally {
            this.publicSwitchTarget.disabled = false;
        }
    }

    applyPublic(open, url) {
        this.publicSwitchTarget.checked = open;
        this.publicEnabledTarget.value = open ? '0' : '1';
        this.publicUrlValue = open ? url : '';

        if (this.hasPublicLineTarget) {
            this.publicLineTarget.textContent = open ? this.publicLineTarget.dataset.on : this.publicLineTarget.dataset.off;
        }
    }

    /**
     * The card URLs after the switch (style => Story URL): a private owner's card shows their name only while the page
     * is open, so the switch gives every card a new version - the old URLs are 404s now. The chips, the buttons and the
     * preview take the new ones (the preview cross-fades to the new card), and the other styles are fetched again.
     */
    applyCards(cards) {
        if (cards === null || typeof cards !== 'object' || !this.hasStylesTarget) {
            return;
        }

        let changed = false;

        this.stylesTarget.querySelectorAll('input[data-story-url]').forEach((input) => {
            const url = cards[input.value];

            if (typeof url === 'string' && url !== '' && url !== input.dataset.storyUrl) {
                input.dataset.storyUrl = url;
                changed = true;
            }
        });

        if (!changed) {
            return;
        }

        const checked = this.stylesTarget.querySelector('input:checked') ?? this.stylesTarget.querySelector('input[data-story-url]');
        const url = checked?.dataset.storyUrl;

        if (!url || url === this.imageUrlValue) {
            return;
        }

        this.imageUrlValue = url;

        if (this.hasSaveTarget) {
            this.saveTarget.href = url;
        }

        this.file = null;
        this.blob = null;
        this.loading = null;
        this.swapPreview(url, checked.dataset.previewAlt ?? '');
        this.prefetch().then(() => this.warmOthers(), () => {});
    }

    prefetch() {
        if (this.loading === null) {
            const url = this.imageUrlValue;
            const loading = this.card(url)
                .then((blob) => {
                    // Another style was picked meanwhile: this answer is not the card shown any more
                    if (url !== this.imageUrlValue) {
                        return this.prefetch();
                    }

                    // The file takes the type the server answered with: a Story is a PNG or a JPEG
                    const type = blob.type === 'image/png' ? 'image/png' : 'image/jpeg';
                    this.blob = blob;
                    this.file = new File([blob], `${this.fileNameValue}.${type === 'image/png' ? 'png' : 'jpg'}`, {
                        type,
                        lastModified: Date.now(),
                    });

                    return this.file;
                });

            this.loading = loading;

            // A failed fetch may be tried again by the next tap (unless another style's fetch took its place)
            loading.catch(() => {
                if (this.loading === loading) {
                    this.loading = null;
                }
            });
        }

        return this.loading;
    }

    canShareFiles() {
        try {
            return typeof navigator.canShare === 'function'
                && navigator.canShare({ files: [new File([''], 'puzzled-2026.png', { type: 'image/png' })] });
        } catch {
            return false;
        }
    }

    canCopyImages() {
        return typeof window.ClipboardItem === 'function' && typeof navigator.clipboard?.write === 'function';
    }

    fallBack(failed) {
        this.mode = 'fallback';
        this.render();
        this.say(failed ? this.failedValue : '');
    }

    render() {
        if (!this.hasShareTarget) {
            return;
        }

        const sharing = this.mode === 'share';
        this.show(this.shareTarget, sharing);
        this.show(this.saveTarget, !sharing);
        this.show(this.copyImageTarget, this.canCopyImages());
        this.show(this.copyLinkTarget, true);
    }

    // `.pz-btn` sets display:block, which the hidden attribute alone would not beat
    show(element, visible) {
        element.hidden = !visible;
        element.style.display = visible ? '' : 'none';
    }

    say(text) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = text;
        }
    }

    async asPng(blob) {
        if (blob.type === 'image/png') {
            return blob;
        }

        const bitmap = await createImageBitmap(blob);
        const canvas = document.createElement('canvas');
        canvas.width = bitmap.width;
        canvas.height = bitmap.height;
        canvas.getContext('2d').drawImage(bitmap, 0, 0);
        bitmap.close?.();

        return new Promise((resolve, reject) => {
            canvas.toBlob((png) => (png ? resolve(png) : reject(new Error('No PNG'))), 'image/png');
        });
    }
}
