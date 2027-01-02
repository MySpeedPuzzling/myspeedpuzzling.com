import { Controller } from '@hotwired/stimulus';
import { Turn, isWindowTurned, pageWidth } from '../after_turn.js';
import { endOfBars } from '../keep_place.js';

// Here the parts of the puzzle's page change from one column to two (_puzzle-page-head.scss)
const TWO_COLUMNS = 992;
const isWide = () => pageWidth() >= TWO_COLUMNS;
// How tall the page is held in one column and in two: each counts only in its own (_puzzle-page-head.scss)
const heldWhen = (wide) => (wide ? '--held-in-two-columns' : '--held-in-one-column');
// What may stand at the top: a person's row, else a part of the page
const PARTS = '.times-row, .puzzle-main .filter-place, .puzzle-first, .puzzle-aside > *, .puzzle-qa, .puzzle-section';
const STEP = 16;
// The page has come to rest: looking for what stands at the top in every frame would cost the scrolling
const RESTS_MS = 100;
// WebKit moved the page until 90 ms after the first event with the new columns. Later than this it is a person: a tap on the clock or
// on the app's tab and VoiceOver scroll without a touch on the page
const SETTLES_MS = 1000;

/**
 * The puzzle's page on a turned iPad, in our app only. Its list is a box with container queries (`.times-list`), and with the other
 * columns WebKit builds it anew: for one layout the list has no height, the page is hardly longer than the screen, and WebKit cuts the
 * place to that - one stood at the top and stayed there. In Safari on the same iPad the place stays.
 *
 * Put back afterwards, the top was still seen for a moment, so the page must not get short. That layout is over before the first event
 * of the turn: at rest already the page gets the height it will need, which counts only with the other columns. The turn then only
 * moves what stood at the top to where it stood.
 */
export default class extends Controller {
    connect() {
        // A phone never has two columns. The screen, not the window: an iPad's may be narrow beside another app
        if (window.nativePlatform !== 'ios' || Math.max(window.screen.width, window.screen.height) < TWO_COLUMNS) {
            return;
        }

        this.query = window.matchMedia(`(min-width: ${TWO_COLUMNS}px)`);
        this.turn = new Turn({ grows: () => this.putBack(), ends: () => this.putBack({ isOver: true }) });
        this.place = null;
        this.hasResized = false;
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

            this.hasResized ||= type === 'resize';
            this.putBack();
        };
        // The page refreshed in place has lost what this wrote on it
        this.rendered = () => this.turn.isSettling || this.rememberSoon();
        this.beforeCache = () => {
            window.clearTimeout(this.timer);
            this.letGo();
        };

        window.addEventListener('scroll', this.moved, { passive: true });
        window.addEventListener('resize', this.moved);
        this.query.addEventListener('change', this.moved);
        document.addEventListener('turbo:render', this.rendered);
        document.addEventListener('turbo:before-cache', this.beforeCache);
        this.rememberSoon();
    }

    disconnect() {
        if (this.moved === undefined) {
            return;
        }

        this.beforeCache();
        this.turn.stop();
        window.removeEventListener('scroll', this.moved);
        window.removeEventListener('resize', this.moved);
        this.query.removeEventListener('change', this.moved);
        document.removeEventListener('turbo:render', this.rendered);
        document.removeEventListener('turbo:before-cache', this.beforeCache);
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
                this.place = { part, top: part.getBoundingClientRect().top - bars, isWide: isWide(), hasTurned: false };
            }
        }

        this.holdForTheTurn();
    }

    /** As tall as the place needs on a screen turned either way; nothing of it is seen before the turn */
    holdForTheTurn() {
        this.letGo();
        this.hasResized = false;

        if (this.place !== null) {
            this.element.style.setProperty(heldWhen(!isWide()), `${Math.ceil(window.scrollY + Math.max(window.innerWidth, window.innerHeight))}px`);
        }
    }

    letGo() {
        [true, false].forEach((wide) => this.element.style.removeProperty(heldWhen(wide)));
    }

    putBack({ isOver = false } = {}) {
        const { place } = this;

        if (place === null) {
            return;
        }

        place.hasTurned ||= place.isWide !== isWide();

        if (!place.hasTurned) {
            return;
        }

        // Measured as long as the page really is, and taken back before anything is drawn
        const { style } = this.element;
        const held = style.getPropertyValue(heldWhen(isWide()));
        style.removeProperty(heldWhen(isWide()));

        const isBuilt = place.part.getClientRects().length > 0;

        if (isBuilt) {
            const height = isWindowTurned() ? window.innerHeight : document.documentElement.clientHeight;
            const wanted = window.scrollY + place.part.getBoundingClientRect().top - endOfBars(window) - place.top;
            const top = Math.max(0, Math.min(wanted, document.documentElement.scrollHeight - height));

            if (Math.abs(top - window.scrollY) >= 1) {
                // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
                window.scrollTo({ top, left: 0, behavior: 'instant' });
            }
        }

        // `resize` is the last an iPad says of a turn. By then the list has its height again, the window maybe not yet
        if (isOver || (this.hasResized && isBuilt && isWindowTurned())) {
            this.holdForTheTurn();
        } else if (held !== '') {
            style.setProperty(heldWhen(isWide()), held);
        }
    }
}
