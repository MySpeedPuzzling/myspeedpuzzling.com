/** A bag nobody added yet: no puzzle of the catalogue, so it has no history to compare with */
export const NEW_BAG = 'new';

const answer = (form) => form?.querySelector('[name="bag_answer"]:checked')?.value === 'bag' ? form.querySelector('[name="bag"]:checked') : null;

/**
 * "What did you solve?" of the result form (bag_question/_question.html.twig): the puzzle the result is really about when one
 * bag was solved - its id, or NEW_BAG also while it is not said which. Null = the puzzle the form holds.
 */
export const pickedBag = (form) => form?.querySelector('[name="bag_answer"]:checked')?.value === 'bag' ? answer(form)?.value ?? NEW_BAG : null;

/** Its pieces, 0 while they are not known. Null = those of the puzzle the form holds */
export function piecesOfPickedBag(form) {
    if (pickedBag(form) === null) {
        return null;
    }

    const typed = form.querySelector('[name="bag_pieces"]')?.value.replace(/\D/g, '');

    return parseInt(answer(form)?.dataset.pieces ?? typed, 10) || 0;
}
