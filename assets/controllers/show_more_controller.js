import { Controller } from '@hotwired/stimulus';
import { announce } from '../live_region.js';

/**
 * The end of a list that goes on (templates/_show_more.html.twig). The list grows in its own way - a Live action, a Turbo
 * Frame, a script - and this only looks after whoever tapped: once new rows are there the focus goes to the first of them
 * (WCAG 2.4.3; the button is gone or further down) and a screen reader hears how many are shown (WCAG 4.1.3).
 *
 * The wait lives in the module: a frame or a morph may take this element away together with the button. Only a tap starts
 * it, so a list made long again on Back moves nothing. A link to another page is left alone.
 */
const PATIENCE_MS = 30000;

let stopWaiting = () => {};

export default class extends Controller {
    static targets = ['button'];

    static values = { list: String, came: String, allCame: String };

    tapped(event) {
        if (!this.buttonTargets.some((button) => button.contains(event.target))) {
            return;
        }

        const list = this.listValue;
        const texts = { came: this.cameValue, allCame: this.allCameValue };
        // A click from the keyboard has no detail
        const keys = event.detail === 0;
        const before = document.querySelectorAll(list).length;

        stopWaiting();

        // Where the reader stands: a frame that is emptied and filled anew loses the place before its scroll event comes
        let stood = window.scrollY;
        const follow = () => {
            stood = window.scrollY;
        };

        const observer = new MutationObserver(() => {
            const rows = document.querySelectorAll(list);

            if (rows.length > before) {
                stopWaiting();
                this.welcome(rows[before], keys);

                if (window.scrollY !== stood) {
                    window.scrollTo({ top: stood, behavior: 'instant' });
                }

                announce(whatCame(list, texts));
            }
        });
        const timer = setTimeout(() => stopWaiting(), PATIENCE_MS);

        stopWaiting = () => {
            observer.disconnect();
            window.removeEventListener('scroll', follow);
            clearTimeout(timer);
            stopWaiting = () => {};
        };

        window.addEventListener('scroll', follow, { passive: true });
        observer.observe(document.body, { childList: true, subtree: true });
    }

    welcome(row, keys) {
        if (!row.hasAttribute('tabindex')) {
            row.setAttribute('tabindex', '-1');
        }

        row.setAttribute('data-show-more-first', keys ? 'keys' : 'tap');
        // It stands where the button was: nothing may scroll
        row.focus({ preventScroll: true });
    }
}

// "100 of 1891" as it stands under the list now; without a number that more came, without the button that it was all
function whatCame(list, texts) {
    const end = [...document.querySelectorAll('[data-show-more-list-value]')].find((element) => element.dataset.showMoreListValue === list);

    if (end === undefined) {
        return texts.allCame;
    }

    return end.querySelector('[data-show-more-count]')?.textContent.trim() || texts.came;
}
