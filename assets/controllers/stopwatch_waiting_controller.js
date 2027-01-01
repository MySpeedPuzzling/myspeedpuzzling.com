/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';
import { ScreenWakeLock } from '../online/wake_lock.js';

/**
 * The page of somebody else's stopwatch before it starts (templates/stopwatch_people/join.html.twig). It has no clock of its own:
 * when the server says that something changed (StopwatchNews over the player's live topic), the page is asked for again and shows
 * what this player may see. A phone that slept has missed the message, so who has joined asks again when the page is back in sight.
 *
 * The screen stays on, as on the page of a running one: the phone lies on the table and must show the start.
 */

// Shown again after a glance at another app: nothing to ask for
const AWAY_MS = 5000;

export default class extends Controller {
    static targets = ['wakeLock', 'wakeLockCheckbox'];

    static values = { id: String, joined: Boolean, url: String };

    connect() {
        this.hiddenAt = null;
        this.wakeLock = new ScreenWakeLock({ onChange: () => this.showWakeLock() }).attach();
        this.wakeLockTarget.classList.toggle('d-none', !this.wakeLock.isSupported());

        this.onMessage = (event) => {
            const news = event.detail;

            if (news?.type === 'stopwatch' && news.stopwatchId === this.idValue) {
                this.askAgain(news.goesOnAs ?? this.idValue);
            }
        };
        // The Android app keeps the page of a hidden tab "visible" and says itself that it is shown again
        this.onShownAgain = () => {
            if (this.joinedValue) {
                this.askAgain(this.idValue);
            }
        };
        this.onVisibility = () => {
            if (document.visibilityState === 'hidden') {
                this.hiddenAt = Date.now();
            } else if (this.joinedValue && this.hiddenAt !== null && Date.now() - this.hiddenAt > AWAY_MS) {
                this.askAgain(this.idValue);
            }
        };
        // Safari grants the first lock only from a tap
        this.onTap = (event) => {
            if (this.wakeLock.wanted && this.wakeLock.state !== 'active' && !this.wakeLockTarget.contains(event.target)) {
                this.wakeLock.request();
            }
        };

        document.addEventListener('mercure:message', this.onMessage);
        document.addEventListener('visibilitychange', this.onVisibility);
        document.addEventListener('msp:shown-again', this.onShownAgain);
        this.element.addEventListener('click', this.onTap);
        this.wakeLock.request();
    }

    disconnect() {
        document.removeEventListener('mercure:message', this.onMessage);
        document.removeEventListener('visibilitychange', this.onVisibility);
        document.removeEventListener('msp:shown-again', this.onShownAgain);
        this.element.removeEventListener('click', this.onTap);
        this.wakeLock.release();
        this.wakeLock.detach();
    }

    askAgain(stopwatchId) {
        visit(this.urlValue.replace('__STOPWATCH_ID__', stopwatchId), { action: 'replace' });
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
