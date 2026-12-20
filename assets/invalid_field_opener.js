/**
 * A field the browser refuses (a wrong number) opens the folded part it stands in: the browser shows its message only beside
 * a field that is seen - in a closed <details> the button would do nothing without a word. Gives back the function that
 * stops it. A field hidden another way (a strategy not chosen) cannot be helped here: it must have no rule of the browser's.
 */
export function openFoldedPartsOfInvalidFields(form) {
    const open = ({ target }) => {
        for (let part = target.closest('details'); part !== null; part = part.parentElement.closest('details')) {
            part.open = true;
        }

        // At once: the page scrolls smoothly, and the browser closes its message while it scrolls
        if (target === [...form.elements].find(field => field.willValidate && !field.validity.valid)) {
            target.scrollIntoView({ block: 'center', behavior: 'instant' });
        }
    };

    // `invalid` does not bubble
    form.addEventListener('invalid', open, true);

    return () => form.removeEventListener('invalid', open, true);
}
