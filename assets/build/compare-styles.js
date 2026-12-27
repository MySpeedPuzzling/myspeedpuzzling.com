#!/usr/bin/env node
/**
 * Which stylesheets does a change really change? Compiles every sheet of assets/styles/ in two folders side by side, the way the
 * build does it, and compares the bytes (CI: .github/workflows/styles.yml, docs/design-system/colours-by-job.md "The proof").
 *
 *   node assets/build/compare-styles.js <folder before> <folder after> [--same]
 *
 * --same = every sheet has to be the same to the byte, otherwise it fails and shows where the first difference is.
 */
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const { pathToFileURL } = require('url');
const { Worker, isMainThread, parentPort } = require('worker_threads');

/** The online events, displays and embeds: outside the site's own look, never dark. */
const APART = /^(?:compete|online_\w+|display|display_editor|standing_embed|live_refresh|analytics_studio|puzzled_story)$/;

async function compile(folder, sheet) {
    const sass = require('sass');
    const postcss = require('postcss');
    const modules = path.join(path.dirname(require.resolve('bootstrap/package.json')), '../');
    const { css } = sass.compile(path.join(folder, 'assets/styles', `${sheet}.scss`), {
        loadPaths: [modules],
        importers: [{ findFileUrl: (url) => (url.startsWith('~') ? new URL(url.slice(1), pathToFileURL(modules)) : null) }],
        quietDeps: true,
        logger: sass.Logger.silent,
    });
    const plugins = [...require('./postcss-plugins.js')(), require('cssnano')({ preset: 'default' })];

    return (await postcss(plugins).process(css, { from: undefined })).css;
}

/** On a shared machine: AT_ONCE=1 */
const atOnce = Number(process.env.AT_ONCE ?? os.availableParallelism());

const sheetsOf = (folder) => fs.readdirSync(path.join(folder, 'assets/styles')).filter((name) => /^[^_].*\.scss$/.test(name)).map((name) => name.slice(0, -5));

/** Several at once, the largest first. */
async function compileAll(folders) {
    const wanted = Object.entries(folders).flatMap(([side, folder]) => sheetsOf(folder).map((sheet) => ({ side, folder, sheet })));
    wanted.sort((a, b) => Number(b.sheet === 'app') - Number(a.sheet === 'app') || Number(b.sheet === 'standing_embed') - Number(a.sheet === 'standing_embed'));
    const compiled = { before: {}, after: {} };

    const lane = () => new Promise((resolve, reject) => {
        const worker = new Worker(__filename);
        const next = () => {
            const job = wanted.shift();

            if (job === undefined) {
                worker.terminate().then(resolve);
            } else {
                worker.postMessage(job);
            }
        };

        worker.on('message', ({ side, sheet, css, error }) => {
            if (error !== undefined) {
                worker.terminate();
                reject(new Error(`${side}, ${sheet}.scss: ${error}`));

                return;
            }

            compiled[side][sheet] = css;
            next();
        });
        worker.on('error', reject);
        next();
    });

    await Promise.all(Array.from({ length: Math.min(atOnce, wanted.length) }, lane));

    return compiled;
}

const size = (css) => (css === undefined ? '–' : `${(Buffer.byteLength(css) / 1000).toFixed(1)} KB (${(zlib.gzipSync(css).length / 1000).toFixed(1)})`);

function firstDifference(before, after) {
    let at = 0;

    while (at < before.length && before[at] === after[at]) {
        at++;
    }

    const from = Math.max(0, at - 100);

    return `    before: …${before.slice(from, at + 60)}…\n    after:  …${after.slice(from, at + 60)}…`;
}

async function main() {
    const [before, after] = process.argv.slice(2, 4).map((folder) => path.resolve(folder));
    const mustBeSame = process.argv.includes('--same');
    const compiled = await compileAll({ before, after });
    const sheets = [...new Set([...Object.keys(compiled.before), ...Object.keys(compiled.after)])].sort((a, b) => Number(APART.test(a)) - Number(APART.test(b)) || a.localeCompare(b));
    const changed = sheets.filter((sheet) => compiled.before[sheet] !== compiled.after[sheet]);

    console.log('| Sheet | Changed | Before (gzip) | After (gzip) |\n|---|---|---|---|');

    for (const sheet of sheets) {
        const what = changed.includes(sheet) ? (APART.test(sheet) ? '**yes**, and it is not a sheet of the site: is that meant?' : 'yes') : 'no';

        console.log(`| ${sheet} | ${what} | ${size(compiled.before[sheet])} | ${size(compiled.after[sheet])} |`);
    }

    console.log(`\n${sheets.length - changed.length} of ${sheets.length} sheets are the same to the byte.`);

    if (mustBeSame && changed.length > 0) {
        console.log(`\nAll of them have to be the same here. The first difference of each:\n\n${changed.map((sheet) => `${sheet}\n${firstDifference(compiled.before[sheet] ?? '', compiled.after[sheet] ?? '')}`).join('\n\n')}`);
        process.exitCode = 1;
    }
}

if (isMainThread) {
    main().catch((error) => {
        console.error(error.message);
        process.exitCode = 2;
    });
} else {
    parentPort.on('message', ({ side, folder, sheet }) => {
        compile(folder, sheet).then(
            (css) => parentPort.postMessage({ side, sheet, css }),
            (error) => parentPort.postMessage({ side, sheet, error: String(error.message ?? error) }),
        );
    });
}
