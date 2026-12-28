/**
 * The look chosen on this phone (docs/features/dark-mode.md): the word in the cookie `msp_look`, which choose_appearance
 * sets. Without it, or with a word nobody knows, `auto` - the same answer as SpeedPuzzling\Web\Value\AppearanceCookie.
 */
export function chosenAppearance(cookies) {
    const [, word] = `; ${cookies}`.match(/; msp_look=([^;]*)/) ?? [];

    return ['light', 'dark'].includes(word) ? word : 'auto';
}
