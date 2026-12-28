/** Opens or closes one puzzler's folded finishes: the row, its list, and what a screen reader hears of it */
export function showFold(row, open) {
    row.querySelector('[data-notification-fold-target="list"]').hidden = !open;
    row.classList.toggle('is-open', open);
    row.querySelector('[data-notification-fold-target="toggle"]').setAttribute('aria-expanded', String(open));
}
