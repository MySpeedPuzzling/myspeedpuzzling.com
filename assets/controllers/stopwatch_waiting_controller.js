/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';
import { ScreenWakeLock } from '../online/wake_lock.js';
import { beganAt, createPartyAsker } from '../stopwatch_party.js';
import { carryStart, readAnchor, saveAnchor } from '../stopwatch_sync.js';
import { undoTextZoom } from '../stopwatch_text_zoom.js';
import { isLive } from './mercure_hub_controller.js';

/**
 * The page of somebody else's stopwatch before it starts for them (templates/stopwatch_people/join.html.twig). Who has joined asks
 * whether it started (assets/stopwatch_party.js) and goes to their own clock, which shows the same countdown as every other phone.
 * Any other change, a puzzle or one more at the table, asks for the page again: it shows what this player may see.
 *
 * The screen stays on, as on the page of a running one: the phone lies on the table and must show the start.
 */
export default class extends Controller {
    static targets = ['wakeLock', 'wakeLockCheckbox', 'digits', 'says', 'signedOut', 'leave'];

    static values = { id: String, joined: Boolean, url: String, askUrl: String, runsFor: Number };

    connect() {
        this.wakeLock = new ScreenWakeLock({ onChange: () => this.showWakeLock() }).attach();
        this.wakeLockTarget.classList.toggle('d-none', !this.wakeLock.isSupported());

        undoTextZoom(this.digitsTarget.parentElement);

        this.mark = null;
        this.asker = createPartyAsker({
            url: () => this.askUrlValue,
            fetchFn: (url, options) => window.fetch(url, options),
            now: () => Date.now(),
            setTimer: (callback, ms) => window.setTimeout(callback, ms),
            clearTimer: (timer) => window.clearTimeout(timer),
            isLive,
            isHidden: () => document.visibilityState === 'hidden',
            random: Math.random,
            onState: (state) => this.show(state),
            // Whatever happened to it, the server says it in one sentence
            onGone: () => this.open(this.idValue),
            onSignedOut: (isSignedOut) => {
                this.saysTarget.hidden = isSignedOut;
                this.signedOutTarget.hidden = !isSignedOut;
                this.leaveTarget.hidden = isSignedOut;
            },
        });

        this.onMessage = (event) => {
            if (event.detail?.type === 'stopwatch' && event.detail.stopwatchId === this.idValue) {
                this.asker.askNow();
            }
        };
        this.onAsk = () => this.asker.askNow();
        this.onOtherRhythm = () => this.asker.rhythmChanged();
        this.onVisibility = () => (document.visibilityState === 'hidden' ? this.asker.rhythmChanged() : this.asker.askNow());
        // Safari grants the first lock only from a tap
        this.onTap = (event) => {
            if (this.wakeLock.wanted && this.wakeLock.state !== 'active' && !this.wakeLockTarget.contains(event.target)) {
                this.wakeLock.request();
            }
        };

        // It runs already: what their own clock will show, which counts from the same start
        if (this.hasRunsForValue) {
            const startedAt = beganAt(this.element, this.runsForValue, Date.now());
            this.ticking = window.setInterval(() => this.renderTime(Math.max(0, Date.now() - startedAt)), 250);
        }

        // Before "Join" there is nothing to miss
        if (this.joinedValue) {
            this.listen('addEventListener');
            this.asker.start();
        }

        this.element.addEventListener('click', this.onTap);
        this.wakeLock.request();
    }

    disconnect() {
        this.asker.stop();
        window.clearInterval(this.ticking);
        this.listen('removeEventListener');
        this.element.removeEventListener('click', this.onTap);
        this.wakeLock.release();
        this.wakeLock.detach();
    }

    listen(how) {
        document[how]('mercure:message', this.onMessage);
        document[how]('mercure:open', this.onAsk);
        document[how]('mercure:lost', this.onOtherRhythm);
        document[how]('visibilitychange', this.onVisibility);
        // The Android app keeps the page of a hidden tab "visible" and says itself that it is shown again
        document[how]('msp:shown-again', this.onAsk);
    }

    show(state) {
        if (state.ownStopwatchId !== null) {
            // The start on this phone's clock, so its page goes on from it without the time the page needs to come
            if (state.startsAtMs !== null && readAnchor(window.localStorage, state.ownStopwatchId) === null) {
                saveAnchor(window.localStorage, state.ownStopwatchId, { status: 'running', laps: 1, totalMs: 0, lastStartAt: Math.round(state.startsAtMs - state.offsetMs) }, Date.now());
                // Only with the first look at the start: a kept copy of this page finds the moment above and says nothing again
                carryStart(window.sessionStorage, state.ownStopwatchId);
            }

            this.open(state.ownStopwatchId);
        } else if (state.stopwatchId !== this.idValue || (this.mark !== null && state.mark !== this.mark)) {
            this.open(state.stopwatchId);
        }

        this.mark = state.mark;
    }

    // "Leave this stopwatch" is on its way. Once it is through, the server says 404 to this page, also to a question asked before the
    // tap: it would open the address they are leaving, which then says that the stopwatch is no longer there
    leaves() {
        this.asker.stop();
    }

    // It did not get through, so they are still in and must see the start. Through or cut off, another page comes
    stays(event) {
        if (event.detail.success === false && this.joinedValue) {
            this.asker.start();
        }
    }

    open(stopwatchId) {
        this.asker.stop();
        visit(this.urlValue.replace('__STOPWATCH_ID__', stopwatchId), { action: 'replace' });
    }

    renderTime(ms) {
        const seconds = Math.floor(ms / 1000);

        [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60].forEach((number, index) => {
            const text = String(number).padStart(2, '0');

            if (this.digitsTargets[index].textContent !== text) {
                this.digitsTargets[index].textContent = text;
            }
        });
    }

    toggleWakeLock() {
        if (this.wakeLockCheckboxTarget.checked) {
            this.wakeLock.request();
        } else {
            this.wakeLock.release();
        }
    }

    // What the player wants, not what the browser holds just now: a hidden page always loses the lock and gets it back
    showWakeLock() {
        this.wakeLockCheckboxTarget.checked = this.wakeLock.wanted && this.wakeLock.state !== 'denied';
    }
}
