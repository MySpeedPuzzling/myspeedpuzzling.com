/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import * as bootstrap from 'bootstrap';
import * as Turbo from '@hotwired/turbo';

/**
 * "Scan barcode" on the rows of "Puzzles needing improvement" (docs/features/puzzles-needing-improvement.md "Scan the
 * barcodes of your puzzles"): one scanner modal for the page. A row's button opens it for that puzzle; the first code
 * read (`barcode-scanner:scanned`) closes it and goes to LinkScannedBarcodeController, whose Turbo stream turns the
 * row's badge into "Barcode added" and shows a toast. Nothing else on the page changes - the list keeps its scroll.
 */
export default class extends Controller {
    static targets = ['modal', 'puzzleName'];

    static values = {
        url: String,
        token: String,
    };

    connect() {
        this.puzzleId = null;
        this.sending = false;
    }

    disconnect() {
        const modal = this.hasModalTarget ? bootstrap.Modal.getInstance(this.modalTarget) : null;
        modal?.hide();
    }

    open(event) {
        event.preventDefault();

        const button = event.currentTarget;
        this.puzzleId = button.dataset.puzzleId;

        if (this.hasPuzzleNameTarget) {
            this.puzzleNameTarget.textContent = button.dataset.puzzleName || '';
        }

        const modal = bootstrap.Modal.getOrCreateInstance(this.modalTarget);
        modal.show();

        // The camera stops however the modal closes (×, Escape, the backdrop, a read)
        this.modalTarget.addEventListener('hidden.bs.modal', () => {
            window.dispatchEvent(new CustomEvent('barcode-scan:close'));
        }, { once: true });

        const toggle = this.modalTarget.querySelector('[data-barcode-scanner-target="toggleButton"]');
        if (toggle && !toggle.classList.contains('active')) {
            toggle.click();
        }
    }

    async scanned(event) {
        const code = event.detail?.code;
        const puzzleId = this.puzzleId;

        if (!code || !puzzleId || this.sending) {
            return;
        }

        this.sending = true;
        this.puzzleId = null;
        bootstrap.Modal.getInstance(this.modalTarget)?.hide();

        const body = new URLSearchParams({ ean: code, _token: this.tokenValue });

        try {
            const response = await fetch(this.urlValue.replace('__PUZZLE__', encodeURIComponent(puzzleId)), {
                method: 'POST',
                headers: {
                    'Accept': 'text/vnd.turbo-stream.html',
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body,
            });

            // 200 = linked, 422 = refused - both are a stream (badge and/or toast)
            if (response.headers.get('Content-Type')?.includes('turbo-stream')) {
                Turbo.renderStreamMessage(await response.text());
            }
        } catch (e) {
            // Offline: the row stays as it was, the button is still there to try again
        } finally {
            this.sending = false;
        }
    }
}
