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
        if (!this.hasBubbleTarget) {
            return;
        }

        if (this.seen() !== false || !this.remember()) {
            // Also a page restored from Turbo's cache (Back), whose snapshot was taken while the bubble showed
            this.bubbleTarget.hidden = true;

            return;
        }

        // Once per browser: remembered the moment it shows (the next page has it no more)
        this.bubbleTarget.hidden = false;
        this.onIconClick = () => this.dismiss();
        this.onResize = () => this.pointAtIcon();
        this.element.querySelector('.site-tool-feedback')?.addEventListener('click', this.onIconClick);
        window.addEventListener('resize', this.onResize, { passive: true });
        this.pointAtIcon();
    }

    disconnect() {
        this.element.querySelector('.site-tool-feedback')?.removeEventListener('click', this.onIconClick);
        window.removeEventListener('resize', this.onResize);
    }

    /**
     * Below 992 px the bubble hangs from the bar's right edge (_site-header.scss), not from the icon: its arrow is
     * moved under the speech bubble icon (`--hint-arrow-right`), and the bubble is widened when the icon stands
     * further left than its text reaches.
     */
    pointAtIcon() {
        const icon = this.element.querySelector('.site-tool-feedback');
        const bubble = this.bubbleTarget;

        bubble.style.removeProperty('--hint-arrow-right');
        bubble.style.minWidth = '';

        if (icon === null || bubble.hidden) {
            return;
        }

        const iconBox = icon.getBoundingClientRect();
        const bubbleBox = bubble.getBoundingClientRect();
        const arrowHalf = 6;
        const right = Math.round(bubbleBox.right - (iconBox.left + iconBox.width / 2) - arrowHalf);

        if (right + 2 * arrowHalf + 8 > bubbleBox.width) {
            bubble.style.minWidth = `${right + 2 * arrowHalf + 8}px`;
        }

        bubble.style.setProperty('--hint-arrow-right', `${Math.max(8, right)}px`);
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
