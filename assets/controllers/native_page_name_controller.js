/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `page-name` (native/_page_name.html.twig renders the
// element only for such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { headingName, pageHeading } from '../page_name.js';

// Everything below the screen's upper edge counts as in sight: a heading far down that a jump leaves behind is noticed too
const DOWNWARDS = { rootMargin: '0px 0px 100000px 0px' };

/*
 * Tells the shell the page's name and whether its heading has gone under the bar
 * (docs/features/mobile-apps/native-chrome.md "The page's name in the bar"). One event, always whole: {name, gone}.
 *
 * The page's upper edge is the bar's lower edge in both apps, so an IntersectionObserver without a margin at the top sees it. Its first
 * callback is also the first message: it comes after Turbo has put a page restored by Back to its place, while a
 * measurement in connect() would say "in sight" for a page that is far down.
 */
export default class extends BridgeComponent {
    static component = 'page-name';
    // A page whose heading is too long for the bar gives a short name (`bar_name`)
    static values = { short: String };

    connect() {
        super.connect();
        this.said = null;
        this.sight = new IntersectionObserver((entries) => this.seen(entries[entries.length - 1]), DOWNWARDS);
        // A heading that is replaced or gets other words (a refresh in place, a live page)
        this.words = new MutationObserver((records) => this.changed(records));
        this.words.observe(document.getElementById('main-content') ?? document.body, { childList: true, characterData: true, subtree: true });
        this.watch();
    }

    disconnect() {
        this.sight.disconnect();
        this.words.disconnect();
        this.heading = null;
        super.disconnect();
    }

    watch() {
        this.sight.disconnect();
        this.heading = pageHeading();

        if (this.heading !== null) {
            this.sight.observe(this.heading);
        } else if (this.said !== null) {
            // The heading was taken away: no name may stay in the bar
            this.say(this.said.name, false);
        }
    }

    seen(entry) {
        // An answer about a heading replaced since, or one hidden by a script (it has no box)
        if (entry.target !== this.heading || (entry.boundingClientRect.width === 0 && entry.boundingClientRect.height === 0)) {
            return;
        }

        // Gone upwards only: a heading below the screen has not been read yet
        this.say(this.pageName(), !entry.isIntersecting && entry.boundingClientRect.bottom <= (entry.rootBounds?.top ?? 0));
    }

    changed(records) {
        // Clocks on the page tick many times a second: only a change that touches the heading is looked at
        if (this.heading?.isConnected) {
            if (this.said !== null && records.some(({ target }) => this.heading.contains(target))) {
                this.say(this.pageName(), this.said.gone);
            }
        } else if (this.heading !== null || records.some(({ type }) => type === 'childList')) {
            this.watch();
        }
    }

    pageName() {
        return this.shortValue || headingName(this.heading);
    }

    say(name, gone) {
        if (name === '' || (this.said?.name === name && this.said.gone === gone)) {
            return;
        }

        this.said = { name, gone };
        this.send('state', { name, gone });
    }
}
