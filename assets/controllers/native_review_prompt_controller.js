import { Controller } from '@hotwired/stimulus';
import { sendToNative } from '../native_bridge.js';
import { ASK_SNOOZE_KEY } from '../push_soft_ask.js';
import { ASKED_KEY, FIRST_SAVE_KEY, reviewStep } from '../review_prompt.js';

/* stimulusFetch: 'lazy' */
/**
 * After a saved result the apps may show the store's own rating window (docs/features/mobile-apps/review-prompt.md). The
 * page only signals the moment - the store decides whether anything shows, and never tells. A moment after the recap
 * settled, and never over another window: then the next saved result asks.
 */
export default class extends Controller {
    static values = { delay: { type: Number, default: 6000 } };

    connect() {
        this.timer = setTimeout(() => this.ask(), this.delayValue);
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    ask() {
        let step;

        try {
            step = reviewStep({
                firstSave: window.localStorage.getItem(FIRST_SAVE_KEY),
                asked: window.localStorage.getItem(ASKED_KEY),
                pushAsked: window.localStorage.getItem(ASK_SNOOZE_KEY),
            }, Date.now());

            if (step === 'remember') {
                window.localStorage.setItem(FIRST_SAVE_KEY, String(Date.now()));
            }
        } catch {
            // No storage: it could never remember that it asked
            return;
        }

        if (step !== 'ask' || document.visibilityState !== 'visible' || document.querySelector('.modal.show, .modal-backdrop, .offcanvas.show, dialog[open]') !== null) {
            return;
        }

        window.localStorage.setItem(ASKED_KEY, String(Date.now()));
        sendToNative('review-prompt', 'ask');
    }
}
