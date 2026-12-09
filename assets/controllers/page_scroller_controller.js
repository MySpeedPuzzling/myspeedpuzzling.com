import { Controller } from '@hotwired/stimulus';
import {
    markHistoryEntry,
    newScrollKey,
    pageScroller,
    rememberPageScroll,
    trackPageScroll,
    untrackPageScroll,
} from '../page_scroller.js';

// The first connect after a full load takes the entry's key (and the position to restore) from the inline script
// _page_scroller_restore.html.twig; every later connect is a Turbo visit - a new entry that starts at the top
let firstPage = true;

// Scrolled down this far in one go: the bars slide away; up this far: they come back (LinkedIn: a short flick up)
const AWAY_AFTER_PX = 16;
const BACK_AFTER_PX = 40;
// Following what grows in after a restore (pictures, live components) ends at the visitor's first touch, or after this
const RESTORE_FOLLOW_MS = 4000;
// The bars' slide in "hide" mode (_web-tab-bar.scss $chrome-motion)
const CHROME_SLIDE_MS = 220;

/**
 * The page's scroller on phone web (#page-scroller in base.html.twig, `display: contents` everywhere else; the module
 * assets/page_scroller.js; docs/features/home-feed/phase-1b-navigation.md "Inner scroller"):
 * - keeps the scroll position of this history entry (sessionStorage, written while scrolling and before every visit
 *   and unload) and, after Back, follows the content growing in until the restored position is reached;
 * - "hide" / "home" mode (_web_nav_mode.html.twig): toggles `nav-chrome-away` on <html> while scrolling down - the
 *   header and the tab bar slide away (_web-tab-bar.scss), back on a scroll up of BACK_AFTER_PX, near the top, at the
 *   end, when focus goes into them, and on every new page;
 * - keeps an open flatpickr calendar (appended to <body>) next to its field while the page scrolls;
 * - scrolls `#top` links (the document's top to a browser) to the scroller's top;
 * - our pull-to-refresh lives in pwa_lifecycle_controller.js (the installed app's, also on the phone web's box);
 * - `navtap` (?navtap=1): keeps the document at 1 px and turns iOS's tap on the clock (document to 0) into "box to top";
 * - undoes iOS Safari's pan of the document that a keyboard may leave behind (the document never scrolls here).
 * It writes no style; nothing runs while the document scrolls (a desktop: the wrapper has no box).
 */
export default class extends Controller {
    static values = { home: Boolean };

    connect() {
        const restore = firstPage ? window.mspPageScroll : null;
        firstPage = false;

        this.key = restore?.key ?? newScrollKey();
        trackPageScroll(this.element, this.key);

        this.lastY = this.element.scrollTop;
        this.down = 0;
        this.up = 0;
        this.root = document.documentElement;
        this.root.classList.remove('nav-chrome-away', 'nav-chrome-gone');

        this.onScroll = () => {
            if (this.frame) {
                return;
            }

            this.frame = requestAnimationFrame(() => {
                this.frame = null;
                this.followScroll();
                this.keepCalendarsByTheirField();
            });

            clearTimeout(this.saveTimer);
            this.saveTimer = setTimeout(() => rememberPageScroll(), 150);
        };
        this.onLeave = () => rememberPageScroll();
        this.onHidden = () => {
            if (document.visibilityState === 'hidden') {
                rememberPageScroll();
            }
        };
        this.onLoad = () => {
            markHistoryEntry();
            this.park();
        };
        this.onFocusIn = (event) => {
            if (event.target instanceof Element && event.target.closest('.site-header, .web-tab-bar')) {
                this.show();
            }
        };
        this.onViewport = () => {
            this.undoKeyboardPan();
            this.park();
        };
        this.onWindowScroll = () => this.statusBarTap();
        this.onFocusOut = (event) => {
            if (event.target instanceof Element && event.target.matches('input, textarea, select, [contenteditable="true"]')) {
                this.lastFieldBlur = Date.now();
            }
        };
        this.onClick = (event) => this.toTop(event);

        this.element.addEventListener('scroll', this.onScroll, { passive: true });
        this.element.addEventListener('click', this.onClick);
        document.addEventListener('turbo:before-visit', this.onLeave);
        document.addEventListener('turbo:before-render', this.onLeave);
        document.addEventListener('turbo:load', this.onLoad);
        document.addEventListener('visibilitychange', this.onHidden);
        document.addEventListener('focusin', this.onFocusIn);
        document.addEventListener('focusout', this.onFocusOut);
        window.addEventListener('pagehide', this.onLeave);
        window.visualViewport?.addEventListener('resize', this.onViewport);
        window.addEventListener('scroll', this.onWindowScroll, { passive: true });
        window.addEventListener('resize', this.onViewport, { passive: true });

        if (restore && restore.y > 0) {
            this.followRestore(restore.y);
        }

        this.park();
    }

