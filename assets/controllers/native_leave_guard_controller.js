/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `leave-guard` - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { isVisitWaiting, visitsWaitUntilBackIsFree } from '../native_way_out.js';
import { OpenOverlays, isSameBack } from '../open_overlays.js';

/*
 * What has to happen before the apps' own Back leaves the page (docs/features/mobile-apps/native-chrome.md "Back over
 * unsaved text" and "Back closes what is open", bridge component `leave-guard`; LeaveGuardComponent.swift, .kt).
 * - A page's own controller sets `held` while something is not saved; Back → the event `native-leave-guard:back` carries
 *   `leave()`, which makes the shell go back.
 * - One on every page has `windows` (base.html.twig): held while a window, a card or a photo is open, and Back closes that.
 *   Android's system Back does it already (`overlay`), this is for the arrow in its bar and for all of iOS.
 * - The shell keeps one `held` per screen and answers the last `change`. So they speak with one voice: what lies on top.
 *   The pages of online events have no such one until March 2027 (docs/TODO.md): there each panel speaks for itself.
 * - Back is never dead: the page says `asked` at once - without that answer the shell goes back by itself.
 * - A page that leaves gives Back free first, the visit waits until the iPhone has heard it (native_way_out.js), and the page
 *   holds Back again only once it is in front ("Leaving with a window open").
 */
const guards = new Set();

// The page a visit led away from: nothing of it holds Back, however slow the answer is, until it is surely in front again.
// Its body stands for it - the next page brings its own
let left = null;
const hasLeft = () => left === document.body;

// The page's last word to the app. Free after held: the visit that may follow waits for the app
let said = { page: null, held: false };
const isPageAsBefore = () => document.querySelector('body.links-as-before') !== null;

const say = (speaker, held, onBack, covered = false) => {
    const wasHeld = said.held && said.page === document.body;
    said = { page: document.body, held };
    // The iPhone alone: with something open over the page, a tap on its top bar must not scroll the page behind to its top
    speaker.send('change', window.nativePlatform === 'ios' ? { held, covered } : { held }, onBack);

    if (wasHeld && !held && !isPageAsBefore()) {
        visitsWaitUntilBackIsFree();
    }
};

// What shows that somebody is on the page. A finished touch: one the swipe back takes over ends with `touchcancel`
const LIFE = ['touchend', 'click', 'focusin', 'visibilitychange'];
// Such a sign counts when no visit has begun by then. The visit of a name tapped twice begins at once, whatever the server does
const SETTLED_MS = 500;
const withoutHash = (address) => address.split('#')[0];

const guardsHere = () => [...guards].filter(({ element }) => element.isConnected);
// The page's guards speak with one voice where one of them has the windows
const together = () => guardsHere().some((guard) => guard.overlays);

const onTop = () => {
    const here = guardsHere();

    return here.find((guard) => guard.overlays?.isOpen()) ?? here.filter((guard) => guard.heldValue).pop() ?? null;
};

export default class extends BridgeComponent {
    static component = 'leave-guard';
    static values = { held: Boolean, windows: Boolean };

    // Again when the shell shows the screen anew (the library calls connect() on `native:restore`)
    connect() {
        super.connect();
        guards.add(this);
        left = hasLeft() ? left : null;
        this.overlays?.stop();
        this.overlays = this.windowsValue ? new OpenOverlays(() => this.changed()) : null;
        this.open = this.overlays?.isOpen() ?? false;
        this.stopWatching();

        if (this.windowsValue) {
            this.watchVisits();
        }

        this.tell();
    }

    disconnect() {
        guards.delete(this);
        this.stopWatching();
        this.overlays?.stop();
        this.overlays = null;
        super.disconnect();

        // Its hold goes with it; the page's others keep theirs
        if (together()) {
            guardsHere()[0].tell();
        }
    }

    heldValueChanged() {
        if (guards.has(this)) {
            this.tell();
        }
    }

    changed() {
        const open = this.overlays.isOpen();

        if (open !== this.open) {
            this.open = open;
            this.tell();
        }
    }

    /**
     * A name tapped in an open window: the iPhone gave its swipe back only while the next screen was coming in, and mostly
     * the swipe stayed dead there. So the hold goes before the visit, and none comes until the page is in front again: the
     * shell takes whatever the page says for the screen that is coming
     */
    watchVisits() {
        // On the window: after everybody on the document who may stop the visit to ask first
        this.onVisit = (event) => event.defaultPrevented || this.leaving();
        // Also the visits the app begins itself: the bell, the search
        this.onVisitBegun = ({ detail }) => {
            this.leaving();
            this.visiting = withoutHash(detail.url);
        };
        this.onLoad = () => hasLeft() && this.isBack();
        this.onLife = () => {
            if (hasLeft()) {
                this.lookAgain();
            }
        };
        window.addEventListener('turbo:before-visit', this.onVisit);
        window.addEventListener('turbo:visit', this.onVisitBegun);
        window.addEventListener('turbo:load', this.onLoad);
        LIFE.forEach((type) => document.addEventListener(type, this.onLife, true));
    }

    stopWatching() {
        clearTimeout(this.looking);

        if (this.onVisit) {
            window.removeEventListener('turbo:before-visit', this.onVisit);
            window.removeEventListener('turbo:visit', this.onVisitBegun);
            window.removeEventListener('turbo:load', this.onLoad);
            LIFE.forEach((type) => document.removeEventListener(type, this.onLife, true));
        }
    }

    leaving() {
        clearTimeout(this.looking);
        this.visiting = null;

        if (hasLeft()) {
            return;
        }

        left = document.body;
        this.address = withoutHash(window.location.href);

        // Also a hold that ended in this very step: its guard tells only after the visit
        if (said.held && said.page === document.body) {
            say(this, false);
        }

        // Typed words wait for no touch: a link that opens over the page may leave no sign when it closes
        if (guardsHere().some((guard) => guard.heldValue)) {
            this.lookAgain();
        }
    }

    lookAgain() {
        clearTimeout(this.looking);
        this.looking = setTimeout(() => {
            if (isVisitWaiting()) {
                this.lookAgain();

                return;
            }

            // No visit began (a link that opens elsewhere), or Back came before the next page did
            const inFront = this.visiting === null || this.visiting === this.address;

            if (hasLeft() && inFront && document.visibilityState === 'visible') {
                this.isBack();
            }
        }, SETTLED_MS);
    }

    isBack() {
        left = null;
        this.visiting = null;
        this.tell();
    }

    tell() {
        const top = hasLeft() ? null : (together() ? onTop() : (this.heldValue ? this : null));
        const speaker = top ?? this;
        say(speaker, top !== null, () => speaker.back(), top?.overlays?.isOpen() ?? false);
    }

    back() {
        this.send('asked');

        if (this.overlays !== null && isSameBack()) {
            // Done already, `overlay` was asked first
            this.tell();
        } else if (this.overlays === null) {
            this.ask();
        } else if (this.closes()) {
            this.changed();
        } else {
            // Closed in the meantime, or nothing that could be closed
            const unsaved = guardsHere().filter((guard) => guard.heldValue).pop();
            unsaved === undefined ? this.leave() : unsaved.ask();
        }
    }

    closes() {
        try {
            return this.overlays.isOpen() && this.overlays.closeTopmost();
        } catch (error) {
            // Said already that it was heard: an error must not keep the player here
            window.reportError?.(error);

            return false;
        }
    }

    ask() {
        this.dispatch('back', { detail: { leave: () => this.leave() } });
    }

    leave() {
        this.send('leave');
    }
}
