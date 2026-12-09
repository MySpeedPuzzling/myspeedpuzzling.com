import { Controller } from '@hotwired/stimulus';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';
import { showToast } from './reactions_controller.js';

/**
 * Share a result's story card (docs/features/home-feed/phase-3-reactions-share.md "The share page"): the apps' `share`
 * bridge first (the shell downloads the signed image and opens the system sheet - Instagram Stories when installed);
 * else Web Share with the image file where the browser can share files (the file is fetched when the page opens, so
 * Safari still counts the tap as the user's); else Save image (a download link) + Copy link stay as they are.
 */
export default class extends Controller {
    static targets = ['share', 'preview', 'copy'];

    static values = {
        imageUrl: String,
        title: String,
        url: String,
        fileName: { type: String, default: 'myspeedpuzzling-story.jpg' },
        failed: String,
        copied: String,
        close: { type: String, default: 'Close' },
    };

    connect() {
        this.file = null;

        if (!this.hasShareTarget) {
            return;
        }

        if (hasNativeBridgeComponent('share')) {
            this.shareTarget.hidden = false;

            return;
        }

        if (typeof navigator.canShare !== 'function') {
            return;
        }

        this.prefetch();
    }

    async prefetch() {
        try {
            const response = await fetch(this.imageUrlValue, { credentials: 'same-origin' });

            if (!response.ok) {
                return;
            }

            const blob = await response.blob();
            const file = new File([blob], this.fileNameValue, { type: 'image/jpeg', lastModified: Date.now() });

            if (navigator.canShare({ files: [file] })) {
                this.file = file;
                this.shareTarget.hidden = false;
                this.element.classList.add('can-share-files');
                // Share is the primary action now; Save image steps back to outline (primary while it is the only way)
                this.element.querySelector('.story-share-save')?.classList.replace('btn-primary', 'btn-outline-primary');
            }
        } catch (error) {
            // Save image stays the way
        }
    }

    previewLoaded() {
        this.previewTarget.closest('.story-share-preview')?.classList.add('is-loaded');
    }

    async share(event) {
        event?.preventDefault();

        if (hasNativeBridgeComponent('share')) {
            const sent = await sendToNative('share', 'share', { imageUrl: this.imageUrlValue, title: this.titleValue });

            if (!sent) {
                showToast(this.failedValue, 'danger', this.closeValue);
            }

            return;
        }

        if (!this.file) {
            return;
        }

        try {
            await navigator.share({ files: [this.file], title: this.titleValue, text: this.titleValue });
        } catch (error) {
            if (error?.name !== 'AbortError') {
                showToast(this.failedValue, 'danger', this.closeValue);
            }
        }
    }

    async copy(event) {
        event.preventDefault();

        try {
            await navigator.clipboard.writeText(this.urlValue);
            showToast(this.copiedValue, 'success', this.closeValue);
        } catch (error) {
            showToast(this.failedValue, 'danger', this.closeValue);
        }
    }
}
