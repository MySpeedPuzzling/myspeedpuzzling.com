import { WINDOW_FIELDS } from './list_end.js';
import { ownIconHtml } from './own_icon.js';

// The "add it as new" row of every picker that can add something, Tom Select's `option_create`. A card of its own - it used to
// be a grey line that read like a hint, and players searched for a way to add a puzzle right past it. It stands below
// the real matches (realMatchesFirst). `label` is "Add as a new puzzle" / "Add as a guest", `input` what the player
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

// With a mouse, on the website, the list may be as high as the room under it (_tom-select.scss, `--ts-list-height`), up to
// this: about four puzzles above "Add as a new puzzle", the last one cut in its middle. Without 200 px of room it keeps the 200 it always had
const LIST_AT_MOST = 384;
const LIST_AT_LEAST = 200;
const LIST_FREE_UNDER = 8;
// The list's own, over and under its rows; and the white of the card that stays in view at its end
const LIST_PADDING = 5;
const CARD_SKIRT = 9;

/**
 * How high the list is when it goes on: its end goes through the middle of a row, between a third and two thirds, so that everybody
 * sees that more follows. Never more than `height`; the lowest list and one whose rows all fit stay as they are.
 *
 * @param {number} height  as high as it may be
 * @param {number} covered  what of it shows no rows
 */
export const endInsideRow = (height, covered, rowHeight, rows) => {
    const seen = (height - covered) / rowHeight;
    const part = seen % 1;

    if (!(rowHeight > 0) || rows <= seen || (part >= 1 / 3 && part <= 2 / 3)) {
        return height;
    }

    const whole = Math.floor(seen) - (part < 1 / 3 ? 1 : 0);

    return Math.max(LIST_AT_LEAST, Math.floor(covered + (whole + 0.6) * rowHeight));
};

// One look at the room when the list opens, before it is painted, and one when the window changes its size; one at its rows as
// soon as there are any, and one at the first ones found: the list from A may have other rows than the search. After that nothing
// is measured while somebody types, only the number of rows counts and whether the card is there
const fitToRoom = (tomSelect) => {
    let room = 0;
    // The line under the rows (tom_select_list_help.js) goes while "Add as a new …" is there: the rows get its room
    let line = 0;
    let rowHeight = 0;
    let cardHeight = 0;
    let searched = false;
    let isGrey = false;

    const fit = () => {
        const content = tomSelect.dropdown_content;
        const card = content.querySelector('.create');
        const found = content.querySelectorAll('.option');
        // The grey ones while the list is on its way (waiting_rows.js)
        const rows = found.length > 0 ? found : content.querySelectorAll('.ts-waiting__row');

        if (tomSelect.isOpen && card && !searched) {
            searched = true;
            cardHeight = card.offsetHeight;
            rowHeight = 0;
        }

        if (tomSelect.isOpen && (rowHeight === 0 || (isGrey && found.length > 0)) && rows.length > 0) {
            isGrey = found.length === 0;
            // The height most of the first rows have: a long name takes two lines
            const heights = Array.from(rows).slice(0, 12).map((row) => row.offsetHeight).sort((one, other) => one - other);
            rowHeight = heights.reduce((most, height) => (heights.filter((other) => other === height).length > heights.filter((other) => other === most).length ? height : most), heights[0]);
        }

        const height = Math.min(room - (card ? 0 : line), LIST_AT_MOST);

        if (height > LIST_AT_LEAST) {
            const covered = LIST_PADDING + (card ? cardHeight + CARD_SKIRT + LIST_PADDING : 0);
            content.style.setProperty('--ts-list-height', `${endInsideRow(height, covered, rowHeight, rows.length)}px`);
        } else {
            content.style.removeProperty('--ts-list-height');
        }
    };
    const measure = () => {
        const { control, dropdown, dropdown_content: content } = tomSelect;
        // In a window whose buttons stay in view, and in the scanner's sheet, the list ends where the fields end
        const fields = dropdown.closest(WINDOW_FIELDS);
        // A narrow window has the site's bar at its end (_phone-bar.scss), a window over the page lies over it
        const bar = dropdown.closest('.modal') ? 0 : Number.parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--page-end')) || 0;
        const end = Math.min(document.documentElement.clientHeight - bar, fields?.getBoundingClientRect().bottom ?? Infinity);
        const box = content.getBoundingClientRect();
        // The list of a bar at the bottom of the page opens upwards (_multiscan.scss): it has its own height
        room = box.top < control.getBoundingClientRect().top ? 0 : Math.floor(end - box.top - LIST_FREE_UNDER);
        line = Math.max(line, Math.ceil(dropdown.getBoundingClientRect().bottom - box.bottom));
        rowHeight = 0;
        searched = false;
        fit();
    };
    const stop = () => window.removeEventListener('resize', measure);

    tomSelect.on('dropdown_open', () => {
        measure();
        window.addEventListener('resize', measure);
    });
    tomSelect.on('dropdown_close', stop);
    tomSelect.on('destroy', stop);
    tomSelect.hook('after', 'refreshOptions', fit);
};

