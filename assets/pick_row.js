/**
 * One found entry of a picker's list, for the lists a script builds itself (artists, players, the scanner's brands): the same markup as
 * src/Value/PickRow.php, held equal by tests/PickRowParityTest.php. The look is _pick-row.scss.
 *
 * Everything passed in is HTML: what a player typed is escaped by the caller.
 *
 * @param {string} picture  HTML of the picture, '' for a list in which nothing has one
 * @param {string} sign  what stands in the picture's place without one: 'brand' or 'event' (PickRow::SIGNS)
 * @param {string[][]} lines  facts by line, an empty fact is left out
 * @param {string} after  what stands beside the name
 */
export function pickRow({ kind, picture = '', sign = '', name, lines = [], after = '' }) {
    const facts = lines
        .map((line) => line.filter((fact) => fact !== ''))
        .filter((line) => line.length > 0)
        .map((line) => `<span class="pick-row__facts"><span>${line.join('</span> <span>')}</span></span>`)
        .join('');
    const place = sign === ''
        ? (picture === '' ? '' : `<span class="pick-row__picture">${picture}</span>`)
        : `<span class="pick-row__picture pick-row__picture--sign"><svg aria-hidden="true"><use href="#own-icon-${sign}"/></svg></span>`;

    return `<span class="pick-row pick-row--${kind}">${place}`
        + `<span class="pick-row__words"><span class="pick-row__name">${name}</span>${after}${facts}</span></span>`;
}
