/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * The owner's order of an album (docs/features/galleries.md §6.7 "Reorder", templates/gallery/manage.html.twig): drag a
 * tile (SortableJS, loaded only here - a long press on a phone) or the ← / → buttons (keyboard, and phones where a drag
 * is awkward). Every change posts the full order as JSON (`{"order": [resultId, …]}`, header X-CSRF-Token -
 * ReorderGalleryController); saves go out one after another. A refused or failed save puts the tiles back in the last
 * order the server took and says so in the page.
 */
export default class extends Controller {
    static targets = ['list', 'error'];

    static values = {
        url: String,
        token: String,
        failedMessage: String,
    };

    async connect() {
        this.saving = Promise.resolve();

        if (!this.hasListTarget) {
            return;
        }

        this.saved = this.order();
        this.updateButtons();

        const { default: Sortable } = await import('sortablejs');

        if (!this.element.isConnected || !this.hasListTarget) {
            return;
        }

        this.sortable = Sortable.create(this.listTarget, {
            draggable: '[data-result-id]',
            filter: 'button, form, input, a',
            preventOnFilter: false,
            animation: 150,
            delay: 250,
            delayOnTouchOnly: true,
            onEnd: (event) => {
                if (event.oldIndex !== event.newIndex) {
                    this.changed();
                }
            },
        });
    }

    disconnect() {
        this.sortable?.destroy();
        this.sortable = null;
    }

    earlier(event) {
        this.move(event.currentTarget, 'earlier');
    }

    later(event) {
        this.move(event.currentTarget, 'later');
    }

    move(button, direction) {
        const item = button.closest('[data-result-id]');
        const sibling = direction === 'earlier' ? item?.previousElementSibling : item?.nextElementSibling;

        if (!item || !sibling || !sibling.matches('[data-result-id]')) {
            return;
        }

        if (direction === 'earlier') {
            sibling.before(item);
        } else {
            sibling.after(item);
        }

        this.changed();

        const same = item.querySelector(`[data-move="${direction}"]`);
        const other = item.querySelector(`[data-move="${direction === 'earlier' ? 'later' : 'earlier'}"]`);
        (same && !same.disabled ? same : other)?.focus();
    }

    changed() {
        this.updateButtons();
        const order = this.order();
        this.saving = this.saving.then(() => this.save(order));
    }

    items() {
        return [...this.listTarget.querySelectorAll(':scope > [data-result-id]')];
    }

    order() {
        return this.items().map((item) => item.dataset.resultId);
    }

    updateButtons() {
        const items = this.items();

        items.forEach((item, index) => {
            const earlier = item.querySelector('[data-move="earlier"]');
            const later = item.querySelector('[data-move="later"]');

            if (earlier) {
                earlier.disabled = index === 0;
            }

            if (later) {
                later.disabled = index === items.length - 1;
            }
        });
    }

    async save(order) {
        try {
            // A redirect means the session is gone (sign-in page) - never a success
            const response = await fetch(this.urlValue, {
                method: 'POST',
                body: JSON.stringify({ order }),
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-Token': this.tokenValue,
                },
                redirect: 'manual',
            });

            if (response.ok) {
                this.saved = order;
                this.showError(false);

                return;
            }
        } catch (error) {
            // offline - put it back below
        }

        this.restore();
        this.showError(true);
    }

    // The last order the server took
    restore() {
        const byId = new Map(this.items().map((item) => [item.dataset.resultId, item]));

        this.saved.forEach((id) => {
            const item = byId.get(id);

            if (item) {
                this.listTarget.append(item);
            }
        });

        this.updateButtons();
    }

    showError(failed) {
        if (!this.hasErrorTarget) {
            return;
        }

        this.errorTarget.textContent = failed ? this.failedMessageValue : '';
        this.errorTarget.classList.toggle('d-none', !failed);
    }
}
