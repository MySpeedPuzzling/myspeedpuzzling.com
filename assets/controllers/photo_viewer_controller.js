import { Controller } from '@hotwired/stimulus';
import { moreIcon } from '../more_icon.js';
import { wordsAsTyped } from '../viewer_words.js';
import { swipesAnew } from '../viewer_swipe.js';
import { readyToZoom } from '../viewer_zoom.js';
import { ownIconHtml } from '../own_icon.js';

/*
 * The photo viewer of a result's photos (docs/features/result-photos.md §1 "Viewer", templates/result_photos/_viewer.html.twig):
 * the site's lightGallery (zoom), one instance per element - the body-level `gallery` controller finds only what the
 * page had when it loaded, never a modal's content or a Live Component's re-render.
 *
 * - its links (`item` targets) open the large stripped rendition without the script;
 * - a menu ("⋯" on iOS and the web, "⋮" on Android) with "Open the result", "Report photo" and - for the viewer's own
 *   finishes - "Add to gallery" (no Share). Report names the photo by its place (`?photo=2`),
 *   the server reads which photo that is;
 * - per item (docs/features/galleries.md §6.5): an item target's own `data-result-url` / `data-report-url` /
 *   `data-add-url` win over the element's values - a page mixing results and uploads (an event's photos) gives each
 *   photo its own; an item's own report URL is used as it is (it names its photo already), an empty one hides the entry
 *   for that photo;
 * - an item's `data-caption` stands under its photo;
 * - iOS app: swipe down or the round × closes it; Android app: system Back closes it first (the `overlay` bridge
 *   component, native_overlay_controller.js, sees `html.lg-on` and sends `msp:close-viewer` to the open viewer);
 * - over the result detail's Bootstrap modal it stands above it and borrows the focus (the modal's focus trap is paused
 *   while it is open); Esc closes the viewer only, wherever the focus is (`escape()`, a capturing listener while open).
 */
export default class extends Controller {
    static targets = ['item'];

    static values = {
        resultUrl: { type: String, default: '' },
        reportUrl: { type: String, default: '' },
        addUrl: { type: String, default: '' },
        addLabel: { type: String, default: '' },
        platform: { type: String, default: 'web' },
        texts: { type: Object, default: {} },
    };

    connect() {
        this.gallery = null;
        this.builtFor = null;
        this.loading = null;
        this.onBeforeCache = () => this.destroy();
        // Answered (preventDefault) so the overlay component knows the viewer heard Back (native_overlay_controller.js)
        this.onCloseRequest = (event) => { event.preventDefault(); this.close(); };
        this.onEscape = (event) => this.escape(event);
        // lightGallery's events on this element - bound here, not in build(): a gallery built again adds none twice
        this.onOpening = () => this.opening();
        this.onClosed = () => this.closed();
        this.onSlide = () => this.hideMenu();
        this.onSlid = () => this.syncMenu();
        document.addEventListener('turbo:before-cache', this.onBeforeCache);
        this.element.addEventListener('lgBeforeOpen', this.onOpening);
        this.element.addEventListener('lgAfterClose', this.onClosed);
        this.element.addEventListener('lgBeforeSlide', this.onSlide);
        this.element.addEventListener('lgAfterSlide', this.onSlid);
        this.element.addEventListener('lgAfterOpen', this.onSlid);
    }

    disconnect() {
        document.removeEventListener('turbo:before-cache', this.onBeforeCache);
        this.element.removeEventListener('lgBeforeOpen', this.onOpening);
        this.element.removeEventListener('lgAfterClose', this.onClosed);
        this.element.removeEventListener('lgBeforeSlide', this.onSlide);
        this.element.removeEventListener('lgAfterSlide', this.onSlid);
        this.element.removeEventListener('lgAfterOpen', this.onSlid);
        this.destroy();
    }

    open(event) {
        // Read now: once the event is dispatched its currentTarget is gone, and the fallback below runs later
        const link = event.currentTarget;
        const index = this.itemTargets.indexOf(link);

        // Modified clicks keep the link (a new tab with the picture)
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button > 0) {
            return;
        }

        event.preventDefault();
        event.stopPropagation(); // the profile row opens the result detail on a click anywhere else

