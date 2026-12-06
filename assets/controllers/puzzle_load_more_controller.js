import { Controller } from '@hotwired/stimulus';
import { session } from '@hotwired/turbo';

// native_page_refresh.js REFRESH_HOLD (not imported: that module is the apps' own bundle part)
const HOLD = 'data-msp-refresh-hold';

/**
 * Appends further puzzle-search result pages from the puzzle_search_items
 * endpoint without re-rendering the already visible items.
 *
 * The grid and the footer carry data-skip-morph, so any live re-render
 * (filter/sort change) wholesale-replaces their content with fresh page-one
 * server HTML - appended items and client-side state are correctly discarded.
 * To keep that self-healing, this controller must only ever mutate INSIDE
 * those containers (LiveComponents re-applies external attribute changes on
 * elements it morphs): the next-page URL therefore lives on the button, and
 * reaching the end of the list empties the footer instead of hiding it.
 *
 * In the apps, Back is a Turbo restore visit that fetches the page fresh (no snapshot cache:
 * turbo-cache-control no-cache, kept while Hotwire iOS is pinned to 1.3.1 - #276): the pages
 * appended here were gone and Turbo's scroll restore stopped at the end of page one. So the
 * number of appended pages and the scroll position are kept per history entry (Turbo's
 * restoration identifier, which a restore visit brings back) and loaded again on Back. A filter
 * or search change (a live re-render brings a new button) starts the count over; the scroll
 * position is written at most every 300 ms.
 *
 * The puzzle list is a class B page in the apps (docs/features/mobile-apps/native-chrome.md "The puzzle list as B"): Back
 * shows the copy Turbo kept - with the appended pages and at the scroll position - and while pages are appended the grid
 * holds a hidden mark `<span hidden data-msp-refresh-hold="N">` (their number), so the background refresh never
 * re-renders PuzzleSearch (that would drop them). A copy with the mark already holds its pages: nothing is loaded again.
 * The mark is a child of the grid, never an attribute of it: the library lays attributes a script set back over its
 * re-renders, but replaces the grid's content as a whole (data-skip-morph) - any re-render (a filter) takes the mark away
 * with the pages.
 */
export default class extends Controller {
    static targets = ['grid', 'footer', 'button', 'spinner', 'label', 'remaining'];

    loading = false;

    connect() {
        if (!window.isNativeApp) {
            return;
        }

        this.restoreKey = this.keyForHere();
        const saved = this.read();
        // A copy kept for Back (class B): its appended pages and the scroll position are there already
        const mark = this.hasGridTarget ? this.gridTarget.querySelector(`[${HOLD}]`) : null;
        const held = mark !== null ? Number(mark.getAttribute(HOLD)) || 0 : 0;

        if (held > 0) {
            this.pages = held;
        } else if (saved !== null && saved.pages > 0) {
            this.restore(saved);
        }

        this.onScroll = () => {
            if (this.pages > 0 && !this.restoring && this.scrollTimer === undefined) {
                this.scrollTimer = setTimeout(() => {
                    this.scrollTimer = undefined;
                    this.remember();
                }, 300);
            }
        };
        window.addEventListener('scroll', this.onScroll, { passive: true });
        this.watching = true;
    }

    disconnect() {
        if (this.onScroll) {
            window.removeEventListener('scroll', this.onScroll);
        }

        clearTimeout(this.scrollTimer);
        this.scrollTimer = undefined;
        this.watching = false;
    }

    // A live re-render (filter, sort, search) replaced the footer with page one's button: the appended pages are gone
    buttonTargetConnected() {
        if (!this.watching || this.restoring) {
            return;
        }

        this.forget();
        this.pages = 0;
        this.restoreKey = this.keyForHere();
        if (this.hasGridTarget) {
            this.gridTarget.querySelectorAll(`[${HOLD}]`).forEach((mark) => mark.remove());
        }
    }

    keyForHere() {
        return `msp-load-more:${session.restorationIdentifier}:${location.pathname}${location.search}`;
    }

    remember() {
        if (this.restoreKey && this.pages > 0) {
            this.write({ pages: this.pages, y: window.scrollY });
        }
    }

    forget() {
        try {
            sessionStorage.removeItem(this.restoreKey);
        } catch {
            // Blocked storage: nothing was kept
        }
    }

    async restore(saved) {
        this.restoring = true;

        try {
            for (let page = 0; page < saved.pages && this.hasButtonTarget && this.buttonTarget.dataset.nextUrl; page++) {
                await this.load();
            }
        } finally {
            this.restoring = false;
        }

        window.scrollTo(0, saved.y);
    }

    read() {
        try {
            return JSON.parse(sessionStorage.getItem(this.restoreKey) ?? 'null');
        } catch {
            return null;
        }
    }

    write(value) {
        try {
            sessionStorage.setItem(this.restoreKey, JSON.stringify(value));
        } catch {
            // Storage full or blocked: Back shows page one, as before
        }
    }

    // The grid's hidden mark of the appended pages (created at the first one)
    holdMark() {
        let mark = this.gridTarget.querySelector(`[${HOLD}]`);
        if (mark === null) {
            mark = document.createElement('span');
            mark.hidden = true;
            this.gridTarget.prepend(mark);
        }

        return mark;
    }

    async load() {
        const url = this.buttonTarget.dataset.nextUrl;

        if (this.loading || !url) {
            return;
        }

        this.loading = true;
        this.buttonTarget.disabled = true;
        this.spinnerTarget.classList.remove('d-none');
        this.labelTarget.classList.add('d-none');

        try {
            const response = await fetch(url, {
                headers: { 'Accept': 'application/json' },
            });

            if (!response.ok) {
                return;
            }

            const data = await response.json();

            this.gridTarget.insertAdjacentHTML('beforeend', data.html);
            this.pages = (this.pages ?? 0) + 1;
            if (window.isNativeApp) {
                this.holdMark().setAttribute(HOLD, String(this.pages));
            }

            if (!this.restoring) {
                this.remember();
            }

            if (data.hasMore) {
                this.buttonTarget.dataset.nextUrl = data.nextUrl;
                this.remainingTarget.textContent = data.remainingLabel;
            } else {
                this.footerTarget.replaceChildren();
            }
        } finally {
            this.loading = false;

            if (this.hasButtonTarget) {
                this.buttonTarget.disabled = false;
                this.spinnerTarget.classList.add('d-none');
                this.labelTarget.classList.remove('d-none');
            }
        }
    }
}
