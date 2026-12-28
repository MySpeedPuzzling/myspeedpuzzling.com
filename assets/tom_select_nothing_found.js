/**
 * "Nothing found for “…”" in the open list of a picker that takes no new name, in place of a list that silently shuts. The
 * words come from the input's `data-list-nothing-found` ("%query%" for what was typed, the form types); a picker without them
 * stays as it is - "Add as a new …" says it there.
 *
 * Symfony UX gives a picker on a text input `shouldLoad = () => false`: Tom Select then asks for `not_loading` on every look,
 * with hits or without, and never for `no_results`. A picker with a search of its own (competition_picker_controller.js) asks
 * for either.
 *
 * `known(query)`: the whole list is here, so nothing found is the truth - not while it is still coming, and not after it failed.
 */
export const sayNothingFoundInList = (options, input, known) => {
    const words = input?.dataset.listNothingFound;

    if (!words) {
        return;
    }

    const line = function ({ input: typed }) {
        const query = typed.trim();

        if (query === '' || this.currentResults.items.length > 0 || !known(query)) {
            return null;
        }

        const row = document.createElement('div');
        row.className = 'no-results ts-nothing-found';
        // As text, and through a function: "$&" in what was typed is no pattern
        row.textContent = words.replace('%query%', () => query);

        return row;
    };

    options.render = { ...options.render, not_loading: line, no_results: line };
};
