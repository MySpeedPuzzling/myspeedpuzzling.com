/** Of new values for a row's data (its card's `dataset`) those that it says at all: nobody's row begins to say what it did not */
export const ofThoseSaid = (data, values) => Object.fromEntries(Object.entries(values).filter(([name]) => data[name] !== undefined));

/** The same on a card in the page (turbo-stream-actions.js `set_data`) */
export const setData = (card, values) => {
    if (card !== null) Object.assign(card.dataset, ofThoseSaid(card.dataset, values));
};
