/**
 * Where the list under a field ends on a touch screen (docs/design-system/forms.md "The list under a field", LISTS_TO_KEYBOARD):
 * inside a row, whatever the rows' height, so that everybody sees that more follows - a phone shows no scroll bar. For the website
 * (list_over_keyboard.js) and the apps (native_keyboard_fields_controller.js) alike. With a mouse: `fitToRoom()` in tom_select_create_option.js.
 */

/** base.html.twig says it (Services\ListsToKeyboard): never on the pages that stay as they are until the online events are over */
export const listsFillTheScreen = () => document.body.classList.contains('lists-to-keyboard');

/** The part of a window or of the scanner's sheet that scrolls: a list ends there, never behind the buttons under it */
export const WINDOW_FIELDS = '.modal-dialog-scrollable .modal-body, .multiscan-sheet-body';

/** Never higher than this, also with the keyboard closed */
export const LIST_AT_MOST = 480;

/** So much of the last row shows: less looks like a line, more like a whole one */
const FROM = 1 / 3;
const TO = 1 / 2;
const PEEK = 0.45;

/**
 * @param {number} room  as high as it may be at most
 * @param {{top: number, bottom: number, last?: boolean}[]} rows  from the list's own top; `last` = "Add as a new …" where it scrolls with
 *     the rows: its words are seen even when its end is not
 * @param {number} pinned  what stays in view at the list's end and shows no rows
 */
export function listHeight(room, rows, pinned = 0) {
    const free = room - pinned;
    const at = rows.findIndex((row) => row.bottom > free);

    if (at < 1) {
        return room;
    }

    const seen = (free - rows[at].top) / (rows[at].bottom - rows[at].top);

    if (rows[at].last && seen >= FROM) {
        return room;
    }

    const inside = (row) => Math.floor(row.top + PEEK * (row.bottom - row.top) + pinned);

    if (seen > TO) {
        return inside(rows[at]);
    }

    // The first row stays whole
    return seen < FROM && at > 1 ? inside(rows[at - 1]) : room;
}

const px = (value) => Number.parseFloat(value) || 0;

function measured(content, room) {
    const start = content.getBoundingClientRect().top - content.scrollTop;
    const card = content.querySelector('.create');
    const look = card ? getComputedStyle(card) : null;
    const stays = look?.position === 'sticky';
    const rows = [];

    for (const row of content.querySelectorAll('.option, .ts-waiting__row, .create')) {
        if (row === card && stays) {
            continue;
        }

        const { top, bottom } = row.getBoundingClientRect();
        rows.push({ top: top - start, bottom: bottom - start, last: row === card });

        if (bottom - start > room) {
            break;
        }
    }

    return {
        rows,
        pinned: stays ? Math.ceil(card.getBoundingClientRect().height + px(look.marginTop) + px(look.marginBottom) + px(getComputedStyle(content).paddingBottom)) : 0,
    };
}

/**
 * The line under the rows that explains the picker (tom_select_list_help.js) is left out where fewer than two whole rows would stand
 * above it: "Add as a new …" says the same as soon as somebody types. Returns the room the rows have then
 *
 * @param {number} room  beside what is seen under the rows now
 */
export function roomBesideHelp(content, room) {
    const dropdown = content.parentElement;
    const line = dropdown.querySelector(':scope > .ts-list-help');

    if (!line) {
        return room;
    }

    const wasOut = dropdown.classList.contains('is-without-help');
    dropdown.classList.remove('is-without-help');
    // 0 while "Add as a new …" is in the list
    const height = line.offsetHeight;
    const beside = wasOut ? room - height : room;

    if (height === 0) {
        return beside;
    }

    const { rows, pinned } = measured(content, beside);
    const end = listHeight(beside, rows, pinned);

    if (rows.slice(0, 2).every((row) => row.bottom <= end)) {
        return beside;
    }

    dropdown.classList.add('is-without-help');

    return beside + height;
}

/**
 * Gives a list this room. "Add as a new …" stays in view under the rows; where that would leave less than one row and a bit of the
 * next, it gets lower (`is-low`), and in the lowest list it comes after the last row (`is-lowest`, _tom-select.scss)
 */
export function fitList(content, room) {
    content.classList.remove('is-low', 'is-lowest');
    let { rows, pinned } = measured(content, room);

    for (const look of ['is-low', 'is-lowest']) {
        if (pinned === 0 || rows.length < 2 || room - pinned >= rows[1].top + FROM * (rows[1].bottom - rows[1].top)) {
            break;
        }

        content.classList.add(look);
        ({ rows, pinned } = measured(content, room));
    }

    content.style.maxHeight = `${listHeight(room, rows, pinned)}px`;
}
