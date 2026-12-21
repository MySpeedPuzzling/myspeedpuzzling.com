/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chooseTranslation } from '../translation_choice.js';

/**
 * Ticking results on "My data" (docs/features/my-data.md "Many at once: who solved them").
 *
 * The page holds every result twice - a row of the wide table and an item of the phone's list, CSS shows one - so the
 * ticked ids are the state and both boxes of a result follow them: a phone turned round, or a window made narrow,
 * keeps what was ticked, and each id is posted once.
 *
 * - The wide table shows its boxes always; on the phone's list "Select" shows them (`my-data-selecting`).
 * - While anything is ticked (or "Select" is on), a tap on a result ticks it instead of opening it.
 * - Shift-click ticks a range. Esc and the bar's × clear. A saved change clears too.
 */
export default class extends Controller {
    static targets = ['checkbox', 'bar', 'count', 'inputs', 'start'];

    static values = {
        countText: Object,
    };

    connect() {
        this.choosing = false;
        this.lastToggled = null;
        // A page restored by the browser or by Turbo may come back with boxes ticked
        this.ids = new Set(this.checkboxTargets.filter((box) => box.checked).map((box) => box.value));
        this.update();
    }

    // The phone's "Select" / "Done"
    start() {
        this.choosing = !this.choosing;

        if (this.choosing === false) {
            this.ids.clear();
        }

        this.update();
    }

    toggle(event) {
        const box = event.currentTarget;

        if (event.shiftKey && this.lastToggled !== null && this.lastToggled !== box) {
            const boxes = this.shownCheckboxes();
            const from = boxes.indexOf(this.lastToggled);
            const to = boxes.indexOf(box);

            if (from !== -1 && to !== -1) {
                boxes.slice(Math.min(from, to), Math.max(from, to) + 1).forEach((one) => this.set(one.value, box.checked));
            }
        }

        this.set(box.value, box.checked);
        this.lastToggled = box;
        this.update();
    }

    rowClick(event) {
        if (!this.selecting()) {
            return;
        }

        const link = event.target.closest('a');
        const box = link?.closest('[data-row-select]')?.querySelector('[data-result-selection-target~="checkbox"]');

        if (!box) {
            return;
        }

        event.preventDefault();
        this.set(box.value, !this.ids.has(box.value));
        this.lastToggled = box;
        this.update();
    }

    selectAll() {
        this.checkboxTargets.forEach((box) => this.ids.add(box.value));
        this.update();
    }

    clear() {
        this.choosing = false;
        this.lastToggled = null;
        this.ids.clear();
        this.update();
    }

    // Heard first (`:capture`): the modal closes itself on the same key, and then nothing says it was open
    escape(event) {
        // Esc in an open modal closes the modal, in a cell or a search box it leaves that - never the selection
        if (event.target instanceof Element && event.target.closest('textarea, select, input:not([type="checkbox"])') !== null) {
            return;
        }

        if (this.selecting() && document.querySelector('.modal.show') === null) {
            this.clear();
        }
    }

    submitted(event) {
        if (event.detail.success && event.target.matches('[data-result-selection-form]')) {
            this.clear();
        }
    }

    selecting() {
        return this.choosing || this.ids.size > 0;
    }

    set(id, ticked) {
        if (ticked) {
            this.ids.add(id);
        } else {
            this.ids.delete(id);
        }
    }

    shownCheckboxes() {
        return this.checkboxTargets.filter((box) => box.getClientRects().length > 0);
    }

    update() {
        const count = this.ids.size;

        this.element.classList.toggle('my-data-selecting', this.selecting());
        // The comparison launcher steps aside for the bar (_collection-selection.scss)
        this.element.classList.toggle('collection-selecting', count > 0);

        this.checkboxTargets.forEach((box) => {
            box.checked = this.ids.has(box.value);
            box.closest('[data-row-select]')?.classList.toggle('my-data-selected', box.checked);
        });

        this.startTargets.forEach((button) => {
            button.setAttribute('aria-pressed', this.selecting() ? 'true' : 'false');
        });

        this.barTarget.hidden = count === 0;

        const text = this.countTextValue;
        this.countTarget.textContent = typeof text.message === 'string'
            ? chooseTranslation(text.message, count, text.locale) ?? String(count)
            : String(count);

        this.inputsTarget.replaceChildren(...[...this.ids].map((id) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'timeIds[]';
            input.value = id;

            return input;
        }));
    }
}
