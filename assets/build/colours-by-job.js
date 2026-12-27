#!/usr/bin/env node
/**
 * Colours by job (docs/design-system/colours-by-job.md): `$white` and the greys say what a colour looks like, `$card`,
 * `$ink` or `$line` say what it is for. This rewrites the first into the second wherever the place itself says the job: a
 * background is a ground, `color` a word, a border a line. In the light every new name has the value of the old one, so the
 * compiled sheets stay the same to the byte.
 *
 *   node assets/build/colours-by-job.js              what a person would have to change, nothing is written
 *   node assets/build/colours-by-job.js --write      change it; a second run finds nothing
 *   node assets/build/colours-by-job.js --json       the same for ColoursByJobGuardTest
 *   … --write <folder>                               another checkout than the one you stand in
 *   … --write --first-time                           once, by the renaming itself: also writes what is left for a person
 *   node assets/build/colours-by-job.js --catch-up   bring main into a branch that is older than the renaming
 *
 * Needs nothing but Node, so it also runs as a single file taken from another branch (--catch-up).
 */
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const STYLES = 'assets/styles/';
/** Written once by the renaming: file => places the rule cannot decide. Its existence is what wakes the guard. */
const LEFT_FILE = 'tests/colours-left-for-a-person.json';

const GROUND = {
    white: 'card', 'gray-100': 'fill-old', 'gray-200': 'fill', 'gray-300': 'track', 'gray-400': 'track-old',
    'gray-900': 'toast', 'gray-800': 'toast-old',
};
const WORD = {
    'gray-900': 'ink', 'gray-800': 'ink-old', 'gray-700': 'text', 'gray-600': 'quiet', 'gray-500': 'pale', 'gray-400': 'pale-old',
};
const LINE = {
    white: 'behind', 'gray-200': 'line-pale', 'gray-300': 'line', 'gray-400': 'line-old', 'gray-500': 'pale', 'gray-600': 'quiet',
    'gray-900': 'ink', 'gray-800': 'ink-old', 'gray-700': 'text',
};
const SHADOW = { 'gray-900': 'shadow-tone', 'gray-800': 'shadow-tone-old' };
const JOBS = { ground: GROUND, word: WORD, line: LINE, shadow: LINE };

/** What else the colour could be there, for the guard's message. */
const HINTS = {
    card: 'a card or a list; $page = the page itself, $raised = a window or an open list, $field = a field, $plate = the chosen piece of a switch, $stays-white = white in the dark too (a QR code)',
    button: 'a white button, nothing in the dark',
    off: 'switched off, locked',
    dim: 'the page behind a window',
    fill: 'a grey tile, a chip, a row under the mouse; $back = a grey page with cards on it, $off = switched off',
    track: 'the empty part of a bar, a shape while loading; $line when it is a line drawn as a ground',
    toast: 'a dark plate on the light page: the short message, a small hint; $stays-dark = the same dark blue in every look',
    behind: 'the gap round something that lies on a card',
    'shadow-tone': 'the colour of a shadow; better a shared one, $shadow-card …',
    veil: 'a ground a little darker than what lies under it',
    ink: 'names, titles, numbers', text: 'sentences', quiet: 'icons, never words', pale: 'switched off, never words', line: 'between rows and parts',
};

/** Names a file gives itself, where only the name of the name says the job. */
const OWN_NAMES = {
    ground: /^(?:--[\w-]+|\$[\w-]+)-(?:stripe|sunken|soft|hover|pill|field|wash|surface-2)$|^--ss-(?:soft|hover)$|^\$(?:lb-stripe|pstats-track|secondary)$/,
    track: /^\$(?:progress-track|shape-bar)$/,
    word: /^\$[\w-]+-(?:ink-2|ink-body|heading|past)$|^--ss-faint$/,
    line: /^\$[\w-]+-(?:grid|divider|line-colour)$/,
};

/** Property, old name, new name: where the job is narrower than "a ground". null = a person decides. */
const SPECIAL = [
    [/btn-(?:active-|disabled-)?bg$/, 'white', 'button'],
    [/^\$input-disabled-bg$/, 'gray-200', 'off'],
    [/^\$modal-backdrop-bg$/, 'gray-900', 'dim'],
    [/^\$footer-bg$/, 'gray-900', null],
    // .bg-light is a card, .text-light a word on coral
    [/^\$light$/, 'white', null],
    [/focus-ring$/, 'white', null],
];

