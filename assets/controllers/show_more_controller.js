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
 * What somebody looks at stays where it is on the screen: the last row above the button, or the one in the middle once they scrolled on.
 * "Show all" fills the gap of a leaderboard too, far above whoever pressed it (289th, and they stood at the 106th). The focus goes
 * to the first new row under the last one. The browser holds on to nothing from the tap on (scroll_anchoring.js).
 */
const PATIENCE_MS = 30000;
// Nothing came (an error, no connection, another filter): looked at this often, the browser holds on again
const LOOKS_MS = 1000;
// Less is a finger that slipped
const SCROLLED_ON = 24;

let stopWaiting = () => {};

export default class extends Controller {
    static targets = ['button'];

    static values = { list: String, came: String, allCame: String };

    tapped(event) {
        // A leaderboard says what came by itself and moves the focus (leaderboards/_window_announcer.html.twig)
        const isQuiet = !this.hasCameValue;

        if (!(isQuiet ? event.target.closest('button') : this.buttonTargets.some((button) => button.contains(event.target)))) {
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
        const tappedAt = window.scrollY;
        // A window scrolls by itself, and the page behind it stays
        const isInWindow = this.element.closest('.modal, dialog') !== null;
        const follow = () => {
            const hasScrolledOn = Math.abs(window.scrollY - tappedAt) > SCROLLED_ON;
            const row = isInWindow ? null : (hasScrolledOn ? nearestTheMiddle(shown) : last);
            stood = { y: window.scrollY, row, top: row?.getBoundingClientRect().top };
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
                const { y, row, top } = stood;

                stopWaiting();

                if (!isQuiet) {
                    welcomeRow((isThere(last) ? rows[[...rows].indexOf(last) + 1] : null) ?? rows[before], keys);
                }

                // Never scrollBy(): iOS 26 moves the page by it twice
                const goal = isThere(row) ? window.scrollY + Math.round(row.getBoundingClientRect().top - top) : y;

                if (window.scrollY !== goal) {
                    window.scrollTo({ top: goal, behavior: 'instant' });
                }

                if (!isQuiet) {
                    announce(whatCame(list, texts));
                }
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

const isThere = (row) => row?.isConnected === true && row.getClientRects().length > 0;

// What somebody looks at who scrolled on: of a list they are past its last row, of one they are not at yet its first
function nearestTheMiddle(rows) {
    const middle = window.innerHeight / 2;
    let nearest = null;
    let least = Infinity;

    for (const row of rows) {
        const { top, bottom, height } = row.getBoundingClientRect();
        const away = Math.abs((top + bottom) / 2 - middle);

        if (height > 0 && away < least) {
            nearest = row;
            least = away;
        }
    }

    return nearest;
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
