#!/usr/bin/env node
/**
 * Is app.css with the dark look over it the same as the whole site compiled dark? (docs/design-system/dark.md "The proof")
 * For every property of the whole sheet, not only for what some page shows: its lines have to come out in the same order from
 * the last file that has them. Then the same line wins on every element.
 *
 *   node assets/build/check-dark.js <folder>
 */
const path = require('path');
const postcss = require('postcss');
const { compile } = require('./compile-sheet.js');
const { familyOf, rulesOf, place } = require('./only-what-turns.js');

async function sheet(file, style) {
    const plugins = require('./postcss-plugins.js')({ file, style });

    return (await postcss(plugins).process(compile(file, 'expanded'), { from: undefined })).root;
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

async function main() {
    const styles = path.join(path.resolve(process.argv[2] ?? '.'), 'assets/styles');
    const [light, whole, dark] = (await Promise.all([
        sheet(path.join(styles, 'app.scss')),
        sheet(path.join(styles, 'dark.scss')),
        sheet(path.join(styles, 'dark.scss'), 'expanded'),
    ])).map(linesByFamily);
    const wrong = [];

    for (const [family, wanted] of whole) {
        const found = dark.get(family) ?? light.get(family) ?? [];
        const at = wanted.findIndex((line, index) => line !== found[index]);

        if (at !== -1 || found.length !== wanted.length) {
            wrong.push(`${family}: "${wanted[at] ?? 'nothing more'}" comes out as "${found[at] ?? 'nothing'}"`);
        }
    }

    console.log(`${whole.size} kinds of properties, ${dark.size} of them turn, ${wrong.length} come out wrong.`);

    if (wrong.length > 0) {
        console.log(wrong.slice(0, 20).join('\n'));
        process.exitCode = 1;
    }
}

main().catch((error) => {
    console.error(error.message);
    process.exitCode = 2;
});
