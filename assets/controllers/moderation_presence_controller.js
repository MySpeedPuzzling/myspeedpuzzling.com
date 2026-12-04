import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

// "Anna has this open right now" on a review page (docs/features/moderation-presence.md, ModerationPresenceController).
// While the page is open and used it tells the server every minute, and shows what the answer says: who else has the
// item open, or who decided it meanwhile (data-final - then it stops). Leaving the page removes the reviewer at once.
//
// A hidden tab keeps beating - reviewing a merge means looking at puzzle pages in other tabs - but a page nobody
// touched for IDLE_AFTER_MS stops counting as worked on (a tab forgotten overnight).
const INTERVAL_MS = 60 * 1000;
const FIRST_BEAT_MS = 1000;
const IDLE_AFTER_MS = 15 * 60 * 1000;
const ACTIVITY_EVENTS = ['pointerdown', 'keydown', 'input', 'scroll', 'visibilitychange'];

export default class extends Controller {
    static values = {
        url: String,
        token: String,
    };

    connect() {
        this.lastActivity = Date.now();
        this.stopped = false;
        this.left = false;
        this.onActivity = () => {
            const wasIdle = this.isIdle();
            this.lastActivity = Date.now();

            if (wasIdle) {
                this.beat();
            }
        };
        this.onPageHide = () => this.leave();

        ACTIVITY_EVENTS.forEach((type) => document.addEventListener(type, this.onActivity, { passive: true, capture: true }));
        window.addEventListener('pagehide', this.onPageHide);

        // Not at once: a page re-rendered by a form's answer says goodbye first (disconnect), and the goodbye must not
        // arrive after this hello
        this.firstBeat = setTimeout(() => this.beat(), FIRST_BEAT_MS);
        this.timer = setInterval(() => this.beat(), INTERVAL_MS);
    }

    disconnect() {
        this.stop();
        ACTIVITY_EVENTS.forEach((type) => document.removeEventListener(type, this.onActivity, { capture: true }));
        window.removeEventListener('pagehide', this.onPageHide);
        this.leave();
    }

    reload(event) {
        event.preventDefault();
        Turbo.visit(window.location.href, { action: 'replace' });
    }

    isIdle() {
        return Date.now() - this.lastActivity > IDLE_AFTER_MS;
    }

    stop() {
        this.stopped = true;
        clearTimeout(this.firstBeat);
        clearInterval(this.timer);
    }

    async beat() {
        if (this.stopped || this.isIdle()) {
            return;
        }

        const body = new FormData();
        body.append('_token', this.tokenValue);

        let response;

        try {
            response = await fetch(this.urlValue, { method: 'POST', body, credentials: 'same-origin' });
        } catch {
            // Offline for a moment - the next beat tries again; presence only informs
            return;
        }

        if (!response.ok || response.redirected) {
            // Signed out (redirected to the sign-in page), no longer allowed, or the item is gone - nothing more to tell
            this.stop();

            return;
        }

        const html = await response.text();

        if (this.stopped) {
            return;
        }

        this.element.innerHTML = html;

        if (this.element.querySelector('[data-final]')) {
            this.stop();
        }
    }

    leave() {
        if (this.left) {
            return;
        }

        this.left = true;

        const body = new FormData();
        body.append('_token', this.tokenValue);
        body.append('leave', '1');

        if (navigator.sendBeacon) {
            navigator.sendBeacon(this.urlValue, body);

            return;
        }

        fetch(this.urlValue, { method: 'POST', body, keepalive: true, credentials: 'same-origin' }).catch(() => {});
    }
}
