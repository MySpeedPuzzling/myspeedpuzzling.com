/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { SHARING_MS, hideRing, showRing } from '../button_ring.js';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';
import { say } from '../floating_message.js';

// Without an answer of the app the ring in the button goes by itself
const PICTURE_MS = 15000;

/**
 * A result's share sheet (templates/result_social/_share_sheet.html.twig, docs/features/home-feed/phase-3-reactions-share.md
 * "The share sheet", Jan 2026-12-11).
 *
 * - The format (Square · Story): a pick swaps the URL every action uses, the preview (the new card replaces the shown
 *   one once decoded - the box keeps its size), Save image's link, and remembers the choice in a cookie of this device
 *   (the server opens the next sheet on it - no swap after the first paint).
 * - Share: the apps' `share` bridge (the shell downloads the card - the URL carries its own key or signature - and opens
 *   the system sheet); on the web Web Share with the file, fetched BEFORE the tap (Safari drops the tap's user
 *   activation across a slow await) - shown only where the browser shares files, else Save image takes its place.
 * - Copy image / Save image: the shell's `image-actions` (android ImageActionsComponent.kt, ios
 *   ImageActionsComponent.swift: `copy` / `save` {imageUrl, title}, answered by {result}); on the
 *   web Copy image is a ClipboardItem with a Promise (Safari) of a PNG (browsers write PNG only), shown only where the
 *   browser can, and Save image a download link.
 * - Copy link: the result detail's address.
 */
export default class extends Controller {
    static targets = ['frame', 'preview', 'share', 'copyImage', 'save', 'storyNote'];

    static values = {
        imageUrl: String,
        format: String,
        cookie: String,
        title: String,
        url: String,
        failed: String,
        actionFailed: String,
        copied: String,
        imageCopied: String,
        imageSaved: String,
        saveDenied: String,
    };

    connect() {
        this.cards = new Map();
        this.file = null;
        this.native = hasNativeBridgeComponent('share');
        this.nativeImage = hasNativeBridgeComponent('image-actions');

        if (this.hasPreviewTarget && this.previewTarget.complete && this.previewTarget.naturalWidth > 0) {
            this.previewLoaded();
        }

        if (window.isNativeApp === true) {
            // The server rendered the apps' buttons as the shell advertises them - nothing to find out here
            return;
        }

        if (this.hasCopyImageTarget && this.canCopyImages()) {
            this.copyImageTarget.hidden = false;
        }

        if (this.canShareFiles()) {
            this.prefetch();
        } else {
            this.saveTakesShare();
        }
    }

    disconnect() {
        this.cards.clear();
        this.file = null;
    }

    previewLoaded() {
        this.frameTarget.classList.add('is-loaded');
    }

    pick(event) {
        const input = event.target;
        const url = input.dataset.url;

        if (!url || url === this.imageUrlValue) {
            return;
        }

        this.imageUrlValue = url;
        this.formatValue = input.value;
        this.file = null;
        this.remember(input.value);

        if (this.hasStoryNoteTarget) {
            this.storyNoteTarget.hidden = input.value !== 'story';
        }

        if (this.hasSaveTarget && this.saveTarget.tagName === 'A') {
            this.saveTarget.href = url;
            this.saveTarget.setAttribute('download', `myspeedpuzzling-${input.value === 'story' ? 'story' : 'result'}.jpg`);
        }

        this.swapPreview(url, input.dataset.alt ?? '', input.dataset.width, input.dataset.height);

        if (!this.native && this.canShareFiles()) {
            // Share waits for the new card's file: a tap meanwhile would have nothing to hand over
            if (this.hasShareTarget && !this.shareTarget.hidden) {
                this.shareTarget.disabled = true;
            }

            this.prefetch();
        }
    }

    /**
     * The chosen card replaces the shown one only once it is decoded: the shown one stays (dimmed a little) meanwhile
     */
    async swapPreview(url, alt, width, height) {
        if (!this.hasPreviewTarget) {
            return;
        }

        this.frameTarget.classList.add('is-switching');
        const next = new Image();
        next.src = url;

        try {
            await next.decode();
        } catch {
            // Not decodable here: the preview's own load still tries, the actions use the URL anyway
        }

        if (url !== this.imageUrlValue) {
            return; // another format was picked meanwhile - its own swap shows it
        }

        this.previewTarget.width = Number(width) || this.previewTarget.width;
        this.previewTarget.height = Number(height) || this.previewTarget.height;
        this.previewTarget.alt = alt;
        this.previewTarget.src = url;
        this.frameTarget.classList.remove('is-switching');
    }

    remember(format) {
        const secure = window.location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = `${this.cookieValue}=${encodeURIComponent(format)}; path=/; max-age=31536000; SameSite=Lax${secure}`;
    }

    /**
     * The card of that URL as a Blob - fetched once per URL (Share's file, Copy image)
     */
    card(url) {
        if (!this.cards.has(url)) {
            const fetching = fetch(url, { credentials: 'same-origin' }).then((response) => {
                if (!response.ok) {
                    throw new Error(`The card answered ${response.status}`);
                }

                return response.blob();
            });
            fetching.catch(() => this.cards.delete(url));
            this.cards.set(url, fetching);
        }

        return this.cards.get(url);
    }

