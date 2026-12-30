/** The words over a field whose list fills a phone's screen, and the × beside them (list_over_keyboard.js, native_keyboard_fields_controller.js) */

import { listsFillTheScreen } from './list_end.js';

/** Three rows: with less left for the list the words make room */
const ROWS = 160;

/** Where a list ends inside a row, one and a bit of the next are enough, with "Add as a new …" under them; in rem, as the letters */
const LOW_ROWS = 7;

const labelOf = (input) => [...(input?.labels ?? [])].find((words) => words.offsetHeight > 1);

const least = () => (listsFillTheScreen() ? LOW_ROWS * (Number.parseFloat(getComputedStyle(document.documentElement).fontSize) || 16) : ROWS);

/**
 * How far the words over a picker ("Artist") reach above it, 0 = they do not go along. By the room alone, never by the list: nothing
 * may move again when results come
 *
 * @param {number} room  for words, field and list together
 */
export function wordsAbove(input, wrapper, room) {
    const field = wrapper.getBoundingClientRect();
    const label = labelOf(input);
    const height = label ? Math.ceil(field.top - label.getBoundingClientRect().top) : 0;

    return height > 0 && height <= 80 && room - height - (field.bottom - field.top) >= least() ? height : 0;
}

/**
 * The words went out of sight and the field says nothing itself ("Brand"): its name stands in it until it is left
 *
 * @param {number} top  where the part of the page that is seen starts
 */
export function nameInField(wrapper, input, top) {
    const tom = wrapper.previousElementSibling?.tomselect;
    const label = labelOf(input);

    if (!tom || !label || tom.settings.placeholder || tom.items.length > 0 || label.getBoundingClientRect().top >= top) {
        return;
    }

    const words = (label.querySelector('.field-label-words, .field-label-text') ?? label).cloneNode(true);
    words.querySelectorAll('.field-star').forEach((star) => star.remove());
    const before = tom.settings.placeholder;
    tom.settings.placeholder = words.textContent.trim();
    tom.inputState();
    input.addEventListener('blur', () => {
        tom.settings.placeholder = before;
        tom.inputState();
    }, { once: true });
}

const places = new WeakMap();

/** What stands where the × goes ("Change default" beside "Collection") makes room for it while the list is open */
function clearThePlace(wrapper, button) {
    const row = wrapper.previousElementSibling?.tomselect?.control_input?.labels?.[0]?.parentElement;
    const others = [...(row?.querySelectorAll('a, button') ?? [])].filter((other) => !wrapper.contains(other));
    const look = () => {
        const open = wrapper.classList.contains('dropdown-active');
        others.forEach((other) => { other.style.visibility = ''; });

        if (open) {
            const place = button.getBoundingClientRect();
            others.filter((other) => {
                const box = other.getBoundingClientRect();

                return box.right > place.left && box.left < place.right && box.bottom > place.top && box.top < place.bottom;
            }).forEach((other) => { other.style.visibility = 'hidden'; });
        }
    };
    const observer = new MutationObserver(look);
    observer.observe(wrapper, { attributes: true, attributeFilter: ['class'] });
    look();

    return () => {
        observer.disconnect();
        others.forEach((other) => { other.style.visibility = ''; });
    };
}

/** Seen while the list is open (_tom-select.scss). For a finger: the keyboard has "Done" or Back for it */
export function giveCloseButton(wrapper, onClose) {
    if (wrapper.querySelector(':scope > .ts-list-close')) {
        return;
    }

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn-close ts-list-close';
    button.tabIndex = -1;
    button.setAttribute('aria-label', document.body.dataset.listClose ?? '');
    button.addEventListener('click', onClose);
    wrapper.append(button);
    places.set(wrapper, clearThePlace(wrapper, button));
}

export function takeCloseButton(wrapper) {
    places.get(wrapper)?.();
    places.delete(wrapper);
    wrapper.querySelector(':scope > .ts-list-close')?.remove();
}

/** What was typed goes first: leaving a field with a new name in it adds that name */
export function closeList(wrapper) {
    const tom = wrapper.previousElementSibling?.tomselect;
    tom?.close();
    tom?.blur();
}
