/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `appearance` (native/_appearance.html.twig renders the
// element only for such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { chosenAppearance } from '../native_appearance.js';

/*
 * Tells the shell the chosen look and whether this page stays light (docs/features/dark-mode.md "What the apps are told").
 * On every visit, Back and a kept copy included - which is why the choice comes from the cookie at this moment: a copy
 * drawn before the choice would bring the old one back.
 */
export default class extends BridgeComponent {
    static component = 'appearance';

    static values = { page: String };

    connect() {
        super.connect();
        this.connected = true;
        this.tell();
    }

    disconnect() {
        this.connected = false;
        super.disconnect();
    }

    // A page refreshed in place (morph) keeps this element and only changes its value
    pageValueChanged() {
        if (this.connected) {
            this.tell();
        }
    }

    tell() {
        this.send('connect', { setting: chosenAppearance(document.cookie), page: this.pageValue });
    }
}
