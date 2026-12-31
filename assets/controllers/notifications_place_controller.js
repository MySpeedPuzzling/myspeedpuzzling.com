import { Controller } from '@hotwired/stimulus';
import { session } from '@hotwired/turbo';
import { showFold } from '../notification_fold.js';
import { OFFER_DISMISSED_KEY, offerAllowed } from '../push_soft_ask.js';

// Shared by the tabs of the app, each its own web view: ids of the reader's own notifications, names of folds, one number and
// whether the offer of this phone's notifications stood above the list, no more
const KEY = 'msp-notifications-place';
// The line the reader was at may be gone meanwhile: the next one that is still there takes its place
const NEXT_LINES = 20;
// push/_card.html.twig: hidden until the phone says whether it may offer itself, which can take seconds
const OFFER = '[data-native-push-mode-value="card"]';
const SCROLLED_MS = 150;

/**
 * The notifications page as it was left, within one sitting (docs/features/notifications.md "New and seen"): the folded
 * lines that were open, and the place. The server knows which sitting it is, what is new in it and how far the list was
 * opened; this only finds the line again.
 *
 * Back leads to the line that was there, whatever came in above it. The page opened anew (the bell on another tab) does so
 * only when nothing came in: news stands on top, and a place further down would hide it.
 */
export default class extends Controller {
    static values = { since: Number, list: String, arrived: Boolean };

    connect() {
        this.listening = new AbortController();
        this.watching = false;
        this.timer = null;
        const { signal } = this.listening;
        const kept = this.kept()[this.listValue] ?? {};

        (Array.isArray(kept.open) ? kept.open : []).forEach((id) => {
            const fold = this.line(id);

            if (fold?.matches('.ntf-fold')) {
                showFold(fold, true);
            }
        });

        const offer = document.querySelector(OFFER);

        // From the first picture on, as it stood when the page was left: later it would push the list out of its place
        if (offer !== null && kept.offer === true && this.mayOffer()) {
            offer.hidden = false;
        }

        const visit = session.navigator.currentVisit;
        const loading = visit !== undefined && visit !== null && ['initialized', 'started'].includes(visit.state);
        // The server counts what this page has first; what the website's dropdown showed meanwhile is known by its id
        const hasNews = this.arrivedValue || (typeof kept.newest === 'string' && this.newest() > kept.newest);
        const put = () => this.put(kept.at, (loading && visit.action === 'restore') || !hasNews);

        if (loading) {
            // Turbo has scrolled by then, and nothing was drawn in between
            document.addEventListener('turbo:load', put, { once: true, signal });
        } else {
            this.timer = window.setTimeout(put, 0);
        }

        window.addEventListener('scroll', () => this.scrolled(), { passive: true, signal });
        this.element.addEventListener('notification-fold:toggled', () => this.keep(), { signal });
        document.addEventListener('turbo:visit', () => {
            this.keep();
            // The next page scrolls before this one is gone
            this.watching = false;
        }, { signal });
        document.addEventListener('turbo:load', () => {
            this.watching = true;
        }, { signal });
        window.addEventListener('pagehide', () => this.keep(), { signal });
    }

    disconnect() {
        window.clearTimeout(this.timer);
        this.listening.abort();
    }

    put(at, wanted) {
        const line = wanted ? this.stillThere(at) : null;

        if (line !== null) {
            window.scrollBy({ top: line.getBoundingClientRect().top - at.y, behavior: 'instant' });
        }

        this.watching = true;
        this.keep();
    }

    scrolled() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.keep(), SCROLLED_MS);
    }

    keep() {
        if (!this.watching) {
            return;
        }

        window.clearTimeout(this.timer);
        const rows = [...this.element.querySelectorAll('.ntf-row')];
        const open = rows.filter((row) => row.matches('.ntf-fold.is-open')).map((row) => row.dataset.fold ?? row.dataset.ntf);
        const first = rows.findIndex((row) => row.getBoundingClientRect().bottom > 0);
        // At the very top the head of the page is seen, and what comes in belongs there
        const at = window.scrollY <= 0 || first < 0
            ? null
            : { y: Math.round(rows[first].getBoundingClientRect().top), lines: rows.slice(first, first + NEXT_LINES).map((row) => row.dataset.fold ?? row.dataset.ntf) };

        try {
            window.localStorage.setItem(KEY, JSON.stringify({ since: this.sinceValue, lists: { ...this.kept(), [this.listValue]: { open, at, newest: this.newest(), offer: document.querySelector(OFFER)?.hidden === false } } }));
        } catch {
            // Blocked or full storage: the list starts at its top, folded
        }
    }

    /** "Not now" may have been said on another tab meanwhile */
    mayOffer() {
        try {
            return offerAllowed(window.localStorage.getItem(OFFER_DISMISSED_KEY));
        } catch {
            return false;
        }
    }

    /** The ids are UUIDs v7: a later notification has a greater one */
    newest() {
        return [...this.element.querySelectorAll('[data-ntf]')].reduce((newest, { dataset }) => (dataset.ntf > newest ? dataset.ntf : newest), '');
    }

    /** By list ("you", "times"); nothing of another sitting */
    kept() {
        try {
            const kept = JSON.parse(window.localStorage.getItem(KEY));

            return kept?.since === this.sinceValue && typeof kept.lists === 'object' ? kept.lists ?? {} : {};
        } catch {
            return {};
        }
    }

    stillThere(at) {
        if (typeof at?.y !== 'number' || !Array.isArray(at.lines)) {
            return null;
        }

        for (const id of at.lines) {
            const line = this.line(id);

            if (line !== null) {
                return line;
            }
        }

        return null;
    }

    /**
     * The row of a notification, alone or folded with others by now - or a fold of applause by its own name: its newest
     * notification is another one as soon as somebody applauds again
     */
    line(id) {
        const name = window.CSS.escape(String(id));

        return this.element.querySelector(`[data-fold="${name}"], [data-ntf="${name}"]`)?.closest('.ntf-row') ?? null;
    }
}
