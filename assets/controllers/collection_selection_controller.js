/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chooseTranslation } from '../translation_choice.js';

/**
 * Select several puzzles on your own collection page or other list page - wishlist, sell/swap, unsolved, lend/borrow
 * (members, docs/features/collections/bulk-actions.md).
 *
 * - Ticking the first checkbox shows the floating bar; while anything is selected a tap anywhere on a card toggles
 *   it instead of opening the puzzle, and the card menus step aside. Shift-click selects a range. Esc clears.
 * - "Select all" picks every card that matches the filters (collection_filter_controller.js hides the rest), also those that
 *   wait behind "Show 50 more" (rows_in_steps.js).
 * - The bar's actions post the selected ids into the modal frame as hidden inputs - never in the URL.
 * - The selection lives on this page only: a reload or another page starts empty.
 * - After a successful Move / Copy / Remove (a form marked data-collection-selection-form) the selection is cleared;
 *   cards the answer removed simply drop out of the targets.
 * The counter's text comes from Twig (browser_translation()), plural form picked like PHP does.
 */
export default class extends Controller {
    // boxCheckbox: on a full box's card - stands for the checkboxes of its puzzles (docs/features/multi-box/README.md)
    static targets = ['checkbox', 'boxCheckbox', 'bar', 'count', 'inputs'];

    static values = {
        countText: Object,
    };

    lastToggled = null;

    connect() {
        this.update();
    }

    checkboxTargetDisconnected(checkbox) {
        // A card removed by a Turbo Stream (removed, replaced) - recount once the DOM settled, the filters' "Total found"
        // too (collection_filter_controller.js only counts when a filter changes). Once per batch of changes, and not at
        // all when every reported box is still on the page: a sort moves the cards (Stimulus reports each as
        // disconnected and connected again, one batch per moved chunk) - nothing was checked, added or removed
        (this.disconnectedBoxes ??= new Set()).add(checkbox);

        if (this.recountQueued) {
            return;
        }

        this.recountQueued = true;

        queueMicrotask(() => {
            this.recountQueued = false;
            const boxes = this.disconnectedBoxes;
            this.disconnectedBoxes = new Set();

            if ([...boxes].every((box) => this.element.contains(box))) {
                return;
            }

            this.update();

            const visibleCount = this.element.querySelector('[data-collection-filter-target~="visibleCount"]');

            if (visibleCount !== null) {
                const cards = this.element.querySelectorAll('[data-collection-filter-target~="item"]');
                visibleCount.textContent = String([...cards].filter((card) => card.style.display !== 'none').length);
            }
        });
    }

    toggle(event) {
        const checkbox = event.currentTarget;

        if (event.shiftKey && this.lastToggled !== null && this.lastToggled !== checkbox) {
            const shown = this.shownCheckboxes();
            const from = shown.indexOf(this.lastToggled);
            const to = shown.indexOf(checkbox);

            if (from !== -1 && to !== -1) {
                shown.slice(Math.min(from, to), Math.max(from, to) + 1).forEach((box) => {
                    (this.boxCheckboxTargets.includes(box) ? this.checkboxesOf(box) : [box]).forEach((one) => {
                        one.checked = checkbox.checked;
                    });
                });
            }
        }

        this.lastToggled = checkbox;
        this.update();
    }

    // The whole box at once
    toggleBox(event) {
        this.checkBox(event.currentTarget, event.currentTarget.checked);
    }

    checkBox(boxCheckbox, checked) {
        this.checkboxesOf(boxCheckbox).forEach((checkbox) => {
            checkbox.checked = checked;
        });

        this.lastToggled = null;
        this.update();
    }

    checkboxesOf(boxCheckbox) {
        const ids = new Set(JSON.parse(boxCheckbox.closest('[data-box-puzzles]').dataset.boxPuzzles));

        return this.checkboxTargets.filter((checkbox) => ids.has(checkbox.value));
    }

