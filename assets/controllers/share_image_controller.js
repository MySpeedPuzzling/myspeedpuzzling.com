import { Controller } from '@hotwired/stimulus';
import { SHARING_MS, hideRing, showRing } from '../button_ring.js';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';

export default class extends Controller {
    static values = {
        title: String,
        imageUrl: String
    }

    connect() {
        // The apps' native share sheet takes the image itself (bridge component `share`, docs/features/mobile-apps/native-chrome.md)
        if (hasNativeBridgeComponent('share')) {
            return;
        }

        // Check if navigator.canShare is supported
        const shareData = { files: [new File([], '')] }; // Dummy data to test support
        if (!(navigator.canShare && navigator.canShare(shareData))) {
            this.element.style.display = 'none'; // Hide the element if sharing is not supported
        }
    }

    async shareImageAsset() {
        if (hasNativeBridgeComponent('share')) {
            // The app loads the picture first and does not say when it is done
            showRing(this.element, { after: 0, atMost: SHARING_MS });

            if (!await sendToNative('share', 'share', { imageUrl: this.imageUrlValue, title: this.titleValue })) {
                hideRing(this.element);
            }

            return;
        }

        showRing(this.element);

        try {
            const response = await fetch(this.imageUrlValue);
            const blobImageAsset = await response.blob();

            // The file takes the type the server answered with: a share started from a page cached before the card
            // became a JPEG can still get a PNG
            const type = blobImageAsset.type === 'image/png' ? 'image/png' : 'image/jpeg';
            const extension = type === 'image/png' ? 'png' : 'jpg';

            const filesArray = [
                new File([blobImageAsset], `${this.titleValue}.${extension}`, {
                    type,
                    lastModified: new Date().getTime(),
                }),
            ];
            const shareData = {
                files: filesArray,
            };
            hideRing(this.element);

            if (navigator.canShare && navigator.canShare(shareData)) {
                await navigator.share(shareData);
            }
        } catch (error) {
            console.error('Error sharing the image:', error);
        } finally {
            hideRing(this.element);
        }
    }
}
