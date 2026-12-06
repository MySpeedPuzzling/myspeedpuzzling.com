import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = {
        refreshUrl: String,
        activeTab: String,
    };

    static targets = ['tabContent'];

    connect() {
        this._refreshTimeout = null;

        this._onMercureMessage = (event) => {
            // The player's private stream also carries the progress of their spreadsheet imports - not ours
            if (event.detail && event.detail.type === 'import_progress') return;

            this.debouncedRefresh();
        };
        document.addEventListener('mercure:message', this._onMercureMessage);
    }

    disconnect() {
        if (this._onMercureMessage) {
            document.removeEventListener('mercure:message', this._onMercureMessage);
        }
        if (this._refreshTimeout) {
            clearTimeout(this._refreshTimeout);
        }
    }

    /**
     * The apps (the action is rendered only there): the tapped conversation shows as read at once - before the visit
     * starts, so the copy Turbo keeps for Back and the shell's screenshot of the screen already have it read. The list is
     * a class B page (docs/features/mobile-apps/native-chrome.md "Messages as B"): Back shows that copy, and its refresh
     * brings the server's word a round trip later (opening the thread marked it read there)
     */
    readOnTap(event) {
        const row = event.currentTarget.closest('.conversation-unread');
        // Offline the thread cannot be opened (nor read on the server): nothing is marked
        if (row === null || navigator.onLine === false) {
            return;
        }

        const before = row.innerHTML;
        row.classList.remove('conversation-unread');
        row.querySelectorAll('[data-unread]').forEach((element) => {
            element.classList.remove(...element.dataset.unread.split(' '));
            if (element.dataset.read) {
                element.classList.add(...element.dataset.read.split(' '));
            }
            element.removeAttribute('data-unread');
            element.removeAttribute('data-read');
        });
        row.querySelectorAll('[data-unread-badge]').forEach((badge) => badge.remove());

        // The visit's request failed (no connection after all): the conversation is unread again, as the server says
        const undo = () => {
            row.classList.add('conversation-unread');
            row.innerHTML = before;
        };
        document.addEventListener('turbo:fetch-request-error', undo, { once: true });
        document.addEventListener('turbo:load', () => document.removeEventListener('turbo:fetch-request-error', undo), { once: true });
    }

    debouncedRefresh() {
        if (this._refreshTimeout) {
            clearTimeout(this._refreshTimeout);
        }

        this._refreshTimeout = setTimeout(() => {
            this.refreshTabContent();
        }, 500);
    }

    async refreshTabContent() {
        if (!this.hasTabContentTarget || !this.refreshUrlValue) return;

        const url = new URL(this.refreshUrlValue, window.location.origin);
        if (this.activeTabValue) {
            url.searchParams.set('tab', this.activeTabValue);
        }

        try {
            const response = await fetch(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (response.ok) {
                this.tabContentTarget.innerHTML = await response.text();
            }
        } catch {
            // Silently fail - will refresh on next event
        }
    }
}
