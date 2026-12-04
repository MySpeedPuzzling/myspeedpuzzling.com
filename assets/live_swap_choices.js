// What a visitor chose inside a live-swapped table area (the public league page's division tabs, its "How scoring
// works" and the grid's sideways scroll - templates/league/_tables.html.twig) survives the swap. Shared by the two DOM
// adapters of assets/standing_live.js: the standing/league page controller and the embed.
//
// A radio's checked state and a <details>' open state live partly in properties, partly in attributes: before the
// fresh HTML is compared with what the page shows, both sides get the visitor's choices as attributes - an unchanged
// table stays unchanged (no swap, no "Updated at"), a changed one comes in with the same tab and the same open parts.

/**
 * Writes the current choices of `current` as attributes onto `current` itself and onto `next` (a parsed element of
 * the fresh answer). Radios are matched by id, <details> by their order.
 */
export function carryChoices(current, next) {
    current.querySelectorAll('input[type="radio"]').forEach((radio) => {
        radio.toggleAttribute('checked', radio.checked);

        if (radio.checked && radio.id !== '') {
            const twin = next.querySelector(`input[type="radio"][id="${CSS.escape(radio.id)}"]`);

            if (twin !== null) {
                // toggleAttribute keeps an attribute that is there in its place - the serialised HTML stays comparable
                next.querySelectorAll(`input[type="radio"][name="${CSS.escape(twin.name)}"]`).forEach((other) => other.toggleAttribute('checked', other === twin));
            }
        }
    });

    const open = [...current.querySelectorAll('details')].map((details) => details.open);
    current.querySelectorAll('details').forEach((details) => details.toggleAttribute('open', details.open));
    next.querySelectorAll('details').forEach((details, index) => details.toggleAttribute('open', open[index] === true));
}

/**
 * Remembers the sideways scroll of the scrolling parts (`selector`) of `container`; the returned function puts it back
 * after the swap.
 */
export function keepScroll(container, selector = '[data-league-grid]') {
    const positions = [...container.querySelectorAll(selector)].map((element) => element.scrollLeft);

    return () => {
        container.querySelectorAll(selector).forEach((element, index) => {
            if (positions[index]) {
                element.scrollLeft = positions[index];
            }
        });
    };
}
