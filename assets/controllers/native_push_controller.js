/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only on pages of an app that advertises `push` - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { Modal } from 'bootstrap';
import { ASK_SNOOZE_KEY, OFFER_DISMISSED_KEY, askAllowed, offerAllowed } from '../push_soft_ask.js';
import { disposeBootstrapInstance } from '../left_page_release.js';

// The page's one `status` exchange with the shell (both shells answer by event name - two `status` messages in flight
// would cross their replies). Shared by every instance of this controller (one module): a second asker on the same
// page joins the exchange in flight or reuses its answer. Keyed by the page's <body> - Turbo renders a new one per
// visit, so nothing leaks into the next page (and an exchange the old page never got an answer to is not waited for).
let statusExchange = null; // {page, data: null|object, waiting: [callback]}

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
 * Four modes: `card` (the one-time "Get notified on this device" offer on the notifications page: shown only while the
 * permission is `undetermined` and this installation never said "Not now"; granted or denied shows nothing, "failed" only
 * right after its own "Turn on"), `settings` (the state row of Settings → Notifications and, until the player has a phone, of
 * its topics: Allowed / Off in device settings / Turn on; asks `status` again when the page is shown again - back from the
 * phone's settings), `sync`
 * (the layout of every page of a signed-in player: keeps a rotated token fresh, shows nothing) and `ask` (the soft ask,
 * push/_soft_ask.html.twig: a sheet at a meaningful moment - after a chat message was sent, in a conversation with the
 * other side's messages, after a saved time - only while the OS permission is `undetermined`, at most once per 30 days
 * after a "Not now"; it also does the sync's job, because the shells answer `status` by event name - two senders on one
 * page would cross their replies).
 */
export default class extends BridgeComponent {
    static component = 'push';

    static values = {
        mode: { type: String, default: 'card' },
        registerUrl: String,
        csrfToken: String,
        playerId: String,
        // The server knows this installation as the player's phone (PushTwigExtension) - else it registers whatever
        // this page remembers: a sign-out, a dead token or another player on the phone removed the row
        registered: Boolean,
        // `settings` mode on a topic's page: it has no switches of the phone yet, they come with the registered phone
        refetch: Boolean,
        // `ask` mode: `load` shows the sheet as soon as the shell says `undetermined`; `chat-send` after the next
        // successful submit of a form marked data-push-ask-after-submit (the conversation's composer)
        trigger: { type: String, default: 'load' },
        // `ask` mode: how long the page settles first (the saved-time recap plays its XP celebration)
        delay: { type: Number, default: 600 },
        // `ask` mode, the saved-time moment: an "Allow" there also switches on pushes of followed puzzlers' times
        followedUrl: String,
    };

    static targets = ['undetermined', 'denied', 'granted', 'failed', 'sheet', 'undeterminedValue', 'deniedValue', 'grantedValue', 'way'];

    connect() {
        super.connect();
        this.busy = false;

        // The user agent advertises the component even where the bridge is not attached (an untrusted origin):
        // then no reply would ever come - the card stays hidden instead of offering a dead button
        if (!this.enabled) {
            return;
        }

        // One conversation with the shell per page: where the card or a soft ask is, the layout's silent sync stands down
        if (this.modeValue === 'sync' && document.querySelector('[data-controller~="native-push"]:not([data-native-push-mode-value="sync"])')) {
            return;
        }

        if (this.modeValue === 'ask') {
            this.armed = false;
            this.closeNow = this.closeNow.bind(this);
            document.addEventListener('turbo:before-cache', this.closeNow);
        }

        // The copy kept for Back has the card as it stood (without the failed line): the list under it is drawn in its place
        // at once, the shell's fresh answer comes later
        if (this.modeValue === 'card') {
            this.hideForCache = () => {
                if (this.hasFailedTarget) {
                    this.failedTarget.hidden = true;
                }
            };
            document.addEventListener('turbo:before-cache', this.hideForCache);
        }

        // Back from the phone's settings (or the app brought to the front): the permission may have changed there
        if (this.modeValue === 'settings') {
            this.refresh = this.refresh.bind(this);
            document.addEventListener('visibilitychange', this.refresh);
            document.addEventListener('msp:shown-again', this.refresh);
        }

        this.askStatus((data, ownExchange) => {
            // A soft ask added later (a stream after the first message) reuses the layout sync's answer: the sync already
            // registered a granted phone - the ask only decides whether to offer itself
            if (ownExchange || this.modeValue !== 'ask') {
                this.handle(data);
            } else {
                this.offerIfUndetermined(data);
            }
        });
    }

    askStatus(callback) {
        const page = document.body;

        if (statusExchange !== null && statusExchange.page === page) {
            if (statusExchange.data !== null) {
                callback(statusExchange.data, false);
            } else {
                statusExchange.waiting.push((data) => callback(data, false));
            }

            return;
        }

        const exchange = { page, data: null, waiting: [] };
        statusExchange = exchange;

        this.send('status', {}, (message) => {
            exchange.data = message.data || {};
            callback(exchange.data, true);
            exchange.waiting.splice(0).forEach((waiting) => waiting(exchange.data));
        });
    }

    // `settings` mode: a fresh `status` - only while nothing else is in flight on this page (the shells answer by event
    // name, two exchanges would cross their replies)
    refresh() {
        if (document.visibilityState !== 'visible' || this.busy || this.refreshing || !this.enabled) {
            return;
        }

        if (statusExchange !== null && statusExchange.page === document.body && statusExchange.data === null) {
            return;
        }

        this.refreshing = true;
        const exchange = { page: document.body, data: null, waiting: [] };
        statusExchange = exchange;

        this.send('status', {}, (message) => {
            this.refreshing = false;
            exchange.data = message.data || {};
            this.handle(exchange.data);
        });
    }

    // `card` mode: "Not now" - hidden for good on this installation (the offer stays on Notification settings), and the
    // soft ask waits its 30 days too: a fresh "no" is never followed by a sheet
    dismiss(event) {
        event.preventDefault();
        this.store(OFFER_DISMISSED_KEY, String(Date.now()));
        this.store(ASK_SNOOZE_KEY, String(Date.now()));
        this.element.hidden = true;
    }

    disconnect() {
        if (this.modeValue === 'card' && this.hideForCache) {
            document.removeEventListener('turbo:before-cache', this.hideForCache);
        }

        if (this.modeValue === 'settings' && this.refresh) {
            document.removeEventListener('visibilitychange', this.refresh);
            document.removeEventListener('msp:shown-again', this.refresh);
        }

        if (this.modeValue === 'ask') {
            document.removeEventListener('turbo:before-cache', this.closeNow);
            clearTimeout(this.offerTimer);
        }

        super.disconnect();
    }

    enable(event) {
        event.preventDefault();

        if (this.busy || !this.enabled) {
            return;
        }

        this.busy = true;
        this.send('request', {}, (message) => {
            this.busy = false;
            this.constructor.remember(message.data || {});
            this.handle(message.data || {}, true);
        });
    }

    openSettings(event) {
        event.preventDefault();

        if (this.enabled) {
            this.send('settings', {});
        }
    }

    static permissionOf(data) {
        return ['granted', 'denied', 'undetermined'].includes(data.permission) ? data.permission : 'undetermined';
    }

    // A `request` answer is the newest word on the permission - a later asker on this page must not reuse the old one
    static remember(data) {
        if (statusExchange !== null && statusExchange.page === document.body && statusExchange.data !== null) {
            statusExchange.data = data;
        }
    }

    // `requested`: the answer to this page's own "Turn on" - only then may a failure show
    async handle(data, requested = false) {
        const permission = this.constructor.permissionOf(data);

        if (permission === 'granted' && typeof data.token === 'string' && data.token !== '') {
            const registered = await this.register(data);

            if (registered && this.refetchValue) {
                window.Turbo.visit(window.location.href, { action: 'replace' });

                return;
            }

            this.show(registered ? 'granted' : (requested ? 'failed' : 'granted'), requested);

            return;
        }

        this.show(permission, requested);
        this.offerIfUndetermined(data);
    }

    // Granted or denied is never asked again - only the OS knows, so it is never stored here
    offerIfUndetermined(data) {
        if (this.modeValue !== 'ask' || this.constructor.permissionOf(data) !== 'undetermined' || !this.askAllowed()) {
            return;
        }

        if (this.triggerValue === 'load') {
            this.offer();
        } else {
            this.armed = true;
        }
    }

    // `ask` mode: turbo:submit-end@document - the chat message was sent (2xx), now is the moment
    sent(event) {
        if (!this.armed || event.detail?.success !== true || !event.target?.matches?.('[data-push-ask-after-submit]')) {
            return;
        }

        this.armed = false;
        this.offer();
    }

    offer(attempt = 0) {
        clearTimeout(this.offerTimer);

        if (!this.hasSheetTarget || !this.askAllowed()) {
            return;
        }

        // A moment after the page or the sent message settled - and never over another modal (the start-conversation
        // modal closes as this arrives): wait until it is gone
        this.offerTimer = setTimeout(() => {
            const other = document.querySelector('.modal.show, .modal-backdrop');

            if (other !== null && attempt < 20) {
                this.offer(attempt + 1);

                return;
            }

            if (other !== null) {
                return;
            }

            // Every way out of the sheet - "Not now", the backdrop, a swipe, leaving the page - counts as "Not now":
            // stamped when shown. "Allow" ends the question for good (the OS permission is no longer undetermined).
            this.store(ASK_SNOOZE_KEY, String(Date.now()));
            Modal.getOrCreateInstance(this.sheetTarget).show();
        }, attempt === 0 ? this.delayValue : 300);
    }

    allow(event) {
        event.preventDefault();

        if (this.busy || !this.enabled) {
            return;
        }

        this.busy = true;
        Modal.getInstance(this.sheetTarget)?.hide();

        this.send('request', {}, async (message) => {
            const data = message.data || {};
            this.constructor.remember(data);
            await this.handle(data);
            this.busy = false;

            if (data.permission === 'granted' && this.followedUrlValue !== '') {
                this.post(this.followedUrlValue, {});
            }
        });
    }

    notNow(event) {
        event.preventDefault();
        Modal.getInstance(this.sheetTarget)?.hide();
    }

    askAllowed() {
        return askAllowed(this.stored(ASK_SNOOZE_KEY), Date.now());
    }

    // Turbo caches the page as it leaves: never with the sheet open (Back would show it again)
    closeNow() {
        // Only when this sheet is the one showing - never another modal's backdrop or body state
        if (!this.hasSheetTarget || (Modal.getInstance(this.sheetTarget) === null && !this.sheetTarget.classList.contains('show'))) {
            return;
        }

        disposeBootstrapInstance(Modal.getInstance(this.sheetTarget));
        this.sheetTarget.classList.remove('show');
        this.sheetTarget.style.display = 'none';
        document.querySelectorAll('.modal-backdrop').forEach((backdrop) => backdrop.remove());
        document.body.classList.remove('modal-open');
        document.body.style.removeProperty('overflow');
        document.body.style.removeProperty('padding-right');
    }

    async register(data) {
        const key = `msp-push-registered:${this.playerIdValue}`;
        const fingerprint = [data.installationId, data.token, data.environment, data.appVersion].join('|');

        if (this.registeredValue && this.stored(key) === fingerprint) {
            return true;
        }

        const registered = await this.post(this.registerUrlValue, {
            installationId: data.installationId,
            token: data.token,
            environment: data.environment,
            appVersion: data.appVersion,
        });

        if (registered) {
            this.store(key, fingerprint);
        }

        return registered;
    }

    async post(url, body) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-Token': this.csrfTokenValue,
                },
                body: JSON.stringify(body),
            });

            return response.ok;
        } catch (error) {
            return false;
        }
    }

    show(state, requested) {
        if (this.modeValue === 'card') {
            this.showCard(state, requested);
        } else if (this.modeValue === 'settings') {
            this.showSettings(state);
        }
    }

    // The offer: only while undetermined and not dismissed here, or right after its own "Turn on" failed. Granted, denied,
    // or a "Not now" earlier: nothing - the state lives on Notification settings. The shell can answer seconds late: once
    // the reader is further down, the card neither comes nor goes above the line they read, the next visit decides again
    showCard(state, requested) {
        const offered = state === 'failed' || (state === 'undetermined' && offerAllowed(this.stored(OFFER_DISMISSED_KEY)));

        if (!requested && window.scrollY > 0) {
            return;
        }

        if (this.hasFailedTarget) {
            this.failedTarget.hidden = state !== 'failed';
        }

        this.element.hidden = !offered;
    }

    // The state row: its help line and its trailing control per state. Below it "Phone" joins the ways of each topic once
    // the player's first phone is allowed (the server prints it by itself while it knows one)
    showSettings(state) {
        const shown = state === 'failed' ? 'undetermined' : state;

        for (const name of ['undetermined', 'denied', 'granted']) {
            const help = `has${name.charAt(0).toUpperCase()}${name.slice(1)}Target`;
            const value = `has${name.charAt(0).toUpperCase()}${name.slice(1)}ValueTarget`;

            if (this[help]) {
                this[`${name}Target`].hidden = name !== shown || state === 'failed';
            }

            if (this[value]) {
                this[`${name}ValueTarget`].hidden = name !== shown;
            }
        }

        if (this.hasFailedTarget) {
            this.failedTarget.hidden = state !== 'failed';
        }

        this.element.classList.remove('is-pending');
        this.wayTargets.forEach((way) => {
            way.hidden = state !== 'granted';
        });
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
