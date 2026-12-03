/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `button` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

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
        }));

        this.send('connect', {
            layout: this.layoutValue,
            title: document.title,
            searchPlaceholder: this.searchPlaceholderValue,
            buttons,
        }, (message) => this.tapped(message.data.id));

        this.sent = true;
        this.countedAt = Date.now();

        if (this.hasBadgeTarget && this.unreadCountsUrlValue && !this.onVisible) {
            this.onVisible = () => this.refreshCounts();
            document.addEventListener('visibilitychange', this.onVisible);
        }
    }

    disconnect() {
        if (this.onVisible) {
            document.removeEventListener('visibilitychange', this.onVisible);
            this.onVisible = null;
        }
        this.sent = false;
        super.disconnect();
    }

    /** A count replaced by a Mercure stream (new or read message) */
    badgeTargetConnected() {
        if (this.sent) {
            this.sendBadges();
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

    sendBadges() {
        const badges = this.badgeTargets.map((element) => ({ id: element.dataset.for, badge: this.badgeOf(element.dataset.for) }));
        this.send('badges', { badges });
    }

    /** Back in the foreground: the page may have sat there for hours, ask for the counts again */
    async refreshCounts() {
        if (document.visibilityState !== 'visible' || Date.now() - this.countedAt < this.constructor.REFRESH_AFTER) {
            return;
        }
        this.countedAt = Date.now();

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
            });
            this.sendBadges();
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
