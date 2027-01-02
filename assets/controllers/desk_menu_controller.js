import { Controller } from '@hotwired/stimulus';

/** A mouse only crossing the bar opens nothing */
export const OPENS_AFTER_MS = 200;
/** Long enough to cut the corner on the way from the word to its menu */
export const CLOSES_AFTER_MS = 500;

/** Narrower than that no page has the bar */
const HAS_BAR = '(min-width: 576px)';
/** From here on it is the computer's, before that the tablet's: window.fitDeskBar asks it */
const IS_WIDE = '(min-width: 992px)';

/**
 * The menus of the computer's top bar: More, Me, the shield and a guest's languages (templates/desk_bar/,
 * docs/design-system/top-bar.md). Each is a `word` (a <button aria-controls>) and the `panel` right after it.
 *
 * - A mouse opens by resting on the word and closes a moment after it left the word and the menu; a click opens and
 *   keeps it open, a second one closes it, and then the word stays quiet until the mouse has left it.
 * - What comes under a mouse at rest opens nothing: a new page (Back from the keyboard), or the bar once something over it
 *   has closed (the X of a big picture lies over Me). The mouse has to move first.
 * - A finger or a pen only taps. A keyboard: Enter or Space, the arrows inside, Tab through and out, Escape.
 * - One thing is open at a time: also the bell's list and the search close a menu, and a menu closes the bell's list.
 *
 * What fits into the bar is decided before it is drawn (window.fitDeskBar, desk_bar/_fit.html.twig); here only again after
 * the window, the room of the bar or the letters changed on an open page.
 */
export default class extends Controller {
    static targets = ['word', 'panel'];

    connect() {
        this.open = null;
        this.held = false;
        this.quiet = null;
        // Where the mouse was last seen, and whether a word came under it while it lay still
        this.at = null;
        this.waits = true;
        this.events = new AbortController();
        const { signal } = this.events;

        document.addEventListener('pointerdown', (event) => this.isInside(event.target) || this.close(), { signal });
        // Before anything on the page can stop them
        document.addEventListener('pointerdown', (event) => this.seen(event), { signal, capture: true, passive: true });
        document.addEventListener('pointermove', (event) => this.moved(event), { signal, capture: true, passive: true });
        // The search field, a window, the page: wherever the keyboard goes
        document.addEventListener('focusin', (event) => this.isInside(event.target) || this.close(), { signal });
        document.addEventListener('keydown', (event) => this.pressed(event), { signal });
        document.addEventListener('show.bs.dropdown', () => this.close(), { signal });
        document.addEventListener('turbo:visit', () => this.close(), { signal });
        document.addEventListener('turbo:before-cache', () => this.close(), { signal });
        window.addEventListener('resize', () => this.resized(), { signal, passive: true });
        // Turned: WebKit often sends `resize` before a media query has its new answer, and no other one after it
        this.queries = [HAS_BAR, IS_WIDE].map((query) => window.matchMedia(query));
        this.queries.forEach((query) => query.addEventListener?.('change', () => this.resized(), { signal }));

        window.fitDeskBar?.();
        this.watch();
    }

    disconnect() {
        this.close();
        this.events.abort();
        this.sizes?.disconnect();
        this.letters?.remove();
        this.letters = null;
    }

    /**
     * Somebody makes the letters larger while the page is open: no window changes its size then and nothing tells a script. A
     * word nobody sees grows with them, in no step of the bar, so what the bar gives up never asks again. The pages of online
     * events have nothing of it (until 28 February 2027).
     */
    watch() {
        const bar = this.element.querySelector(':scope > .navbar > .container');

        if (bar === null || window.ResizeObserver === undefined || document.body.classList.contains('links-as-before')) {
            return;
        }

        // A copy of the page that Turbo kept has the word of its time in it
        this.element.querySelectorAll('[data-desk-letters]').forEach((old) => old.remove());

        this.bar = bar;
        this.letters = document.createElement('span');
        this.letters.dataset.deskLetters = '';
        this.letters.textContent = 'MySpeedPuzzling';
        this.letters.setAttribute('aria-hidden', 'true');
        this.letters.style.cssText = 'position:absolute;top:0;left:0;visibility:hidden;white-space:nowrap;font-size:1rem;pointer-events:none';
        this.element.append(this.letters);
        this.fitted = this.room();
        this.sizes = new window.ResizeObserver(() => this.changed());
        this.sizes.observe(this.letters);
        this.sizes.observe(bar);
    }

    /** The two widths the answer of window.fitDeskBar hangs on; null while the header is not shown */
    room() {
        const letters = this.letters.getBoundingClientRect().width;
        const bar = this.bar.getBoundingClientRect().width;

        return letters === 0 || bar === 0 ? null : { letters, bar };
    }

    /** Called before the page is drawn, so nobody sees the bar in between. Less than half a pixel is no change */
    changed() {
        const now = this.room();

        if (now === null || !window.matchMedia(HAS_BAR).matches) {
            return;
        }

        if (this.fitted === null || Math.abs(now.letters - this.fitted.letters) >= .5 || Math.abs(now.bar - this.fitted.bar) >= .5) {
            this.resized();
        }
    }

    /** `pointerenter` comes before it, so the word that waited for this move is entered here */
    moved(event) {
        if (event.pointerType !== 'mouse' || this.isAtRest(event)) {
            return;
        }

        this.seen(event);

        if (!this.waits) {
            return;
        }

        this.waits = false;
        const under = [...this.wordTargets, ...this.panelTargets].find((element) => element.contains(event.target));

        if (under !== undefined) {
            this.rest(this.wordOf(under));
        }
    }

