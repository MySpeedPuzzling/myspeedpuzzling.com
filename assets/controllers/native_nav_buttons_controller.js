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
 */
export default class extends BridgeComponent {
    static component = 'button';

    static targets = ['button'];

    static values = { layout: { type: String, default: 'standard' }, searchPlaceholder: String };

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
        }));

        this.send('connect', {
            layout: this.layoutValue,
            title: document.title,
            searchPlaceholder: this.searchPlaceholderValue,
            buttons,
        }, (message) => this.tapped(message.data.id));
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
