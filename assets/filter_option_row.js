import { pickRow } from './pick_row.js';
import { chooseTranslation } from './translation_choice.js';

/**
 * A brand or an artist in the open list of a filter, as in the forms (docs/design-system/forms.md "The list under a field"): the logo or
 * the sign, the name, how many under it. What is chosen stays one line of text in the field.
 *
 * An option without a name of its own (a page rendered before, a list of something else) keeps its text: null.
 *
 * @param {'brand'|'artist'|''} kind
 * @param {{name?: string, count?: number, logo?: string}} option  `count` is a number, `message` says of what
 * @param {{message?: string, locale?: string}} words  "%count% puzzle|%count% puzzles" with all its forms: browser_translation()
 * @param {(value: string) => string} escape
 */
export function filterOptionRow(kind, option, words, escape) {
    if (kind === '' || typeof option.name !== 'string') {
        return null;
    }

    const count = Number(option.count);
    const said = Number.isFinite(count) ? (chooseTranslation(words.message, count, words.locale) ?? String(count)) : '';

    return `<div>${pickRow({
        kind,
        picture: option.logo ? `<img alt="" src="${escape(option.logo)}" loading="lazy" decoding="async">` : '',
        sign: kind === 'brand' && !option.logo ? 'brand' : '',
        name: escape(option.name),
        lines: [[said === '' ? '' : `<span class="no-highlight">${escape(said)}</span>`]],
    })}</div>`;
}
