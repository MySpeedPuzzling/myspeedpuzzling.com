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

/**
 * The puzzle's page on a turned iPad, in our app only. Its list is a box with container queries (`.times-list`), and with the other
 * columns WebKit builds it anew: for one layout the list has no height, the page is hardly longer than the screen, and WebKit cuts the
 * place to that - one stood at the top and stayed there. In Safari on the same iPad the place stays.
 *
 * What stood at the top is put back there, before a frame is drawn; only when the columns changed and the place is lost.
 */
export default class extends Controller {
    connect() {
        if (window.nativePlatform !== 'ios') {
            return;
        }

        this.query = window.matchMedia(`(min-width: ${TWO_COLUMNS}px)`);
        this.turn = new Turn();
        this.place = null;
        this.moved = () => (this.turn.goesOn() ? this.putBack() : this.rememberSoon());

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
                this.place = { part, top: part.getBoundingClientRect().top - bars, y: window.scrollY, isWide: pageWidth() >= TWO_COLUMNS, isLost: false };
            }
        }
    }

    putBack() {
        window.clearTimeout(this.timer);
        const { place } = this;

        if (place === null || !(place.part.getClientRects().length > 0)) {
            return;
        }

        const isWide = pageWidth() >= TWO_COLUMNS;

        if (place.isWide !== isWide) {
            place.isWide = isWide;
            place.isLost = window.scrollY < place.y - 1;
        }

        if (place.isLost) {
            const moved = place.part.getBoundingClientRect().top - endOfBars(window) - place.top;

            if (Math.abs(moved) >= 1) {
                // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
                window.scrollTo({ top: window.scrollY + moved, left: 0, behavior: 'instant' });
            }

            place.y = window.scrollY;
        }
    }
}
