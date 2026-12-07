/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Previous / next of a strip of the puzzle database's starting view (docs/features/puzzle-overview/popular-puzzles.md
 * "Strips"). The strip is a native scroller (swipe, trackpad, keyboard); the buttons - shown only for a fine pointer
 * (_popular-puzzles.scss) - scroll it by about a view and are disabled at its ends. Never moves by itself. Holds no
 * state: the buttons' disabled state is read from the scroll position (a page copy kept for Back works the same), and a
 * strip whose cards all fit shows none.
 */
export default class extends Controller {
    static targets = ['track', 'previous', 'next'];

    connect() {
        this.onScroll = () => {
            if (this.frame === undefined) {
                this.frame = requestAnimationFrame(() => {
                    this.frame = undefined;
                    this.update();
                });
            }
        };
        this.trackTarget.addEventListener('scroll', this.onScroll, { passive: true });
        window.addEventListener('resize', this.onScroll, { passive: true });
        this.update();
    }

    disconnect() {
        this.trackTarget.removeEventListener('scroll', this.onScroll);
        window.removeEventListener('resize', this.onScroll);
        if (this.frame !== undefined) {
            cancelAnimationFrame(this.frame);
            this.frame = undefined;
        }
    }

    previous() {
        this.scrollByView(-1);
    }

    next() {
        this.scrollByView(1);
    }

    scrollByView(direction) {
        const track = this.trackTarget;
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        track.scrollBy({ left: direction * Math.max(track.clientWidth * 0.85, 120), behavior: reduced ? 'auto' : 'smooth' });
    }

    update() {
        const track = this.trackTarget;
        const end = track.scrollWidth - track.clientWidth;
        // Everything in view (a wide screen, two event cards): no buttons at all
        this.element.classList.toggle('popular-strip-fits', end <= 2);
        if (this.hasPreviousTarget) {
            this.previousTarget.disabled = track.scrollLeft <= 2;
        }
        if (this.hasNextTarget) {
            this.nextTarget.disabled = track.scrollLeft >= end - 2;
        }
    }
}
