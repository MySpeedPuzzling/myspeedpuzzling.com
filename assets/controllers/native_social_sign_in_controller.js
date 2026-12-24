/* stimulusFetch: 'lazy' */
// Lazy: the bridge library (window.HotwireNative) loads only on the sign-in pages of an app that advertises
// `social-sign-in` - never for web visitors (the shells' adapters attach whenever it announces itself)
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * "Continue with Google/Microsoft/Apple/Facebook" inside the apps (docs/features/mobile-apps/social-sign-in.md).
 * Google and Facebook refuse to sign anybody in inside a WebView, so the provider flow runs in the system
 * authentication session the shell opens (bridge component `social-sign-in`):
 *
 *  1. POST begin: the server puts a verifier into an HttpOnly cookie of THIS WebView and answers its challenge;
 *  2. the shell opens <site>/native/auth/{provider}/start?challenge=… in the system browser session (it builds that
 *     URL itself - it never opens a URL this page hands it) and replies with what came back through the claimed https
 *     callback or the app's custom scheme: a hand-off token, a failure code, or "cancelled";
 *  3. a form POST to complete: the server checks the token against the verifier cookie, signs this WebView in and
 *     redirects to where the player was headed - or back to /login with the reason (the web's own messages).
 *
 * Rendered only when the shell advertises the component (the server reads the user agent); Stimulus skips the
 * controller otherwise too (BridgeComponent.shouldLoad).
 */
export default class extends BridgeComponent {
    static component = 'social-sign-in';

    static targets = ['message', 'words', 'button'];

    static values = {
        beginUrl: String,
        completeUrl: String,
        returnPath: String,
        failedMessage: String,
    };

    connect() {
        super.connect();
        this.busy = false;
    }

    async start(event) {
        event.preventDefault();

        if (this.busy) {
            return;
        }

        const provider = event.params.provider;

        this.hideMessage();

        // The user agent advertises the component even when the bridge is not attached to this page (e.g. an origin
        // the shell does not trust): then no reply would ever come and the buttons would stay dead. Say so instead,
        // before a verifier cookie is set for nothing.
        if (!this.enabled) {
            this.fail();
            return;
        }

        this.setBusy(true);

        try {
            const response = await fetch(this.beginUrlValue.replace('__provider__', encodeURIComponent(provider)), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            const body = response.ok ? await response.json() : null;

            if (!body || typeof body.challenge !== 'string') {
                throw new Error(`begin answered ${response.status}`);
            }

            const data = {
                provider,
                challenge: body.challenge,
                returnPath: this.returnPathValue,
                // "https" = come back through the claimed https callback where the shell can (social-sign-in.md,
                // "Verified https callback"); the server's switch, ignored by shells built before it
                callback: body.callback === 'https' ? 'https' : 'scheme',
            };

            // false = the server refuses the custom scheme on this platform: after a cancelled https attempt the shell
            // tries https again instead of switching to the scheme (social-sign-in.md "Callback policy"). Forwarded
            // only as the server sent it - absent stays absent (the shells keep their old behaviour then)
            if (typeof body.schemeFallback === 'boolean') {
                data.schemeFallback = body.schemeFallback;
            }

            this.send('start', data, (message) => this.complete(provider, message.data || {}));
        } catch (error) {
            this.fail();
        }
    }

    // A real Turbo form submission, like the password form: the server always answers a redirect, Turbo follows the
    // chain and the shell gets the final URL proposed (e.g. the historical location that closes the sign-in modal).
    // Failures come back as /login with the web's own message.
    complete(provider, result) {
        const fields = { provider, return: this.returnPathValue };

        if (typeof result.token === 'string' && result.token !== '') {
            fields.token = result.token;
        } else {
            fields.error = result.cancelled === true ? 'provider_cancelled' : (typeof result.error === 'string' ? result.error : 'provider_error');
        }

        const form = document.createElement('form');
        form.method = 'post';
        form.action = this.completeUrlValue;
        form.hidden = true;

        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        });

        this.element.appendChild(form);
        form.requestSubmit();
    }

    fail(message = null) {
        this.setBusy(false);

        if (this.hasMessageTarget) {
            this.wordsTarget.textContent = message || this.failedMessageValue;
            this.messageTarget.hidden = false;
        }
    }

    hideMessage() {
        if (this.hasMessageTarget) {
            this.messageTarget.hidden = true;
        }
    }

    setBusy(busy) {
        this.busy = busy;
        this.buttonTargets.forEach((button) => {
            button.classList.toggle('disabled', busy);
            button.setAttribute('aria-disabled', busy ? 'true' : 'false');
        });
    }
}
