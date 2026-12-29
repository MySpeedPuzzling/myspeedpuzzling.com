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
 * - The bar's actions post the selected ids into the modal frame - never in the URL, and in one field: PHP reads 1,000
 *   fields of a form and drops the rest without a word (Value\PuzzleSelection).
 * - What is ticked is kept as ids (`selected`), so one tap touches one card, not every card of a long list.
 * - The selection lives on this page only: a reload or another page starts empty.
 * - After a successful Move / Copy / Remove (a form marked data-collection-selection-form) the selection is cleared;
 *   cards the answer removed simply drop out of the targets.
 * The counter's text comes from Twig (browser_translation()), plural form picked like PHP does.
 */
export default class extends Controller {
    // boxCheckbox: on a full box's card - stands for the checkboxes of its puzzles (docs/features/multi-box/README.md)
    static targets = ['waiting', 'checkbox', 'boxCheckbox', 'bar', 'count', 'inputs'];

    static values = {
        countText: Object,
    };

    lastToggled = null;

    connect() {
        // A page the browser brings back may come with ticked cards
        this.selected = new Set();
        this.set(this.checkboxTargets.filter((checkbox) => checkbox.checked), true);
    }

    checkboxTargetDisconnected(checkbox) {
        // A card removed by a Turbo Stream (removed, replaced) - recount once the DOM settled (the list's own count is
        // collection_filter_controller.js's). Once per batch of changes, and not at all when every reported box is still on
        // the page: a sort moves the cards (Stimulus reports each as disconnected and connected again, one batch per moved
        // chunk) - nothing was checked, added or removed
        (this.disconnectedBoxes ??= new Set()).add(checkbox);

        if (this.recountQueued) {
            return;
        }

        this.recountQueued = true;

        queueMicrotask(() => {
            this.recountQueued = false;
            const boxes = this.disconnectedBoxes;
            this.disconnectedBoxes = new Set();

            const gone = [...boxes].filter((box) => !this.element.contains(box));

            if (gone.length === 0) {
                return;
            }

            // Unticked as well: Undo brings the very same card back (taken_off.js)
            const still = new Set(this.checkboxTargets.filter((box) => box.checked).map((box) => box.value));
            this.mark(gone, false);
            // Lent and borrowed: the puzzle's row on the other tab is there, and ticked
            gone.filter((box) => still.has(box.value)).forEach((box) => this.selected.add(box.value));
            this.update();
        });
    }

    // A box drawn again, or back with Undo (not yet while the page starts: connect())
    boxCheckboxTargetConnected(boxCheckbox) {
        if (this.selected !== undefined) {
            this.showBox(boxCheckbox);
        }
    }

    set(checkboxes, checked) {
        this.mark(checkboxes, checked);
        this.update();
    }

    mark(checkboxes, checked) {
        checkboxes.forEach((checkbox) => {
            checkbox.checked = checked;
            checkbox.closest('[data-collection-filter-target~="item"]')?.classList.toggle('collection-item-selected', checked);

            if (checked) {
                this.selected.add(checkbox.value);
            } else {
                this.selected.delete(checkbox.value);
            }
        });
    }

    // A tick is about the puzzle: lent and borrowed, it has a row on both tabs
    rowsOf(checkbox) {
        return this.element.querySelectorAll(`[data-collection-selection-target~="checkbox"][value="${checkbox.value}"]`);
    }

    toggle(event) {
        const checkbox = event.currentTarget;
        const changed = [...this.rowsOf(checkbox)];

        if (event.shiftKey && this.lastToggled !== null && this.lastToggled !== checkbox) {
            const shown = this.shownCheckboxes();
            const from = shown.indexOf(this.lastToggled);
            const to = shown.indexOf(checkbox);

            if (from !== -1 && to !== -1) {
                shown.slice(Math.min(from, to), Math.max(from, to) + 1).forEach((box) => {
                    changed.push(...(this.boxCheckboxTargets.includes(box) ? this.checkboxesOf(box) : [box]));
                });
            }
        }

        this.lastToggled = checkbox;
        this.set(changed, checkbox.checked);
    }

