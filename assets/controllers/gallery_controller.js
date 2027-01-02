import { Controller } from '@hotwired/stimulus';
import { focusComesBack } from '../viewer_focus.js';
import { ON_A_PHONE } from '../viewer_settings.js';
import { wordsAsTyped, wordsOfButtons } from '../viewer_words.js';
import { swipesAnew } from '../viewer_swipe.js';
import { readyToZoom } from '../viewer_zoom.js';

/**
 * lightGallery 2.7.2's fullscreen plugin listens on the document under a multi-line list of event names: its `on()`
 * splits it by single spaces (the newline and the indentation become "event names" of their own) and its `off()` in
 * destroy() matches none of them; the gallery's own destroy then empties the registry entries of its namespace while
 * taking them off `window` only. The listeners stayed on the document after every destroy(), holding the plugin, its
 * gallery and through the gallery's element the whole page that went - every puzzle page visited stayed in memory for the
 * document's life (in the apps one document per tab - left_page_release.js has the measurement).
 *
 * Collected before the gallery's destroy(): the document listeners filed under this gallery's namespace
 * (`….lg.global<id>`) and under blank "event names" (no event of that name ever fires - they only hold memory).
 * Returns a function that takes them off; run it once destroy() has finished.
 */
export function lightGalleryLeftovers($LG, lgId, doc = document) {
    if (typeof $LG !== 'function' || lgId === undefined || lgId === null) {
        return () => {};
    }

    const registry = $LG(doc).constructor?.eventListeners;
    if (!registry || typeof registry !== 'object') {
        return () => {};
    }

    const namespace = 'global' + lgId;
    const found = [];
    const blank = [];

    for (const name of Object.keys(registry)) {
        if (!Array.isArray(registry[name])) {
            continue;
        }

        const parts = name.split('.');
        if (name.trim() === '') {
            blank.push(name);
        } else if (parts.includes('lg') && parts.includes(namespace)) {
            registry[name].forEach((listener) => found.push([parts[0], listener]));
        }
    }

    return () => {
        found.forEach(([type, listener]) => doc.removeEventListener(type, listener));
        blank.forEach((name) => {
            (registry[name] || []).forEach((listener) => doc.removeEventListener(name, listener));
            registry[name] = [];
        });
    };
}

export default class extends Controller {
    // The buttons' words, in the page's language (base.html.twig)
    static values = { texts: { type: Object, default: {} } };

    connect() {
        this.galleries = [];
        this.containers = [];
        this.onBeforeCache = () => this.destroy();
        // Answered (preventDefault) so the overlay component knows the viewer heard Back
        this.onCloseRequest = (event) => { event.preventDefault(); this.close(); };
        document.addEventListener('turbo:before-cache', this.onBeforeCache);
        this.building = this.build();
    }

    disconnect() {
        document.removeEventListener('turbo:before-cache', this.onBeforeCache);
        this.destroy();
    }

    async build() {
        const elements = [...document.querySelectorAll('.gallery')];

        if (elements.length === 0) {
            return;
        }

        const [
            { default: lightGallery },
            { default: lgFullscreen },
            { default: lgZoom },
        ] = await Promise.all([
            import('lightgallery'),
            import('lightgallery/plugins/fullscreen'),
            import('lightgallery/plugins/zoom'),
            import('lightgallery/css/lightgallery-bundle.min.css'),
        ]);

        // The page went while the viewer's code loaded: nothing to build for it
        if (!this.element.isConnected) {
            return;
        }

        for (const element of elements) {
            if (!element.isConnected) {
                continue;
            }

            const gallery = lightGallery(element, {
                selector: '.gallery-item',
                plugins: [lgZoom, lgFullscreen],
                licenseKey: 'D4194FDD-48924833-A54AECA3-D6F8E646',
                download: false,
                autoplayVideoOnSlide: true,
                zoomFromOrigin: false,
                mobileSettings: ON_A_PHONE,
                // A picture that does not come says what it always did here
                strings: wordsOfButtons({ failed: 'Oops... Failed to load content...', ...this.textsValue }),
            });
            wordsAsTyped(gallery);
            readyToZoom(gallery);
            swipesAnew(gallery);
            focusComesBack(gallery, element, () => gallery.items);
            this.galleries.push(gallery);

            const container = document.getElementById('lg-container-' + gallery.lgId);
            if (container) {
                container.addEventListener('msp:close-viewer', this.onCloseRequest);
                this.containers.push(container);
            }
        }
    }

    close() {
        this.galleries.forEach((gallery) => {
            if (gallery.lgOpened) {
                gallery.closeGallery();
            }
        });
    }

    destroy() {
        this.containers.forEach((container) => container.removeEventListener('msp:close-viewer', this.onCloseRequest));
        this.containers = [];

        // lightGallery's destroy() closes an open viewer first - its lock on <html> goes at once
        this.galleries.forEach((gallery) => {
            try {
                const $LG = (gallery.plugins || []).find((plugin) => plugin && typeof plugin.$LG === 'function')?.$LG;
                const release = lightGalleryLeftovers($LG, gallery.lgId);
                // destroy() answers how long its closing takes; the plugins are destroyed after it
                const closing = gallery.destroy();
                window.setTimeout(() => {
                    try {
                        release();
                    } catch {
                        // the page is going anyway
                    }
                }, (Number(closing) || 0) + 50);
            } catch {
                // the page is going anyway
            }
        });
        this.galleries = [];
    }
}
