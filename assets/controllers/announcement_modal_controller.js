import { Controller } from '@hotwired/stimulus';
import { disposeBootstrapInstance } from '../left_page_release.js';
import * as bootstrap from 'bootstrap';

/** How long the page has to stay in front of the player first. The apps load a page up to three times in 1.5 s at start. */
export const SETTLED_MS = 2000;
/** Somebody types or has something open: look again after this */
export const BUSY_MS = 1000;

const BUSY = '.modal.show, .offcanvas.show, .dropdown-menu.show, .desk-panel.is-open, dialog[open], body.modal-open';
const TYPING = 'textarea, select, [contenteditable="true"], input:not([type="checkbox"]):not([type="radio"]):not([type="button"]):not([type="submit"])';

/**
 * The marker of an announcement modal this page may show (docs/features/announcement-modals.md). A player gets each modal
 * once ever, so the page asks for it only after it stayed visible and quiet for a moment: a page that is replaced before
 * that uses nothing up. The server hands the modal to one request ever - no answer, no modal, never a second one.
 * The modal then opens itself (autoshow_modal_controller.js).
 */
export default class extends Controller {
    static values = { url: String };

    connect() {
        this.asked = false;
        this.modal = null;
        this.events = new AbortController();
        const { signal } = this.events;

        document.addEventListener('visibilitychange', () => this.settle(), { signal });
        // Something else is on its way: this page may be gone in a moment. turbo:load = it stayed after all
        document.addEventListener('turbo:visit', () => window.clearTimeout(this.timer), { signal });
        document.addEventListener('turbo:load', () => this.settle(), { signal });
        document.addEventListener('turbo:before-cache', () => this.leaveNothingInTheCopy(), { signal });

        this.settle();
    }

    disconnect() {
        window.clearTimeout(this.timer);
        this.events.abort();
    }

    settle() {
        if (this.asked) {
            return;
        }

        window.clearTimeout(this.timer);

        if (document.visibilityState === 'visible') {
            this.timer = window.setTimeout(() => this.whenQuiet(() => this.ask()), SETTLED_MS);
        }
    }

    whenQuiet(callback) {
        const turboIsLoading = document.documentElement.matches('[data-turbo-preview], [aria-busy="true"]');

        if (turboIsLoading || document.querySelector(BUSY) !== null || document.activeElement?.matches(TYPING)) {
            this.timer = window.setTimeout(() => this.whenQuiet(callback), BUSY_MS);

            return;
        }

        callback();
    }

    async ask() {
        this.asked = true;
        let html;

        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                body: new URLSearchParams({ page: window.location.pathname + window.location.search }),
                credentials: 'same-origin',
            });

            // 204 = shown before, or another tab was first; redirected = signed out meanwhile
            if (response.status !== 200 || response.redirected) {
                return;
            }

            html = await response.text();
        } catch {
            return;
        }

        if (this.element.isConnected) {
            // A slow answer may find the player in the middle of something
            this.whenQuiet(() => this.open(html));
        }
    }

    open(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        this.modal = template.content.querySelector('#announcement-modal');

        if (this.modal !== null) {
            this.element.after(this.modal);
        }
    }

    /** Turbo's copy of the page (Back) must not open the modal again */
    leaveNothingInTheCopy() {
        if (this.modal === null) {
            return;
        }

        const wasOpen = this.modal.classList.contains('show');
        disposeBootstrapInstance(bootstrap.Modal.getInstance(this.modal));
        this.modal.remove();
        this.modal = null;

        if (wasOpen) {
            document.body.classList.remove('modal-open');
            document.body.style.removeProperty('overflow');
            document.body.style.removeProperty('padding-right');
        }

        this.element.remove();
    }
}
