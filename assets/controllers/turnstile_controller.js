import { Controller } from '@hotwired/stimulus';

// Explicit rendering: the script loads only when a form that needs the check is on the page, never site-wide
const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

// Turnstile's own width: the normal and the flexible widget need 300 px, the compact one 150 px
const FULL_WIDTH_PX = 300;

// The one client error code that means the widget itself did not load (its iframe was blocked or the network failed) -
// every other code is a check that ran and did not confirm (developers.cloudflare.com/turnstile/troubleshooting/client-side-errors/error-codes/)
const WIDGET_DID_NOT_LOAD = '200500';

let scriptPromise = null;

function loadTurnstile() {
    if (window.turnstile) {
        return Promise.resolve(window.turnstile);
    }

    if (scriptPromise === null) {
        scriptPromise = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = SCRIPT_URL;
            script.async = true;
            script.onload = () => (window.turnstile ? resolve(window.turnstile) : reject(new Error('Turnstile missing')));
            script.onerror = () => {
                // A content blocker or a network error - the next form may try again
                scriptPromise = null;
                script.remove();
                reject(new Error('Turnstile did not load'));
            };
            document.head.appendChild(script);
        });
    }

    return scriptPromise;
}

/**
 * Cloudflare Turnstile ("are you a person?") on a form - the newsletter signup step. The widget writes its
 * single-use token into the form as `cf-turnstile-response`; the server checks it (TurnstileVerifier). The submit
 * button stays disabled until the check passed and again when the token expired; a form with more buttons hears it as
 * `turnstile:passed` / `turnstile:expired` (an error too) on its element (the venue's partner step), and
 * `turnstile:interactive` when the check wants a tap. When the script cannot load
 * (content blocker), a line says so instead of a button that never wakes up (`unavailable`). A form with the optional
 * `failed` target tells the other case apart: the check loaded but could not confirm (Cloudflare tries again by itself) -
 * its own words, never "didn't load"; without that target `unavailable` stands for both. A place narrower than the
 * widget's 300 px (a phone of 320 px, a card's padding) gets the compact widget instead of one cut off at the edge.
 */
export default class extends Controller {
    static targets = ['widget', 'submit', 'unavailable', 'failed'];

    static values = {
        siteKey: String,
        action: String,
        language: String,
    };

    widgetId = null;

    connect() {
        this.submitTarget.disabled = true;

        loadTurnstile()
            .then((turnstile) => {
                if (!this.element.isConnected || this.widgetId !== null) {
                    return;
                }

                this.widgetId = turnstile.render(this.widgetTarget, {
                    sitekey: this.siteKeyValue,
                    action: this.actionValue,
                    language: this.languageValue || 'auto',
                    theme: 'light',
                    size: this.widgetSize(),
                    callback: () => {
                        this.showProblem(null);
                        this.submitTarget.disabled = false;
                        this.dispatch('passed');
                    },
                    'expired-callback': () => {
                        this.submitTarget.disabled = true;
                        this.dispatch('expired');
                    },
                    'error-callback': (code) => {
                        // Cloudflare tries again by itself; until it passes, say why the button sleeps
                        this.showProblem(String(code) === WIDGET_DID_NOT_LOAD ? 'unavailable' : 'failed');
                        this.submitTarget.disabled = true;
                        this.dispatch('expired');
                    },
                    // The check wants a tap: a form that hides the widget at the moment shows it (turnstile:interactive)
                    'before-interactive-callback': () => {
                        this.dispatch('interactive');
                    },
                });
            })
            .catch(() => {
                this.showProblem('unavailable');
            });
    }

    /**
     * @param {null|'unavailable'|'failed'} problem the one line to show, null = none
     */
    showProblem(problem) {
        if (!this.hasFailedTarget) {
            this.unavailableTarget.hidden = problem === null;

            return;
        }

        this.unavailableTarget.hidden = problem !== 'unavailable';
        this.failedTarget.hidden = problem !== 'failed';
    }

    /**
     * Flexible (the whole width, at least 300 px) where it fits, compact (150 px wide, taller) where the widget's place is
     * narrower. A place not shown yet measures 0: the screen's width decides then - 375 px, what the venue's card needs
     * around a 300 px widget (16 px page sides, a 21 px card padding and border each side).
     */
    widgetSize() {
        const room = this.widgetTarget.getBoundingClientRect().width;
        const fits = room > 0 ? room >= FULL_WIDTH_PX : document.documentElement.clientWidth >= 375;

        return fits ? 'flexible' : 'compact';
    }

    disconnect() {
        if (this.widgetId !== null && window.turnstile) {
            window.turnstile.remove(this.widgetId);
        }

        this.widgetId = null;
    }
}
