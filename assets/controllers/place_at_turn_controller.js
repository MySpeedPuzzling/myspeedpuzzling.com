import { Controller } from '@hotwired/stimulus';
import { Turn, pageWidth } from '../after_turn.js';
import { endOfBars } from '../keep_place.js';

// Here the parts of the puzzle's page change from one column to two (_puzzle-page-head.scss)
const TWO_COLUMNS = 992;
// What may stand at the top: a person's row, else a part of the page
const PARTS = '.times-row, .puzzle-main .filter-place, .puzzle-first, .puzzle-aside > *, .puzzle-qa, .puzzle-section';
const STEP = 16;
// The page has come to rest: looking for what stands at the top in every frame would cost the scrolling
const RESTS_MS = 100;
// The place was seen cut 90 ms after the first event with the new columns. Later than this it is a person: a tap on the clock or on the
// app's tab and VoiceOver scroll without a touch on the page
const SETTLES_MS = 1000;

/**
 * The puzzle's page on a turned iPad, in our app only. Its list is a box with container queries (`.times-list`), and with the other
 * columns WebKit builds it anew: for one layout the list has no height, the page is hardly longer than the screen, and WebKit cuts the
 * place to that - one stood at the top and stayed there. In Safari on the same iPad the place stays.
 *
 * What stood at the top is put back there, before a frame is drawn; only when the columns changed and the place is lost. The place may
 * still be the old one in the first events with the new columns, and be cut again after it was put back: every event of the turn asks.
 */
export default class extends Controller {
    connect() {
        if (window.nativePlatform !== 'ios') {
            return;
        }

        this.query = window.matchMedia(`(min-width: ${TWO_COLUMNS}px)`);
        this.turn = new Turn();
        this.place = null;
        this.moved = ({ type }) => {
            const wasSettling = this.turn.isSettling;

            if (!this.turn.goesOn()) {
                this.rememberSoon();

                return;
            }

            if (!wasSettling || type !== 'scroll') {
                window.clearTimeout(this.timer);
                this.timer = window.setTimeout(this.turn.end, SETTLES_MS);
            }

            this.putBack();
        };

        window.addEventListener('scroll', this.moved, { passive: true });
        window.addEventListener('resize', this.moved);
        this.query.addEventListener('change', this.moved);
        this.rememberSoon();
    }

    disconnect() {
        if (this.moved === undefined) {
            return;
        }

        window.clearTimeout(this.timer);
        this.turn.stop();
        window.removeEventListener('scroll', this.moved);
        window.removeEventListener('resize', this.moved);
        this.query.removeEventListener('change', this.moved);
    }

    rememberSoon() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.remember(), RESTS_MS);
    }

    remember() {
        const bars = endOfBars(window);
        this.place = null;

        for (let y = bars + 1; window.scrollY > 0 && y < window.innerHeight && this.place === null; y += STEP) {
            const part = document.elementFromPoint(pageWidth() / 2, y)?.closest(PARTS);

            if (part) {
                this.place = { part, top: part.getBoundingClientRect().top - bars, y: window.scrollY, isWide: pageWidth() >= TWO_COLUMNS, hasTurned: false, isLost: false };
            }
        }
    }

    putBack() {
        const { place } = this;

        if (place === null || !(place.part.getClientRects().length > 0)) {
            return;
        }

        // Both stay until somebody scrolls: `y` is the last place nobody had cut, and once put back it is put back at the next turn too
        place.hasTurned ||= place.isWide !== (pageWidth() >= TWO_COLUMNS);
        place.isLost ||= place.hasTurned && window.scrollY < place.y - 1;

        if (!place.isLost) {
            return;
        }

        const moved = place.part.getBoundingClientRect().top - endOfBars(window) - place.top;

        if (Math.abs(moved) >= 1) {
            // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
            window.scrollTo({ top: window.scrollY + moved, left: 0, behavior: 'instant' });
        }
    }
}
