/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

// Scrolled less than this since the last direction change: not a direction yet (a finger resting on the screen)
const SCROLL_STEP = 8;
// Near the top or the end of the page the pill is always out: nothing to read under it there (the end keeps room for it)
const EDGE_ROOM = 120;
const YEAR_SECONDS = 365 * 24 * 60 * 60;

/**
 * The comparison launcher (templates/comparison_entry/_launcher.html.twig, docs/features/player-comparison.md D2) out of
 * the reader's way (tester feedback 2026-12-12):
 *
 * - scrolling down slips the pill under the screen's edge, scrolling up brings it back - the way both platforms treat a
 *   floating action while a list is read (Material's FAB on scroll, iOS bars minimizing); never while it has focus;
 * - its chevron puts it aside as a small tab on the right edge, the tab brings it back. The choice is a cookie
 *   (ComparisonLineUp::LAUNCHER_ASIDE_COOKIE), so the server renders the next page that way at once - no blip, and
 *   the apps' tabs share it (one cookie store). Right after "Add to comparison" the server shows it in full again.
 *
 * Only classes on its own element change (`is-away`, `is-aside`); native_page_refresh.js ignores `is-away` when it
 * compares the launcher of a refreshed page.
 */
export default class extends Controller {
    static targets = ['pill', 'asideButton', 'tab'];

    static values = { cookie: String };

    connect() {
        // A restored copy of the page may hold the state it had when it was left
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
    }

    disconnect() {
        window.removeEventListener('scroll', this.onScroll);
    }

    putAside() {
        this.element.classList.remove('is-new', 'is-away');
        this.element.classList.add('is-aside');
        this.remember(true);
        if (this.hasTabTarget) {
            this.tabTarget.focus({ preventScroll: true });
        }
    }

    bringBack() {
        this.element.classList.remove('is-aside', 'is-away');
        this.remember(false);
        if (this.hasPillTarget) {
            this.pillTarget.focus({ preventScroll: true });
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

        const focused = this.element.contains(document.activeElement);
        this.element.classList.toggle('is-away', delta > 0 && !focused);
        this.lastY = y;
    }

    remember(aside) {
        if (!this.cookieValue) {
            return;
        }
        const secure = window.location.protocol === 'https:' ? '; Secure' : '';
        const lifetime = aside ? YEAR_SECONDS : 0;
        document.cookie = `${this.cookieValue}=${aside ? '1' : ''}; path=/; max-age=${lifetime}; SameSite=Lax${secure}`;
    }
}
