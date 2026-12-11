/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an Android app that advertises `image-menu` (base.html.twig renders the
// element only for such a shell) - never for web visitors, never on iOS (WebKit shows its own Copy / Save / Share)
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { sitePathOf } from '../native_bridge.js';

const MAX_TITLE_LENGTH = 120;
const REPEAT_MS = 1500;

/*
 * The long-press image menu in the Android app (docs/features/mobile-apps/native-chrome.md "Image menu", bridge
 * component `image-menu`): Android's WebView shows nothing on a long press of a picture, where a browser offers to copy,
 * save or share it - a tester copies her result card into her own notes that way (2026-12-11). A long press makes the
 * WebView fire `contextmenu` on the picture; when it is a picture of this site outside a link (a link's long press is
 * the link menu's), the page keeps the event from the WebView and asks the shell for its menu (`show` {imageUrl, title}):
 * Share image, Save image, Copy image - the shell downloads it from the path itself, as `share` does.
 * `data-native-image-menu="off"` on a picture or around it opts out.
 */
export default class extends BridgeComponent {
    static component = 'image-menu';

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
        let picture;

        try {
            picture = this._menuPicture(event.target);
        } catch (e) {
            return;
        }

        if (!picture) {
            return;
        }

        event.preventDefault();

        // One menu per long press, should the event ever come twice for it (the shell also keeps one sheet at a time)
        const now = Date.now();
        if (this.lastPicture === picture && now - this.lastAt < REPEAT_MS) {
            return;
        }
        this.lastPicture = picture;
        this.lastAt = now;

        this.send('show', { imageUrl: this._path(picture), title: this._title(picture) });
    }

    // A loaded picture of this site, outside a link and outside anything that opted out
    _menuPicture(target) {
        if (!(target instanceof HTMLImageElement) || target.closest('a[href], [data-native-image-menu="off"]')) {
            return null;
        }

        if (!target.complete || target.naturalWidth === 0) {
            return null;
        }

        return this._path(target) ? target : null;
    }

    // The picture's path on this site (the shell downloads only from there), else nothing
    _path(picture) {
        const source = picture.currentSrc || picture.src;
        const path = sitePathOf(source);

        return typeof path === 'string' && path.startsWith('/') && !path.startsWith('//') ? path : null;
    }

    // What the picture is: its description, else the page's title - one line, trimmed
    _title(picture) {
        const text = (picture.alt || document.title || '').replace(/\s+/g, ' ').trim();

        return text.length > MAX_TITLE_LENGTH ? `${text.slice(0, MAX_TITLE_LENGTH - 1)}…` : text;
    }
}
