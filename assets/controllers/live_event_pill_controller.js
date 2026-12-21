import { Controller } from '@hotwired/stimulus';
import { Dropdown } from 'bootstrap';

// Not lazy on purpose: the pill is drawn hidden and shown here (`is-ready`) - an eager controller connects before the
// first paint of a Turbo visit, so the pill is simply there on every page, never a blip (a lazy one would fade in on
// each visit). Only on a full page load does it fade in once the bundle runs.

/** Where the player's "not now" for an event day is kept: `{ "<competitionId>:<Y-m-d>": <saved at, ms> }` */
export const DISMISSED_STORAGE_KEY = 'msp-live-event-pill-dismissed';
// A put-away day older than this is forgotten (its day is long over)
const KEEP_DISMISSED_MS = 14 * 24 * 60 * 60 * 1000;
// The comparison launcher's scroll rules (comparison_launcher_controller.js), so both pills move together
const SCROLL_STEP = 8;
const EDGE_ROOM = 120;

export function readDismissed(storage) {
    try {
        const parsed = JSON.parse(storage.getItem(DISMISSED_STORAGE_KEY) || '{}');

        return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (error) {
        return {};
    }
}

/**
 * Put away = every event the pill shows was put away for its current day; the next event day has another key
 */
export function isDismissed(keys, dismissed) {
    return keys.length > 0 && keys.every((key) => Object.prototype.hasOwnProperty.call(dismissed, key));
}

export function withDismissed(keys, dismissed, now) {
    const kept = {};
    Object.entries(dismissed).forEach(([key, savedAt]) => {
        if (typeof savedAt === 'number' && now - savedAt < KEEP_DISMISSED_MS) {
            kept[key] = savedAt;
        }
    });
    keys.forEach((key) => {
        kept[key] = now;
    });

    return kept;
}

/**
 * "Your event is live" (templates/live_event_pill/_pill.html.twig, docs/features/live-event-shortcut.md): shown unless
 * put away for this event day, the × puts it away (no confirmation), and it slips under the screen's edge while the page
 * scrolls down - back on the way up, like the comparison launcher. Only classes on its own element change (`is-ready`,
 * `is-away`); native_page_refresh.js ignores both when it compares the pill of a refreshed page.
 */
export default class extends Controller {
    static values = { keys: Array };

    connect() {
        this.element.classList.remove('is-away');
        this.element.classList.toggle('is-ready', !isDismissed(this.keysValue, readDismissed(window.localStorage)));
        this.lastY = window.scrollY;
        this.ticking = false;
        this.onScroll = () => {
            if (this.ticking) {
                return;
            }
            this.ticking = true;
            window.requestAnimationFrame(() => {
                this.ticking = false;
                this.follow();
            });
        };
        window.addEventListener('scroll', this.onScroll, { passive: true });
    }

    disconnect() {
        // The list's Dropdown is made by Bootstrap's data API on a tap: left_page_release.js sweeps it with the page
        window.removeEventListener('scroll', this.onScroll);
    }

    dismiss() {
        const toggle = this.element.querySelector('[data-bs-toggle="dropdown"]');
        if (toggle) {
            Dropdown.getInstance(toggle)?.hide();
        }
        try {
            const kept = withDismissed(this.keysValue, readDismissed(window.localStorage), Date.now());
            window.localStorage.setItem(DISMISSED_STORAGE_KEY, JSON.stringify(kept));
        } catch (error) {
            // No storage (private mode): put away for this page only
        }
        this.element.classList.remove('is-ready');
    }

    follow() {
        const y = window.scrollY;
        const delta = y - this.lastY;
        const nearTop = y < EDGE_ROOM;
        const nearEnd = window.innerHeight + y >= document.documentElement.scrollHeight - EDGE_ROOM;

        if (nearTop || nearEnd) {
            this.element.classList.remove('is-away');
            this.lastY = y;

            return;
        }

        if (Math.abs(delta) < SCROLL_STEP) {
            return;
        }

        // Never away under a keyboard user, nor while its list is open
        const held = this.element.querySelector(':focus-visible, .dropdown-menu.show') !== null;
        this.element.classList.toggle('is-away', delta > 0 && !held);
        this.lastY = y;
    }
}