// Before anything is measured: the list has its final rows
const putSameNameFirst = (tomSelect, sameName) => {
    let before = null;
    let lastTyped = '';

    tomSelect.hook('before', 'refreshOptions', () => {
        before = tomSelect.activeOption;
    });
    tomSelect.hook('after', 'refreshOptions', () => {
        const content = tomSelect.dropdown_content;
        const typed = tomSelect.inputValue();
        const isNewText = typed !== lastTyped;
        lastTyped = typed;
        const { brand, all } = sameName(typed);
        // Also one the search left out, or one beyond the list's end
        const rows = all.map((value) => tomSelect.getOption(value, true)).filter(Boolean);
        tomSelect.dropdown.classList.toggle('has-that-name', brand !== null && rows.length > 0);

        if (rows.length === 0) {
            return;
        }

        content.querySelector(':scope > .no-results')?.remove();
        content.prepend(...rows);

        if (brand !== null) {
            content.querySelector(':scope > .create')?.remove();
        }

        // Not under the arrows of somebody who went on to another row
        if (isNewText || tomSelect.activeOption !== before || !content.contains(tomSelect.activeOption)) {
            tomSelect.setActiveOption(rows[0]);
            tomSelect.scroll(0, 'auto');
        }
    });
};

// Every picker that can add something new (Jan, 2026-12-04, brands and puzzles; collections, people and artists since): the real matches first, the first of them highlighted, so a tap at the
// top or Enter picks an existing puzzle; "Add as a new …" is the last row - on top it was the easy tap that created a
// duplicate. Without any match it stays the only row (and so the highlighted one). Tom Select always puts the row first
// and highlights the row after it (`addPrecedence` false); this moves it to the end once the list is built, nothing
// else - the create flow itself is untouched.
// Enter right after typing first builds the list of what was typed: Tom Select waits 300 ms after a keystroke
// (`refreshThrottle`), and a quick "flower⏎" met the list from before the typing and picked its first puzzle. Only Enter
// does it - building the list on every keystroke cost ~80 ms on a 6x slowed CPU for Ravensburger's 6,000 puzzles.
// Covered by tests/TomSelectCreateOptionScriptTest.php.
//
// `sameName` (brands: sameBrandName()) = what is there under the typed name: {brand, all}. It stands first and highlighted, whatever the
// search made of it, and with a `brand` nothing is offered to add. Only the row goes: `createFilter` would also keep a left field from
// taking that brand, and what was typed would be lost.
export const realMatchesFirst = (tomSelect, sameName = null) => {
    if (!tomSelect || tomSelect.realMatchesFirst === true) {
        return;
    }

    tomSelect.realMatchesFirst = true;

    if (sameName !== null) {
        putSameNameFirst(tomSelect, sameName);
    }

    // The card sticks to the bottom of the list (_tom-select.scss, `ts-create-last`): always in view without scrolling
    tomSelect.wrapper?.classList.add('ts-create-last');
    fitToRoom(tomSelect);

    // Tom Select scrolls the highlighted row into the list's full height - the bottom one would end up under the
    // sticky card. The same scroll, with the card's height, the white above it and the list's own padding under it taken off the
    // bottom - where the card is not sticky it covers nothing
    tomSelect.hook('instead', 'scrollToOption', (option, behavior) => {
        if (!option) {
            return;
        }

        const content = tomSelect.dropdown_content;
        const card = content.lastElementChild;
        const covers = card && card !== option && card.classList.contains('create') && getComputedStyle(card).position === 'sticky';
        const covered = covers ? card.offsetHeight + 9 + (Number.parseFloat(getComputedStyle(content).paddingBottom) || 0) : 0;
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
