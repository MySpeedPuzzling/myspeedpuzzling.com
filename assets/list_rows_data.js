/**
 * Unpacks a list's data (Services\CollectionListData): a row's data has the names and the values of its card's data attributes,
 * so whatever reads a card's `dataset` (list_rows.js) reads this as well. What the card does not say is missing here too.
 *
 * null = an answer of another version, or none at all: the page says that it is out of date (far_rows.js), it never loads itself again.
 */
const VERSION = 1;

/** @returns {null|{rows: Object[], boxes: {id: string, name: string, search: string, puzzles: string[]}[]}} in the page's own order */
export const unpackRows = (answer) => {
    if (answer?.v !== VERSION || !Array.isArray(answer.ids)) {
        return null;
    }

    const { ids, names, search, pieces, brands, brand, eans, artists, by, solved, lent, ownerSolved, tiers, scores, wishes, comments, people, boxes, rowKeys } = answer;
    const artistsOf = (at) => (by[at] === 0 ? [] : by[at].map((index) => artists[index]));

    const rows = ids.map((puzzleId, at) => {
        const [manufacturer, foldedBrand] = brand[at] === null ? ['', ''] : brands[brand[at]];
        const theirs = artistsOf(at);

        return {
            puzzleId,
            ...(rowKeys?.[at] === undefined ? {} : { rowKey: rowKeys[at] }),
            piecesCount: String(pieces[at]),
            search: search[at] + (brand[at] === null ? '' : `${foldedBrand}\n`) + theirs.map(([, , lines]) => lines).join(''),
            artists: JSON.stringify(theirs.map(([id, name]) => ({ id, name }))),
            manufacturer,
            brand: foldedBrand,
            name: names[at] ?? search[at].slice(0, search[at].indexOf('\n')),
            ean: eans[at],
            ...(solved === undefined ? {} : { solved: solved[at] }),
            ...(lent === undefined ? {} : { lent: lent[at] }),
            ...(ownerSolved === undefined ? {} : { ownerSolved: ownerSolved[at] }),
            ...(tiers === undefined ? {} : { difficultyTier: tiers[at], difficultyScore: scores[at] }),
            ...(comments === undefined ? {} : { comment: comments[at] ?? '' }),
            ...(people === undefined ? {} : { people: people[at] ?? '' }),
            ...(wishes === undefined ? {} : { offers: String(wishes[at][0]), shipsToMe: String(wishes[at][1]), favorites: String(wishes[at][2]), organizations: String(wishes[at][3] ?? 0) }),
        };
    });

    return { rows, boxes: boxes.map(([id, name, boxSearch, puzzles]) => ({ id, name, search: boxSearch, puzzles: puzzles.map((index) => ids[index]) })) };
};