const OLD = /\$(white|gray-[1-9]00)(?![\w-]|\s*:)/g;
const CALLS = /([\w$-]+)\(/g;

const blank = (text) => text.replace(/[^\n]/g, ' ');

/** The source without what is no code; `#{…}` stays one word, so that `--#{$prefix}btn-bg` is one property. Same length. */
function masked(source) {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, blank)
        .replace(/(^|[^:"'(])(\/\/[^\n]*)/g, (match, before, comment) => before + blank(comment))
        .replace(/url\((?:"[^"]*"|'[^']*'|[^)]*)\)/g, (match) => (match.includes('#{') ? match : blank(match)))
        .replace(/#\{[^{}]*\}/g, (match) => 'i'.repeat(match.length));
}

function propertyAt(source, mask, at) {
    const start = Math.max(mask.lastIndexOf(';', at - 1), mask.lastIndexOf('{', at - 1), mask.lastIndexOf('}', at - 1)) + 1;
    const match = /^(\s*)([$\w-]+)\s*:/.exec(mask.slice(start, at));

    if (match === null) {
        return null;
    }

    const from = start + match[1].length;
    const ends = [mask.indexOf(';', at), mask.indexOf('}', at)].filter((end) => end !== -1);

    return { name: source.slice(from, from + match[2].length), from, to: ends.length === 0 ? source.length : Math.min(...ends) };
}

function jobOf(property) {
    const name = property.replace(/#\{[^}]*\}/g, '');

    if (OWN_NAMES.track.test(name)) {
        return 'ground';
    }

    if (/shadow|ring|^\$line-|^filter$/.test(name)) {
        return 'shadow';
    }

    if (/^background|bg(?:-color)?$|(?:ground|surface|-plate|-tint|-dim)$/.test(name) || OWN_NAMES.ground.test(name)) {
        return 'ground';
    }

    if (OWN_NAMES.line.test(name) || /border|outline|divider|text-decoration|(?:edge|line)$/.test(name)) {
        return 'line';
    }

    if (/^(?:color|fill|stroke|caret-color)$|(?:-color|ink|-text|-icon)$/.test(name) || OWN_NAMES.word.test(name)) {
        return 'word';
    }

    return null;
}

/** The innermost function around a place, with the text before and after the place inside its brackets. */
function functionAround(source, from, at, to) {
    let depth = 0;

    for (let i = at - 1; i >= from; i--) {
        if (source[i] === ')') {
            depth++;
        } else if (source[i] === '(') {
            if (depth === 0) {
                const name = /([\w-]*)$/.exec(source.slice(from, i))[1];

                return { name, before: source.slice(i + 1, at), after: source.slice(at, to) };
            }

            depth--;
        }
    }

    return null;
}

function newName(old, job, property, source, at) {
    if (job === null) {
        return null;
    }

    const value = source.slice(property.from, property.to);
    const around = functionAround(source, property.from, at, property.to);

    const special = SPECIAL.find(([name, colour]) => colour === old && name.test(property.name));

    if (special !== undefined) {
        return special[2];
    }

    if (around === null || /^(?:linear|radial|conic)-gradient$|^var$|^if$|^$/.test(around.name)) {
        return JOBS[job][old] ?? null;
    }

    if (around.name === 'rgba') {
        const alpha = Number.parseFloat((/^[^,]*,\s*(\d*\.\d+|\d+%?)/.exec(around.after) ?? [])[1] ?? 'NaN');

        if (old === 'gray-900' && /^\$gray-900,\s*\$window-dim\)/.test(around.after)) {
            return 'dim';
        }

        if (job === 'shadow') {
            return SHADOW[old] ?? null;
        }

        if (old === 'gray-900' && job !== 'word' && alpha < 0.2) {
            return 'veil';
        }

        // The page or a card that fades out: the same value also has it in full
        if (old === 'white' && job === 'ground' && value.includes('gradient(') && value.replace(/rgba\([^()]*\)/g, '').includes('$white')) {
            return 'card';
        }

        return job === 'word' ? WORD[old] ?? null : null;
    }

    if (around.name === 'drop-shadow') {
        return SHADOW[old] ?? null;
    }

    if (around.name === 'mix' || around.name === 'color-mix') {
        if (old === 'white' && job !== 'word') {
            return 'card';
        }

        return job === 'word' ? WORD[old] ?? null : null;
    }

    return around.name === 'word-darken' || (around.name === 'darken' && job === 'word') ? JOBS[job][old] ?? null : null;
}

function rename(source) {
    const changes = [];
    let mask = masked(source);
    const lineOf = (at) => source.slice(0, at).split('\n').length;
    const isCode = (at, length) => mask.slice(at, at + length).trim() !== '';

    // Sums first: where a pale ground goes to (white) and where the word on it goes to (black) turn round in the dark
    source = source.replace(CALLS, (match, name, at) => {
        if (!['tint-color', 'shade-color', 'darken'].includes(name)) {
            return match;
        }

        const property = isCode(at, match.length) ? propertyAt(source, mask, at) : null;
        const job = property === null ? null : jobOf(property.name);
        const better = name === 'tint-color' ? 'ground-tint' : job === 'word' || job === 'line' ? { 'shade-color': 'word-shade', darken: 'word-darken' }[name] : null;

        if (property === null || better === null) {
            return match;
        }

        changes.push({ line: lineOf(at), property: property.name, from: `${name}()`, to: `${better}()`, hint: null });

        return `${better}(`;
    });
    mask = masked(source);

    const left = [];
    const text = source;

    source = text.replace(OLD, (match, old, at) => {
        if (!isCode(at, match.length)) {
            return match;
        }

        const property = propertyAt(text, mask, at);
        const job = property === null ? null : jobOf(property.name);
        const better = property === null ? null : newName(old, job, property, text, at);
        const line = text.slice(0, at).split('\n').length;

        if (better === null) {
            // White as a word stays white: it stands on coral, on a photo, on a dark plate
            if (!(old === 'white' && job === 'word')) {
                left.push({ line, property: property?.name ?? '', from: match });
            }

            return match;
        }

        changes.push({ line, property: property.name, from: match, to: `$${better}`, hint: HINTS[better] ?? null });

        return `$${better}`;
    });

    return { source, changes, left };
}

/** The files of the site's own sheet: everything app.scss imports. The sheets of the online events, displays and embeds stay as they are. */
function filesOf(root) {
    const styles = path.join(root, STYLES);
    const seen = new Set();

    const walk = (file) => {
        if (seen.has(file)) {
            return;
        }

        seen.add(file);
        const source = masked(fs.readFileSync(file, 'utf8'));

        for (const [, list] of source.matchAll(/@(?:import|use|forward)\s+([^;]+);/g)) {
            for (const [, , wanted] of list.matchAll(/(["'])([^"']+)\1/g)) {
                const found = [path.dirname(file), styles].flatMap((folder) => {
                    const { dir, base } = path.parse(path.join(folder, wanted));

                    return [path.join(dir, base), path.join(dir, `${base}.scss`), path.join(dir, `_${base}.scss`), path.join(dir, `_${base}`), path.join(dir, base, '_index.scss')];
                }).find((candidate) => fs.existsSync(candidate) && fs.statSync(candidate).isFile());

                // Not found = Bootstrap and other packages
                if (found !== undefined) {
                    walk(found);
                }
            }
        }
    };

    walk(path.join(styles, 'app.scss'));

    return [...seen].sort();
}

function run(root, write) {
    const result = { changes: {}, left: {} };

    for (const file of filesOf(root)) {
        const name = path.relative(root, file).split(path.sep).join('/');

        if (name === `${STYLES}_colours.scss`) {
            continue;
        }

        const { source, changes, left } = rename(fs.readFileSync(file, 'utf8'));

        if (changes.length > 0) {
            result.changes[name] = changes;

            if (write) {
                fs.writeFileSync(file, source);
            }
        }

        if (left.length > 0) {
            result.left[name] = left;
        }
    }

    return result;
}

function writeLeft(root, { left }) {
    const places = Object.fromEntries(Object.entries(left).map(([file, all]) => [file, all.length]));

    fs.writeFileSync(path.join(root, LEFT_FILE), `${JSON.stringify(places, null, 4)}\n`);
}

/**
 * Main renamed the colours, this branch has not: merging main as it is would clash in every place the branch touched. Instead
 * the branch first takes main as it was before the renaming, renames its own files the same way, and then both sides say
 * the same. Run it again after a clash of the first step is solved and committed.
 */
function catchUp(root) {
    const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8' }).trim();
    const has = (commit) => {
        try {
            git('merge-base', '--is-ancestor', commit, 'HEAD');

            return true;
        } catch {
            return false;
        }
    };
    const stop = (message) => {
        console.error(message);
        process.exit(1);
    };

    if (git('status', '--porcelain', '--untracked-files=no') !== '') {
        stop('Commit your changes first.');
    }

    const renaming = git('log', 'origin/main', '--diff-filter=A', '--format=%H', '--', LEFT_FILE).split('\n')[0];

    if (renaming === '') {
        stop('Main has not renamed the colours yet (git fetch?).');
    }

    if (has(renaming)) {
        stop('This branch already has the renaming. Merge main as always; what is new here: node assets/build/colours-by-job.js --write');
    }

    try {
        git('merge', '--no-edit', `${renaming}^`);
    } catch {
        stop(`Main as it was before the renaming clashes with this branch in:\n${git('diff', '--name-only', '--diff-filter=U')}\nSolve that, commit, and run the same command again.`);
    }

    // The rules as they were that day, or this branch would say something else than main
    const day = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'colours-by-job-')), 'tool.js');
    fs.writeFileSync(day, execFileSync('git', ['show', `${renaming}:assets/build/colours-by-job.js`], { cwd: root }));
    const { changes } = require(day).run(root, true);
    const files = Object.keys(changes);

    if (files.length > 0) {
        git('commit', '--quiet', '-m', 'Colours by job, as on main (assets/build/colours-by-job.js)', '--', ...files);
    }

    try {
        git('merge', '--no-edit', renaming);
    } catch {
        const clashes = git('diff', '--name-only', '--diff-filter=U').split('\n');

        // In the styles both sides are renamed: where they still differ, it is this branch's own change beside a renamed line
        for (const file of clashes.filter((name) => name.startsWith(STYLES))) {
            const sides = [2, 1, 3].map((side) => {
                const copy = path.join(path.dirname(day), String(side));
                fs.writeFileSync(copy, execFileSync('git', ['show', `:${side}:${file}`], { cwd: root }));

                return copy;
            });

            fs.writeFileSync(path.join(root, file), execFileSync('git', ['merge-file', '-p', '--ours', ...sides]));
            git('add', '--', file);
        }

        const others = clashes.filter((name) => !name.startsWith(STYLES));

        if (others.length > 0) {
            stop(`Your styles are renamed. Left to solve and commit, then merge origin/main as always:\n${others.join('\n')}`);
        }

        git('commit', '--no-edit');
    }

    console.log(`Done: ${count(changes)} places in ${files.length} files. Now merge origin/main as always and compile the styles.`);
}

const count = (perFile) => Object.values(perFile).reduce((sum, places) => sum + places.length, 0);

module.exports = { rename, run, filesOf, LEFT_FILE };

if (require.main === module) {
    const options = process.argv.slice(2).filter((argument) => argument.startsWith('--'));
    const folder = process.argv.slice(2).find((argument) => !argument.startsWith('--'));
    const root = folder === undefined ? execFileSync('git', ['rev-parse', '--show-toplevel'], { encoding: 'utf8' }).trim() : path.resolve(folder);

    if (options.includes('--catch-up')) {
        catchUp(root);
    } else {
        const result = run(root, options.includes('--write'));

        if (options.includes('--json')) {
            process.stdout.write(JSON.stringify(result));
        } else {
            for (const [file, changes] of Object.entries(result.changes)) {
                console.log(`${file}\n${changes.map(({ line, property, from, to }) => `    ${line}: ${property}: ${from} -> ${to}`).join('\n')}`);
            }

            console.log(`${count(result.changes)} places in ${Object.keys(result.changes).length} files ${options.includes('--write') ? 'renamed' : 'to rename'}, ${count(result.left)} left for a person`);
        }

        if (options.includes('--first-time')) {
            writeLeft(root, result);
        }
    }
}
