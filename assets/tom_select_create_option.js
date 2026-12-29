import { ownIconHtml } from './own_icon.js';

// The "add it as new" row of the brand and puzzle pickers, Tom Select's `option_create`. A card of its own - it used to
// be a grey line that read like a hint, and players searched for a way to add a puzzle right past it. It stands below
// the real matches (realMatchesFirst). `label` is "Add as a new puzzle" / "Add as a new brand", `input` what the player
// typed (escaped here).
export const renderCreateOption = (label, input, escape) => `<div class="create create--new">`
    + `<span class="create__icon" aria-hidden="true">${ownIconHtml('plus')}</span>`
    + `<span class="create__text"><span class="create__label">${escape(label)}</span>`
    + `<span class="create__name">${escape(input)}</span></span>`
    + `</div>`;

// Fields built by Symfony UX Autocomplete with `create` get the same card from a `data-create-label` attribute on the
// input (set in the form type) - runs after the field's own controllers, so the attribute is the last word. And they get it in
// the same place, below what exists: a collection "Mini shelf" lay hidden under "Add as a new collection: Mini" (2026-12-29).
export const installCreateOptionLabels = (root = document) => {
    root.addEventListener('autocomplete:pre-connect', (event) => {
        const label = event.target?.dataset?.createLabel;
        const render = event.detail?.options?.render;

        if (label && render) {
            render.option_create = (data, escape) => renderCreateOption(label, data.input, escape);
        }
    });
    root.addEventListener('autocomplete:connect', (event) => {
        if (event.target?.dataset?.createLabel) {
            realMatchesFirst(event.detail?.tomSelect);
        }
    });
};

// Every picker that can add something new (Jan, 2026-12-04, brands and puzzles; collections and people since): the real matches first, the first of them highlighted, so a tap at the
// top or Enter picks an existing puzzle; "Add as a new …" is the last row - on top it was the easy tap that created a
// duplicate. Without any match it stays the only row (and so the highlighted one). Tom Select always puts the row first
// and highlights the row after it (`addPrecedence` false); this moves it to the end once the list is built, nothing
// else - the create flow itself is untouched.
// Enter right after typing first builds the list of what was typed: Tom Select waits 300 ms after a keystroke
// (`refreshThrottle`), and a quick "flower⏎" met the list from before the typing and picked its first puzzle. Only Enter
// does it - building the list on every keystroke cost ~80 ms on a 6x slowed CPU for Ravensburger's 6,000 puzzles.
// Covered by tests/TomSelectCreateOptionScriptTest.php.
export const realMatchesFirst = (tomSelect) => {
    if (!tomSelect || tomSelect.realMatchesFirst === true) {
        return;
    }

    tomSelect.realMatchesFirst = true;
    // The card sticks to the bottom of the list (_tom-select.scss, `ts-create-last`): always in view without scrolling
    tomSelect.wrapper?.classList.add('ts-create-last');

    // Tom Select scrolls the highlighted row into the list's full height - the bottom one would end up under the
    // sticky card. The same scroll, with the card's height (and the white above it) taken off the bottom - where the card
    // is not sticky it covers nothing
    tomSelect.hook('instead', 'scrollToOption', (option, behavior) => {
        if (!option) {
            return;
        }

        const content = tomSelect.dropdown_content;
        const card = content.lastElementChild;
        const covers = card && card !== option && card.classList.contains('create') && getComputedStyle(card).position === 'sticky';
        const covered = covers ? card.offsetHeight + 9 : 0;
        const height = content.clientHeight - covered;
        const scrollTop = content.scrollTop || 0;
        const top = option.getBoundingClientRect().top - content.getBoundingClientRect().top + scrollTop;

        if (top + option.offsetHeight > height + scrollTop) {
            tomSelect.scroll(top - height + option.offsetHeight, behavior);
        } else if (top < scrollTop) {
            tomSelect.scroll(top, behavior);
        }
    });

    tomSelect.hook('before', 'onKeyDown', (event) => {
        if (event?.keyCode === 13 && tomSelect.refreshTimeout) {
            clearTimeout(tomSelect.refreshTimeout);
            tomSelect.refreshTimeout = null;
            tomSelect._onInput();
        }
    });

    tomSelect.hook('after', 'refreshOptions', () => {
        const content = tomSelect.dropdown_content;
        const create = Array.from(content.children).find((row) => row.classList.contains('create'));

        if (!create || content.lastElementChild === create) {
            return;
        }

        const hasMatch = Array.from(content.querySelectorAll('[data-selectable]')).some((row) => row !== create);

        // While the list is on its way too: "Add as new" under the loading sign, not above it
        if (hasMatch || tomSelect.loading) {
            content.append(create);

            // Tom Select scrolled to the first match while the card still stood above it: in a low list its top was cut off
            if (tomSelect.activeOption && tomSelect.activeOption === content.querySelector('[data-selectable]')) {
                tomSelect.scroll(0, 'auto');
            }
        }
    });
};
