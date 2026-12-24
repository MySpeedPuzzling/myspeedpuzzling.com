/**
 * The order chosen in the shared list (templates/filters/_sort.html.twig) of rows sorted in the browser: every line that can be
 * chosen carries `data-sort`, the chosen one `aria-current`.
 */
export function chosenSort(choices) {
    return choices.find((choice) => choice.getAttribute('aria-current') === 'true')?.dataset.sort ?? '';
}

/** Moves the tick and the words on the button; an order the page does not offer changes nothing */
export function markSort(choices, value) {
    const chosen = choices.find((choice) => choice.dataset.sort === value);

    if (chosen === undefined || value === chosenSort(choices)) return;

    const tick = choices.map((choice) => choice.querySelector('.action-list-icon > *')).find((icon) => icon !== null);

    choices.forEach((choice) => {
        if (choice === chosen) {
            choice.setAttribute('aria-current', 'true');
        } else {
            choice.removeAttribute('aria-current');
        }
    });

    if (tick) chosen.querySelector('.action-list-icon').append(tick);

    const words = chosen.closest('.filter-sort')?.querySelector('.filter-sort-words');
    if (words) words.textContent = chosen.textContent.trim();
}
