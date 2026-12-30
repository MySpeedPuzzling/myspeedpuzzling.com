/**
 * The list behind ⋯ of a row in a long list (docs/design-system/action-lists.md "In a long list"). The row has only the numbers of
 * its lines (`data-lines`), every different line stands once in the page's `<template id="row-menu-lines">`, with placeholders for
 * ids and names (Services\\PuzzleRowMenus, where which lines a row has is decided). Put together when the list opens for the first
 * time; it stays then, its forms and answers need it.
 *
 * What a person typed goes in as text or as the value of an attribute, never as HTML.
 */
const PLACEHOLDER = /00000000-0000-7000-8000-0000000000a[1-5]|~puzzle-name~|~reserved-for~|~loan-with~/g;
const ADDRESSES = ['href', 'action'];
const NOTES = ['lines', 'item', 'offer', 'loan', 'person', 'reserved-for', 'loan-with', 'short-name', 'no-picture'];

/**
 * @param {HTMLElement} menu The `<ul class="action-list" data-lines>` of a row, or a list that has its lines
 * @returns {boolean} false: the page does not have these lines, so the list must not open - a list with a line missing would be wrong
 */
export function fillRowMenu(menu) {
    if (menu.dataset.lines === undefined) {
        return true;
    }

    const kept = document.getElementById('row-menu-lines');

    if (!(menu.dataset.lines.match(/\d+/g) ?? []).every((number) => kept?.content.children[number])) {
        return false;
    }

    const row = menu.closest('[data-puzzle-id]');
    const name = row.querySelector('.puzzle-row-name').textContent;
    const { item, offer, loan, person, reservedFor, loanWith, shortName = name } = menu.dataset;
    const values = {
        '00000000-0000-7000-8000-0000000000a1': row.dataset.puzzleId,
        '00000000-0000-7000-8000-0000000000a2': item,
        '00000000-0000-7000-8000-0000000000a3': offer,
        '00000000-0000-7000-8000-0000000000a4': loan,
        '00000000-0000-7000-8000-0000000000a5': person,
        '~puzzle-name~': name,
        '~reserved-for~': reservedFor,
        '~loan-with~': loanWith,
    };
    const linesOf = (numbers) => {
        const lines = document.createDocumentFragment();
        lines.append(...numbers.split(' ').filter(Boolean).map((number) => document.importNode(kept.content.children[number], true)));
        fill(lines, values, shortName);

        return lines;
    };

    const [own, shared] = menu.dataset.lines.split('|');
    const wrapper = menu.querySelector(':scope > [class^="puzzle-dropdown-actions-"]');

    // An answer may have replaced this part already, then it is newer than the page
    if (shared !== undefined && wrapper?.childElementCount === 0) {
        wrapper.append(linesOf(shared));
    }

    menu.prepend(linesOf(own));
    describe(menu, row, name, kept.dataset.close);
    // From now on it is a list like any other
    NOTES.forEach((note) => menu.removeAttribute(`data-${note}`));

    return true;
}

/**
 * Rows fetched later (far_rows.js) bring the different lines of their own lists, numbered from 0: each goes into the page's own
 * lines once, however many rows come, and the rows get the page's numbers.
 *
 * @param {DocumentFragment} answer
 * @param {HTMLElement} page Where the lines go when the page had none
 */
export function takeMenuLines(answer, page) {
    const theirs = answer.querySelector('#row-menu-lines');

    if (theirs === null) {
        return;
    }

    theirs.remove();
    let kept = document.getElementById('row-menu-lines');

    if (kept === null) {
        kept = theirs.cloneNode(false);
        page.append(kept);
    }

    const numbers = new Map([...kept.content.children].map((line, number) => [sameLine(line), number]));
    const pages = [...theirs.content.children].map((line) => {
        const said = sameLine(line);

        if (!numbers.has(said)) {
            numbers.set(said, kept.content.children.length);
            kept.content.append(document.importNode(line, true));
        }

        return numbers.get(said);
    });

    answer.querySelectorAll('[data-lines]').forEach((menu) => {
        menu.dataset.lines = menu.dataset.lines.replace(/\d+/g, (number) => String(pages[number]));
    });
}

// A form's token is written in another way every time, and is the same
const sameLine = (line) => line.outerHTML.replace(/(name="_token" value=")[^"]*/g, '$1');

function fill(lines, values, shortName) {
    const walker = document.createTreeWalker(lines, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);

    while (walker.nextNode()) {
        const node = walker.currentNode;

        if (node.nodeType === Node.TEXT_NODE) {
            node.data = node.data.replace(PLACEHOLDER, (placeholder) => values[placeholder] ?? '');

            continue;
        }

        for (const { name, value } of [...node.attributes]) {
            const filled = value.replace(PLACEHOLDER, (placeholder) => {
                // A question says a very long name shorter
                const own = name === 'data-turbo-confirm' && placeholder === '~puzzle-name~' ? shortName : values[placeholder] ?? '';

                return ADDRESSES.includes(name) ? encodeURIComponent(own) : own;
            });

            if (filled !== value) {
                node.setAttribute(name, filled);
            }
        }
    }
}

// What action_list/_attributes.html.twig prints where a list has its lines from the start: the row says all of it already
function describe(menu, row, name, close) {
    const picture = menu.hasAttribute('data-no-picture') ? null : row.querySelector('.puzzle-row-picture img');

    menu.setAttribute('aria-label', name);
    menu.dataset.listTitle = name;
    menu.dataset.listRow = name;
    menu.dataset.listNote = row.querySelector('.puzzle-row-meta').textContent.replace(/\s+/g, ' ').trim();
    menu.dataset.listClose = close;
    menu.setAttribute('data-native-prevent-pull-to-refresh', '');

    if (picture !== null) {
        menu.dataset.listPicture = picture.getAttribute('src');
    }
}