    disconnect() {
        untrackPageScroll(this.element);
        this.stopRestore();

        this.element.removeEventListener('scroll', this.onScroll);
        this.element.removeEventListener('click', this.onClick);
        document.removeEventListener('turbo:before-visit', this.onLeave);
        document.removeEventListener('turbo:before-render', this.onLeave);
        document.removeEventListener('turbo:load', this.onLoad);
        document.removeEventListener('visibilitychange', this.onHidden);
        document.removeEventListener('focusin', this.onFocusIn);
        document.removeEventListener('focusout', this.onFocusOut);
        window.removeEventListener('pagehide', this.onLeave);
        window.visualViewport?.removeEventListener('resize', this.onViewport);
        window.removeEventListener('scroll', this.onWindowScroll);
        window.removeEventListener('resize', this.onViewport);
        clearTimeout(this.parkTimer);

        cancelAnimationFrame(this.frame);
        this.frame = null;
        clearTimeout(this.saveTimer);
        clearTimeout(this.goneTimer);
        this.root.classList.remove('nav-chrome-away', 'nav-chrome-gone');
    }

    active() {
        return pageScroller() === this.element;
    }

    // ---- Back: the position the inline script set, kept while the page grows in -------------------------------------

    followRestore(y) {
        this.restoreTo = y;

        const apply = () => {
            if (this.restoreTo === null || !this.active()) {
                return;
            }

            const max = this.element.scrollHeight - this.element.clientHeight;

            if (Math.abs(this.element.scrollTop - Math.min(this.restoreTo, max)) > 1) {
                this.element.scrollTo({ top: this.restoreTo, left: 0, behavior: 'instant' });
            }

            this.lastY = this.element.scrollTop;

            if (max >= this.restoreTo) {
                // Reached; whatever grows later grows below the visitor's view or is theirs to scroll to
                this.stopRestore();
            }
        };

        this.stopRestoreOnInput = () => this.stopRestore();
        ['touchstart', 'wheel', 'keydown', 'pointerdown'].forEach((type) => {
            window.addEventListener(type, this.stopRestoreOnInput, { passive: true, capture: true });
        });

        if (typeof ResizeObserver !== 'undefined') {
            this.restoreObserver = new ResizeObserver(apply);
            [...this.element.children].forEach((child) => this.restoreObserver.observe(child));
        }

        this.restoreApply = apply;
        window.addEventListener('load', apply);
        this.restoreTimer = setTimeout(() => this.stopRestore(), RESTORE_FOLLOW_MS);
        apply();
    }

    stopRestore() {
        if (this.restoreTo === undefined || this.restoreTo === null) {
            return;
        }

        this.restoreTo = null;
        this.restoreObserver?.disconnect();
        this.restoreObserver = null;
        clearTimeout(this.restoreTimer);
        window.removeEventListener('load', this.restoreApply);
        ['touchstart', 'wheel', 'keydown', 'pointerdown'].forEach((type) => {
            window.removeEventListener(type, this.stopRestoreOnInput, { capture: true });
        });
    }