    seen(event) {
        if (event.pointerType === 'mouse') {
            this.at = { x: event.screenX, y: event.screenY };
        }
    }

    /** Less than a pixel is no move */
    isAtRest(event) {
        return this.at !== null && Math.abs(event.screenX - this.at.x) < 1 && Math.abs(event.screenY - this.at.y) < 1;
    }

    enter(event) {
        if (event.pointerType !== 'mouse') {
            return;
        }

        window.clearTimeout(this.timer);

        if (this.at === null || this.isAtRest(event)) {
            this.waits = true;

            return;
        }

        this.rest(this.wordOf(event.currentTarget));
    }

    /** The mouse is on the word or in its menu */
    rest(word) {
        window.clearTimeout(this.timer);

        // Something was opened on purpose: only a click takes its place
        if (this.open === word || this.quiet === word || this.held || this.openList() !== null) {
            return;
        }

        this.timer = window.setTimeout(() => this.show(word, false), OPENS_AFTER_MS);
    }

    leave(event) {
        if (event.pointerType !== 'mouse') {
            return;
        }

        const word = this.wordOf(event.currentTarget);
        window.clearTimeout(this.timer);

        if (event.currentTarget === word && this.quiet === word) {
            this.quiet = null;
        }

        if (this.open !== null && !this.held) {
            this.timer = window.setTimeout(() => this.close(), CLOSES_AFTER_MS);
        }
    }

    toggle(event) {
        const word = event.currentTarget;
        window.clearTimeout(this.timer);

        if (this.open !== word) {
            this.show(word, true);
        } else if (!this.held) {
            this.held = true;
        } else {
            this.close();
            this.quiet = word;
        }
    }

    /** A line was chosen: the menu goes at once, the page may take a moment. A new tab leaves it open */
    chosen(event) {
        if (!event.metaKey && !event.ctrlKey && !event.shiftKey && event.target.closest('a')) {
            this.close();
        }
    }

    show(word, held) {
        this.close();
        this.openList()?.hide();

        const panel = this.panelOf(word);
        this.open = word;
        this.held = held;
        word.setAttribute('aria-expanded', 'true');
        panel.classList.add('is-open');
        this.place();
    }

    close({ focus = false } = {}) {
        window.clearTimeout(this.timer);

        if (this.open === null) {
            return;
        }

        const word = this.open;
        this.open = null;
        this.held = false;
        this.panelOf(word).classList.remove('is-open');
        word.setAttribute('aria-expanded', 'false');

        if (focus) {
            word.focus();
        }
    }

    pressed(event) {
        if (event.isComposing) {
            return;
        }

        if (event.key === 'Escape' && this.open !== null) {
            this.close({ focus: this.isInside(document.activeElement) });

            return;
        }

        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
            return;
        }

        const at = document.activeElement;
        const word = this.wordTargets.find((one) => one === at || this.panelOf(one).contains(at));

        if (word === undefined || (word === at && event.key === 'ArrowUp')) {
            return;
        }

        event.preventDefault();

        if (word === at) {
            window.clearTimeout(this.timer);
            this.open === word ? (this.held = true) : this.show(word, true);
        }

        // A word that has room in the bar is not shown in its menu
        const lines = [...this.panelOf(word).querySelectorAll('a[href]')].filter((line) => line.getClientRects().length > 0);
        const next = lines.indexOf(at) + (event.key === 'ArrowDown' ? 1 : -1);

        (next < 0 ? word : lines[Math.min(next, lines.length - 1)]).focus();
    }

    /** Under its word; the last one ends with the bar, the shield's stands under the middle of its icon */
    place() {
        if (this.open === null) {
            return;
        }

        const panel = this.panelOf(this.open);
        const bar = panel.offsetParent;

        if (bar === null) {
            return;
        }

        const word = this.open.getBoundingClientRect();
        const start = bar.getBoundingClientRect().left;
        // 8 px over the last word's own air on the right
        const end = bar.clientWidth - parseFloat(window.getComputedStyle(bar).paddingRight) + 8;
        const width = panel.offsetWidth;
        const left = {
            start: word.left - start - 12,
            middle: word.left - start + word.width / 2 - width / 2,
            end: word.right - start - width,
            bar: end - width,
        }[panel.dataset.deskMenuPlace ?? 'start'];

        panel.style.left = `${Math.round(Math.max(12, Math.min(left, end - width)))}px`;
    }

    resized() {
        window.fitDeskBar?.();

        if (this.letters) {
            this.fitted = this.room();
        }

        if (this.open === null) {
            return;
        }

        // A narrow window has its own header (and very large letters the one of before): the word is gone, its menu with it
        if (window.matchMedia(HAS_BAR).matches && this.open.getClientRects().length > 0) {
            this.place();
        } else {
            this.close();
        }
    }

    isInside(node) {
        return node instanceof Node && this.wordTargets.some((word) => word.contains(node) || this.panelOf(word).contains(node));
    }

    wordOf(element) {
        return this.wordTargets.find((word) => word === element || this.panelOf(word) === element);
    }

    panelOf(word) {
        return this.panelTargets.find((panel) => panel.id === word.getAttribute('aria-controls'));
    }

    /** The bell's list, when it is open */
    openList() {
        const toggle = this.element.querySelector('[data-bs-toggle="dropdown"].show');

        return toggle === null ? null : window.bootstrap?.Dropdown.getInstance(toggle) ?? null;
    }
}
