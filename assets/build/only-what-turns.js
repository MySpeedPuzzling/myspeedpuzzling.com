/**
 * The dark look as a file that lies over the light one (assets/styles/dark.scss, docs/design-system/dark.md).
 *
 * dark.scss is the whole site compiled once more with dark values: the same rules in the same order, other colours. Of those
 * 1.4 MB only what turns is needed. Writing just the changed lines would be wrong: `.btn` turns, `.btn-primary` after it does
 * not, and the dark `.btn` would now come last and win. So for every property that turns anywhere (the background, the colour
 * of words, …) ALL its lines are written, in their order. Then the last one that fits an element is the same as in the whole file.
 *
 * It stops the build when that cannot be promised: the two compiles have other rules, or a property turns that is not in the lists below.
 */
const path = require('path');
const postcss = require('postcss');
const { compile } = require('./compile-sheet.js');

/** A shorthand sets the others back, so they stay together. */
const TOGETHER = [
    ['border', /^border(?!-(?:radius|collapse|spacing|(?:top|bottom|start|end)-(?:left|right|start|end)-radius)$)/],
    ['background', /^background/],
    ['outline', /^outline(?!-offset$)/],
    ['text-decoration', /^text-decoration/],
    ['text-emphasis', /^text-emphasis/],
    ['column-rule', /^column-rule/],
    ['mask', /^mask/],
];
const ALONE = new Set([
    'color', 'fill', 'stroke', 'stop-color', 'opacity', 'fill-opacity', 'box-shadow', 'text-shadow', 'filter', 'backdrop-filter',
    'caret-color', 'accent-color', 'scrollbar-color', 'text-fill-color', 'tap-highlight-color', 'color-scheme',
]);

function familyOf(property) {
    if (property.startsWith('--')) {
        return property;
    }

    const name = property.toLowerCase().replace(/^-(?:webkit|moz|ms|o)-/, '');
    const together = TOGETHER.find(([, pattern]) => pattern.test(name));

    return together === undefined ? name : together[0];
}

const isKeyframes = (node) => node.type === 'atrule' && /keyframes$/i.test(node.name);

function around(rule) {
    const chain = [];

    for (let node = rule.parent; node && node.type !== 'root'; node = node.parent) {
        chain.unshift(node);
    }

    return chain;
}

const place = (rule) => [...around(rule).map((node) => (node.type === 'atrule' ? `@${node.name} ${node.params}` : node.selector)), rule.selector].join(' > ');
const lines = (rule) => rule.nodes.filter((node) => node.type === 'decl');
const same = (a, b) => a.value === b.value && Boolean(a.important) === Boolean(b.important);

/** Rules with lines of their own, without those inside @keyframes: these belong to their animation. */
function rulesOf(root) {
    const rules = [];
    root.walkRules((rule) => {
        if (lines(rule).length > 0 && !around(rule).some(isKeyframes)) {
            rules.push(rule);
        }
    });

    return rules;
}

/** The dark sheet has every rule of the light one, in its order; what it has more is its own. */
function pairs(light, dark) {
    const lightRules = rulesOf(light);
    const found = [];
    let next = 0;

    for (const rule of rulesOf(dark)) {
        const twin = lightRules[next];
        const isTwin = twin !== undefined && place(twin) === place(rule) && lines(twin).map(({ prop }) => prop).join() === lines(rule).map(({ prop }) => prop).join();

        found.push([isTwin ? twin : null, rule]);
        next += isTwin ? 1 : 0;
    }

    if (next < lightRules.length) {
        throw new Error(`The dark look may change values only, but this rule is not the same there: ${place(lightRules[next])}`);
    }

    return found;
}

function onlyWhatTurns(light, dark) {
    const all = pairs(light, dark);
    const turning = new Set();

    for (const [twin, rule] of all) {
        lines(rule).forEach((line, index) => {
            if (twin === null || !same(lines(twin)[index], line)) {
                const family = familyOf(line.prop);

                if (!family.startsWith('--') && !ALONE.has(family) && !TOGETHER.some(([name]) => name === family)) {
                    throw new Error(`"${line.prop}" turns with the look (${place(rule)}). Is it part of a shorthand? Add it to TOGETHER or ALONE in ${path.basename(__filename)}.`);
                }

                turning.add(family);
            }
        });
    }

    dark.walkDecls(/^all$/i, (line) => {
        throw new Error(`"all" sets every property back, this step cannot follow that: ${place(line.parent)}`);
    });

    const result = postcss.root();

    const put = (rule, wanted) => {
        let into = result;

        for (const node of around(rule)) {
            const last = into.last;

            if (last?.type === 'atrule' && last.name === node.name && last.params === node.params) {
                into = last;
            } else {
                const copy = node.clone({ nodes: [] });
                into.append(copy);
                into = copy;
            }
        }

        const copy = rule.clone({ nodes: [] });
        copy.append(wanted.map((line) => line.clone()));
        into.append(copy);
    };

    for (const [, rule] of all) {
        const wanted = lines(rule).filter((line) => turning.has(familyOf(line.prop)));

        if (wanted.length > 0) {
            put(rule, wanted);
        }
    }

    // An animation is replaced as a whole or not at all
    const lightAnimations = new Set();
    light.walkAtRules((rule) => isKeyframes(rule) && lightAnimations.add(rule.toString()));
    dark.walkAtRules((rule) => {
        if (isKeyframes(rule) && !lightAnimations.has(rule.toString())) {
            result.append(rule.clone());
        }
    });

    if (result.nodes.length === 0) {
        throw new Error('The dark look is empty: the page would take an empty sheet for a broken one and load again and again.');
    }

    return { result, turning };
}

const plugin = ({ file, style }) => ({
    postcssPlugin: 'only-what-turns',
    Once(dark) {
        const light = postcss.parse(compile(path.join(path.dirname(file), 'app.scss'), style));
        const { result } = onlyWhatTurns(light, dark);

        dark.removeAll();
        dark.append(result.nodes);
    },
});
plugin.postcss = true;

module.exports = plugin;
module.exports.onlyWhatTurns = onlyWhatTurns;
module.exports.familyOf = familyOf;
module.exports.rulesOf = rulesOf;
module.exports.place = place;
