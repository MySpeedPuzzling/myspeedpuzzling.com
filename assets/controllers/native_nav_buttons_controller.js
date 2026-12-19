/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `button` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { restoredFromSnapshot } from '../native_page_cache.js';

/*
 * The page's native top bar (docs/features/mobile-apps/native-chrome.md "Top bar", bridge component `button`): sends the
 * layout and the list of buttons (id, title, side, style, icon per platform, the avatar's picture) on every page - an
 * empty list clears the bar - and clicks the
 * page's own element of a button when the shell reports its tap. The buttons and their icons are decided on the server
 * (templates/native/_nav_buttons.html.twig).
 *
 * Badges (shells advertising `nav-badges`): Messages and Notifications carry their unread count (`badge`, 0 = none) and
 * `badgeLabel` (the spoken label, `%count%` filled in by the shell, which also decides the text: 1-9, then 9+). The
 * counts sit in hidden `badge` targets (native/_nav_badge.html.twig); when one is replaced - the Mercure stream of a new
 * or read message - or the app comes back to the foreground (native_unread_counts), the new counts go to the shell as
 * `badges`, which older shells ignore.
 *
 * Notifications also carry `dot` (new finishes of followed puzzlers only, `data-dot` of its badge target) and `dotLabel`
 * (its spoken label): shells since 2026-12-19 draw a small dot without a number while the count is 0; older shells
 * ignore both fields. A badge target without `data-dot` sends no `dot`, so the shell keeps the one it has.
 *
 * A page restored from the page cache (native_page_cache.js, Back to a class A page) never reports the counts it was
 * rendered with: the shells keep every report in one store shared by all tabs, so an old count would bring back a badge
 * cleared elsewhere, and a button sent without a number is drawn without a badge. Every count this controller sends is
 * mirrored in localStorage (shared by all the app's WebViews, like the shell's store); a restored page sends those and
 * asks for fresh counts (native_unread_counts, at most every 15 s across the app).
 */
export default class extends BridgeComponent {
    static component = 'button';

    static targets = ['button', 'badge'];

    static values = {
        layout: { type: String, default: 'standard' },
        searchPlaceholder: String,
        unreadCountsUrl: String,
    };

    /** A foreground refresh at most this often (ms) */
    static REFRESH_AFTER = 15000;

    connect() {
        super.connect();

        const restored = restoredFromSnapshot(document);
        if (restored) {
            this.takeLastReportedCounts();
        }

        const buttons = this.buttonTargets.map((element) => ({
            id: element.dataset.id,
            title: element.dataset.title,
            side: ['left', 'center'].includes(element.dataset.side) ? element.dataset.side : 'right',
            style: element.dataset.style || 'icon',
            iosImage: element.dataset.iosImage || null,
            androidImage: element.dataset.androidImage || null,
            imageUrl: element.dataset.imageUrl || null,
            initials: element.dataset.initials || null,
            // A tab the shell switches to itself (the top bar's logo → Home); older shells ignore it and click the link
            tab: element.dataset.tab || null,
            badge: this.badgeOf(element.dataset.id),
            badgeLabel: element.dataset.badgeLabel || null,
            dot: this.dotOf(element.dataset.id),
            dotLabel: element.dataset.dotLabel || null,
        }));

        this.send('connect', {
            layout: this.layoutValue,
            title: document.title,
            searchPlaceholder: this.searchPlaceholderValue,
            buttons,
        }, (message) => this.tapped(message.data.id));

        this.sent = true;
        this.countedAt = restored ? 0 : Date.now();
        rememberReportedCounts(this.badgeTargets, (id) => this.badgeOf(id), (id) => this.dotOf(id));

        if (this.hasBadgeTarget && this.unreadCountsUrlValue && !this.onVisible) {
            this.onVisible = () => this.refreshCounts();
            document.addEventListener('visibilitychange', this.onVisible);
        }

        if (restored && this.hasBadgeTarget && this.unreadCountsUrlValue) {
            this.refreshCounts();
        }
    }

    /** The counts last sent to the shell by any of the app's pages, in place of the restored page's own */
    takeLastReportedCounts() {
        const counts = lastReportedCounts();
        this.badgeTargets.forEach((element) => {
            const count = counts[element.dataset.for];
            if (Number.isInteger(count) && count >= 0) {
                element.setAttribute('value', String(count));
            }
            const dot = counts[dotKey(element.dataset.for)];
            if (element.hasAttribute('data-dot') && typeof dot === 'boolean') {
                element.setAttribute('data-dot', dot ? '1' : '0');
            }
        });
    }

