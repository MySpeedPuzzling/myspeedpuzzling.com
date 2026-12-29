/**
 * The `:has()` rules of the site's sheet (assets/styles/app.scss) that cost time on every page, for HasRulesGuardTest.
 * WebKit goes through all of them for every element that comes into a page: a list of 150 puzzles has 22,000.
 *
 *   node assets/build/has-rules.js [folder of the site]     {"numbered": [selector, …], "bare": [selector, …]}
 *
 * numbered = counts siblings inside `:has()`; bare = looks inside it for "anything" (`> *`, `:not([hidden])`).
 * How long a page takes: assets/build/measure-put-in.swift.
 */
const path = require('path');
const { compile } = require('./compile-sheet.js');

/** What stands in every `:has(…)` of a selector, brackets inside it included */
const insides = (selector) => {
    const found = [];

    for (let start = selector.indexOf(':has('); start !== -1; start = selector.indexOf(':has(', start + 1)) {
        let depth = 0;
        let end = start + 4;

        for (; end < selector.length; end++) {
            depth += { '(': 1, ')': -1 }[selector[end]] ?? 0;

            if (depth === 0) {
                break;
            }
        }

        found.push(selector.slice(start + 5, end));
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

const find = (css) => {
    const numbered = new Set();
    const bare = new Set();

    require('postcss').parse(css).walkRules((rule) => rule.selectors.filter((selector) => selector.includes(':has(')).forEach((selector) => {
        const one = selector.replace(/\s+/g, ' ');
        insides(one).some(isNumbered) && numbered.add(one);
        insides(one).some(isBare) && bare.add(one);
    }));

    return { numbered: [...numbered].sort(), bare: [...bare].sort() };
};

module.exports = { find };

if (require.main === module) {
    const site = process.argv[2] ?? path.join(__dirname, '../..');
    process.stdout.write(JSON.stringify(find(compile(path.join(site, 'assets/styles/app.scss')))));
}
