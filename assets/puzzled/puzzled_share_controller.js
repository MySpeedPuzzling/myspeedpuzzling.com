import { Controller } from '@hotwired/stimulus';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';

/**
 * Puzzled 2026: sharing the Story card from the share slide (templates/puzzled/_share_buttons.html.twig, PLAN §6.4).
 * Registered by the story's own entry (assets/puzzled_story.js) - a plain module, not a lazy controller of the site.
 *
 * - The style picker (radio chips): each style is its own signed URL; picking one makes it the URL every way of
 *   sharing below uses, forgets the file fetched for the previous style and fetches the new one at once.
 *
 * - Apps: the shell's `share` bridge component gets the signed image URL and opens the native share sheet (the shell
 *   downloads the image itself, without cookies - the URL carries its own signature).
 * - Web with file sharing: the image is fetched as a file as soon as the slide is on screen (IntersectionObserver),
 *   BEFORE any tap - Safari drops the tap's user activation across a slow await, so navigator.share() gets a file
 *   that is already there.
 * - Otherwise (no file sharing, or the share failed): Save image (download link), Copy image (ClipboardItem with a
 *   Promise - what Safari needs; browsers write PNG only, so a JPEG card is turned into a PNG first), Copy link.
 *   Copy link copies the site's address only: the story's URL is personal. Once the opt-in public page exists (M4),
 *   it copies that page's address.
 */
export default class PuzzledShareController extends Controller {
    static targets = ['share', 'save', 'copyImage', 'copyLink', 'status'];

    static values = {
        imageUrl: String,
        fileName: String,
        text: String,
        siteUrl: String,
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
        this.native = hasNativeBridgeComponent('share');
        this.mode = this.native || this.canShareFiles() ? 'share' : 'fallback';
        this.render();

        // Prefetch once the share slide is shown, not when the story loads
        if ('IntersectionObserver' in window) {
            this.observer = new IntersectionObserver((entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    this.observer.disconnect();
                    this.prefetch().catch(() => {});
                }
            });
            // The wrapper is display:contents (no box of its own): watch its first visible button
            this.observer.observe(this.mode === 'share' ? this.shareTarget : this.saveTarget);
        } else {
            this.prefetch().catch(() => {});
        }
    }

    disconnect() {
        this.observer?.disconnect();
    }

    pick(event) {
        const url = event.target.dataset.storyUrl;

        if (!url || url === this.imageUrlValue) {
            return;
        }

        this.imageUrlValue = url;
        this.saveTarget.href = url;
        this.file = null;
        this.blob = null;
        this.loading = null;
        this.say('');
        this.prefetch().catch(() => {});
    }

    async share(event) {
        event?.preventDefault();

        if (this.native) {
            // Warms the server's copy, so the shell's own download is quick
            this.prefetch().catch(() => {});
            let sent = false;

            try {
                sent = await sendToNative('share', 'share', { imageUrl: this.imageUrlValue, title: this.textValue });
            } catch {
                sent = false;
            }

            // The bridge could not be reached (its chunk did not load…): the web's buttons instead, never a dead tap
            if (sent === false) {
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
            await navigator.clipboard.writeText(this.siteUrlValue);
            this.say(this.copiedLinkValue);
        } catch {
            this.say(this.failedValue);
        }
    }

    prefetch() {
        if (this.loading === null) {
            const url = this.imageUrlValue;
            const loading = fetch(url, { credentials: 'same-origin' })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error(`The card answered ${response.status}`);
                    }

                    return response.blob();
                })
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
        const sharing = this.mode === 'share';
        this.show(this.shareTarget, sharing);
        this.show(this.saveTarget, !sharing);
        this.show(this.copyImageTarget, !sharing && this.canCopyImages());
        this.show(this.copyLinkTarget, !sharing);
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
