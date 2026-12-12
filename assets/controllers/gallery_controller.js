import { Controller } from '@hotwired/stimulus';

/*
 * The page's own picture galleries (`.gallery` with `.gallery-item` links - the puzzle's picture on its page, a
 * listing's photos): one lightGallery each, built when the page connects (the controller sits on <body>).
 *
 * A viewer still open when the page goes is closed with it (disconnect, and before Turbo keeps a copy): its lock on
 * <html> (`lg-on`) would otherwise stay on the next page of the same WebView, which then never scrolled (viewer_lock.js).
 * Android's system Back closes an open viewer first: the `overlay` bridge component (native_overlay_controller.js) asks
 * the viewer's container with `msp:close-viewer`, as for the result photos' viewer (photo_viewer_controller.js).
 */
export default class extends Controller {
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
            });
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
                gallery.destroy();
            } catch {
                // the page is going anyway
            }
        });
        this.galleries = [];
    }
}