    async prefetch() {
        const url = this.imageUrlValue;

        try {
            const blob = await this.card(url);

            if (url !== this.imageUrlValue) {
                return;
            }

            const type = blob.type === 'image/png' ? 'image/png' : 'image/jpeg';
            const name = `myspeedpuzzling-${this.formatValue === 'story' ? 'story' : 'result'}.${type === 'image/png' ? 'png' : 'jpg'}`;
            const file = new File([blob], name, { type, lastModified: Date.now() });

            if (navigator.canShare({ files: [file] })) {
                this.file = file;
                this.shareTarget.hidden = false;
            } else {
                this.saveTakesShare();
            }
        } catch {
            // Offline or failing: Save image is the way
            if (this.shareTarget.hidden) {
                this.saveTakesShare();
            }
        } finally {
            if (url === this.imageUrlValue) {
                this.shareTarget.disabled = false;
            }
        }
    }

    // The web without file sharing: Save image becomes the primary button in Share's place
    saveTakesShare() {
        if (!this.hasSaveTarget || this.saveTarget.tagName !== 'A' || this.saveTarget.classList.contains('btn-primary')) {
            return;
        }

        this.saveTarget.classList.replace('btn-outline-secondary', 'btn-primary');
        this.shareTarget.after(this.saveTarget);
    }

    async share(event) {
        event?.preventDefault();

        if (this.native) {
            // The app loads the picture first and does not say when it is done
            showRing(this.shareTarget, { after: 0, atMost: SHARING_MS });
            const sent = await sendToNative('share', 'share', { imageUrl: this.imageUrlValue, title: this.titleValue });

            if (!sent) {
                hideRing(this.shareTarget);
                say(this.failedValue, 'danger');
            }

            return;
        }

        if (this.file === null) {
            say(this.failedValue, 'danger');

            return;
        }

        try {
            await navigator.share({ files: [this.file], title: this.titleValue, text: this.titleValue });
        } catch (error) {
            if (error?.name !== 'AbortError') {
                say(this.failedValue, 'danger');
            }
        }
    }

    async copyImage(event) {
        event?.preventDefault();

        if (this.nativeImage) {
            showRing(this.copyImageTarget, { atMost: PICTURE_MS });
            const sent = await sendToNative('image-actions', 'copy', { imageUrl: this.imageUrlValue, title: this.titleValue }, (reply) => {
                hideRing(this.copyImageTarget);

                if (reply.result === 'copied') {
                    // Android 13+ confirms every copy itself - a second confirmation would be noise
                    if (reply.confirmed !== true) {
                        say(this.imageCopiedValue);
                    }
                } else {
                    say(this.actionFailedValue, 'danger');
                }
            });

            if (!sent) {
                hideRing(this.copyImageTarget);
                say(this.actionFailedValue, 'danger');
            }

            return;
        }

        try {
            // Safari: the ClipboardItem is made right in the tap, its data a Promise
            const png = this.card(this.imageUrlValue).then((blob) => this.asPng(blob));
            png.catch(() => {});
            await navigator.clipboard.write([new ClipboardItem({ 'image/png': png })]);
            say(this.imageCopiedValue);
        } catch {
            say(this.actionFailedValue, 'danger');
        }
    }

    async save(event) {
        // The web's Save image is a download link: nothing to do here
        if (!this.nativeImage) {
            return;
        }

        event?.preventDefault();
        showRing(this.saveTarget, { atMost: PICTURE_MS });

        const sent = await sendToNative('image-actions', 'save', { imageUrl: this.imageUrlValue, title: this.titleValue }, (reply) => {
            hideRing(this.saveTarget);

            if (reply.result === 'saved') {
                say(this.imageSavedValue);
            } else if (reply.result === 'denied') {
                say(this.saveDeniedValue, 'danger');
            } else {
                // 'unsupported' (Android 9 would ask for the whole storage): Share can still put it in Files / Photos
                if (reply.result === 'unsupported' && this.hasSaveTarget) {
                    this.saveTarget.hidden = true;
                }

                say(this.actionFailedValue, 'danger');
            }
        });

        if (!sent) {
            hideRing(this.saveTarget);
            say(this.actionFailedValue, 'danger');
        }
    }

    async copyLink(event) {
        event?.preventDefault();

        try {
            await navigator.clipboard.writeText(this.urlValue);
            say(this.copiedValue);
        } catch {
            say(this.actionFailedValue, 'danger');
        }
    }

    canShareFiles() {
        try {
            return typeof navigator.canShare === 'function'
                && navigator.canShare({ files: [new File([''], 'myspeedpuzzling-result.jpg', { type: 'image/jpeg' })] });
        } catch {
            return false;
        }
    }

    canCopyImages() {
        if (typeof window.ClipboardItem !== 'function' || typeof navigator.clipboard?.write !== 'function') {
            return false;
        }

        // Chrome 121+ / Safari 17.4+ say so; older ones that have ClipboardItem write PNG
        return typeof window.ClipboardItem.supports !== 'function' || window.ClipboardItem.supports('image/png');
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
