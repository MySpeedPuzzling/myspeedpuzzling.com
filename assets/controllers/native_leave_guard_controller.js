/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `leave-guard` - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * The apps' own Back asks before typed text is lost (docs/features/mobile-apps/native-chrome.md "Back over unsaved text",
 * bridge component `leave-guard`; LeaveGuardComponent.swift, LeaveGuardComponent.kt).
 * - The page's own controller sets `held` while something is not saved; only then does the shell hold Back.
 * - Back → the shell replies to the last `change`. The page says `asked` at once - without that answer the shell goes
 *   back by itself, Back is never dead - and asks with its own window: the event `native-leave-guard:back` carries
 *   `leave()`, which makes the shell go back.
 */
export default class extends BridgeComponent {
    static component = 'leave-guard';
    static values = { held: Boolean };

    // Again when the shell shows the screen anew (the library calls connect() on `native:restore`)
    connect() {
        super.connect();
        this.told = true;
        this.tell();
    }

    disconnect() {
        this.told = false;
        super.disconnect();
    }

    heldValueChanged() {
        if (this.told) {
            this.tell();
        }
    }

    tell() {
        this.send('change', { held: this.heldValue }, () => this.back());
    }

    back() {
        this.send('asked');
        this.dispatch('back', { detail: { leave: () => this.send('leave') } });
    }
}
