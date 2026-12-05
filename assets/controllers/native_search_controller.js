/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only on the apps' native search page (/native/{locale}/search, shells advertising
// `search`) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * Bridge component `search` (docs/features/site-search.md, contract in docs/features/mobile-apps/native-chrome.md): the
 * web part of the apps' native search screen. The shell owns the search field and the scan button; this page shows
 * the empty state and the results below them (site_search_controller.js on the same element).
 *
 * web → native  `connect` {placeholder, scanTitle, scanLocked, query} - once per page; the shell replies to it
 *               as often as it likes: {action: 'query', query} on every change of its field (the panel waits for a
 *               pause before it asks the server), {action: 'submit', query} for the keyboard's Search key,
 *               {action: 'scan'} for its scan button - the page opens its own scan control (members: the camera,
 *               anybody else: the members-only modal; the server decides, never the shell).
 *               A text typed before the page connected comes as the first reply.
 * web → native  `fill` {query} - a text the page chose (a recent search, a scanned code): the shell puts it into its
 *               field without replying it back.
 * A tapped result is an ordinary link: the path configuration opens it in the tab the search was started from and the
 * shell closes its search screen (Hotwire: a default-context visit from a modal).
 */
export default class extends BridgeComponent {
    static component = 'search';

    static values = {
        placeholder: String,
        scanTitle: String,
        scanLocked: Boolean,
    };

    connect() {
        super.connect();
        this.onFill = (event) => this.send('fill', { query: String(event.detail?.query ?? '') });
        this.element.addEventListener('site-search:fill', this.onFill);

        this.send('connect', {
            placeholder: this.placeholderValue,
            scanTitle: this.scanTitleValue,
            scanLocked: this.scanLockedValue,
            query: this.panel()?.query ?? '',
        }, (message) => this.received(message.data ?? {}));
    }

    disconnect() {
        this.element.removeEventListener('site-search:fill', this.onFill);
        super.disconnect();
    }

    received(data) {
        const panel = this.panel();
        if (!panel) {
            return;
        }
        switch (data.action) {
            case 'query':
                panel.setQuery(String(data.query ?? ''), { fromNative: true });
                break;
            case 'submit':
                panel.setQuery(String(data.query ?? panel.query), { fromNative: true });
                panel.remember(panel.query);
                break;
            case 'scan':
                panel.scan();
                break;
            default:
                break;
        }
    }

    panel() {
        return this.application.getControllerForElementAndIdentifier(this.element, 'site-search');
    }
}
