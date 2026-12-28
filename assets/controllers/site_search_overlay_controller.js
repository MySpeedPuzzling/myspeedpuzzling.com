import { Controller } from '@hotwired/stimulus';
import { isTypingIn, lockPageScroll, opensSearch, trapIndex } from '../site_search.js';
import { giveFocus } from '../give_focus.js';

/*
 * The web's search overlay (templates/site_search/_overlay.html.twig, docs/features/site-search.md), on <body> for web
 * visitors. Opened by the header's search link, `/` or Ctrl/⌘+K; the field gets the focus in the same tap - a phone
 * raises its keyboard only for a focus inside the person's own gesture, so nothing here waits for a frame or a fetch
 * before focus(). Closed by Esc, the × button, a click outside or a visit. While open: Tab stays inside (focus trap), the
 * page does not scroll - without moving sideways: a classic scrollbar's width is given to the page as padding while it
 * is hidden (lockPageScroll(), Bootstrap's modal recipe; released once the fade has ended, so the sheet does not slide
 * either) -, and `body.global-search-shown` tells the floating page parts (compare bar, homepage CTA,
 * collection bar) and the PWA's pull-to-refresh what the old search told them.
 */
export default class extends Controller {
    static targets = ['overlay', 'sheet'];

    static CLOSE_MS = 180;

    connect() {
        this.onKeydown = (event) => this.keydown(event);
        this.onVisit = () => this.close({ immediate: true });
        document.addEventListener('keydown', this.onKeydown);
        document.addEventListener('turbo:before-visit', this.onVisit);
        document.addEventListener('turbo:before-cache', this.onVisit);
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKeydown);
        document.removeEventListener('turbo:before-visit', this.onVisit);
        document.removeEventListener('turbo:before-cache', this.onVisit);
        clearTimeout(this.closing);
        document.body.classList.remove('global-search-shown');
        this.releaseScroll();
    }

    get isOpen() {
        return this.hasOverlayTarget && !this.overlayTarget.hidden && this.overlayTarget.classList.contains('is-open');
    }

    get panel() {
        return this.hasSheetTarget ? this.sheetTarget.querySelector('[data-controller~="site-search"]') : null;
    }

    get input() {
        return this.panel?.querySelector('input[name="q"]') ?? null;
    }

    open(event) {
        if (!this.hasOverlayTarget) {
            // The search page itself has no overlay: its own field takes the focus
            const field = document.querySelector('.ss-page input[name="q"]');
            if (field) {
                event?.preventDefault();
                field.focus();
            }
            return;
        }
        event?.preventDefault();

        if (this.isOpen) {
            this.input?.focus();
            return;
        }

        clearTimeout(this.closing);
        this.opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        // Still locked when it opens again during the closing fade - never twice
        this.unlockScroll ??= lockPageScroll(window);
        this.overlayTarget.hidden = false;
        // In the same tap, before anything else: the phone's keyboard comes up only now
        this.input?.focus({ preventScroll: true });
        this.overlayTarget.classList.add('is-open');
        document.body.classList.add('global-search-shown');
        this.collapseNavbar();
        // Another tab may have stored a search meanwhile
        this.panelController()?.renderRecent();
        this.panelController()?.loadSuggestions();
    }

    close({ immediate = false } = {}) {
        if (!this.hasOverlayTarget || this.overlayTarget.hidden) {
            return;
        }
        this.overlayTarget.classList.remove('is-open');
        document.body.classList.remove('global-search-shown');
        window.dispatchEvent(new CustomEvent('barcode-scan:close'));

        // The elements of this close - never whatever the targets are by the time the fade ends (a new page, a new open)
        const overlay = this.overlayTarget;
        const panel = this.panelController();
        const finish = () => {
            if (overlay.classList.contains('is-open')) {
                return;
            }
            overlay.hidden = true;
            this.releaseScroll();
            panel?.setQuery('');
        };
        clearTimeout(this.closing);
        if (immediate) {
            finish();
            return;
        }
        this.closing = setTimeout(finish, this.constructor.CLOSE_MS);
        if (this.opener?.isConnected) {
            giveFocus(this.opener);
        }
        this.opener = null;
    }

    keydown(event) {
        // An input method composing: its Esc cancels the conversion, not the search (Safari: keyCode 229)
        if (event.isComposing || event.keyCode === 229) {
            return;
        }
        // A Bootstrap modal over the search (the members-only one) handles its own keys - its Esc closes only the modal
        // (Bootstrap has taken `.show` away by the time the key reaches the document, but not `modal-open`)
        if (event.defaultPrevented || document.body.classList.contains('modal-open') || document.querySelector('.modal.show')) {
            return;
        }

        if (this.isOpen) {
            if (event.key === 'Escape') {
                event.preventDefault();
                this.close();
            } else if (event.key === 'Tab') {
                this.trapTab(event);
            }
            return;
        }

        if (this.hasOverlayTarget && opensSearch(event, isTypingIn(document.activeElement))) {
            event.preventDefault();
            this.open();
        }
    }

    /**
     * Gives the page its scrolling (and inline styles) back. While a Bootstrap modal is still open or closing, it restores
     * what it found when it opened - the lock - once it is hidden, so the page is given back after that
     */
    releaseScroll() {
        const unlock = this.unlockScroll;
        this.unlockScroll = null;
        if (!unlock) {
            return;
        }
        if (document.body.classList.contains('modal-open')) {
            document.addEventListener('hidden.bs.modal', () => unlock(), { once: true });
            return;
        }
        unlock();
    }

    trapTab(event) {
        const focusables = [...this.sheetTarget.querySelectorAll('a[href], button:not([disabled]), input:not([type="hidden"]), [tabindex]:not([tabindex="-1"])')]
            .filter((element) => element.closest('[hidden]') === null && element.getClientRects().length > 0);
        const index = trapIndex(focusables.length, focusables.indexOf(document.activeElement), event.shiftKey);
        if (index !== null) {
            event.preventDefault();
            focusables[index].focus();
        }
    }

    panelController() {
        const panel = this.panel;
        return panel ? this.application.getControllerForElementAndIdentifier(panel, 'site-search') : null;
    }

    collapseNavbar() {
        const navbarCollapse = document.querySelector('.navbar-collapse.show');
        if (navbarCollapse) {
            navbarCollapse.classList.remove('show');
            document.querySelector('.navbar-toggler[aria-expanded="true"]')?.setAttribute('aria-expanded', 'false');
        }
    }
}
