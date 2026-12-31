/**
 * The `:has()` rules of the site's sheet (assets/styles/app.scss) that cost time on every page, for HasRulesGuardTest.
 * WebKit goes through all of them for every element that comes into a page: a list of 150 puzzles has 22,000. Chrome keeps ONE
 * list of everything that is styled behind a `:has()` and styles all of it again at any change it cannot rule out: a button
 * that is disabled, an element put in (docs/design-system/long-lists.md "What a change costs").
 *
 *   node assets/build/has-rules.js [folder of the site]     {"numbered": [selector, …], "bare": […], "nameless": […], "times": […]}
 *
 * numbered = counts siblings inside `:has()`; bare = looks inside it for "anything" (`> *`, `:not([hidden])`);
 * nameless = what is styled behind the `:has()` has no class, id or attribute (`:has(…) > *`, `:has(…) > span`);
 * times = it has a name, but one that every row of a list of times carries (`:has(…) > .times-people`): hundreds of elements.
 * How long a page takes: assets/build/measure-put-in.swift.
 */
const path = require('path');
const { compile } = require('./compile-sheet.js');

/** Where the bracket that opens here closes */
const closing = (selector, start) => {
    let depth = 0;
    let end = start;

    for (; end < selector.length; end++) {
        depth += { '(': 1, ')': -1 }[selector[end]] ?? 0;

        if (depth === 0) {
            break;
        }
    }

    return end;
};

/** What stands in every `:has(…)` of a selector, brackets inside it included */
const insides = (selector) => {
    const found = [];

    for (let start = selector.indexOf(':has('); start !== -1; start = selector.indexOf(':has(', start + 1)) {
        found.push(selector.slice(start + 5, closing(selector, start + 4)));
    }

    return found;
};

/** Cuts at a character that stands in no bracket */
const cut = (selector, at) => {
    const parts = [''];
    let depth = 0;

    for (const character of selector) {
        depth += { '(': 1, '[': 1, ')': -1, ']': -1 }[character] ?? 0;

        if (depth === 0 && at.includes(character)) {
            parts.push('');
        } else {
            parts[parts.length - 1] += character;
        }
    }

    return parts.map((part) => part.trim()).filter((part) => part !== '');
};

const isNumbered = (inside) => /:nth-(?:last-)?(?:child|of-type)\(/.test(inside);
// A name of its own (class, id, element, attribute) is thrown out at once, "anything" is not
const isBare = (inside) => cut(inside, ',').some((one) => /^[*:]/.test(cut(one, ' >+~').pop() ?? ''));

/**
 * A class, an id or an attribute of its own. Inside `:is()` / `:where()` every choice needs one, and no element name may stand
 * before it (`span:where(.name)` still counts as `span`); what other brackets say is no name
 */
const isNamed = (compound, element = /^[a-z]/i.test(compound)) => {
    const open = compound.indexOf('(');

    if (open === -1) {
        return /[.#[]/.test(compound);
    }

    const close = closing(compound, open);
    const before = compound.slice(0, open);

    return /[.#[]/.test(before)
        || (!element && /^:(?:is|where)$/.test(before) && cut(compound.slice(open + 1, close), ',').every((choice) => isNamed(cut(choice, ' >+~').pop() ?? '')))
        || isNamed(compound.slice(close + 1), element);
};

/** What is styled, when the `:has()` stands at an element before it */
const behindHas = (selector) => {
    const parts = cut(selector, ' >+~');

    return parts.slice(0, -1).some((part) => part.includes(':has(')) ? parts[parts.length - 1] : null;
};

const isNameless = (selector) => {
    const styled = behindHas(selector);

    return styled !== null && !isNamed(styled);
};

const isPartOfTimes = (selector) => /\.times-/.test(behindHas(selector) ?? '');

const find = (css) => {
    const numbered = new Set();
    const bare = new Set();
    const nameless = new Set();
    const times = new Set();

    require('postcss').parse(css).walkRules((rule) => rule.selectors.filter((selector) => selector.includes(':has(')).forEach((selector) => {
        const one = selector.replace(/\s+/g, ' ');
        insides(one).some(isNumbered) && numbered.add(one);
        insides(one).some(isBare) && bare.add(one);
        isNameless(one) && nameless.add(one);
        isPartOfTimes(one) && times.add(one);
    }));

    return { numbered: [...numbered].sort(), bare: [...bare].sort(), nameless: [...nameless].sort(), times: [...times].sort() };
};

module.exports = { find, isNameless };

if (require.main === module) {
    const site = process.argv[2] ?? path.join(__dirname, '../..');
    process.stdout.write(JSON.stringify(find(compile(path.join(site, 'assets/styles/app.scss')))));
}
