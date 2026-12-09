import { Controller } from '@hotwired/stimulus';

const KEY = 'msp-feedback-moved-hint';

/**
 * "Send feedback moved here" (_site_header.html.twig, phase 1b Decisions 3): a bubble under the header's feedback icon,
 * once per browser. Storage that cannot be read or written (a private window, blocked site data) means it is never
 * shown - so it can never nag. Dismissed by its ×, or by using the icon.
 */
export default class extends Controller {
    static targets = ['bubble'];

    connect() {
        if (!this.hasBubbleTarget || this.seen() !== false) {
            return;
        }

        this.bubbleTarget.hidden = false;
        this.onIconClick = () => this.dismiss();
        this.element.querySelector('.site-tool-feedback')?.addEventListener('click', this.onIconClick);
    }

    disconnect() {
        this.element.querySelector('.site-tool-feedback')?.removeEventListener('click', this.onIconClick);
    }

    dismiss() {
        if (this.hasBubbleTarget) {
            this.bubbleTarget.hidden = true;
        }

        try {
            window.localStorage.setItem(KEY, '1');
        } catch {
            // storage unavailable: the bubble stays closed on this page and never shows again where it cannot be stored
        }
    }

    // true = seen, false = not yet, null = storage unavailable (never show)
    seen() {
        try {
            return window.localStorage.getItem(KEY) === '1';
        } catch {
            return null;
        }
    }
}
