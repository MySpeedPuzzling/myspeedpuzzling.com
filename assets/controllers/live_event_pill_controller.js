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
 *   "Live", "next in 40 min" or "Today" by the same rule as LiveEventWhen.php (assets/live_event_when.js) - every 30 s
 *   and at the second a round starts or ends, no request; "starts at 18:30" in the device's time;
 * - lets it slip under the screen's edge while the page scrolls down and back on the way up, like the launcher.
 * native_page_refresh.js ignores `is-away`; the words it may find changed are the fresher page's anyway.
 */
export default class extends Controller {
    static values = { texts: Object };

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
        this.tell();
    }

    disconnect() {
        // The list's Dropdown is made by Bootstrap's data API on a tap: left_page_release.js sweeps it with the page
        window.removeEventListener('scroll', this.onScroll);
        window.clearTimeout(this.timer);
    }

    /** The words of now, then again at the next start or end of a window or in 30 s, whichever comes first */
    tell() {
        window.clearTimeout(this.timer);
        const now = Math.floor(Date.now() / 1000);
        const whens = [];
        let boundary = null;

        this.eventTargets.forEach((element) => {
            const windows = this.windowsOf(element);
            const when = whenOf(windows, now);
            whens.push(when);
            this.show(element, when);
            const next = nextBoundaryIn(windows, now);
            if (next !== null && (boundary === null || next < boundary)) {
                boundary = next;
            }
        });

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
        const startsAt = when.nextStart === null ? '' : (texts.starts_at ?? '').replace('%time%', this.timeOf(when.nextStart));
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

    timeOf(seconds) {
        try {
            return new Date(seconds * 1000).toLocaleTimeString(document.documentElement.lang || undefined, { hour: '2-digit', minute: '2-digit' });
        } catch (error) {
            return '';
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
