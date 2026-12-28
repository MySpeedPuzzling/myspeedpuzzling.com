/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { hasChosenAppearance } from '../native_appearance.js';
import { SETTLED_MS, BUSY_MS, somebodyIsBusy } from '../quiet_page.js';

/** Told once on this phone. Not a cookie: the server never needs it */
const TOLD = 'msp:dark-told';
const DARK = '(prefers-color-scheme: dark)';
const PHONE = '(max-width: 575.98px)';

/*
 * "Dark now follows your phone." + Change (docs/features/dark-mode.md "The message"): the first time a page is dark because
 * the device is, also when it turns while somebody looks at it. The element stands only on a page that can turn and only
 * while nobody has chosen (templates/_dark_notice.html.twig).
 *
 * It waits like an announcement: the page has to stay in front for a moment, with nothing open and nobody typing - the apps
 * load tabs nobody looks at. It never takes the place of another message, and where an announcement is on its way this page
 * says nothing: the next one will.
 */
export default class extends Controller {
    static targets = ['phone', 'device'];

    connect() {
        if (this.wasTold() || document.querySelector('[data-controller~="announcement-modal"]') !== null) {
            return;
        }

        this.events = new AbortController();
        const { signal } = this.events;
        const settle = () => this.settle();

        this.dark = window.matchMedia(DARK);
        this.dark.addEventListener('change', settle, { signal });
        document.addEventListener('visibilitychange', settle, { signal });
        // Another page is on its way; turbo:load = this one stayed after all
        document.addEventListener('turbo:visit', () => window.clearTimeout(this.timer), { signal });
        document.addEventListener('turbo:load', settle, { signal });
        this.settle();
    }

    disconnect() {
        window.clearTimeout(this.timer);
        this.events?.abort();
    }

    settle() {
        window.clearTimeout(this.timer);

        if (this.dark.matches && document.visibilityState === 'visible') {
            this.timer = window.setTimeout(() => this.whenQuiet(), SETTLED_MS);
        }
    }

    whenQuiet() {
        if (somebodyIsBusy() || document.querySelector('[data-toast-target~="message"]') !== null) {
            this.timer = window.setTimeout(() => this.whenQuiet(), BUSY_MS);

            return;
        }

        this.tell();
    }

    tell() {
        // A page kept for Back, or another tab, may be from before the choice or the message. Where nothing can be kept it
        // would come on every page: rather never
        if (hasChosenAppearance(document.cookie) || this.wasTold() || !this.keepTold()) {
            return;
        }

        const message = window.matchMedia(PHONE).matches ? this.phoneTarget : this.deviceTarget;

        document.dispatchEvent(new CustomEvent('toast:show', { detail: { html: message.innerHTML } }));
        this.disconnect();
    }

    wasTold() {
        try {
            return window.localStorage.getItem(TOLD) !== null;
        } catch {
            return true;
        }
    }

    keepTold() {
        try {
            window.localStorage.setItem(TOLD, '1');

            return true;
        } catch {
            return false;
        }
    }
}
