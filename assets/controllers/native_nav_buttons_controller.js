/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `button` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * The page's native bar buttons (docs/features/mobile-apps/native-chrome.md, bridge component `button`): sends the
 * list of buttons (id, title, side, icon per platform) on every page - an empty list clears the bar - and clicks the
 * page's own element of a button when the shell reports its tap. The buttons and their icons are decided on the server
 * (templates/native/_nav_buttons.html.twig).
 */
export default class extends BridgeComponent {
    static component = 'button';

    static targets = ['button'];

    connect() {
        super.connect();

        const buttons = this.buttonTargets.map((element) => ({
            id: element.dataset.id,
            title: element.dataset.title,
            side: element.dataset.side === 'left' ? 'left' : 'right',
            iosImage: element.dataset.iosImage || null,
            androidImage: element.dataset.androidImage || null,
        }));

        this.send('connect', { buttons }, (message) => this.tapped(message.data.id));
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