    // While selecting, a tap on a card (outside its checkbox) toggles the card instead of following its links
    cardClick(event) {
        if (!this.selecting()) {
            return;
        }

        const box = event.target.closest('[data-box-puzzles]');

        if (box !== null && this.element.contains(box)) {
            const boxCheckbox = box.querySelector('[data-collection-selection-target~="boxCheckbox"]');

            // Its "Show one by one" keeps working: that is how one puzzle is left out
            if (boxCheckbox !== null && event.target.closest('input, button, .collection-select-check') === null) {
                event.preventDefault();
                this.checkBox(boxCheckbox, !boxCheckbox.checked);
            }

            return;
        }

        const card = event.target.closest('[data-collection-filter-target~="item"]');

        // The personal estimate opens its own sheet (docs/features/insights/estimates.md) - never ticks the card
        if (card === null || !this.element.contains(card) || event.target.closest('input, .collection-select-check, .est-line')) {
            return;
        }

        const checkbox = card.querySelector('[data-collection-selection-target~="checkbox"]');

        if (checkbox === null) {
            return;
        }

        event.preventDefault();
        checkbox.checked = !checkbox.checked;
        this.lastToggled = checkbox;
        this.update();
    }

    selectAll() {
        this.visibleCheckboxes().forEach((checkbox) => {
            checkbox.checked = true;
        });

        this.update();
    }

    // "Ask the fewest people for the most puzzles" (docs/features/wishlist-availability.md): ticks exactly the puzzles
    // of the suggested plan - data-collection-selection-puzzles-param holds their ids
    selectSuggested(event) {
        const suggested = new Set(event.params.puzzles ?? []);

        this.checkboxTargets.forEach((checkbox) => {
            checkbox.checked = suggested.has(checkbox.value);
        });

        this.update();
    }

    escape() {
        // Esc in an open modal closes the modal, not the selection
        if (document.querySelector('.modal.show') === null) {
            this.clear();
        }
    }

    clear() {
        if (!this.selecting()) {
            return;
        }

        this.checkboxTargets.forEach((checkbox) => {
            checkbox.checked = false;
        });

        this.lastToggled = null;
        this.update();
    }

    submitted(event) {
        if (event.detail.success && event.target.matches('[data-collection-selection-form]')) {
            this.clear();
        }
    }

    selecting() {
        return this.checkboxTargets.some((checkbox) => checkbox.checked);
    }

    // The cards a person sees, in their order: a closed box stands for its puzzles, which wait hidden anywhere in the list
    shownCheckboxes() {
        return [...this.element.querySelectorAll('[data-collection-selection-target~="checkbox"], [data-collection-selection-target~="boxCheckbox"]')].filter((checkbox) => {
            const card = checkbox.closest('[data-collection-filter-target~="item"], [data-collection-filter-target~="box"]');

            return card === null || card.getClientRects().length > 0;
        });
    }

    visibleCheckboxes() {
        return this.checkboxTargets.filter((checkbox) => {
            const card = checkbox.closest('[data-collection-filter-target~="item"]');

            // Hidden by a filter, or on another tab (lend/borrow): not shown = not picked by "Select all"
            // - but behind its box's card it is shown, by the box
            return card === null || card.getClientRects().length > 0
                || (card.classList.contains('row-waits') && card.style.display !== 'none')
                || (card.matches('.collection-in-box') && this.element.matches('.collection-boxes-apart') === false);
        });
    }

    update() {
        const selected = this.checkboxTargets.filter((checkbox) => checkbox.checked);
        const count = selected.length;

        this.element.classList.toggle('collection-selecting', count > 0);
        this.checkboxTargets.forEach((checkbox) => {
            checkbox.closest('[data-collection-filter-target~="item"]')?.classList.toggle('collection-item-selected', checkbox.checked);
        });

        this.boxCheckboxTargets.forEach((boxCheckbox) => {
            const boxes = this.checkboxesOf(boxCheckbox);
            const checked = boxes.filter((checkbox) => checkbox.checked).length;

            boxCheckbox.checked = checked > 0 && checked === boxes.length;
            boxCheckbox.indeterminate = checked > 0 && checked < boxes.length;
            boxCheckbox.closest('[data-box-puzzles]').classList.toggle('collection-item-selected', boxCheckbox.checked);
        });

        if (!this.hasBarTarget) {
            return;
        }

        this.barTarget.hidden = count === 0;

        if (this.hasCountTarget) {
            const text = this.countTextValue;
            this.countTarget.textContent = text && typeof text.message === 'string'
                ? chooseTranslation(text.message, count, text.locale) ?? String(count)
                : String(count);

            // On a phone the list behind the bar's ⋯ covers the bar: the count stands on top of it (action_list.js)
            const list = this.barTarget.querySelector('.action-list');

            if (list) {
                list.dataset.listTitle = this.countTarget.textContent;
            }
        }

        if (this.hasInputsTarget) {
            this.inputsTarget.replaceChildren(...selected.map((checkbox) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'puzzleIds[]';
                input.value = checkbox.value;

                return input;
            }));
        }
    }
}