        this.ensureGallery()
            .then((gallery) => gallery.openGallery(Math.max(0, index)))
            .catch(() => {
                // Without the viewer (its chunk gone after a deploy, offline) the picture itself opens
                window.location.href = link.href;
            });
    }

    close() {
        if (this.gallery && this.gallery.lgOpened) {
            this.gallery.closeGallery();
        }
    }

    ensureGallery() {
        // A Live Component re-render (the profile's results sorted or filtered) morphs this element in place: other
        // photos, another result - a gallery built for what it showed before is built again
        if (this.gallery && this.builtFor !== this.contentKey()) {
            this.destroy();
        }

        if (this.gallery) {
            return Promise.resolve(this.gallery);
        }

        if (this.loading === null) {
            this.loading = Promise.all([
                import('lightgallery'),
                import('lightgallery/plugins/zoom'),
                import('lightgallery/css/lightgallery-bundle.min.css'),
            ]).then(([{ default: lightGallery }, { default: lgZoom }]) => {
                this.builtFor = this.contentKey();
                this.gallery = this.build(lightGallery, lgZoom);

                return this.gallery;
            }).finally(() => {
                this.loading = null;
            });
        }

        return this.loading;
    }

    contentKey() {
        return JSON.stringify([
            this.itemTargets.map((item) => [item.href, item.dataset.resultUrl, item.dataset.reportUrl, item.dataset.addUrl]),
            this.resultUrlValue,
            this.reportUrlValue,
            this.addUrlValue,
        ]);
    }

    build(lightGallery, lgZoom) {
        const texts = this.textsValue;
        const gallery = lightGallery(this.element, {
            dynamic: true,
            dynamicEl: this.itemTargets.map((item) => ({
                src: item.href,
                thumb: item.dataset.thumb || item.href,
                alt: item.dataset.alt || '',
                subHtml: item.dataset.caption || '',
            })),
            plugins: [lgZoom],
            licenseKey: 'D4194FDD-48924833-A54AECA3-D6F8E646',
            addClass: 'msp-photo-viewer msp-photo-viewer-' + this.platformValue,
            download: false,
            counter: this.itemTargets.length > 1,
            // Swipe down closes (iOS), the × is there on phones too - the iOS app draws it round
            swipeToClose: true,
            closeOnTap: true,
            mobileSettings: { controls: false, showCloseIcon: true, download: false },
            strings: {
                closeGallery: texts.close || 'Close',
                previousSlide: texts.previous || 'Previous',
                nextSlide: texts.next || 'Next',
                download: '',
                playVideo: '',
                mediaLoadingFailed: texts.failed || '',
                toggleMaximize: '',
            },
        });

        wordsAsTyped(gallery);
        readyToZoom(gallery);
        swipesAnew(gallery);
        this.addMenu(gallery);

        return gallery;
    }

    addMenu(gallery) {
        const toolbar = document.getElementById('lg-toolbar-' + gallery.lgId);
        const container = document.getElementById('lg-container-' + gallery.lgId);
        const texts = this.textsValue;

        if (!toolbar || !container) {
            return;
        }

        this.viewerContainer = container;
        container.addEventListener('msp:close-viewer', this.onCloseRequest);

        const offers = (kind) => this[kind + 'UrlValue'] !== '' || this.itemTargets.some((item) => (item.dataset[kind + 'Url'] ?? '') !== '');

        if (!offers('result') && !offers('report') && !offers('add')) {
            return;
        }

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'lg-icon msp-photo-viewer-more';
        button.setAttribute('aria-label', texts.more || '');
        button.setAttribute('aria-haspopup', 'menu');
        button.setAttribute('aria-expanded', 'false');
        button.innerHTML = '<i class="bi ' + moreIcon() + '" aria-hidden="true"></i>';

        const menu = document.createElement('div');
        menu.className = 'msp-photo-viewer-menu';
        menu.setAttribute('role', 'menu');
        menu.hidden = true;

        if (offers('result')) {
            menu.append(this.menuLink('result', 'bi-box-arrow-up-right', texts.open_result || '', () => this.currentUrl('result')));
        }

        if (offers('add')) {
            menu.append(this.menuLink('add', 'plus', this.addLabelValue || texts.add || '', () => this.currentUrl('add')));
        }

        if (offers('report')) {
            menu.append(this.menuLink('report', 'bi-flag', texts.report || '', () => this.reportUrl()));
        }

        button.addEventListener('click', (event) => {
            event.stopPropagation();
            menu.hidden ? this.showMenu() : this.hideMenu();
        });

        // A tap anywhere else in the viewer closes the menu, not the viewer
        container.addEventListener('click', (event) => {
            if (!menu.hidden && !menu.contains(event.target) && event.target !== button) {
                event.stopPropagation();
                this.hideMenu();
            }
        }, true);

        // lightGallery closes on Esc from the window: an open menu closes first
        container.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !menu.hidden) {
                event.stopPropagation();
                this.hideMenu();
                button.focus();
            }
        }, true);

        toolbar.prepend(button);
        toolbar.append(menu);
        this.menuButton = button;
        this.menu = menu;
        this.syncMenu();
    }

    menuLink(kind, icon, label, hrefOf) {
        const link = document.createElement('a');
        link.className = 'msp-photo-viewer-menu-item';
        link.setAttribute('role', 'menuitem');
        link.dataset.menu = kind;
        link.href = hrefOf() || '#';
        link.rel = 'nofollow';
        // The result and the report open in the shared modal, like everywhere else
        link.dataset.turboFrame = 'modal-frame';
        link.innerHTML = icon.startsWith('bi-') ? '<i class="bi ' + icon + ' me-2" aria-hidden="true"></i>' : ownIconHtml(icon, 'me-2');
        link.append(document.createTextNode(label));
        link.addEventListener('click', () => {
            link.href = hrefOf();
            this.hideMenu();
            // The link goes on to Turbo; the viewer gets out of its way
            this.close();
        });

        return link;
    }

    // The photo shown now: its own URL of this kind, else the element's (an item's empty one = none for it)
    currentUrl(kind) {
        const item = this.itemTargets[this.gallery ? this.gallery.index : 0];
        const own = item ? item.dataset[kind + 'Url'] : undefined;

        return own !== undefined ? own : this[kind + 'UrlValue'];
    }

    reportUrl() {
        const item = this.itemTargets[this.gallery ? this.gallery.index : 0];

        // An item's own report URL names its photo already
        if (item && item.dataset.reportUrl !== undefined) {
            return item.dataset.reportUrl;
        }

        if (this.reportUrlValue === '') {
            return '';
        }

        const url = new URL(this.reportUrlValue, window.location.href);
        url.searchParams.set('photo', String((this.gallery ? this.gallery.index : 0) + 1));

        return url.pathname + url.search;
    }

    // Each entry for the photo shown now: its URL, or hidden when it has none
    syncMenu() {
        if (!this.menu) {
            return;
        }

        let any = false;

        this.menu.querySelectorAll('[data-menu]').forEach((link) => {
            const kind = link.dataset.menu;
            const url = kind === 'report' ? this.reportUrl() : this.currentUrl(kind);
            link.hidden = url === '';
            link.href = url === '' ? '#' : url;
            any = any || url !== '';
        });

        // Nothing to offer for this photo: no "⋯" either
        this.menuButton.hidden = !any;
    }

    showMenu() {
        if (!this.menu) {
            return;
        }

        this.syncMenu();
        this.menu.hidden = false;
        this.menuButton.setAttribute('aria-expanded', 'true');
        this.menu.querySelector('a:not([hidden])')?.focus();
    }

    hideMenu() {
        if (!this.menu) {
            return;
        }

        this.menu.hidden = true;
        this.menuButton.setAttribute('aria-expanded', 'false');
    }

    // Esc while the focus is still on the page under the viewer (the result detail's modal above all): the viewer
    // closes, nothing else - Bootstrap's modal would close on the same key, and lightGallery listens on the window only
    escape(event) {
        if (event.key !== 'Escape' || !this.gallery || !this.gallery.lgOpened) {
            return;
        }

        if (this.viewerContainer && this.viewerContainer.contains(event.target)) {
            return; // the viewer's own handlers (the menu first, then lightGallery)
        }

        event.preventDefault();
        event.stopPropagation();

        if (this.menu && !this.menu.hidden) {
            this.hideMenu();
        } else {
            this.close();
        }
    }

    // The result detail's Bootstrap modal keeps the focus inside itself: paused while the viewer is open
    opening() {
        const modal = this.element.closest('.modal.show');
        this.pausedFocusTrap = null;
        document.addEventListener('keydown', this.onEscape, true);

        if (modal) {
            import('bootstrap').then((bootstrap) => {
                const trap = bootstrap.Modal.getInstance(modal)?._focustrap;

                if (trap && this.gallery && this.gallery.lgOpened) {
                    trap.deactivate();
                    this.pausedFocusTrap = trap;
                }
            }).catch(() => {});
        }
    }

    closed() {
        document.removeEventListener('keydown', this.onEscape, true);
        this.hideMenu();

        if (this.pausedFocusTrap && this.element.closest('.modal.show')) {
            this.pausedFocusTrap.activate();
        }

        this.pausedFocusTrap = null;
    }

    destroy() {
        document.removeEventListener('keydown', this.onEscape, true);

        if (this.viewerContainer) {
            this.viewerContainer.removeEventListener('msp:close-viewer', this.onCloseRequest);
            this.viewerContainer = null;
        }

        if (this.gallery) {
            try {
                this.gallery.destroy();
            } catch (error) {
                // the page is going anyway
            }
        }

        this.gallery = null;
        this.builtFor = null;
        this.menu = null;
        this.menuButton = null;
    }
}
