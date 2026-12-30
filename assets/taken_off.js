/**
 * A card that left a list at one tap, and its way back with Undo (docs/features/undo.md). The page keeps the very card, so
 * Undo needs no new page: the reader keeps the place, the opened steps, the filters and the sort, and the card has
 * everything it had. Two Turbo Stream actions (turbo-stream-actions.js):
 *
 * - `take_off`: the card goes. With a template and `empties="<id of the list's container>"` the template (the empty state)
 *   takes the place of everything in the container, which is kept too.
 * - `put_back`: the server has the item back, so the card comes back. Nothing happens when it is on the page already.
 *
 * Every card is kept by its own id until the page goes: an answer can only ever bring back the card it names.
 */
import { giveFocus } from './give_focus.js';
import { whenPageIsReplaced } from './page_replaced.js';
import { keepsPlaceOnce } from './scroll_anchoring.js';

const kept = new Map();

const BOX = '[data-box-puzzles]';

whenPageIsReplaced(document, () => kept.clear());

export function takeOff(id, { empties = null, emptyState = null } = {}) {
    const card = document.getElementById(id);

    if (card === null) {
        return;
    }

    const list = card.parentElement;
    // The list's script takes a box apart when one of its puzzles goes (collection_filter_controller.js)
    const box = [...list.children].find((child) => child.matches(BOX) && holds(child, card.dataset.puzzleId)) ?? null;
    const container = empties === null ? null : document.getElementById(empties);
    const leaving = { card, box, list, order: [...list.children], container, rest: null };

    const focusGoes = isLost(document.activeElement) || card.contains(document.activeElement);

    card.remove();
    card.style.order = '';

    if (container !== null && emptyState !== null) {
        leaving.rest = document.createDocumentFragment();
        leaving.rest.append(...container.childNodes);
        container.append(emptyState);
    }

    kept.set(id, leaving);

    if (focusGoes) {
        focusNear(leaving);
    }
}

/** @returns {boolean} false = the page does not have it any more */
export function putBack(id) {
    const leaving = kept.get(id);
    kept.delete(id);

    if (document.getElementById(id) !== null) {
        return true;
    }

    if (leaving === undefined) {
        return false;
    }

    const { card, box, list, order, container, rest } = leaving;

    if (rest !== null && !list.isConnected && container.isConnected) {
        container.replaceChildren(rest);
    }

    if (!list.isConnected) {
        return false;
    }

    const seen = [...list.children].find((child) => child.getBoundingClientRect().bottom > 0) ?? null;
    const before = seen?.getBoundingClientRect().top;

    // The browser would move the page as well, or not at all (Safari): here it is said once
    keepsPlaceOnce();
    insert(card, list, order);

    if (box !== null && !box.isConnected) {
        insert(box, list, order);
    }

    card.querySelectorAll('input[type="checkbox"]').forEach((checkbox) => { checkbox.checked = false; });
    // Its place under the filter and the sort of the moment
    card.dispatchEvent(new CustomEvent('msp:put-back', { bubbles: true }));

    // Above what is on the screen: what the reader looks at stays where it is. A big list keeps it itself (rows_window.js)
    if (!list.hasAttribute('data-keeps-place') && seen !== null && card.getBoundingClientRect().top < 0) {
        window.scrollBy({ top: seen.getBoundingClientRect().top - before, behavior: 'instant' });
    }

    // The Undo goes with its message; a filter chosen since may hide the card
    if (isBusy(document.activeElement) === false) {
        if (isShown(card)) {
            giveFocus(nameIn(card));
        } else if (isLost(document.activeElement)) {
            focusNear(leaving);
        }
    }

    return true;
}

/**
 * The name of the card that took its place, else of the one before it, else of the first one on the screen, else the list with
 * nothing in it. A big list scrolled far away has none of the first two in the page, only empty places (rows_window.js).
 */
function focusNear({ card, list, order, container }) {
    const at = order.indexOf(card);
    const canTakeIt = (child) => child.parentElement === list && isShown(child) && nameIn(child) !== null;
    const near = [...order.slice(at + 1), ...order.slice(0, at).reverse()].find(canTakeIt)
        ?? [...list.children].find((child) => child.getBoundingClientRect().bottom > 0 && canTakeIt(child));
    const target = (near ? nameIn(near) : null) ?? container;

    if (target === container && container !== null) {
        container.tabIndex = -1;
    }

    giveFocus(target);
}

/** The puzzle's name, a person's; a hidden person has no link: the first thing in the row that can be tapped */
function nameIn(card) {
    return card.querySelector('.puzzle-row-name') ?? [...card.querySelectorAll('a, button')].find(isShown) ?? null;
}

function isShown(card) {
    return card.isConnected && card.style.display !== 'none' && (card.checkVisibility?.() ?? true);
}

/** Nowhere, or in the message with the Undo, which is about to go */
function isLost(element) {
    return element === null || element === document.body || element.closest('[data-toast-target="message"]') !== null;
}

/** Somebody is typing, or in a window */
function isBusy(element) {
    return element?.closest('input:not([type="checkbox"]), textarea, select, [contenteditable], .modal, dialog') != null;
}

/** Before the first of those that stood behind it and are still there */
function insert(node, list, order) {
    const next = order.slice(order.indexOf(node) + 1).find((child) => child.parentElement === list) ?? null;

    list.insertBefore(node, next);
}

function holds(box, puzzleId) {
    try {
        return JSON.parse(box.dataset.boxPuzzles).includes(puzzleId);
    } catch {
        return false;
    }
}