    // `#top` (the puzzle list's "Back to top") is the top of the document to a browser - which does not scroll here
    toTop(event) {
        const link = event.target instanceof Element ? event.target.closest('a[href="#top"]') : null;

        if (link === null || event.defaultPrevented || !this.active() || document.getElementById('top') !== null) {
            return;
        }

        event.preventDefault();
        this.element.scrollTo({ top: 0, left: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
    }

    // ---- "hide" mode -------------------------------------------------------------------------------------------------

    hides() {
        return this.root.classList.contains('navmode-hide') || (this.root.classList.contains('navmode-home') && this.homeValue);
    }

    followScroll() {
        const element = this.element;
        const max = Math.max(0, element.scrollHeight - element.clientHeight);
        // Clamped: the rubber band past either end is no change of direction
        const y = Math.min(Math.max(element.scrollTop, 0), max);
        const delta = y - this.lastY;
        this.lastY = y;

        if (!this.hides() || !this.active() || (this.restoreTo ?? null) !== null) {
            this.show();
            return;
        }

        const header = element.querySelector(':scope > .site-header');
        const nearTop = y <= (header ? header.offsetHeight : 56);
        const atEnd = y >= max - 2;

        if (nearTop || atEnd) {
            this.show();
            return;
        }

        if (delta > 0) {
            this.down += delta;
            this.up = 0;

            // Never while the visitor works in the header or the bar (a dropdown open, a focused control)
            if (this.down >= AWAY_AFTER_PX && !document.activeElement?.closest?.('.site-header, .web-tab-bar')) {
                this.away();
            }
        } else if (delta < 0) {
            this.up -= delta;
            this.down = 0;

            if (this.up >= BACK_AFTER_PX) {
                this.show();
            }
        }
    }

    away() {
        if (this.root.classList.contains('nav-chrome-away')) {
            return;
        }

        this.root.classList.add('nav-chrome-away');
        // Out of the page after the slide: iOS 26 Safari tints its toolbar from the bar even when it is moved away
        clearTimeout(this.goneTimer);
        this.goneTimer = setTimeout(() => {
            if (this.root.classList.contains('nav-chrome-away')) {
                this.root.classList.add('nav-chrome-gone');
            }
        }, CHROME_SLIDE_MS + 40);
    }

    show() {
        this.down = 0;
        this.up = 0;
        clearTimeout(this.goneTimer);

        if (this.root.classList.contains('nav-chrome-gone')) {
            this.root.classList.remove('nav-chrome-gone');
            // Laid out again below the screen first, so it slides in rather than appearing
            document.querySelector('.web-tab-bar')?.getBoundingClientRect();
        }

        this.root.classList.remove('nav-chrome-away');
    }

    // flatpickr puts its calendar into <body> at the field's place in the document - which does not scroll here, so an
    // open calendar would stay behind while its field scrolls away (the add-result form's date). It is placed again
    keepCalendarsByTheirField() {
        if (document.querySelector('.flatpickr-calendar.open') === null) {
            return;
        }

        document.querySelectorAll('.flatpickr-input').forEach((input) => {
            const picker = input._flatpickr;

            if (picker?.isOpen && typeof picker._positionCalendar === 'function') {
                picker._positionCalendar();
            }
        });
    }

    // ---- the status-bar tap (`navtap`, ?navtap=1 - Jan's comparison) ----------------------------------------------

    // iOS scrolls only the DOCUMENT to the top on a tap on the clock. With `navtap` the document is one pixel taller
    // than the screen (_web-tab-bar.scss) and kept at 1; swipes go to the box (overscroll contained), so the document
    // moves only by that tap - to 0, which is the signal
    tapsTheClock() {
        return this.root.classList.contains('navtap') && this.active();
    }

    park() {
        if (!this.tapsTheClock() || window.scrollY === 1) {
            return;
        }

        window.scrollTo({ top: 1, left: 0, behavior: 'instant' });
    }

    statusBarTap() {
        if (!this.tapsTheClock() || window.scrollY > 0) {
            return;
        }

        // Not a tap on the clock: an overlay chaining its scroll out, or iOS settling after the keyboard
        if (this.overlayOpen() || this.typedRecently()) {
            clearTimeout(this.parkTimer);
            this.parkTimer = setTimeout(() => this.park(), 450);

            return;
        }

        this.show();
        this.element.scrollTo({ top: 0, left: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });

        // Back to 1 once iOS's own glide of the document to 0 is over (parking at once would fight it)
        clearTimeout(this.parkTimer);
        this.parkTimer = setTimeout(() => this.park(), 450);
    }

    overlayOpen() {
        return this.root.matches('.site-menu-open, .ev-sheet-open')
            || document.body.matches('.modal-open, .global-search-shown')
            || document.querySelector('dialog[open], .offcanvas.show, .offcanvas-lg.show') !== null;
    }

    typedRecently() {
        return document.activeElement?.matches?.('input, textarea, select, [contenteditable="true"]') === true
            || Date.now() - (this.lastFieldBlur ?? 0) < 1500;
    }

    // ---- iOS keyboard ------------------------------------------------------------------------------------------------

    // The document never scrolls here, but iOS Safari pans it to show a focused field above the keyboard. Once the
    // keyboard is gone (the visual viewport is the whole window again) a pan left behind is taken back, or the header
    // would stay cut off with nothing able to scroll it back
    undoKeyboardPan() {
        const viewport = window.visualViewport;

        if (!viewport || !this.active() || Math.abs((viewport.scale || 1) - 1) > 0.01) {
            return;
        }

        // `navtap` keeps the document at 1 (above); a pan to 0 would read as a tap on the clock
        const rest = this.tapsTheClock() ? 1 : 0;

        if (viewport.height >= window.innerHeight - 1 && window.scrollY !== rest) {
            window.scrollTo({ top: rest, left: 0, behavior: 'instant' });
        }
    }
}
