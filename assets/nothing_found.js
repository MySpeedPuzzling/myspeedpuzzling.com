/**
 * What a list says when a script filtered or searched all of it away (templates/_nothing_found.html.twig): the server wrote
 * the sentences - for one filter, for two and so on, "%query%" for what was typed - the script only picks the right one.
 */
export function sayNothingFound(element, { filters = 0, query = '' }) {
    element.querySelectorAll('[data-nothing-found]').forEach((words) => {
        const sentences = JSON.parse(words.dataset.nothingFound);
        words.textContent = sentences[Math.min(Math.max(filters, 1), sentences.length) - 1].replace('%query%', () => query);
    });
}
