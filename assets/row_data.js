/**
 * What a row is called, from its data (its card's `dataset`): the puzzle - but a borrowed one on "Unsolved puzzles" its loan, for the
 * puzzle can be one's own as well and has two rows then (Results\UnsolvedPuzzleItem::rowKey()). A tick is about the puzzle.
 */
export const keyOfRow = ({ rowKey, puzzleId }) => rowKey ?? puzzleId;

/** Of new values for a row's data (its card's `dataset`) those that it says at all: nobody's row begins to say what it did not */
export const ofThoseSaid = (data, values) => Object.fromEntries(Object.entries(values).filter(([name]) => data[name] !== undefined));

/** The same on a card in the page (turbo-stream-actions.js `set_data`) */
export const setData = (card, values) => {
    if (card !== null) Object.assign(card.dataset, ofThoseSaid(card.dataset, values));
};
