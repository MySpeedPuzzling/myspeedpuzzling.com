import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { visit } from '@hotwired/turbo';

/*
 * "Continue with Google/Microsoft/Apple/Facebook" inside the apps (docs/features/mobile-apps/social-sign-in.md).
 * Google and Facebook refuse to sign anybody in inside a WebView, so the provider flow runs in the system
 * authentication session the shell opens (bridge component `social-sign-in`):
 *
 *  1. POST begin: the server puts a verifier into an HttpOnly cookie of THIS WebView and answers its challenge;
 *  2. the shell opens <site>/native/auth/{provider}/start?challenge=… in the system browser session (it builds that
 *     URL itself - it never opens a URL this page hands it) and replies with what came back through the app's
 *     custom scheme: a hand-off token, a failure code, or "cancelled";
 *  3. POST complete: the server checks the token against the verifier cookie, signs this WebView in and answers where
 *     to go - or a message, shown above the buttons, with the buttons usable again.
 *
 * Rendered only when the shell advertises the component (the server reads the user agent); Stimulus skips the
 * controller otherwise too (BridgeComponent.shouldLoad).
 */
export default class extends BridgeComponent {
    static component = 'social-sign-in';

    static targets = ['message', 'button'];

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

        this.setBusy(true);
        this.hideMessage();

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

            this.send('start', {
                provider,
                challenge: body.challenge,
                returnPath: this.returnPathValue,
            }, (message) => this.complete(provider, message.data || {}));
        } catch (error) {
            this.fail();
        }
    }

    async complete(provider, result) {
        const form = new FormData();
        form.append('provider', provider);

        if (typeof result.token === 'string' && result.token !== '') {
            form.append('token', result.token);
        } else {
            form.append('error', result.cancelled === true ? 'provider_cancelled' : (typeof result.error === 'string' ? result.error : 'provider_error'));
        }

        try {
            const response = await fetch(this.completeUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body: form,
            });
            const body = await response.json();

            if (typeof body.location === 'string' && body.location.startsWith('/')) {
                visit(body.location, { action: 'replace' });

                return;
            }

            this.fail(typeof body.message === 'string' ? body.message : null);
        } catch (error) {
            this.fail();
        }
    }

    fail(message = null) {
        this.setBusy(false);

        if (this.hasMessageTarget) {
            this.messageTarget.textContent = message || this.failedMessageValue;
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
