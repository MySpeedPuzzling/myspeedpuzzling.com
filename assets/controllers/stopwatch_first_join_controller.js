/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';
import { createPartyAsker } from '../stopwatch_party.js';
import { stopwatchOutbox } from '../stopwatch_sync.js';
import { isLive } from './mercure_hub_controller.js';

// Nobody waits for it: until the owner's page knows, their taps go the old way and count all the same (StopwatchOldPage)
const ASK_MS = 10_000;
const ASK_LIVE_MS = [50_000, 70_000];
const BUSY_WAIT_MS = 1000;

/**
 * On the page of somebody's own stopwatch: has anybody joined it on their phone? Then it is one clock on several phones, and its page is
 * another one (stopwatch.html.twig, `shared`). It never touches the clock. Who solves alone, or only with people without an account, and
 * shows nobody the code is asked about nothing
 */
export default class extends Controller {
    static values = { askUrlTemplate: String, expected: Boolean };

    connect() {
        this.asker = createPartyAsker({
            url: () => this.askUrlTemplateValue.replace('__STOPWATCH_ID__', this.stopwatchId()),
            fetchFn: (url, options) => window.fetch(url, options),
            now: () => Date.now(),
            setTimer: (callback, ms) => window.setTimeout(callback, ms),
            clearTimer: (timer) => window.clearTimeout(timer),
            isLive,
            isHidden: () => document.visibilityState === 'hidden',
            random: Math.random,
            askMs: ASK_MS,
            liveMs: ASK_LIVE_MS,
            onState: (answer) => {
                if (answer.isShared !== false) this.joined();
            },
            // Deleted, or back at 0:00 and the server has not heard of it yet: the next tap or look asks again
            onGone: () => { this.isAsking = false; },
        });
        this.isAsking = false;
        this.onMessage = (event) => {
            if (event.detail?.type === 'stopwatch' && event.detail.stopwatchId === this.stopwatchId()) this.ask();
        };
        this.onCode = (event) => {
            if (event.target.id === 'stopwatch-code') this.ask();
        };
        this.onAsk = () => this.isAsking && this.asker.askNow();
        this.onOtherRhythm = () => this.asker.rhythmChanged();
        this.onVisibility = () => (document.visibilityState === 'hidden' ? this.asker.rhythmChanged() : this.onAsk());
        this.listen('addEventListener');

        if (this.expectedValue) {
            this.isAsking = true;
            this.asker.start({ atOnce: false });
        }
    }

    disconnect() {
        this.asker.stop();
        window.clearTimeout(this.timer);
        this.listen('removeEventListener');
    }

    listen(how) {
        document[how]('mercure:message', this.onMessage);
        document[how]('turbo:frame-load', this.onCode);
        document[how]('mercure:open', this.onAsk);
        document[how]('mercure:lost', this.onOtherRhythm);
        document[how]('visibilitychange', this.onVisibility);
        document[how]('msp:shown-again', this.onAsk);
    }

    ask() {
        if (this.isAsking) {
            this.asker.askNow();
        } else {
            this.isAsking = true;
            this.asker.start();
        }
    }

    // Not under somebody's hands, and not before the server has every tap of this phone
    joined() {
        this.asker.stop();

        if (this.isBusy()) {
            this.timer = window.setTimeout(() => this.joined(), BUSY_WAIT_MS);

            return;
        }

        visit(this.page().dataset.stopwatchPageUrlTemplateValue.replace('__STOPWATCH_ID__', this.stopwatchId()), { action: 'replace' });
    }

    isBusy() {
        const nameInput = this.page().querySelector('[data-stopwatch-target="nameInput"]');

        return navigator.onLine === false || document.visibilityState === 'hidden' || stopwatchOutbox().state().pending > 0
            || (nameInput !== null && !nameInput.classList.contains('d-none'))
            || document.querySelector('.modal.show, dialog[open], .dropdown-menu.show, .desk-panel.is-open, .offcanvas.show') !== null;
    }

    // "Back to 0:00" goes on with another one on the same page
    stopwatchId() {
        return this.page().dataset.stopwatchStopwatchIdValue;
    }

    page() {
        return this.element.closest('[data-controller~="stopwatch"]');
    }
}
