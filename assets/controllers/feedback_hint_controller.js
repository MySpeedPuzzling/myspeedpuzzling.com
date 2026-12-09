import { Controller } from '@hotwired/stimulus';

const KEY = 'msp-feedback-moved-hint';

/**
 * "Send feedback moved here" (_site_header.html.twig, phase 1b Decisions 3): a bubble under the header's feedback icon,
 * once per browser (remembered when it shows). Storage that cannot be read or written (a private window, blocked site
 * data) means it is never shown - so it can never nag. Closed by its ×, or by using the icon.
 */
export default class extends Controller {
    static targets = ['bubble'];

    connect() {
        if (!this.hasBubbleTarget || this.seen() !== false || !this.remember()) {
            return;
        }

        // Once per browser: remembered the moment it shows (the next page has it no more)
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
    }

    // false when the browser cannot store it - then it is never shown, so it can never nag
    remember() {
        try {
            window.localStorage.setItem(KEY, '1');

            return true;
        } catch {
            return false;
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
