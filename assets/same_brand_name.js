import { foldSearchText } from './search_fold.js';

/**
 * Is what somebody typed the name of a brand that is there? The one place that decides it for the add form and the scanner: whether
 * "Add as a new brand" is offered at all, and what a typed name becomes when it is chosen or the field is left
 * (docs/features/brand-duplicates.md). The server compares capitals and spacing only (ManufacturerResolver).
 */
const asTyped = (name) => name.trim().replace(/\s+/g, ' ').toLowerCase();

// Without accents, punctuation and spaces: "dtoys" = "D-Toys" = "D. Toys". A name of nothing else ("???") is only itself
const bare = new Map();

function bareName(name) {
    let folded = bare.get(name);

    if (folded === undefined) {
        folded = foldSearchText(name).replace(/[^\p{L}\p{N}\p{M}]+/gu, '');

        // A list asks for each of its brands after every key
        if (bare.size > 20000) {
            bare.clear();
        }

        bare.set(name, folded);
    }

    return folded;
}

/**
 * @template T
 * @param {string} typed
 * @param {Array<[T, string]>} names [what stands for it, the name]
 * @returns {{brand: T|null, all: T[]}} `brand` = the one that is meant: spelled exactly so, else the only one of that name. With several
 *     nobody can know, and it is null; `all` has them, one that is only like it ("Trefl" for "Tref") is never among them
 */
export function sameBrandName(typed, names) {
    const wanted = asTyped(typed);

    if (wanted === '') {
        return { brand: null, all: [] };
    }

    const exact = names.find(([, name]) => asTyped(name) === wanted);

    if (exact) {
        return { brand: exact[0], all: [exact[0]] };
    }

    const wantedBare = bareName(typed);
    const all = wantedBare === '' ? [] : names.filter(([, name]) => bareName(name) === wantedBare).map(([value]) => value);

    return { brand: all.length === 1 ? all[0] : null, all };
}
