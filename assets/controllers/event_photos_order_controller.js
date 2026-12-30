/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { say } from '../floating_message.js';

/**
 * The event team arranges its Official photos (templates/event_photos/_official_team_tiles.html.twig,
 * docs/features/galleries.md §4.2): drag a photo to another place (SortableJS - on a touch screen after a long press, so
 * a swipe still scrolls and a tap still opens the viewer). The page's new order is POSTed as JSON
 * (ReorderOfficialPhotosController, the page's token as `X-CSRF-Token`); when it is not saved the photos go back to
 * where they were and a floating message says so.
 */
export default class extends Controller {
    static targets = ['photo'];

    static values = {
        url: String,
        token: String,
        failed: { type: String, default: '' },
    };

    async connect() {
        const { default: Sortable } = await import('sortablejs');

        if (!this.element.isConnected) {
            return;
        }

        this.sortable = Sortable.create(this.element, {
            draggable: '[data-event-photos-order-target="photo"]',
            filter: 'form, button',
            preventOnFilter: false,
            delay: 250,
            delayOnTouchOnly: true,
            animation: 150,
            ghostClass: 'ep-official-ghost',
            // Not `onStart`: by then a touch screen has a floating copy of the photo in this same list, counted as one more
            onChoose: () => {
                this.before = this.order();
            },
            onEnd: () => this.save(),
        });
    }

    disconnect() {
        if (this.sortable) {
            this.sortable.destroy();
            this.sortable = null;
        }
    }

    order() {
        return this.photoTargets.map((photo) => photo.getAttribute('data-photo-id'));
    }

    async save() {
        const before = this.before || [];
        const after = this.order();

        if (before.join() === after.join()) {
            return;
        }

        let saved = false;

        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.tokenValue },
                body: JSON.stringify({ order: after }),
            });
            saved = response.ok;
        } catch (error) {
            saved = false;
        }

        if (saved) {
            return;
        }

        // Back to where they were
        const byId = new Map(this.photoTargets.map((photo) => [photo.getAttribute('data-photo-id'), photo]));

        for (const id of before) {
            const photo = byId.get(id);

            if (photo) {
                this.element.append(photo);
            }
        }

        if (this.failedValue !== '') {
            this.element.setAttribute('data-order-failed', '');
            say(this.failedValue, 'danger');
        }
    }
}
