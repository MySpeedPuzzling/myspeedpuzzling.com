#!/usr/bin/env node
/**
 * Is app.css with a dark sheet over it - the purple one, the coral one - the same as the whole site compiled dark?
 * (docs/design-system/dark.md "The proof")
 * For every property of the whole sheet, not only for what some page shows: its lines have to come out in the same order from
 * the last file that has them. Then the same line wins on every element.
 * And can the words still be read in it, in every state (dark-words.js)? Does a box in a box leave its ground behind (box-grounds.js)?
 * Are the colours of the levels seen (level-colours.js)?
 *
 *   node assets/build/check-dark.js <folder>
 */
const path = require('path');
const postcss = require('postcss');
const { compile } = require('./compile-sheet.js');
const { groundsLeftBehind } = require('./box-grounds.js');
const { levelsHardToSee } = require('./level-colours.js');
const { wordsLostInTheDark, KNOWN } = require('./dark-words.js');
const { familyOf, rulesOf, place } = require('./only-what-turns.js');

async function sheet(css, file, whole = false) {
    const plugins = require('./postcss-plugins.js')({ file, whole });

    return (await postcss(plugins).process(css, { from: undefined })).root;
}

/** Family of properties => its lines in their order, with the rule each stands in. */
function linesByFamily(root) {
    const families = new Map();

    for (const rule of rulesOf(root)) {
        for (const line of rule.nodes.filter(({ type }) => type === 'decl')) {
            const family = familyOf(line.prop);

            if (!families.has(family)) {
                families.set(family, []);
            }

            families.get(family).push(`${place(rule)} { ${line.toString()} }`);
        }
    }

    return families;
}

/** One dark sheet over the light one: `dark` or `dark-coral` */
async function check(name, styles, lightFile, lightCss) {
    const darkFile = path.join(styles, `${name}.scss`);
    const darkCss = compile(darkFile);
    const [light, whole, dark] = (await Promise.all([
        sheet(lightCss, lightFile),
        sheet(darkCss, darkFile, true),
        sheet(darkCss, darkFile),
    ])).map(linesByFamily);
    const wrong = [];

    for (const [family, wanted] of whole) {
        const found = dark.get(family) ?? light.get(family) ?? [];
        const at = wanted.findIndex((line, index) => line !== found[index]);

        if (at !== -1 || found.length !== wanted.length) {
            wrong.push(`${family}: "${wanted[at] ?? 'nothing more'}" comes out as "${found[at] ?? 'nothing'}"`);
        }
    }

    console.log(`${name}: ${whole.size} kinds of properties, ${dark.size} of them turn, ${wrong.length} come out wrong.`);

    if (wrong.length > 0) {
        console.log(wrong.slice(0, 20).join('\n'));
        process.exitCode = 1;
    }

    const { checked, lost, gone } = wordsLostInTheDark(lightCss, darkCss);

    console.log(`${name}: ${checked} grounds with words on them, ${lost.length} hard to read only in the dark (${Object.keys(KNOWN).length} known ones stay).`);

    if (lost.length > 0 || gone.length > 0) {
        console.log([
            ...lost,
            ...(lost.length > 0 ? ['Take a colour by its job for the word or the ground (docs/design-system/colours-by-job.md).'] : []),
            ...gone.map((key) => `${key} is found no longer: take it off the list KNOWN in assets/build/dark-words.js.`),
        ].join('\n'));
        process.exitCode = 1;
    }

    const levels = levelsHardToSee(lightCss, darkCss);

    console.log(`${name}: ${levels.checked} colours of levels, ${levels.wrong.length} faults in the dark.`);

    if (levels.wrong.length > 0) {
        console.log(levels.wrong.join('\n'));
        process.exitCode = 1;
    }
}

async function main() {
    const styles = path.join(path.resolve(process.argv[2] ?? '.'), 'assets/styles');
    const lightFile = path.join(styles, 'app.scss');
    const lightCss = compile(lightFile);

    for (const name of ['dark', 'dark-coral']) {
        await check(name, styles, lightFile, lightCss);
    }

    const boxes = groundsLeftBehind(lightCss);

    if (boxes.left.length > 0 || boxes.gone.length > 0) {
        console.log([
            ...boxes.left.map((selector) => `${selector}: without its shadow and its edge it needs "background: none" too, or a square stays in the dark.`),
            ...boxes.gone.map((selector) => `${selector} is found no longer: take it off the list KNOWN in assets/build/box-grounds.js.`),
        ].join('\n'));
        process.exitCode = 1;
    }
}

main().catch((error) => {
    console.error(error.message);
    process.exitCode = 2;
});
