import { Controller } from '@hotwired/stimulus';
import { announce } from '../live_region.js';
import { keepsPlaceOnce } from '../scroll_anchoring.js';

/* stimulusFetch: 'lazy' */

/**
 * After a leaderboard's gap row or "Show more" revealed rows (templates/leaderboards/_window_announcer.html.twig,
 * docs/features/xp-levels/ux-polish/design-spec.md §8.4): focus moves to the first new row (WCAG 2.4.3) and a polite live
 * region says what came (WCAG 4.1.3). Runs on connect (a Turbo Frame render) and whenever the values change (a Live
 * Component morph).
 */
export default class extends Controller {
    static values = { focus: String, announce: String };

    connect() {
        this.run();
    }

    focusValueChanged() {
        this.run();
    }

    announceValueChanged() {
        this.run();
    }

    run() {
        if (!this.element.isConnected || this.lastRun === `${this.focusValue}|${this.announceValue}`) {
            return;
        }

        this.lastRun = `${this.focusValue}|${this.announceValue}`;

        const row = this.focusValue ? document.getElementById(this.focusValue) : null;

        if (row) {
            // Before the focus lays the page out
            keepsPlaceOnce();

            if (!row.hasAttribute('tabindex')) {
                row.setAttribute('tabindex', '-1');
            }

            row.focus({ preventScroll: false });
        }

        if (this.announceValue) {
            announce(this.announceValue);
        }
    }
}
