/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import * as bootstrap from 'bootstrap';
import * as Turbo from '@hotwired/turbo';

const COVERS_FOR_MS = 1500;

// A connection that hangs must not keep the button dead
const GIVES_UP_AFTER_MS = 20000;

/**
 * "Scan barcode" on the rows of "Puzzles needing improvement" (docs/features/puzzles-needing-improvement.md "Scan the
 * barcodes of your puzzles"): one scanner modal for the page. A row's button opens it for that puzzle; the first code
 * read (`barcode-scanner:scanned`) goes to LinkScannedBarcodeController, whose Turbo stream turns the row's badge into
 * "Barcode added" and shows a toast. Nothing else on the page changes - the list keeps its scroll.
 * The puzzle's own page and the page after a saved result ask for the barcode the same way
 * (puzzle/_improvement_hint.html.twig); there "Type the number instead" goes on to the change form: a typed number is a
 * suggestion, a scanned one is written at once.
 *
 * The window closes with the answer, so what the answer takes away moves the page while the window still covers it - but
 * never later than COVERS_FOR_MS after the read.
 */
export default class extends Controller {
    static targets = ['modal', 'puzzleName', 'typeLink'];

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

        // The last scan is still on its way
        if (this.sending) {
            return;
        }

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

    // The form's window opens when this one is gone, one never lies over the other
    typeInstead() {
        const link = this.typeLinkTarget;

        this.modalTarget.addEventListener('hidden.bs.modal', () => link.click(), { once: true });
        bootstrap.Modal.getInstance(this.modalTarget)?.hide();
    }

    async scanned(event) {
        const code = event.detail?.code;
        const puzzleId = this.puzzleId;

        if (!code || !puzzleId || this.sending) {
            return;
        }

        this.sending = true;
        this.puzzleId = null;

        const modal = bootstrap.Modal.getInstance(this.modalTarget);
        const answered = this.send(puzzleId, code).finally(() => {
            this.sending = false;
        });

        await Promise.race([answered, new Promise((resolve) => setTimeout(resolve, COVERS_FOR_MS))]);
        modal?.hide();
    }

    async send(puzzleId, code) {
        try {
            const response = await fetch(this.urlValue.replace('__PUZZLE__', encodeURIComponent(puzzleId)), {
                method: 'POST',
                headers: {
                    'Accept': 'text/vnd.turbo-stream.html',
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: new URLSearchParams({ ean: code, _token: this.tokenValue }),
                signal: AbortSignal.timeout?.(GIVES_UP_AFTER_MS),
            });

            // 200 = linked, 422 = refused - both are a stream (badge and/or toast)
            if (response.headers.get('Content-Type')?.includes('turbo-stream')) {
                Turbo.renderStreamMessage(await response.text());
            }
        } catch (e) {
            // Offline: the page stays as it was, the button is still there to try again
        }
    }
}
