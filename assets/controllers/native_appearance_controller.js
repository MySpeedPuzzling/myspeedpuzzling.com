// Part of the main script, unlike the other bridge controllers: an app waits 1.5 s after Turbo has shown the page and then
// takes a silent one for light - on a dark phone everything turned white until a file of its own had come (after a deploy, on
// a slow network). Turbo stands in the main script as well, so the word is there whenever a page is. The element is in an
// app's page only (native/_appearance.html.twig); for a visitor on the web it is about 1 KB more, once
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { chosenAppearance } from '../native_appearance.js';

// The apps drop a word whose address is not the page's own at the moment they read it, and some pages rewrite theirs right after
// loading (Compare, one opened from a notification). So it is said again as soon as the browser reports another address, and once
// more before the apps' 1.5 s are over: for a browser that does not report it (before 2026). The same word twice changes nothing
const SAID_AGAIN_AFTER = 700;
const REWRITES_FOR = 5000;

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
        this.path = window.location.pathname;
        this.tell();
        this.stopRepeating();
        this.again = setTimeout(() => this.tell(), SAID_AGAIN_AFTER);
        window.navigation?.addEventListener('currententrychange', this.addressChanged);
        this.settled = setTimeout(() => this.stopRepeating(), REWRITES_FOR);
    }

    disconnect() {
        this.connected = false;
        this.stopRepeating();
        super.disconnect();
    }

    // Another path is another page, with a word of its own
    addressChanged = () => {
        if (window.location.pathname === this.path && window.location.href !== this.toldAt) {
            this.tell();
        }
    };

    stopRepeating() {
        clearTimeout(this.again);
        clearTimeout(this.settled);
        window.navigation?.removeEventListener('currententrychange', this.addressChanged);
    }

    // A page refreshed in place (morph) keeps this element and only changes its value
    pageValueChanged() {
        if (this.connected) {
            this.tell();
        }
    }

    tell() {
        this.toldAt = window.location.href;
        this.send('connect', { setting: chosenAppearance(document.cookie), page: this.pageValue });
    }
}
