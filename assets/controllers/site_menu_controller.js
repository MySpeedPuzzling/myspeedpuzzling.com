import { Controller } from '@hotwired/stimulus';

/**
 * The web's ☰ (_site_menu_dialog.html.twig, docs/features/home-feed/phase-1b-navigation.md): a <dialog> opened with
 * showModal() - the browser gives the focus trap, Esc, the top layer (the backdrop covers the tab bar, as the apps'
 * sheet does) and the focus back on the ☰ button. On <body>: the button sits in the header, the dialog after it.
 *
 * - A click on the backdrop closes it (the dialog element itself is the click target there).
 * - The page under it does not scroll while it is open (`site-menu-open` on <html>).
 * - Android Back: Chrome's CloseWatcher closes a modal dialog on Back by itself (Chrome, Samsung Internet). No history
 *   entry of our own for other browsers: popping it is a Turbo restoration visit, which app.js turns into a full
 *   reload - Back would reload the page under the menu (decided in the build; docs "As built").
 * - A link inside closes the dialog before Turbo follows it.
 */
export default class extends Controller {
    static targets = ['dialog'];

    disconnect() {
        document.documentElement.classList.remove('site-menu-open');
    }

    open(event) {
        event?.preventDefault();

        if (!this.hasDialogTarget || this.dialogTarget.open) {
            return;
        }

        this.dialogTarget.showModal();
        document.documentElement.classList.add('site-menu-open');
    }

    close() {
        if (this.hasDialogTarget && this.dialogTarget.open) {
            this.dialogTarget.close();
        }
    }

    backdropClick(event) {
        if (event.target === this.dialogTarget) {
            this.close();
        }
    }

    // The dialog closed (✕, Esc, backdrop, Back, a link): the page scrolls again
    closed() {
        document.documentElement.classList.remove('site-menu-open');
    }

    linkClick(event) {
        const link = event.target.closest('a[href]');

        if (link && !event.metaKey && !event.ctrlKey && !event.shiftKey && link.target !== '_blank') {
            this.close();
        }
    }
}
