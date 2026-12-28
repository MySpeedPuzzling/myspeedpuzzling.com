/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an Android app that advertises `link-menu` (base.html.twig renders the
// element only for such a shell) - never for web visitors, never on iOS (WebKit asks the shell itself there)
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { visit } from '@hotwired/turbo';

const MAX_TITLE_LENGTH = 120;
const MAX_ACTIONS = 3;
const REPEAT_MS = 1500;

/*
 * The long-press link menu in the Android app (docs/features/mobile-apps/native-chrome.md "Link menu", bridge
 * component `link-menu`): a long press on a link makes the WebView fire `contextmenu` on it. When the link is a
 * navigation - `_native-app.scss` gives exactly those `--native-link-menu: 1` - the page keeps the event from the
 * WebView and asks the shell for its menu (`show` {url, title}); the shell checks the URL against the path
 * configuration (`link_menu: false`), shows its bottom sheet and shares or copies by itself. Its Open replies, and the
 * page clicks the link: the same Turbo visit a tap makes (a player's link, whose tap opens their card, is visited). Any
 * other long press is left alone - text selection, the picture's own menu.
 * A link may add its own actions (`data-native-link-menu-actions`, JSON [{title, url, icon}] - a puzzle row's "Add
 * solving" and "Stopwatch"): sent as `actions` with absolute URLs; the shell checks them again and routes a picked
 * one itself, as it routes any visit.
 */
export default class extends BridgeComponent {
    static component = 'link-menu';

    connect() {
        super.connect();
        this.onContextMenu = (event) => this._contextMenu(event);
        document.addEventListener('contextmenu', this.onContextMenu, true);
    }

    disconnect() {
        document.removeEventListener('contextmenu', this.onContextMenu, true);
        super.disconnect();
    }

    _contextMenu(event) {
        let link;

        try {
            link = this._menuLink(event.target);
        } catch (e) {
            return;
        }

        if (!link) {
            return;
        }

        event.preventDefault();

        // One menu per long press, should the event ever come twice for it (the shell also keeps one sheet at a time)
        const now = Date.now();
        if (this.lastLink === link && now - this.lastAt < REPEAT_MS) {
            return;
        }
        this.lastLink = link;
        this.lastAt = now;

        this.send('show', { url: link.href, title: this._title(link), actions: this._actions(link) }, (message) => {
            if (message?.data?.action === 'open' && link.isConnected) {
                this._open(link);
            }
        });
    }

    // The visit a tap makes - but a tap on a player or a puzzle opens a card (players_card_controller.js), and Open means the page
    _open(link) {
        if (link.closest('[data-player-card], [data-opens-puzzle-card]') !== null) {
            visit(link.href);
        } else {
            link.click();
        }
    }

    _menuLink(target) {
        const link = target instanceof Element ? target.closest('a[href]') : null;

        if (!link || !/^https?:$/.test(link.protocol)) {
            return null;
        }

        return getComputedStyle(link).getPropertyValue('--native-link-menu').trim() === '1' ? link : null;
    }

    // The link's own actions: titles and absolute URLs of the page's site, at most three - anything else is dropped
    _actions(link) {
        const raw = link.getAttribute('data-native-link-menu-actions');
        let parsed;

        try {
            parsed = raw ? JSON.parse(raw) : [];
        } catch (e) {
            return [];
        }

        if (!Array.isArray(parsed)) {
            return [];
        }

        const actions = [];

        for (const action of parsed) {
            if (actions.length === MAX_ACTIONS) {
                break;
            }

            if (!action || typeof action.title !== 'string' || action.title.trim() === '' || typeof action.url !== 'string') {
                continue;
            }

            let url;
            try {
                url = new URL(action.url, document.baseURI);
            } catch (e) {
                continue;
            }

            if (url.origin !== window.location.origin) {
                continue;
            }

            actions.push({ title: action.title.trim(), url: url.href, icon: typeof action.icon === 'string' ? action.icon : '' });
        }

        return actions;
    }

    // What the link says: its text, else its label or its picture's description - one line, trimmed
    _title(link) {
        const text = (link.innerText || link.getAttribute('aria-label') || link.getAttribute('title') || link.querySelector('img[alt]')?.alt || '')
            .replace(/\s+/g, ' ')
            .trim();

        return text.length > MAX_TITLE_LENGTH ? `${text.slice(0, MAX_TITLE_LENGTH - 1)}…` : text;
    }
}
