/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `app-language` (base.html.twig renders the element only
// for such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * Tells the shell the language chosen in the app's menu (docs/features/mobile-apps/native-chrome.md "Choosing the
 * language", bridge component `app-language`): the tab labels, the native screens, the quick actions and the home-screen
 * widgets follow it, not the phone's. '' = never chosen, the shell follows the phone.
 */
export default class extends BridgeComponent {
    static component = 'app-language';

    static values = { language: String };

    connect() {
        super.connect();
        // The menu's own page says it the moment the choice is saved: the page under it may be one that is never reloaded
        this.onChosen = (event) => {
            const chosen = event.detail?.formSubmission?.submitter?.getAttribute('lang');
            if (event.target.matches?.('form[data-msp-language]') && event.detail.success && chosen) {
                this.report(chosen);
            }
        };
        document.addEventListener('turbo:submit-end', this.onChosen);
        this.connected = true;
        this.reportPage();
    }

    disconnect() {
        this.connected = false;
        document.removeEventListener('turbo:submit-end', this.onChosen);
        super.disconnect();
    }

    // A page refreshed in place (morph) keeps this element and only changes its value
    languageValueChanged() {
        if (this.connected) {
            this.reportPage();
        }
    }

    reportPage() {
        // A copy, not the server's answer (a Turbo preview, a page restored on Back): it may be older than the choice
        if (document.documentElement.hasAttribute('data-turbo-preview') || document.body?.hasAttribute('data-msp-snapshot')) {
            return;
        }

        this.report(this.languageValue);
    }

    report(language) {
        this.send('connect', { language: language || null });
    }
}