    disconnect() {
        if (this.onVisible) {
            document.removeEventListener('visibilitychange', this.onVisible);
            this.onVisible = null;
        }
        this.sent = false;
        super.disconnect();
    }

    /**
     * A count replaced by a Mercure stream (new or read message): only that badge goes to the shell - the page's other
     * counts are as old as the page, and the shell's store is shared by every tab (a retained older page must never
     * bring back a badge cleared elsewhere)
     */
    badgeTargetConnected(element) {
        if (this.sent) {
            this.sendBadges([element]);
        }
    }

    badgeOf(id) {
        const target = this.badgeTargets.find((element) => element.dataset.for === id);
        if (!target) {
            return null;
        }
        const count = parseInt(target.getAttribute('value'), 10);

        return Number.isFinite(count) && count > 0 ? count : 0;
    }

    /** The dot of a badge target that has one (Notifications), else null - the shell keeps what it has */
    dotOf(id) {
        const target = this.badgeTargets.find((element) => element.dataset.for === id);
        if (!target || !target.hasAttribute('data-dot')) {
            return null;
        }

        return target.getAttribute('data-dot') === '1';
    }

    sendBadges(elements) {
        const badges = elements.map((element) => {
            const badge = { id: element.dataset.for, badge: this.badgeOf(element.dataset.for) };
            const dot = this.dotOf(element.dataset.for);
            if (dot !== null) {
                badge.dot = dot;
            }

            return badge;
        });
        this.send('badges', { badges });
        rememberReportedCounts(elements, (id) => this.badgeOf(id), (id) => this.dotOf(id));
    }

    /**
     * Back in the foreground: the page may have sat there for hours, ask for the counts again - fresh, so all of them
     * go to the shell. At most every 15 s across all the app's pages (each tab has a page of its own)
     */
    async refreshCounts() {
        const now = Date.now();
        if (document.visibilityState !== 'visible' || now - Math.max(this.countedAt, lastSharedRefresh()) < this.constructor.REFRESH_AFTER) {
            return;
        }
        this.countedAt = now;
        rememberSharedRefresh(now);

        try {
            const response = await fetch(this.unreadCountsUrlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (response.status !== 200) {
                return;
            }
            const counts = await response.json();
            this.badgeTargets.forEach((element) => {
                const count = counts[element.dataset.for];
                if (Number.isInteger(count)) {
                    element.setAttribute('value', String(count));
                }
                // native_unread_counts names the notifications' dot `newFinishes`
                if (element.dataset.for === 'notifications' && element.hasAttribute('data-dot') && typeof counts.newFinishes === 'boolean') {
                    element.setAttribute('data-dot', counts.newFinishes ? '1' : '0');
                }
            });
            this.sendBadges(this.badgeTargets);
        } catch {
            // Offline: the next page or the next foreground brings them
        }
    }

    tapped(id) {
        const element = this.buttonTargets.find((target) => target.dataset.id === id);

        if (!element) {
            return;
        }

        const control = element.matches('a, button') ? element : element.querySelector('a, button');
        control?.click();
    }
}

const SHARED_REFRESH_KEY = 'msp-unread-counts-at';
const REPORTED_COUNTS_KEY = 'msp-nav-badge-counts';

function lastReportedCounts() {
    try {
        const counts = JSON.parse(window.localStorage.getItem(REPORTED_COUNTS_KEY) || '{}');
        return counts !== null && typeof counts === 'object' ? counts : {};
    } catch {
        return {};
    }
}

function dotKey(id) {
    return `${id}:dot`;
}

function rememberReportedCounts(elements, countOf, dotOf) {
    if (elements.length === 0) {
        return;
    }
    const counts = lastReportedCounts();
    elements.forEach((element) => {
        const count = countOf(element.dataset.for);
        if (Number.isInteger(count)) {
            counts[element.dataset.for] = count;
        }
        const dot = dotOf(element.dataset.for);
        if (typeof dot === 'boolean') {
            counts[dotKey(element.dataset.for)] = dot;
        }
    });
    try {
        window.localStorage.setItem(REPORTED_COUNTS_KEY, JSON.stringify(counts));
    } catch {
        // Storage off: a restored page then sends the counts it was rendered with, and asks for fresh ones
    }
}

function lastSharedRefresh() {
    try {
        return parseInt(window.localStorage.getItem(SHARED_REFRESH_KEY) || '0', 10) || 0;
    } catch {
        return 0;
    }
}

function rememberSharedRefresh(time) {
    try {
        window.localStorage.setItem(SHARED_REFRESH_KEY, String(time));
    } catch {
        // Storage off: each page keeps its own 15 s
    }
}
