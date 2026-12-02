/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only on pages of an app that advertises `push` - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * Push notifications on this phone (docs/features/mobile-apps/push-notifications.md, bridge component `push`).
 *
 * The shell owns the OS permission and the token; this page owns the session. Messages to the shell:
 *  - `status`   → {permission: granted|denied|undetermined, token?, environment?, installationId, appVersion}
 *  - `request`  → the OS prompt (only on a tap here - never at launch), then the same reply
 *  - `settings` → opens the app's notification settings of the OS (after a "don't allow")
 * When the reply carries a token, it is posted to the server (RegisterPushDeviceController) - unless the server knows this
 * installation as the player's phone (`registered`) and the token is what this player last sent from it (localStorage), so
 * the silent `sync` on every page costs nothing once registered.
 *
 * Two modes: `card` (the "Get notified on this phone" card - notifications page, Push notifications page) and `sync`
 * (the layout of every page of a signed-in player: keeps a rotated token fresh, shows nothing).
 */
export default class extends BridgeComponent {
    static component = 'push';

    static targets = ['undetermined', 'denied', 'granted', 'failed'];

    static values = {
        mode: { type: String, default: 'card' },
        registerUrl: String,
        csrfToken: String,
        playerId: String,
        // The server knows this installation as the player's phone (PushTwigExtension) - else it registers whatever
        // this page remembers: a sign-out, a dead token or another player on the phone removed the row
        registered: Boolean,
    };

    connect() {
        super.connect();
        this.busy = false;

        // The user agent advertises the component even where the bridge is not attached (an untrusted origin):
        // then no reply would ever come - the card stays hidden instead of offering a dead button
        if (!this.enabled) {
            return;
        }

        // One registration per page: where the card is, the layout's silent sync stands down
        if (this.modeValue === 'sync' && document.querySelector('[data-controller~="native-push"][data-native-push-mode-value="card"]')) {
            return;
        }

        this.send('status', {}, (message) => this.handle(message.data || {}));
    }

    enable(event) {
        event.preventDefault();

        if (this.busy || !this.enabled) {
            return;
        }

        this.busy = true;
        this.send('request', {}, (message) => {
            this.busy = false;
            this.handle(message.data || {});
        });
    }

    openSettings(event) {
        event.preventDefault();

        if (this.enabled) {
            this.send('settings', {});
        }
    }

    async handle(data) {
        const permission = ['granted', 'denied', 'undetermined'].includes(data.permission) ? data.permission : 'undetermined';

        if (permission === 'granted' && typeof data.token === 'string' && data.token !== '') {
            const registered = await this.register(data);
            this.show(registered ? 'granted' : 'failed');

            return;
        }

        this.show(permission);
    }

    async register(data) {
        const key = `msp-push-registered:${this.playerIdValue}`;
        const fingerprint = [data.installationId, data.token, data.environment, data.appVersion].join('|');

        if (this.registeredValue && this.stored(key) === fingerprint) {
            return true;
        }

        try {
            const response = await fetch(this.registerUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-Token': this.csrfTokenValue,
                },
                body: JSON.stringify({
                    installationId: data.installationId,
                    token: data.token,
                    environment: data.environment,
                    appVersion: data.appVersion,
                }),
            });

            if (!response.ok) {
                return false;
            }

            this.store(key, fingerprint);

            return true;
        } catch (error) {
            return false;
        }
    }

    show(state) {
        if (this.modeValue !== 'card') {
            return;
        }

        for (const name of ['undetermined', 'denied', 'granted', 'failed']) {
            const has = `has${name.charAt(0).toUpperCase()}${name.slice(1)}Target`;

            if (this[has]) {
                this[`${name}Target`].hidden = name !== state;
            }
        }

        this.element.hidden = false;
    }

    stored(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (error) {
            return null;
        }
    }

    store(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch (error) {
            // A private window or blocked storage: the next page registers again, which is harmless
        }
    }
}
