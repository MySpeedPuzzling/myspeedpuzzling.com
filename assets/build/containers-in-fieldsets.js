/**
 * Size containers (`container-type`) that stand in a `<fieldset>` or are one, for ContainersInFieldsetsGuardTest. Chromium gives
 * such a box the height 0 when something above it comes or goes in the moment something inside it changes: the list is gone and
 * what follows moves up. Safari does not.
 *
 *   node assets/build/containers-in-fieldsets.js [folder of the site]     ["names-editor | admin/puzzle_box_change.html.twig", …]
 *
 * Read from the templates and what they include, six deep: a name of a template or a class that is put together is not followed.
 */
const fs = require('fs');
const path = require('path');
const { compile } = require('./compile-sheet.js');

/** The classes of every container; `.list > *` is known by the list */
const containers = (css) => {
    const found = new Map();

    require('postcss').parse(css).walkDecls(/^container(-type)?$/, (declaration) => {
        if (!/\b(inline-)?size\b/.test(declaration.value.split('/').pop())) {
            return;
        }

        declaration.parent.selectors.forEach((selector) => {
            const compounds = selector.replace(/:[a-z-]+\([^()]*(\([^()]*\)[^()]*)*\)/g, '').split(/[\s>+~]+/);
            const named = compounds.map((compound) => compound.match(/\.[\w-]+/g)).filter(Boolean);
            // Every card has a body: it is known by what it stands in
            const classes = named.slice(named[named.length - 1]?.[0] === '.card-body' ? -2 : -1).flat();
            classes.length > 0 && found.set(classes.join(''), classes.map((name) => name.slice(1)));
        });
    });

    return [...found.values()];
};

const isIn = (text, name) => new RegExp(`(?:^|[^\\w-])${name}(?![\\w-])`).test(text);

const find = (site, css) => {
    const templates = path.join(site, 'templates');
    const all = containers(css);
    const read = (name) => {
        const file = path.join(templates, name);

        return fs.existsSync(file) ? fs.readFileSync(file, 'utf8').replace(/\{#[\s\S]*?#\}/g, '') : '';
    };
    const withIncluded = (text, seen, deep = 0) => (deep > 6 ? '' : text + [...text.matchAll(/['"]([\w/.-]+\.html\.twig)['"]/g)]
        .filter(([, name]) => !seen.has(name) && seen.add(name))
        .map(([, name]) => withIncluded(read(name), seen, deep + 1)).join('\n'));

    return [...new Set(fs.readdirSync(templates, { recursive: true }).filter((name) => name.endsWith('.twig')).flatMap((name) => (
        [...read(name).matchAll(/<fieldset[\s\S]*?<\/fieldset>/g)].flatMap(([fieldset]) => {
            const classes = [...withIncluded(fieldset, new Set([name])).matchAll(/class[^>]*/gi)].map(([found]) => found).join('\n');

            return all.filter((container) => container.every((one) => isIn(classes, one))).map((container) => `${container.join('.')} | ${name}`);
        })
    )))].sort();
};

module.exports = { containers, find };

if (require.main === module) {
    const site = process.argv[2] ?? path.join(__dirname, '../..');
    process.stdout.write(JSON.stringify(find(site, compile(path.join(site, 'assets/styles/app.scss')))));
}
