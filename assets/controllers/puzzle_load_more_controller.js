import { Controller } from '@hotwired/stimulus';
import { session } from '@hotwired/turbo';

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

        if (saved !== null && saved.pages > 0) {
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
