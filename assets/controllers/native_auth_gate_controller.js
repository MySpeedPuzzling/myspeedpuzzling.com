import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
/**
 * On the apps' guest pages that a signed-in player never sees (the sign-in gates of the Add and Profile tabs, the
 * guest welcome page - docs/features/mobile-apps/README.md). Each app tab keeps its own WebView, so after signing in
 * on one tab the other tabs still show their guest page. Whenever such a page becomes visible again, ask the server
 * whether it would still show it: a signed-in player gets a redirect there, and the tab replaces the page with a fresh
 * visit (one redirect to the real page).
 */
export default class extends Controller {
    connect() {
        this.check = this.check.bind(this);
        document.addEventListener('visibilitychange', this.check);
        window.addEventListener('focus', this.check);
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.check);
        window.removeEventListener('focus', this.check);
    }

    async check() {
        if (document.visibilityState !== 'visible' || this.checking) {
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
