import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * A full Times board (templates/components/LadderTable.html.twig): "Show more" and the gap row bring only their new rows
 * (LadderRowsController, Turbo Stream).
 *  - A board that changed since the page loaded can send a row that is already on screen (somebody new above shifted the
 *    positions by one) - its copy is dropped before the rows go in, so no row shows twice and no id is doubled.
 *  - The answer moves focus to the first new row (_window_announcer.html.twig). Turbo puts focus back on whatever had it
 *    when the answer arrived, if that has an id - a row revealed by the tap before keeps it on iOS, where a tapped button
 *    takes no focus - so focus leaves the board when a tap starts.
 */
export default class extends Controller {
    connect() {
        this.board = this.element.closest('[data-live-name-value="LadderTable"]') ?? this.element.parentElement;
        this.onBeforeStreamRender = (event) => this.dropRowsOnScreen(event);
        this.onSubmitStart = (event) => this.releaseFocus(event);
        document.addEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
        document.addEventListener('turbo:submit-start', this.onSubmitStart);
    }

    disconnect() {
        document.removeEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
        document.removeEventListener('turbo:submit-start', this.onSubmitStart);
    }

    releaseFocus(event) {
        const form = event.target;

        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-turbo-stream') || !this.board?.contains(form)) {
            return;
        }

        if (document.activeElement instanceof HTMLElement && this.board.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    }

    dropRowsOnScreen(event) {
        const stream = event.target;
        const action = stream.getAttribute('action');

        if (!['before', 'after', 'append'].includes(action)) {
            return;
        }

        const target = document.getElementById(stream.getAttribute('target') || '');

        if (!target || !this.element.contains(target)) {
            return;
        }

        const template = stream.querySelector('template');

        if (!template) {
            return;
        }

        template.content.querySelectorAll('tr[id]').forEach((row) => {
            if (document.getElementById(row.id)) {
                row.remove();
            }
        });
    }
}
