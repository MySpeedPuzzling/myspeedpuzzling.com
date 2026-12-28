import { punctuationVariants } from './search_fold.js';

// A puzzle is found also with punctuation its name lacks: a typed "mr. bean" finds "Mr Bean", as in the search of the site
// (PuzzleSearchQuery, docs/features/puzzle-names/README.md "Punctuation key"). The other way round - "spiderman" for
// "Spider-Man" - is the options' own `loose` field (PuzzleChoicesBuilder), so the pickers that have it are the ones meant.
// Such a match stands below every match of the text as typed, whose order stays as it was.
// "mr." finds "Mr Bean" while it is typed; a single letter ("c.") would only find half the brand. The site's search starts at
// 3, for its index (PuzzleSearchQuery::MIN_VARIANT_LENGTH) - here is none
const MIN_VARIANT_LENGTH = 2;
const AS_TYPED = 1000; // more than any score of Tom Select, which adds up shares of 1.5 times a weight of 3 at most

// Tom Select's `score` setting: called on its instance with the typed text, answers with the function that rates an option
export function scoreWithoutPunctuation(typed) {
    const asTyped = this.getScoreFunction(typed);
    const variants = punctuationVariants(typed)
        .filter((variant) => variant.length >= MIN_VARIANT_LENGTH)
        .map((variant) => this.getScoreFunction(variant));

    if (variants.length === 0) {
        return asTyped;
    }

    return (option) => {
        const score = asTyped(option);

        return score > 0 ? AS_TYPED + score : Math.max(...variants.map((variant) => variant(option)));
    };
}

export const installPunctuationSearch = (root = document) => {
    root.addEventListener('autocomplete:pre-connect', ({ detail }) => {
        const options = detail?.options;

        if (Array.isArray(options?.searchField) && options.searchField.some((searched) => searched?.field === 'loose')) {
            options.score ??= scoreWithoutPunctuation;
        }
    });
};