    // The whole box at once
    toggleBox(event) {
        this.checkBox(event.currentTarget, event.currentTarget.checked);
    }

    checkBox(boxCheckbox, checked) {
        this.lastToggled = null;
        this.set(this.checkboxesOf(boxCheckbox), checked);
    }

    // Exactly the ones with a row here: a box that lost one is taken off the page (collection_filter_controller.js syncBoxes())
    puzzlesOf(boxCheckbox) {
        return JSON.parse(boxCheckbox.closest('[data-box-puzzles]').dataset.boxPuzzles);
    }

    checkboxesOf(boxCheckbox) {
        const ids = new Set(this.puzzlesOf(boxCheckbox));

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
        this.lastToggled = checkbox;
        this.set(this.rowsOf(checkbox), !checkbox.checked);
    }

    selectAll() {
        this.set(this.visibleCheckboxes(), true);
    }

    // "Ask the fewest people for the most puzzles" (docs/features/wishlist-availability.md): ticks exactly the puzzles
    // of the suggested plan - data-collection-selection-puzzles-param holds their ids
    selectSuggested(event) {
        const suggested = new Set(event.params.puzzles ?? []);

        this.set(this.checkboxTargets.filter((checkbox) => checkbox.checked && !suggested.has(checkbox.value)), false);
        this.set(this.checkboxTargets.filter((checkbox) => suggested.has(checkbox.value)), true);
    }

    escape() {
        // Esc in an open window or in the open filters closes those, not the selection
        if (document.querySelector('.modal.show, .filter-sheet.show, .filter-sheet.is-panel-open') === null) {
            this.clear();
        }
    }

    clear() {
        if (!this.selecting()) {
            return;
        }

        this.lastToggled = null;
        this.set(this.checkboxTargets.filter((checkbox) => checkbox.checked), false);
    }

    submitted(event) {
        if (event.detail.success && event.target.matches('[data-collection-selection-form]')) {
            this.clear();
        }
    }

    selecting() {
        return this.selected.size > 0;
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
                || (card.matches('.collection-in-box') && card.style.display !== 'none');
        });
    }

    showBox(boxCheckbox) {
        const ids = this.puzzlesOf(boxCheckbox);
        const checked = ids.filter((id) => this.selected.has(id)).length;

        boxCheckbox.checked = checked > 0 && checked === ids.length;
        boxCheckbox.indeterminate = checked > 0 && checked < ids.length;
        boxCheckbox.closest('[data-box-puzzles]').classList.toggle('collection-item-selected', boxCheckbox.checked);
    }

    update() {
        const count = this.selected.size;

        this.element.classList.toggle('collection-selecting', count > 0);

        this.boxCheckboxTargets.forEach((boxCheckbox) => this.showBox(boxCheckbox));

        if (!this.hasBarTarget) {
            return;
        }

        if (this.barTarget.hidden && count > 0) {
            // The bar takes the place of what the last action said (toast_controller.js)
            document.dispatchEvent(new CustomEvent('msp:bar-comes'));
        }

        this.barTarget.hidden = count === 0;

        if (count > 0) {
            // The windows of the bar say how many with the tap that opens them, before the server's answer
            this.waitingTargets.forEach((template) => template.content.querySelectorAll('[data-count-words]').forEach((place) => {
                place.textContent = this.words(JSON.parse(place.dataset.countWords), count);
            }));
        }

        if (this.hasCountTarget) {
            this.countTarget.textContent = this.words(this.countTextValue, count);

            // On a phone the list behind the bar's ⋯ covers the bar: the count stands on top of it (action_list.js)
            const list = this.barTarget.querySelector('.action-list');

            if (list) {
                list.dataset.listTitle = this.countTarget.textContent;
            }
        }

        if (this.hasInputsTarget) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'puzzles';
            input.value = [...this.selected].join(',');
            this.inputsTarget.replaceChildren(...(count > 0 ? [input] : []));
        }
    }

    words(text, count) {
        return text && typeof text.message === 'string'
            ? chooseTranslation(text.message, count, text.locale) ?? String(count)
            : String(count);
    }
}
