/**
 * A question opened by a tap: its button with the focus looks as always until a key is pressed, then the browser's focus
 * look is back (styles/_question.scss). Safari does not focus a clicked button and then takes every focus() of a script for
 * the keyboard's: Cancel would look chosen after a tap. For every window with the class `question` that a script opens itself,
 * and for the list at a cell of the participants sheet (its first line).
 */
let tapped = false;

if (typeof window !== 'undefined') {
    window.addEventListener('pointerdown', () => { tapped = true; }, true);
    window.addEventListener('keydown', () => {
        tapped = false;
        document.querySelectorAll('[data-tapped]').forEach((box) => box.removeAttribute('data-tapped'));
    }, true);
}

/** Right before the window opens */
export function markTapped(box) {
    box.toggleAttribute('data-tapped', tapped);
}
