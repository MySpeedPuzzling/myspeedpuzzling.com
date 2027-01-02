import { BY_A_PERSON } from './keep_place.js';

/**
 * A tablet was turned: WebKit moves the page after `resize` too, in several steps and nobody knows how many. What stands beside
 * something in the page is placed again at each of them, until the person touches the page: the scrolls after that are theirs.
 */
export class Turn {
    /**
     * @param {() => void} [grows] the page has another size while the turn goes on: it may grow after its last scroll
     * @param {() => void} [ends] a turn that went on is over
     */
    constructor({ grows, ends } = {}) {
        this.width = pageWidth();
        this.isSettling = false;
        this.grows = grows;
        this.sizes = null;
        this.end = () => {
            if (this.isSettling) {
                this.isSettling = false;
                this.forgetSizes();
                ends?.();
            }
        };
        BY_A_PERSON.forEach((name) => window.addEventListener(name, this.end, { capture: true, passive: true }));
    }

    /** Asked at every `resize` and scroll. A keyboard or a browser's bar changes only the height: no turn */
    goesOn() {
        const width = pageWidth();

        if (!this.isSettling && width !== this.width) {
            this.isSettling = true;

            if (this.grows !== undefined) {
                this.sizes = new ResizeObserver(this.grows);
                this.sizes.observe(document.body);
            }
        }

        this.width = width;

        return this.isSettling;
    }

    stop() {
        this.forgetSizes();
        BY_A_PERSON.forEach((name) => window.removeEventListener(name, this.end, { capture: true }));
    }

    forgetSizes() {
        this.sizes?.disconnect();
        this.sizes = null;
    }
}

/** Not innerWidth: on an iPad it is still the old one in the `resize` of a turn, and no other `resize` comes */
export const pageWidth = () => document.documentElement.clientWidth;

/** False while the window still says its size from before the turn: WebKit may cut the place by that old height */
export const isWindowTurned = () => window.innerWidth === pageWidth();
