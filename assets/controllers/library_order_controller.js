/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { prefersReducedMotion } from '../reduced_motion.js';

/*
 * The order of the owner's collections on the library page (docs/features/collections/types-and-look.md "Library page",
 * templates/puzzle_library.html.twig). Three ways to move a row, one save:
 * - a mouse: the handle that shows on hover (CSS only);
 * - touch and the apps: "Reorder" swaps every ⋯ for the handle until "Done". Never a long press on the row - it would
 *   fight scrolling, pull-to-refresh and the link menu. Only the handle starts a drag, the rest of the row scrolls;
 * - "Move up" / "Move down" in ⋯: keyboards and screen readers, told the new place.
 *
 * Each change posts the whole order (`{"order": ["main", id, …]}`, header X-CSRF-Token - ReorderCollectionsController),
 * one request at a time and always the newest order. A failed save puts the rows back to the last order the server took
 * and says so. SortableJS loads with the first mouse over the rows or the first "Reorder", not with the page.
 */
export default class extends Controller {
    static targets = ['list', 'toggle', 'status'];

    static values = {
        url: String,
        token: String,
        moved: String,
        failed: String,
        reorder: String,
        done: String,
    };

    connect() {
        this.saved = this.order();
        this.wanted = null;
        this.saving = false;
        this.dragging = false;
        this.putBackAfterDrag = false;
        this.preloadWithMouse = (event) => {
            if (event.pointerType === 'mouse') {
                this.prepare().catch(() => {});
            }
        };
        this.listTarget.addEventListener('pointerover', this.preloadWithMouse);
        // A copy of the page may have been taken in the middle
        this.reordering(false);
        this.updateButtons();
    }

    disconnect() {
        this.listTarget.removeEventListener('pointerover', this.preloadWithMouse);
        this.reordering(false);
        this.sortable?.destroy();
        this.sortable = null;
        this.prepared = null;
    }

    toggle() {
        const on = !this.element.classList.contains('is-reordering');

        this.reordering(on);

        if (on) {
            this.prepare().catch(() => {
                // Offline: the handles would do nothing
                this.reordering(false);
                this.say(this.failedValue);
            });
        }
    }

    reordering(on) {
        this.element.classList.toggle('is-reordering', on);

        if (this.hasToggleTarget) {
            // The word says the state ("Reorder" / "Done") - with aria-pressed on top it would be "Done, pressed"
            this.toggleTarget.textContent = on ? this.doneValue : this.reorderValue;
        }
    }

    prepare() {
        this.prepared ??= import('sortablejs').then(({ default: Sortable }) => {
            if (!this.element.isConnected || this.sortable) {
                return;
            }

            this.sortable = Sortable.create(this.listTarget, {
                draggable: '[data-collection]',
                handle: '[data-library-handle]',
                direction: 'vertical',
                animation: prefersReducedMotion() ? 0 : 150,
                // One behaviour everywhere: the browsers' own drag and drop has no touch and no say in how it looks
                forceFallback: true,
                fallbackTolerance: 3,
                ghostClass: 'library-row-place',
                fallbackClass: 'library-row-dragged',
                // A long list scrolls on when the row is held near an edge - the edge of what is seen, see scrolls()
                scrollSensitivity: 280,
                scrollFn: (offsetX, offsetY, event, pointer) => (this.scrolls(offsetY, pointer) ? 'continue' : undefined),
                onStart: () => {
                    this.dragging = true;
                    this.hiddenAtTheBottom = parseFloat(getComputedStyle(this.element).getPropertyValue('--library-safe-bottom')) || 0;
                },
                onEnd: (event) => {
                    this.dragging = false;

                    if (event.oldIndex !== event.newIndex) {
                        this.changed(event.item);
                    } else if (this.putBackAfterDrag) {
                        this.putBack();
                    }

                    this.putBackAfterDrag = false;
                },
            });
        }).catch((error) => {
            // The next try loads it again
            this.prepared = null;

            throw error;
        });

        return this.prepared;
    }

    // SortableJS knows the window's edges only. The first rows hide under the header and the player's bar, the last ones
    // under the iOS app's tab bar, so a finger would have to leave the list to scroll it.
    scrolls(offsetY, { clientY }) {
        const reach = 48;

        if (offsetY < 0) {
            const bar = document.querySelector('.player-header--slim.is-stuck .player-slim');

            return clientY < (bar ? bar.getBoundingClientRect().bottom : 0) + reach;
        }

        return clientY > window.innerHeight - this.hiddenAtTheBottom - reach;
    }

    up(event) {
        this.move(event.currentTarget, 'previousElementSibling', 'before');
    }

    down(event) {
        this.move(event.currentTarget, 'nextElementSibling', 'after');
    }

    move(button, neighbour, side) {
        const row = button.closest('[data-collection]');
        const other = row?.[neighbour];

        if (!other) {
            return;
        }

        other[side](row);
        this.changed(row);

        // Moving an element loses the focus: back to its ⋯, so the next move is one key away
        row.querySelector('[data-bs-toggle="dropdown"]')?.focus({ preventScroll: true });
        row.scrollIntoView({ block: 'nearest' });
    }

    changed(row) {
        this.updateButtons();
        this.announce(row);
        this.wanted = this.order();

        if (!this.saving) {
            this.save();
        }
    }

    rows() {
        return [...this.listTarget.querySelectorAll(':scope > [data-collection]')];
    }

    order() {
        return this.rows().map((row) => row.dataset.collection);
    }

    updateButtons() {
        const rows = this.rows();

        rows.forEach((row, index) => {
            row.querySelector('[data-move="up"]')?.toggleAttribute('disabled', index === 0);
            row.querySelector('[data-move="down"]')?.toggleAttribute('disabled', index === rows.length - 1);
        });
    }

    announce(row) {
        const rows = this.rows();
        const facts = { name: row.dataset.name, position: rows.indexOf(row) + 1, total: rows.length };

        this.statusTarget.textContent = this.movedValue.replace(/\{(name|position|total)\}/g, (_, key) => facts[key]);
    }

    async save() {
        this.saving = true;

        while (this.wanted !== null) {
            const order = this.wanted;
            this.wanted = null;

            if (await this.post(order)) {
                this.saved = order;
            } else if (this.wanted === null) {
                // Something moved meanwhile? Then that order is sent first - it is the whole list again
                this.failed();
            }
        }

        this.saving = false;
    }

    async post(order) {
        try {
            // A redirect means the session is gone (sign-in page) - never a success. `keepalive`: a save outlives a tap
            // on the next page
            const response = await fetch(this.urlValue, {
                method: 'POST',
                body: JSON.stringify({ order }),
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-Token': this.tokenValue,
                },
                redirect: 'manual',
                keepalive: true,
            });

            return response.ok;
        } catch (error) {
            return false;
        }
    }

    failed() {
        if (!this.element.isConnected) {
            return;
        }

        this.say(this.failedValue);

        if (this.dragging) {
            this.putBackAfterDrag = true;

            return;
        }

        this.putBack();
    }

    // The last order the server took
    putBack() {
        const byId = new Map(this.rows().map((row) => [row.dataset.collection, row]));

        this.saved.forEach((id) => {
            if (byId.has(id)) {
                this.listTarget.append(byId.get(id));
            }
        });

        this.updateButtons();
        this.statusTarget.textContent = '';
    }

    // The site's toast (toast_controller.js): in view wherever the list is scrolled to, and it moves nothing
    say(message) {
        document.dispatchEvent(new CustomEvent('toast:show', { detail: { message, type: 'error' } }));
    }
}
