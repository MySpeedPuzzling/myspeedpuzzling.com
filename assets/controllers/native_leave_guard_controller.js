/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `leave-guard` - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { visitsWaitUntilBackIsFree } from '../native_way_out.js';

/*
 * The apps' own Back asks before typed text is lost (docs/features/mobile-apps/native-chrome.md "Back over unsaved text",
 * bridge component `leave-guard`; LeaveGuardComponent.swift, LeaveGuardComponent.kt).
 * - The page's own controller sets `held` while something is not saved; only then does the shell hold Back.
 * - Back → the shell replies to the last `change`. The page says `asked` at once - without that answer the shell goes
 *   back by itself, Back is never dead - and asks with its own window: the event `native-leave-guard:back` carries
 *   `leave()`, which makes the shell go back.
 * - A hold that ends as the page leaves: "free" is said before the visit, and the visit waits until the iPhone has heard it
 *   (native_way_out.js). Not on the pages of online events until March 2027 (docs/TODO.md).
 */
const isPageAsBefore = () => document.querySelector('body.links-as-before') !== null;

export default class extends BridgeComponent {
    static component = 'leave-guard';
    static values = { held: Boolean };

    // Again when the shell shows the screen anew (the library calls connect() on `native:restore`)
    connect() {
        super.connect();
        this.told = true;
        // On the window: after everybody on the document who may stop the visit to ask first
        this.onVisit ??= (event) => event.defaultPrevented || this.leaving();
        window.addEventListener('turbo:before-visit', this.onVisit);
        this.tell();
    }

    disconnect() {
        this.told = false;
        window.removeEventListener('turbo:before-visit', this.onVisit);
        super.disconnect();
    }

    heldValueChanged() {
        if (this.told) {
            this.tell();
        }
    }

    // The page let go and left in one step: its new value is told only after the visit
    leaving() {
        if (this.held && !this.heldValue && !isPageAsBefore()) {
            this.tell();
            // Held again in the same step: Stimulus sees no change then
            queueMicrotask(() => this.told && this.held !== this.heldValue && this.tell());
        }
    }

    tell() {
        const wasHeld = this.held;
        this.held = this.heldValue;
        this.send('change', { held: this.held }, () => this.back());

        if (wasHeld && !this.held && !isPageAsBefore()) {
            visitsWaitUntilBackIsFree();
        }
    }

    back() {
        this.send('asked');
        this.dispatch('back', { detail: { leave: () => this.send('leave') } });
    }
}
