// Part of the main script, unlike the other bridge controllers: an app waits 1.5 s after Turbo has shown the page and then
// takes a silent one for light - on a dark phone everything turned white until a file of its own had come (after a deploy, on
// a slow network). Turbo stands in the main script as well, so the word is there whenever a page is. The element is in an
// app's page only (native/_appearance.html.twig); for a visitor on the web it is about 1.5 KB more, once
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
