import { Controller } from '@hotwired/stimulus';
import { session } from '@hotwired/turbo';

// native_page_refresh.js REFRESH_HOLD (not imported: that module is the apps' own bundle part)
const HOLD = 'data-msp-refresh-hold';
// The rows a "Show more" appended - taken out right before the component re-renders
const APPENDED = 'data-msp-appended';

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
 * reaching the end of the list empties the footer instead of hiding it (a popular window's list puts the answer's
 * `endHtml` - "Browse all puzzles" - there instead; docs/features/puzzle-overview/popular-puzzles.md).
 *
 * The footer holds the shared end of a list (templates/_show_more.html.twig): after each page its words are written anew
 * from the answer; "Show all" (`all=1`, up to 500 rows) brings the rest in one answer and is remembered for Back as `all`.
 *
 * Back is a Turbo restore visit that fetches the page fresh (no snapshot cache:
 * turbo-cache-control no-cache - in the apps kept while Hotwire iOS is pinned to 1.3.1, #276): the pages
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
 * While a page loads the button is `aria-busy` (a page in that state is never kept for Back - native_page_cache.js); a copy
 * kept anyway shows the button ready again. A tap while PuzzleSearch re-renders (the library's `aria-busy` on its root, or
 * the background refresh's `data-msp-quiet-render` set just before) waits for that render: it would replace the grid with
 * page one under the appended page.
 *
 * The appended rows carry `data-msp-appended` and leave the grid right before any re-render of the component (its
 * `render:started`): the library keeps an element a script added when the new HTML has one with the same id, unmorphed -
 * a puzzle appended by "Show more" that is also on the new page one (the popular window switched to All time, a brand
 * filter) stayed with its old row ("N puzzlers" under All time). A fetched row whose id the grid holds already is
 * skipped: the read-time guard leaving a puzzle out shifts the pages after it, so one row can come twice.
 */
export default class extends Controller {
    static targets = ['grid', 'footer', 'button', 'all'];

    loading = false;

    connect() {
        this.watchRenders();
        // "Try again" (show_more_late.js): this one is let go, then the button is pressed again
        this.letGo = () => this.asking?.abort();
        this.element.addEventListener('show-more:again', this.letGo);

        // A copy taken while a page loaded: the button is ready again (that load ended with the page it was on)
        this.loading = false;
        this.ready();

        this.restoreKey = this.keyForHere();
        const saved = this.read();
        // A copy kept for Back (class B): its appended pages and the scroll position are there already
        const mark = this.hasGridTarget ? this.gridTarget.querySelector(`[${HOLD}]`) : null;
        const held = mark !== null ? Number(mark.getAttribute(HOLD)) || 0 : 0;

        if (held > 0) {
            this.pages = held;
            this.all = saved?.all;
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
        this.element.removeEventListener('show-more:again', this.letGo);

        if (this.component) {
            this.component.off('render:started', this.dropAppended);
            this.component = null;
        }

        if (this.onScroll) {
            window.removeEventListener('scroll', this.onScroll);
        }

        clearTimeout(this.scrollTimer);
        this.scrollTimer = undefined;
        this.watching = false;
    }

    // The component's re-renders: the appended rows go first (see the class comment). The library is imported lazily - it is
    // in the page already; a page without the component (or a test harness without the library) appends as before
    watchRenders() {
        const root = this.element.closest('[data-controller~="live"]');
        if (root === null) {
            return;
        }

        this.dropAppended = () => {
            if (this.hasGridTarget) {
                this.gridTarget.querySelectorAll(`:scope > [${APPENDED}]`).forEach((row) => row.remove());
            }
        };

        import('@symfony/ux-live-component')
            .then(({ getComponent }) => getComponent(root))
            .then((component) => {
                if (this.element.isConnected && !this.component) {
                    this.component = component;
                    component.on('render:started', this.dropAppended);
                }
            })
            .catch(() => {});
    }

    // A live re-render (filter, sort, search) replaced the footer with page one's button: the appended pages are gone
    buttonTargetConnected() {
        if (!this.watching || this.restoring) {
            return;
        }

        this.forget();
        this.pages = 0;
        this.all = false;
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
            this.write({ pages: this.pages, all: this.all === true, y: window.scrollY });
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
            for (let page = 1; page <= saved.pages && this.hasButtonTarget && this.buttonTarget.dataset.nextUrl; page++) {
                await (saved.all === true && page === saved.pages && this.hasAllTarget ? this.loadAll() : this.load());
            }
        } finally {
            this.restoring = false;
        }

        window.scrollTo({ top: saved.y, behavior: 'instant' });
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

    ready() {
        this.buttons().forEach((button) => {
            button.removeAttribute('aria-busy');
            button.disabled = false;
        });
        this.part('wheel')?.classList.add('d-none');
    }

    buttons() {
        return [...this.buttonTargets, ...this.allTargets];
    }

    // The label, the wheel, the count and "Show all" of the shared end of a list (templates/_show_more.html.twig)
    part(name) {
        return this.hasFooterTarget ? this.footerTarget.querySelector(`[data-show-more-${name}]`) : null;
    }

    // A re-render of the component running (the library's own `aria-busy` on its root, or the background refresh's mark):
    // done when its root has neither (or after 10 s)
    renderDone() {
        const root = this.element.closest('[data-controller~="live"]') ?? this.element.closest('[data-msp-quiet-render]');
        const rendering = () => root !== null && (root.getAttribute('aria-busy') === 'true' || root.hasAttribute('data-msp-quiet-render'));
        if (!rendering()) {
            return Promise.resolve();
        }

        return new Promise((resolve) => {
            const observer = new MutationObserver(() => {
                if (!rendering()) {
                    finish();
                }
            });
            const timer = setTimeout(() => finish(), 10000);
            const finish = () => {
                observer.disconnect();
                clearTimeout(timer);
                resolve();
            };
            observer.observe(root, { attributes: true, attributeFilter: ['aria-busy', 'data-msp-quiet-render'] });
        });
    }

    load() {
        return this.loadFrom(() => (this.hasButtonTarget ? this.buttonTarget : null));
    }

    // "Show all": the rest in one page
    async loadAll() {
        const pages = this.pages ?? 0;
        this.all = true;
        await this.loadFrom(() => (this.hasAllTarget ? this.allTarget : null));

        if ((this.pages ?? 0) === pages) {
            this.all = false;
        }
    }

    async loadFrom(tapped) {
        if (this.loading || !tapped()?.dataset.nextUrl) {
            return;
        }

        // "Remember my filters" writes its filters into the address after this list is there; Back asks under that one
        if (!this.restoring && !this.pages) {
            this.restoreKey = this.keyForHere();
        }

        this.loading = true;
        this.buttons().forEach((button) => {
            button.setAttribute('aria-busy', 'true');
            button.disabled = true;
        });
        this.part('wheel')?.classList.remove('d-none');

        try {
            await this.renderDone();
            // After a background re-render the button is page one's: its URL is the one to load
            const url = tapped()?.dataset.nextUrl;
            if (!url) {
                return;
            }

            const asking = this.asking = new AbortController();
            const response = await fetch(url, {
                headers: { 'Accept': 'application/json' },
                signal: asking.signal,
            });

            if (!response.ok) {
                return;
            }

            const data = await response.json();

            const page = document.createElement('template');
            page.innerHTML = data.html;
            // A row the list shows already (the read-time guard left a puzzle out of an earlier page, the next one shifted
            // by it) is not shown twice - ids stay unique
            const shown = new Set([...this.gridTarget.children].map((row) => row.id).filter((id) => id !== ''));
            [...page.content.children].forEach((row) => {
                if (row.id !== '' && shown.has(row.id)) {
                    row.remove();
                    return;
                }
                shown.add(row.id);
                row.setAttribute(APPENDED, '');
            });
            this.gridTarget.append(page.content);
            this.pages = (this.pages ?? 0) + 1;
            if (window.isNativeApp) {
                this.holdMark().setAttribute(HOLD, String(this.pages));
            }

            if (!this.restoring) {
                this.remember();
            }

            if (data.hasMore) {
                this.buttonTarget.dataset.nextUrl = data.nextUrl;
                this.part('label').textContent = data.buttonLabel;
                this.part('count').textContent = data.countLabel;
                if (this.hasAllTarget && data.allUrl) {
                    this.allTarget.dataset.nextUrl = data.allUrl;
                } else {
                    this.part('all')?.setAttribute('hidden', '');
                }
            } else if (data.endHtml) {
                // A popular window's last page: the footer turns into "Browse all puzzles" (inside the footer only)
                this.footerTarget.innerHTML = data.endHtml;
            } else {
                this.footerTarget.replaceChildren();
            }
        } catch (error) {
            if (!this.asking?.signal.aborted) {
                throw error;
            }
        } finally {
            this.asking = null;
            this.loading = false;
            this.ready();
        }
    }
}
