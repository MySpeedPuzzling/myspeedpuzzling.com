/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';
import { createPartyAsker } from '../stopwatch_party.js';
import { doneOutbox, stopwatchOutbox } from '../stopwatch_sync.js';
import { isLive } from './mercure_hub_controller.js';

/**
 * The others under somebody's own clock (templates/stopwatch_people/_party_place.html.twig): asks whether anything changed and has the
 * server draw the list again, which knows whom this player may see.
 *
 * It only ever listens to the clock. What another phone did never starts, stops or changes it and is never told to the card on the lock
 * screen. Two things it says: the player's own part is over (`over`), when somebody set everybody back to 0:00, and the owner's own
 * stopwatch is no longer there (`gone`).
 */
export default class extends Controller {
    static targets = ['list'];

    static values = { own: String, id: String, askUrl: String };

    connect() {
        this.outboxes = [stopwatchOutbox(), doneOutbox()];
        this.asker = createPartyAsker({
            url: () => this.askUrlValue,
            fetchFn: (url, options) => window.fetch(url, options),
            now: () => Date.now(),
            setTimer: (callback, ms) => window.setTimeout(callback, ms),
            clearTimer: (timer) => window.clearTimeout(timer),
            isLive,
            isHidden: () => document.visibilityState === 'hidden',
            random: Math.random,
            // Nobody waits for it at 0:00 here: a list that is half a minute old harms nobody
            askMs: 10_000,
            liveMs: [50_000, 70_000],
            onState: (state) => this.changed(state),
            onGone: () => this.gone(),
        });

        this.onMessage = (event) => {
            if (event.detail?.type === 'stopwatch' && event.detail.stopwatchId === this.idValue) {
                this.asker.askNow();
            }
        };
        this.onDrawn = () => this.waitForBegin();
        // An error page or the sign-in is no list: what is shown stays
        this.onMissing = (event) => event.preventDefault();
        this.onAsk = () => this.asker.askNow();
        // Somebody added or taken off in the window over this page
        this.onSent = (event) => event.detail?.success && this.asker.askNow();
        this.onOtherRhythm = () => this.asker.rhythmChanged();
        this.onVisibility = () => (document.visibilityState === 'hidden' ? this.asker.rhythmChanged() : this.asker.askNow());
        // A tap on this phone, on the clock or for somebody without one
        this.onOutbox = () => {
            const isPending = this.outboxes.some((outbox) => outbox.state().pending > 0);

            // Drawn in any case: what the server did not take must not stay on the list
            if (this.wasPending && !isPending) {
                this.draw();
            }

            this.wasPending = isPending;
        };
        this.wasPending = false;
        this.unsubscribe = this.outboxes.map((outbox) => outbox.subscribe(this.onOutbox));

        this.listen('addEventListener');
        this.waitForBegin();
        this.asker.start();
        doneOutbox().drain();
    }

    disconnect() {
        this.asker.stop();
        this.listen('removeEventListener');
        this.unsubscribe.forEach((unsubscribe) => unsubscribe());
        window.clearTimeout(this.beginTimer);
    }

    listen(how) {
        this.element[how]('turbo:frame-load', this.onDrawn);
        this.element[how]('turbo:frame-missing', this.onMissing);
        document[how]('mercure:message', this.onMessage);
        document[how]('turbo:submit-end', this.onSent);
        document[how]('mercure:open', this.onAsk);
        document[how]('mercure:lost', this.onOtherRhythm);
        document[how]('visibilitychange', this.onVisibility);
        document[how]('msp:shown-again', this.onAsk);
    }

    // "Everybody starts together" is over when they have started. After each drawing: a morph keeps the element
    waitForBegin() {
        window.clearTimeout(this.beginTimer);
        const beginsIn = this.hasListTarget ? Number(this.listTarget.dataset.beginsIn) || 0 : 0;

        if (beginsIn > 0) {
            this.beginTimer = window.setTimeout(() => this.draw(), beginsIn);
        }
    }

    // Deleted by its owner, or this player was taken off: their own clock goes on alone. The owner's own clock is the one that is gone.
    // Once it is saved the page has no clock, and nobody hears it
    gone() {
        if (this.ownValue !== this.idValue || !this.dispatch('gone', { cancelable: true }).defaultPrevented) {
            this.frame().replaceChildren();
        }
    }

    changed(state) {
        // Back to 0:00 for everybody: the clock on this page is gone, its player waits for the next start
        if (state.stopwatchId !== this.idValue || (state.ownStopwatchId !== null && state.ownStopwatchId !== this.ownValue)) {
            this.asker.stop();
            this.dispatch('over');
            visit(this.element.dataset.pageUrl.replace('__STOPWATCH_ID__', state.ownStopwatchId ?? state.stopwatchId), { action: 'replace' });

            return;
        }

        if (this.hasListTarget && this.listTarget.dataset.mark !== state.mark) {
            this.draw();
        }
    }

    // Morphed: what has the focus keeps it, and the old list stays until the new one is there
    draw() {
        this.frame().reload();
    }

    frame() {
        return this.element.querySelector('turbo-frame');
    }
}
