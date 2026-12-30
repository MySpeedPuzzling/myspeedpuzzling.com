/**
 * One found entry of a picker's list, for the lists a script builds itself (artists, players): the same markup as
 * src/Value/PickRow.php, held equal by tests/PickRowParityTest.php. The look is _pick-row.scss.
 *
 * Everything passed in is HTML: what a player typed is escaped by the caller.
 *
 * @param {string} picture  HTML of the picture, '' for a list in which nothing has one
 * @param {string[][]} lines  facts by line, an empty fact is left out
 * @param {string} after  what stands beside the name
 */
export function pickRow({ kind, picture = '', name, lines = [], after = '' }) {
    const facts = lines
        .map((line) => line.filter((fact) => fact !== ''))
        .filter((line) => line.length > 0)
        .map((line) => `<span class="pick-row__facts"><span>${line.join('</span> <span>')}</span></span>`)
        .join('');

    return `<span class="pick-row pick-row--${kind}">${picture === '' ? '' : `<span class="pick-row__picture">${picture}</span>`}`
        + `<span class="pick-row__words"><span class="pick-row__name">${name}</span>${after}${facts}</span></span>`;
}
