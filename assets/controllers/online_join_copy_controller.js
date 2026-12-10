/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';

/**
 * Copy / Share of a link on the join page's "You're in" and the organiser's Join link card (docs/features/
 * online-competitions/join-link.md §3.4). share(): the app's native share sheet (bridge component `share`), else the
 * browser's (phones), else a copy - copy(): the clipboard. The button says "Copied" for a moment; where the clipboard
 * is refused, a prompt with the link lets the system's own copy take over.
 */
export default class extends Controller {
    static targets = ['label'];

    static values = {
        url: String,
        title: String,
        copied: String,
    };

    disconnect() {
        clearTimeout(this.restore);
    }

    async share() {
        if (hasNativeBridgeComponent('share')) {
            await sendToNative('share', 'share', { url: this.urlValue, title: this.titleValue });

            return;
        }

        if (navigator.share) {
            try {
                await navigator.share({ url: this.urlValue, title: this.titleValue || undefined });
            } catch {
                // Cancelled - nothing to do
            }

            return;
        }

        await this.copy();
    }

    async copy() {
        try {
            await navigator.clipboard.writeText(this.urlValue);
        } catch {
            window.prompt('', this.urlValue);

            return;
        }

        if (!this.hasLabelTarget) {
            return;
        }

        const label = this.labelTarget;
        this.original ??= Array.from(label.childNodes).map((node) => node.cloneNode(true));
        label.textContent = this.copiedValue;
        clearTimeout(this.restore);
        this.restore = setTimeout(() => {
            label.replaceChildren(...this.original.map((node) => node.cloneNode(true)));
        }, 2000);
    }
}
