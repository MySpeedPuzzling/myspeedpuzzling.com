/**
 * The colours of a level (components/_xp.scss .xp-level-band-*) in the finished dark sheet: can the ring, its rest and the tab be
 * seen on the page and on a card, and the tab's words be read? They are custom properties, which dark-words.js does not see. A new
 * band is checked by itself. For check-dark.js.
 */
const postcss = require('postcss');
const { colour, over, ratio } = require('./dark-words.js');

const RING = 3;
const TAB = 3; // the tab, or the edge it has instead
const WORDS = 4.5;
const REST = 1.8; // the rest of the circle: seen,
const ARC_OVER_REST = 2; // and clearly quieter than the arc

/** selector => its lines, the last one wins */
function rulesOf(css) {
    const rules = new Map();

    postcss.parse(css).walkRules((rule) => {
        if (rule.parent.type === 'root') {
            rule.selectors.forEach((selector) => {
                const said = rules.get(selector) ?? {};
                rule.each((line) => {
                    if (line.type === 'decl') {
                        said[line.prop] = line.value;
                    }
                });
                rules.set(selector, said);
            });
        }
    });

    return rules;
}

/** Every colour of a value: one, or the ends of a gradient */
const coloursIn = (value) => (value.match(/#[0-9a-f]{3,8}\b|rgba?\([^)]+\)/gi) ?? []).map(colour);

/**
 * @param {string} lightCss
 * @param {string} darkCss the whole dark compile, not only what turns
 * @returns {{checked: number, wrong: string[]}}
 */
function levelsHardToSee(lightCss, darkCss) {
    const light = rulesOf(lightCss);
    const dark = rulesOf(darkCss);
    const grounds = {
        page: colour(dark.get(':root')?.['--cz-body-bg'] ?? ''),
        card: colour(dark.get('.card')?.['--cz-card-bg'] ?? ''),
    };
    const bands = [...dark.keys()].filter((selector) => /^\.xp-level-band-\d+$/.test(selector));

    if (!grounds.page || !grounds.card || bands.length === 0) {
        throw new Error('The dark sheet has no page, no card or no level in it: the colours of the levels cannot be checked.');
    }

    const wrong = [];

    for (const band of bands) {
        const said = dark.get(band);
        const ring = [said['--xp-level-ring'], said['--xp-level-ring-to']].flatMap(coloursIn);
        const [rest] = coloursIn(said['--xp-level-track']);
        const tab = coloursIn(said['--xp-level-ink']);
        const [word] = coloursIn(said['--xp-level-ink-text']);
        const shadow = (dark.get(`${band} .xp-level-tab`)?.['box-shadow'] ?? '').replace(/var\((--[\w-]+)\)/g, (all, name) => said[name] ?? all);
        const [edge] = coloursIn(shadow);
        const least = (what, wanted, ratios) => {
            const found = Math.min(...ratios);

            if (!(found >= wanted) || !Number.isFinite(found)) {
                wrong.push(`${band}: ${what} has ${found.toFixed(2)} : 1 in the dark, it needs ${wanted}`);
            }
        };

        least('the words on the tab', WORDS, tab.map((ground) => ratio(word, ground, ground)));

        for (const [name, ground] of Object.entries(grounds)) {
            const seenRest = [...over(rest, ground), 1];

            least(`the ring on a ${name}`, RING, ring.map((arc) => ratio(arc, ground, ground)));
            least(`the rest of the circle on a ${name}`, REST, [ratio(seenRest, ground, ground)]);
            least(`the ring beside the rest of the circle on a ${name}`, ARC_OVER_REST, ring.map((arc) => ratio(arc, seenRest, seenRest)));
            least(`${edge ? "the tab's edge" : 'the tab'} on a ${name}`, TAB, (edge ? [edge] : tab).map((seen) => ratio(seen, ground, ground)));
        }

        // The round medal of "Level up" and the reveal (templates/xp/_level_medallion.html.twig) is white in every look
        const medal = { ...said, ...dark.get(`.lpr-emblem-art${band}`), white: dark.get(':root')['--cz-white'] };
        const inTheLight = { ...light.get(band), white: light.get(':root')['--cz-white'] };

        for (const name of ['white', '--xp-level-ring', '--xp-level-ring-to', '--xp-level-track']) {
            if (medal[name] !== inTheLight[name]) {
                wrong.push(`${band}: the round medal is white in the dark too, but its ${name} is ${medal[name]} instead of ${inTheLight[name]}`);
            }
        }
    }

    return { checked: bands.length, wrong };
}

module.exports = { levelsHardToSee };
