/**
 * Words that can be read in the light and no longer in the dark, in every state of the finished sheet - also the ones no page
 * shows to a test (chosen, pressed, under the mouse, over its limit, an error). For check-dark.js.
 *
 * It sees the ground and the word of ONE rule; when a state sets only one of them, the other comes from the rule without the
 * state. It does not see a ground that comes from a parent, a picture, a gradient or a custom property, nor `opacity`, nor the
 * sheets of libraries that come later (docs/design-system/dark.md).
 */
const postcss = require('postcss');

const LEAST = 3; // to one; the light look has places under 4.5 on purpose (white on coral)

/**
 * Known and left as they are, each with its reason. A line that is found no longer has to go from here: so the list stays true,
 * and a check that stops seeing anything turns red.
 */
const KNOWN = {
    '.results-desk-missing': 'the Results desk stays light until after 28 February 2027',
    '.valid-tooltip': 'from Bootstrap, no page has one',
    '.list-group-item-accent.list-group-item-action.active': 'from Bootstrap, no page chooses a row that has a colour',
    '.list-group-item-primary.list-group-item-action.active': 'from Bootstrap, no page chooses a row that has a colour',
    '.list-group-item-danger.list-group-item-action.active': 'from Bootstrap, no page chooses a row that has a colour',
    '.list-group-item-dark.list-group-item-action.active': 'from Bootstrap, no page chooses a row that has a colour',
    '.recap-icon-competition': 'no page has it any more',
    '.recap-icon-place': 'no page has it any more',
};

const NAMED = { white: [255, 255, 255, 1], black: [0, 0, 0, 1] };

function colour(value) {
    const text = value.replace(/!important/, '').trim().toLowerCase();

    if (NAMED[text]) {
        return NAMED[text];
    }

    const hex = text.match(/^#([0-9a-f]{3,8})$/)?.[1];

    if (hex) {
        const long = hex.length < 6 ? [...hex].map((c) => c + c).join('') : hex;
        const at = (i) => parseInt(long.slice(i, i + 2), 16);

        return [at(0), at(2), at(4), long.length === 8 ? at(6) / 255 : 1];
    }

    const numbers = text.match(/^rgba?\(([^)]+)\)$/)?.[1].split(/[\s,/]+/).filter(Boolean).map(parseFloat);

    return numbers?.length >= 3 && numbers.every(Number.isFinite) ? [numbers[0], numbers[1], numbers[2], numbers[3] ?? 1] : null;
}

const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3]));

function brightness(rgb) {
    const [r, g, b] = rgb.map((c) => (c / 255 <= 0.03928 ? c / 255 / 12.92 : ((c / 255 + 0.055) / 1.055) ** 2.4));

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function ratio(word, ground, behind) {
    const back = over(ground, behind);
    const [low, high] = [brightness(back), brightness(over(word, back))].sort((a, b) => a - b);

    return (high + 0.05) / (low + 0.05);
}

/** The same selector without the state of its last part: `.a.is-on:hover` => `.a`, `.b[aria-pressed="true"] > .c` stays */
function withoutState(selector) {
    const parts = selector.match(/^(.*[\s>+~])?([^\s>+~]+)$/s);

    if (!parts) {
        return selector;
    }

    const plain = parts[2].replace(/:(?:not|has|is|where)\((?:[^()]|\([^()]*\))*\)|\[[^\]]*\]|:(?!:)[a-z-]+(?:\([^)]*\))?/g, '').replace(/\.(?:is-[\w-]+|active|show|disabled|checked)(?![\w-])/g, '');

    return (parts[1] ?? '') + (plain || parts[2]);
}

/** place and selector => what the last rule there says about ground and word */
function looksOf(css) {
    const looks = new Map();

    postcss.parse(css).walkRules((rule) => {
        if (rule.parent.type === 'atrule' && /keyframes|print/.test(rule.parent.name + rule.parent.params)) {
            return;
        }

        const media = rule.parent.type === 'atrule' ? `@${rule.parent.name} ${rule.parent.params} ` : '';
        const said = {};

        rule.each((line) => {
            if (line.prop === 'color') {
                said.word = line.value;
            }

            if (line.prop === 'background' || line.prop === 'background-color') {
                said.ground = line.value;
            }
        });

        if (said.word === undefined && said.ground === undefined) {
            return;
        }

        for (const selector of rule.selectors) {
            looks.set(media + selector, { ...looks.get(media + selector), ...said, media, selector });
        }
    });

    return looks;
}

function answers(css, behind) {
    const looks = looksOf(css);
    const found = new Map();

    for (const [key, { media, selector, ...said }] of looks) {
        const plain = withoutState(selector);
        const base = { ...looks.get(plain), ...looks.get(media + plain) };
        const word = colour(said.word ?? base.word ?? '');
        const ground = colour(said.ground ?? base.ground ?? '');

        if (word && ground && ground[3] > 0) {
            found.set(key, { ratio: ratio(word, ground, behind), word: said.word ?? base.word, ground: said.ground ?? base.ground });
        }
    }

    return found;
}

/**
 * @param {string} lightCss
 * @param {string} darkCss the whole dark compile, not only what turns
 * @returns {{checked: number, lost: string[], gone: string[]}} lost: to repair; gone: known ones that are found no longer
 */
function wordsLostInTheDark(lightCss, darkCss) {
    let page;

    postcss.parse(darkCss).walkDecls(/-body-bg$/, (line) => {
        page ??= colour(line.value) ?? undefined;
    });

    if (!page) {
        throw new Error('The dark sheet gives the page no ground: the words cannot be checked.');
    }

    const light = answers(lightCss, [255, 255, 255]);
    const dark = answers(darkCss, page.slice(0, 3));
    const found = [...dark]
        .filter(([key, now]) => now.ratio < LEAST && light.get(key)?.ratio >= LEAST)
        .sort(([, a], [, b]) => a.ratio - b.ratio);

    return {
        checked: dark.size,
        lost: found.filter(([key]) => !(key in KNOWN)).map(([key, now]) => `${key.replace(/\s+/g, ' ')}: ${now.word} on ${now.ground} is `
            + `${now.ratio.toFixed(2)} : 1 in the dark (light ${light.get(key).ratio.toFixed(1)} : 1)`),
        gone: Object.keys(KNOWN).filter((key) => !found.some(([other]) => other === key)),
    };
}

module.exports = { wordsLostInTheDark, KNOWN, colour, over, ratio };
