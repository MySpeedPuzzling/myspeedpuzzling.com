import { Controller } from '@hotwired/stimulus';
import { announce } from '../live_region.js';
import { fromKeyboard, welcomeRow } from '../new_rows.js';
import { keepsPlaceUntilNow } from '../scroll_anchoring.js';

/**
 * The end of a list that goes on (templates/_show_more.html.twig). The list grows in its own way - a Live action, a Turbo
 * Frame, a script - and this only looks after whoever tapped: once new rows are there the focus goes to the first of them
 * (WCAG 2.4.3; the button is gone or further down) and a screen reader hears how many are shown (WCAG 4.1.3).
 *
 * The wait lives in the module: a frame or a morph may take this element away together with the button. Only a tap starts
 * it, so a list made long again on Back moves nothing. A link to another page is left alone.
 *
 * The last row above the button stays where it is on the screen, and the first new row under it is the one that takes the focus:
 * "Show all" fills the gap of a leaderboard too, far above whoever pressed it (289th, and they stood at the 106th). The browser holds
 * on to nothing from the tap on (scroll_anchoring.js).
 */
const PATIENCE_MS = 30000;
// Nothing came (an error, no connection, another filter): looked at this often, the browser holds on again
const LOOKS_MS = 1000;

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
        const keys = fromKeyboard(event);
        const shown = document.querySelectorAll(list);
        const before = shown.length;
        const last = shown[before - 1] ?? null;

        stopWaiting();

        // Where the reader stands: a frame that is emptied and filled anew loses the place before its scroll event comes
        let stood = null;
        const follow = () => {
            stood = { y: window.scrollY, top: last?.getBoundingClientRect().top };
        };
        const letGo = keepsPlaceUntilNow();
        const looks = setInterval(() => {
            if (!isAsking(this.element)) {
                clearInterval(looks);
                letGo();
            }
        }, LOOKS_MS);

        follow();

        const observer = new MutationObserver(() => {
            const rows = document.querySelectorAll(list);

            if (rows.length > before) {
                const { y, top } = stood;
                const isThere = last?.isConnected === true && last.getClientRects().length > 0;

                stopWaiting();
                welcomeRow((isThere ? rows[[...rows].indexOf(last) + 1] : null) ?? rows[before], keys);

                // Never scrollBy(): iOS 26 moves the page by it twice
                const goal = isThere ? window.scrollY + Math.round(last.getBoundingClientRect().top - top) : y;

                if (window.scrollY !== goal) {
                    window.scrollTo({ top: goal, behavior: 'instant' });
                }

                announce(whatCame(list, texts));
            }
        });
        const timer = setTimeout(() => stopWaiting(), PATIENCE_MS);

        stopWaiting = () => {
            observer.disconnect();
            clearInterval(looks);
            letGo();
            window.removeEventListener('scroll', follow);
            clearTimeout(timer);
            stopWaiting = () => {};
        };

        window.addEventListener('scroll', follow, { passive: true });
        observer.observe(document.body, { childList: true, subtree: true });
    }
}

// The ring turns or the button waits, whoever brings the rows: a Live action, a frame (frame_more.js), a script (times_board_controller.js)
function isAsking(end) {
    return end.isConnected && end.querySelector('[data-show-more-wheel]:not(.d-none), [data-bringing], :disabled, [aria-disabled="true"]') !== null;
}

// "100 of 1891" as it stands under the list now; without a number that more came, without the button that it was all
function whatCame(list, texts) {
    const end = [...document.querySelectorAll('[data-show-more-list-value]')].find((element) => element.dataset.showMoreListValue === list);

    if (end === undefined) {
        return texts.allCame;
    }

    return end.querySelector('[data-show-more-count]')?.textContent.trim() || texts.came;
}
