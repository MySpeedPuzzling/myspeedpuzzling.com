/**
 * A box that gives up its shadow and its edge (or its round corners) because it stands in another box has to give up its ground as
 * well: in the light both are white and nobody sees it, in the dark a square of another colour stays behind its words. So a
 * rule that takes the one says something about the other. For check-dark.js.
 *
 * It does not see a ground in the card's colour on a box that never had an edge (docs/design-system/dark.md "The proof").
 */
const postcss = require('postcss');

/** Rules that need no ground, each with its reason. One that is found no longer has to go from here. */
const KNOWN = {
    '.stopwatch-puzzle-picker .ts-dropdown': 'an open list in a window: both are raised',
    '.filter-line-field .ts-dropdown': 'an open list in a window: both are raised',
    '.numbers--bare': 'only in a card, its cells have the card\'s ground',
    '.result-rows': 'on a phone, @include row-ground gives it the page\'s ground there',
    '.times-list': 'on a phone, @include row-ground gives it the page\'s ground there',
    '.wz-main .fold-body .field-group': 'only in the fold of a card',
    '.hf-moment-picture.is-fitted': 'a picture fills it',
    '.ns-ios .ns-group': 'its rows have the ground (.set-fields)',
};

const nothing = (value) => /^(0|none)(?:\s*!important)?$/.test(value ?? '');

/**
 * @param {string} css a whole sheet
 * @returns {{left: string[], gone: string[]}} left: to repair; gone: known ones that are found no longer
 */
module.exports.groundsLeftBehind = (css) => {
    const found = new Set();

    postcss.parse(css).walkRules((rule) => {
        const said = {};

        rule.each((line) => {
            if (line.type === 'decl') {
                said[line.prop] = line.value;
            }
        });

        if (nothing(said['box-shadow']) && (nothing(said.border) || nothing(said['border-radius'])) && !Object.keys(said).some((name) => /^background|-bg$/.test(name))) {
            rule.selectors.forEach((selector) => found.add(selector.replace(/\s+/g, ' ')));
        }
    });

    return {
        left: [...found].filter((selector) => !(selector in KNOWN)),
        gone: Object.keys(KNOWN).filter((selector) => !found.has(selector)),
    };
};
