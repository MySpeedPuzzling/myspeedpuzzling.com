import { Controller } from '@hotwired/stimulus';
import { dotOf, manyOf, nextBoundaryIn, whenOf, wordsOf } from '../live_event_when.js';

// The comparison launcher's scroll rules (comparison_launcher_controller.js), so both pills move together
const SCROLL_STEP = 8;
const EDGE_ROOM = 120;
// The words are told again this often (minutes count down) and at every start and end of a window
const REFRESH_MS = 30000;

/**
 * "Your event is live" (templates/live_event_pill/_pill.html.twig, docs/features/live-event-shortcut.md): the pill is
 * drawn by the server and stays until its event day is over - nothing to put away. This
 * - counts on from the server's words: each event's today's windows (`data-windows`, Unix seconds) give "in 6 h",
 *   "Live", "next in 40 min" or "Today" by the same rule as LiveEventWhen.php (assets/live_event_when.js) - every 30 s,
 *   at the second a round starts or ends and when the page is shown again, no request;
 * - takes an event away at `data-gone-at` (its day is over, or the round live past midnight ended), the whole pill
 *   with the last one;
 * - says "starts at 18:30" with the server's own text for that start (`data-starts`: the round's zone, named when the
 *   viewer's clock - the saved zone, else the device's - shows another time); it never formats a time itself;
 * - lets it slip under the screen's edge while the page scrolls down and back on the way up, like the launcher.
 * native_page_refresh.js compares its `data-refresh-key`, never the words.
 */
export default class extends Controller {
    static values = { texts: Object, viewerZone: String };

    static targets = ['event', 'manyDot', 'manyText'];

    connect() {
        this.element.classList.remove('is-away');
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
        // A phone asleep or a tab in the background lets timers lag: shown again, the words are told at once
        this.onVisible = () => {
            if (document.visibilityState === 'visible') {
                this.tell();
            }
        };
        document.addEventListener('visibilitychange', this.onVisible);
        this.tell();
    }

    disconnect() {
        // The list's Dropdown is made by Bootstrap's data API on a tap: left_page_release.js sweeps it with the page
        window.removeEventListener('scroll', this.onScroll);
        document.removeEventListener('visibilitychange', this.onVisible);
        window.clearTimeout(this.timer);
    }

    /** The words of now, then again at the next start or end of a window, an event's end or in 30 s - the soonest */
    tell() {
        window.clearTimeout(this.timer);
        const now = Math.floor(Date.now() / 1000);
        const whens = [];
        let boundary = null;
        const soonest = (seconds) => {
            if (seconds !== null && (boundary === null || seconds < boundary)) {
                boundary = seconds;
            }
        };

        this.eventTargets.forEach((element) => {
            const goneAt = Number(element.dataset.goneAt || 0);
            const gone = goneAt > 0 && now >= goneAt;
            // A row of the list goes with its <li>; the one event's link goes with the pill
            (element.closest('li') ?? element).hidden = gone;
            if (gone) {
                return;
            }
            soonest(goneAt > 0 ? goneAt - now : null);
            const windows = this.windowsOf(element);
            const when = whenOf(windows, now);
            whens.push(when);
            this.show(element, when);
            soonest(nextBoundaryIn(windows, now));
        });

        // Its day is over for every event: nothing to show until the next page brings what is on
        this.element.hidden = whens.length === 0;
        if (whens.length === 0) {
            return;
        }

        if (this.hasManyTextTarget) {
            const many = manyOf(whens, now);
            const texts = this.textsValue;
            const dot = dotOf(many);
            this.manyTextTarget.textContent = many.state === 'live'
                ? texts.many_live
                : (dot === 'upcoming' ? texts.many_next.replace('%when%', wordsOf(many, texts)) : texts.many_today);
            this.setDot(this.manyDotTarget, dot);
        }

        const delay = boundary === null ? REFRESH_MS : Math.min(REFRESH_MS, boundary * 1000 + 50);
        this.timer = window.setTimeout(() => this.tell(), delay);
    }

    show(element, when) {
        const texts = this.textsValue;
        const words = wordsOf(when, texts);
        const startsAt = this.startsAtOf(element, when.nextStart);
        const wordsElement = element.querySelector('[data-role="when"]');
        if (wordsElement) {
            wordsElement.textContent = words;
            wordsElement.title = startsAt;
        }
        this.setDot(element.querySelector('[data-role="dot"]'), dotOf(when));

        // The one event's link says it all to a screen reader: name, when (with the time), where it leads
        if (element.dataset.label !== undefined) {
            const role = element.dataset.roleWord ?? '';
            element.setAttribute('aria-label', `${element.dataset.label} – ${words}${startsAt ? ` (${startsAt})` : ''}${role ? ` – ${role}` : ''}`);
        }
    }

    setDot(dot, state) {
        if (!dot) {
            return;
        }
        ['live', 'upcoming', 'today'].forEach((name) => dot.classList.toggle(`is-${name}`, name === state));
    }

    windowsOf(element) {
        try {
            const windows = JSON.parse(element.dataset.windows || '[]');

            return Array.isArray(windows) ? windows : [];
        } catch (error) {
            return [];
        }
    }

    /** The server's "starts at 18:30" for that start - with its zone named when the viewer's clock shows another time */
    startsAtOf(element, start) {
        if (start === null) {
            return '';
        }
        let starts = [];
        try {
            starts = JSON.parse(element.dataset.starts || '[]');
        } catch (error) {
            return '';
        }
        const entry = Array.isArray(starts) ? starts.find((item) => Array.isArray(item) && item[0] === start) : undefined;
        if (!entry) {
            return '';
        }
        const [, zone, plain, zoned] = entry;

        return this.sameClock(start, zone) ? plain : zoned;
    }

    /** Whether the viewer (their saved zone, else the device's) reads the same hour and minute as the round's zone */
    sameClock(start, zone) {
        try {
            const clock = (timeZone) => new Intl.DateTimeFormat('en-GB', { timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(start * 1000));

            return clock(zone) === clock(this.viewerZoneValue || undefined);
        } catch (error) {
            // An unknown zone: the plain time, as the server's first answer without a saved zone
            return true;
        }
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
