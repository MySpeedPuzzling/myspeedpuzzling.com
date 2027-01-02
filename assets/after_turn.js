const TAKEN = ['pointerdown', 'touchstart', 'wheel', 'keydown'];

/**
 * A tablet was turned: WebKit moves the page after `resize` too, in several steps and nobody knows how many. What stands beside
 * something in the page is placed again at each of them, until the person touches the page: the scrolls after that are theirs.
 */
export class Turn {
    constructor() {
        this.width = pageWidth();
        this.isSettling = false;
        this.end = () => { this.isSettling = false; };
        TAKEN.forEach((name) => window.addEventListener(name, this.end, { capture: true, passive: true }));
    }

    /** Asked at every `resize` and scroll. A keyboard or a browser's bar changes only the height: no turn */
    goesOn() {
        const width = pageWidth();
        this.isSettling ||= width !== this.width;
        this.width = width;

        return this.isSettling;
    }

    stop() {
        TAKEN.forEach((name) => window.removeEventListener(name, this.end, { capture: true }));
    }
}

/** Not innerWidth: on an iPad it is still the old one in the `resize` of a turn, and no other `resize` comes */
export const pageWidth = () => document.documentElement.clientWidth;
