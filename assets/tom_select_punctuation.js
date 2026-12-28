import { foldSearchText, punctuationVariants } from './search_fold.js';

// A puzzle or a brand is found also with punctuation its name lacks: a typed "mr. bean" finds "Mr Bean", as in the search of the site
// (PuzzleSearchQuery, docs/features/puzzle-names/README.md "Punctuation key"). The other way round - "spiderman" for
// "Spider-Man" - is the options' own `loose` field (PuzzleChoicesBuilder, BrandChoicesBuilder), so the pickers that have it are the ones meant.
// Such a match stands below every match of the text as typed, whose order stays as it was.
// Tom Select looks for every word on its own, anywhere in a name: "u.s.a" as "u s a" would find each puzzle with these three
// letters somewhere. So a word needs 2 letters, only the last one may still be on its way ("mr. b"). "usa" is tried anyway.
// The site's search looks for the text as one piece and starts at 3 letters, for its index (PuzzleSearchQuery::MIN_VARIANT_LENGTH)
const MIN_LENGTH = 2;
const isWorthTrying = (variant) => variant.length >= MIN_LENGTH && variant.split(' ').slice(0, -1).every((word) => word.length >= MIN_LENGTH);
const AS_TYPED = 1000; // more than any score of Tom Select, which adds up shares of 1.5 times a weight of 3 at most

// Tom Select's `score` setting: called on its instance with the typed text, answers with the function that rates an option.
// `scoreOf` = how the picker rates a text by itself
export function scoreWithoutPunctuation(typed, scoreOf = (text) => this.getScoreFunction(text)) {
    const asTyped = scoreOf(typed);
    const variants = punctuationVariants(typed)
        .filter(isWorthTrying)
        .map((variant) => scoreOf(variant));

    if (variants.length === 0) {
        return asTyped;
    }

    return (option) => {
        const score = asTyped(option);

        return score > 0 ? AS_TYPED + score : Math.max(...variants.map((variant) => variant(option)));
    };
}

// Whether a picker's `searchField` has the field - a brand picker without it (the organiser forms) works as before
export const searchesWithoutPunctuation = (searchField) => Array.isArray(searchField) && searchField.some((searched) => searched?.field === 'loose');

const writings = (name) => {
    const folded = foldSearchText(name);

    return folded === '' ? [] : [folded, ...punctuationVariants(folded)];
};

/**
 * The only name that is the typed one but for its punctuation ("D.Toys" and "dtoys" for D-Toys): so a brand is not added a
 * second time. With two of them nobody can know which one is meant.
 *
 * @template T
 * @param {string} typed
 * @param {Array<[T, string]>} names [what stands for it, the name]
 * @returns {T|null}
 */
export function onlySameName(typed, names) {
    const wanted = new Set(writings(typed));
    const same = names.filter(([, name]) => writings(name).some((writing) => wanted.has(writing)));

    return same.length === 1 ? same[0][0] : null;
}

export const installPunctuationSearch = (root = document) => {
    root.addEventListener('autocomplete:pre-connect', ({ detail }) => {
        const options = detail?.options;

        if (searchesWithoutPunctuation(options?.searchField)) {
            // Symfony UX Autocomplete brings one of its own (it takes the HTML out of an option's text): asked for each
            // text, not replaced
            const own = options.score;

            options.score = typeof own === 'function'
                ? function (typed) { return scoreWithoutPunctuation.call(this, typed, (text) => own.call(this, text)); }
                : scoreWithoutPunctuation;
        }
    });
};
