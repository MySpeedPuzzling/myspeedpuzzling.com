/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `overlay` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { OpenOverlays, overlayHasClosed } from '../open_overlays.js';

/*
 * System Back in the Android app closes what is open over the page before it leaves it (docs/features/mobile-apps/
 * rc-fixes.md, bridge component `overlay`): the page tells the shell whenever something opens or closes, the shell
 * holds Back only while something is open (predictive back keeps working) and replies on Back - this closes the
 * topmost overlay, which reports again. `window`: what opens is a window over the page and not a small list - in a sheet
 * of the app the page then scrolls by itself, so it is said at once, while the window is still fading in.
 */
export default class extends BridgeComponent {
    static component = 'overlay';

    // Again when the shell shows the screen anew (the library calls connect() on `native:restore`)
    connect() {
        super.connect();
        this.open = null;
        this.window = null;
        this.overlays?.stop();
        this.overlays = new OpenOverlays(() => this._report());
        this._report();
    }

    disconnect() {
        this.overlays.stop();
        super.disconnect();
    }

    _report() {
        const open = this.overlays.isOpen();
        const windowOpen = this.overlays.isWindowOpen();

        if (open === this.open && windowOpen === this.window) {
            return;
        }

        this.open = open;
        this._send();
    }

    // Answers at once with the state after the close started (a modal fades out for 300 ms first): the shell knows its Back
    // was heard - without an answer it gives Back back to the app (a page that was replaced or never loaded). Nothing it
    // knows how to close: Back is released (open false), so it never goes dead
    closeTopmost() {
        const closed = this.overlays.closeTopmost();

        if (closed) {
            overlayHasClosed();
        }

        this.open = closed && this.overlays.isOpen();
        this._send();
    }

    _send() {
        this.window = this.overlays.isWindowOpen();
        this.send('change', { open: this.open, window: this.window }, () => this.closeTopmost());
    }
}
