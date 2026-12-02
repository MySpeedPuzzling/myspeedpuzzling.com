import { Controller } from '@hotwired/stimulus';
import { hasNativeBridgeComponent } from '../native_bridge.js';

/* stimulusFetch: 'lazy' */
/**
 * On the apps' guest pages that a signed-in player never sees (the sign-in gates of the Add and Profile tabs, the
 * guest welcome page - docs/features/mobile-apps/README.md). Each app tab keeps its own WebView, so after signing in
 * on one tab the other tabs still show their guest page. When another tab reports a sign-in (the `msp-native-auth`
 * localStorage key, written by assets/app.js from the page's `msp-native-auth` meta - a `storage` event reaches every
 * other WebView of the app) or the page becomes visible again, ask the server whether it would still show it: a
 * signed-in player gets a redirect there, and the tab replaces the page with a fresh visit (one redirect to the real
 * page). Android keeps a hidden tab "visible", so the storage event is what works there.
 */
export default class extends Controller {
    connect() {
        // A shell with `auth-state` starts this tab over by itself (native_auth_state_controller.js)
        if (hasNativeBridgeComponent('auth-state')) {
            return;
        }

        this.check = this.check.bind(this);
        this.signedInElsewhere = this.signedInElsewhere.bind(this);
        document.addEventListener('visibilitychange', this.check);
        window.addEventListener('storage', this.signedInElsewhere);
    }

    disconnect() {
        if (!this.check) {
            return;
        }

        document.removeEventListener('visibilitychange', this.check);
        window.removeEventListener('storage', this.signedInElsewhere);
    }

    signedInElsewhere(event) {
        if (event.key === 'msp-native-auth' && event.newValue === 'in') {
            this.check(true);
        }
    }

    async check(force = false) {
        if ((force !== true && document.visibilityState !== 'visible') || this.checking) {
            return;
        }

        this.checking = true;

        try {
            const response = await fetch(window.location.href, {
                redirect: 'manual',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'text/html' },
            });

            if (response.type === 'opaqueredirect' && window.Turbo) {
                window.Turbo.visit(window.location.href, { action: 'replace' });
            }
        } catch {
            // Offline or the server is away: the page stays as it is
        } finally {
            this.checking = false;
        }
    }
}
