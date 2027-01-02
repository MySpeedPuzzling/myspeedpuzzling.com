/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `live-card` (the element is rendered only for such a shell)
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { visit } from '@hotwired/turbo';
import { sendToNative } from '../native_bridge.js';
import { cardOnThisPhone, carriedTap, carryTap, createLiveCard, endOfShownCard, readTap, shownCardWithoutBest } from '../live_card.js';
import { createCardTokens } from '../live_card_tokens.js';

/*
 * The running stopwatch on the lock screen (docs/features/mobile-apps/lock-screen.md "The contract", bridge component
 * `live-card`). Three modes:
 *
 *  - `stopwatch` (the stopwatch page): hears `stopwatch:changed` of stopwatch_controller.js and sends the card; hands a tap the
 *    app noted (voice, a tile, the card's Continue) to the page as `live-card:tap`, which goes the way of a finger
 *  - `settings` (Settings, "On the lock screen"): whether the phone allows it, and what a switch turned off takes away
 *  - `page` (the layout of every page of a signed-in player): ends the cards of the stopwatches this answer saved, shows the
 *    player's round of today to a phone our push did not reach, and gives our server the tokens an iPhone has for its cards,
 *    so that a change made elsewhere reaches them
 *
 * The tap's clock, the outbox and the screen never wait for any of it: the stopwatch only tells (an event), everything here
 * runs in a later turn, and an app that throws or never answers is ignored.
 */
export default class extends BridgeComponent {
    static component = 'live-card';

    static targets = ['forbidden'];

    static values = {
        mode: { type: String, default: 'page' },
        playerId: String,
        shown: Boolean,
        serverNow: Number,
        facts: Object,
        withoutCard: Array,
        words: Object,
        pageUrlTemplate: String,
        newUrl: String,
        ended: Array,
        round: Object,
        registerUrl: String,
        csrfToken: String,
    };

    connect() {
        super.connect();

        // A copy, not the server's answer: a preview or a page kept for Back
        if (document.documentElement.hasAttribute('data-turbo-preview') || document.body?.hasAttribute('data-msp-snapshot')) {
            return;
        }

        if (this.modeValue === 'page') {
            this.endedValue.forEach((id) => this.tell([{ event: 'end', data: { id } }]));

            if (this.hasRoundValue) {
                this.tell([{ event: 'show', data: { card: cardOnThisPhone(this.roundValue, Date.now() - this.serverNowValue), tapped: false } }]);
            }

            if (this.registerUrlValue !== '') {
                this.takeTokens();
            }

            return;
        }

        if (this.modeValue === 'stopwatch') {
            this.changes = [];
            this.card = createLiveCard({
                storage: window.localStorage,
                now: () => Date.now(),
                clockOffset: this.serverNowValue > 0 ? Date.now() - this.serverNowValue : 0,
                playerId: this.playerIdValue,
                shown: this.shownValue,
                facts: this.factsValue,
                withoutCard: this.withoutCardValue,
                words: this.wordsValue,
                pathOf: (stopwatchId) => this.pathOf(stopwatchId),
            });

            // The page tells what it shows now, and a tap that came with it from another page is done first
            document.removeEventListener('stopwatch:changed', this.hear);
            document.addEventListener('stopwatch:changed', this.hear);
            document.dispatchEvent(new CustomEvent('live-card:ready'));

            const carried = carriedTap(window.sessionStorage, this.playerIdValue, Date.now());
            if (carried !== null) {
                this.handOver(carried);
            }
        }

        this.ask('connect', (data) => {
            if (this.hasForbiddenTarget) {
                this.forbiddenTarget.hidden = data.allowed !== false;
            }

            this.take(data.tap);
        });
        this.ask('tap', (data) => this.take(data));
    }

    disconnect() {
        document.removeEventListener('stopwatch:changed', this.hear);
        this.flush();
        super.disconnect();
    }

    // The stopwatch did something (its tap is read, shown and kept): said to the app in a later turn
    hear = (event) => {
        event.preventDefault();
        this.changes.push(event.detail);

        if (this.changes.length === 1) {
            this.timer = window.setTimeout(() => this.flush(), 0);
        }
    };

    flush() {
        window.clearTimeout(this.timer);

        if (this.changes?.length > 0) {
            this.tell(this.card.after(this.changes.splice(0)));
        }
    }

    tell(messages) {
        messages.forEach(({ event, data }) => {
            try {
                this.send(event, data);
            } catch {
                // The card is not worth an error on the page
            }
        });
    }

    ask(event, onAnswer) {
        try {
            this.send(event, {}, (message) => onAnswer(message.data ?? {}));
        } catch {
            // As above
        }
    }

    // --- An iPhone's tokens (lock-screen.md "Tokens"), registered under the player's session ---

    takeTokens() {
        const tokens = createCardTokens({
            storage: window.localStorage,
            playerId: this.playerIdValue,
            now: () => Date.now(),
            setTimer: (callback, ms) => window.setTimeout(callback, ms),
            send: (body) => this.register(body),
            onSecret: (secret) => {
                if (!this.element.isConnected) {
                    return false;
                }

                this.tell([{ event: 'secret', data: { secret } }]);

                return true;
            },
        });
        tokens.sendWaiting();
        this.ask('token', (data) => tokens.take(data));
    }

    async register(body) {
        try {
            const response = await window.fetch(this.registerUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                body: JSON.stringify(body),
            });

            return { status: response.status, secret: response.ok ? (await response.json()).secret : undefined };
        } catch {
            return { status: 0 };
        }
    }

    // --- A tap the app noted ---

    take(raw) {
        const tap = readTap(raw ?? null, { nowMs: Date.now(), storage: window.localStorage });

        if (tap === null || this.handOver(tap)) {
            return;
        }

        // Not to be done on this page: a new stopwatch needs a fresh page, a Continue the stopwatch itself. The server opens it
        // only for its owner
        carryTap(window.sessionStorage, tap, this.playerIdValue);
        visit(tap.action === 'start' ? this.newUrlValue : this.pathOf(tap.stopwatchId));
    }

    // True when the stopwatch of this page took it, or there is nothing left to do
    handOver(tap) {
        if (this.modeValue !== 'stopwatch') {
            return false;
        }

        this.flush();

        return this.card.isBeforeLastStop(tap)
            || !document.dispatchEvent(new CustomEvent('live-card:tap', { detail: tap, cancelable: true }));
    }

    pathOf(stopwatchId) {
        return this.pageUrlTemplateValue.replace('__STOPWATCH_ID__', stopwatchId);
    }

    openPhoneSettings() {
        sendToNative('app-settings', 'open');
    }

    // --- Settings: the switches save by themselves (settings_autosave_controller.js), the card follows at once ---

    switched(event) {
        const field = event.target;

        if (field.checked) {
            return;
        }

        if (field.name === 'lock_screen[stopwatch]') {
            this.tell(endOfShownCard(window.localStorage));
        } else if (field.name === 'lock_screen[best_time]') {
            this.tell(shownCardWithoutBest(window.localStorage, this.wordsValue));
        } else if (field.name === 'lock_screen[competitions]' && this.hasRoundValue) {
            this.tell([{ event: 'end', data: { id: this.roundValue.id } }]);
        }
    }
}
