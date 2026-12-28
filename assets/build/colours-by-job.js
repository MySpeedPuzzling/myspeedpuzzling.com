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
/**
 * Where the place does not say the job: a white ground is a card for the rule, and here a window. Only for the renaming and
 * the branches that catch up with it; what is renamed says its job itself. An entry that finds no place is an error, not silence.
 *
 * File => [the end of the place's selectors, from the outside in, or the variable it gives its value to; the old name; the new one]
 */
const EXCEPTIONS = {
    '_action-list.scss': [['.action-list-head', 'white', 'raised']],
    '_catalogue-directory.scss': [['.brand-directory-logo', 'white', 'logo-ground']],
    '_christmas-window.scss': [['.xmas-snow i', 'white', 'stays-white']],
    '_collection-selection.scss': [['.collection-selection-bar', 'white', 'raised']],
    '_comparison-entry.scss': [['.comparison-launcher', 'white', 'raised']],
    '_copuzzler-picker.scss': [
        ['.ts-wrapper .ts-control, .ts-wrapper.single .ts-control', 'white', 'field'],
        ['.ts-wrapper.focus .ts-control', 'white', 'field'],
    ],
    '_desk-bar.scss': [['.desk-panel-box', 'white', 'raised']],
    '_events-organizer.scss': [['.ev-menu-dialog', 'white', 'raised']],
    '_filters.scss': [['.filter-sheet', 'white', 'raised'], ['.filter-sheet-body &::after', 'white', 'raised']],
    '_gift-voucher.scss': [['.gift-announcement &__snow i', 'white', 'stays-white']],
    '_home-collection.scss': [['.listing-photo-picker-state', 'white', 'stays-white']],
    '_homepage.scss': [['.homepage-locale-banner', 'white', 'raised']],
    '_moderators.scss': [['.moderators-page .btn-warning', 'gray-900', 'stays-dark']],
    '_multiscan.scss': [['.multiscan-flash &.is-read', 'white', 'stays-white'], ['.multiscan-brand-logo', 'white', 'logo-ground']],
    '_my-data.scss': [['.my-data .my-data-cell-note', 'white', 'raised']],
    '_notification-settings.scss': [
        ['.ns-ios .ns-switch .form-check-input &::after', 'white', 'stays-white'],
        ['.ns-android .ns-switch .form-check-input &:checked &::after', 'white', 'stays-white'],
    ],
    '_organization-page.scss': [['.ev-org-dir-logo img', 'white', 'logo-ground']],
    '_organizer-wizard.scss': [['.wz-bar &::before', 'white', 'raised']],
    '_organizer.scss': [
        ['.mng-savebar .is-dirty &', 'white', 'raised'],
        ['.mng-toggle &::after', 'white', 'stays-white'],
        ['.mng-menu-list', 'white', 'raised'],
        ['.mng-menu-list', 'gray-900', 'shadow-tone'],
        ['> li:not(:has(.mng-menu-item--danger)) + li:not([hidden]):has(.mng-menu-item--danger)', 'gray-300', 'line'],
    ],
    '_partner-finder-gate.scss': [['.pfg-logo', 'white', 'logo-ground']],
    '_player-statistics.scss': [['.pstats-picker__month &.is-active &::after', 'white', 'stays-white']],
    '_popular-puzzles.scss': [['.popular-event-logo', 'white', 'logo-ground']],
    '_puzzle-page-head.scss': [['.puzzle-status-toggle-disc .is-on > &', 'white', 'switch-piece']],
    '_question.scss': [['.question', 'white', 'raised'], ['.question-text', 'white', 'raised'], ['.question-text', 'gray-300', 'line']],
    '_result-picture.scss': [
        ['.rpe-sheet &__body', 'white', 'raised'],
        ['.rpe-guide &__corner', 'white', 'stays-white'],
        ['.rpe-rail, .rpe-tools &__line', 'gray-300', 'line'],
        ['.rpe-tones &__line', 'gray-300', 'line'],
    ],
    '_result-social.scss': [['.rx-popover', 'white', 'raised']],
    '_results-desk.scss': [['td.is-table > .results-desk-editor', 'white', 'raised']],
    '_search-field.scss': [['.form-control.search-field-input', 'white', 'field']],
    '_seg-switch.scss': [['#{$seg-switch-chosen}', 'white', 'switch-piece']],
    '_settings.scss': [['.set-position-stage', 'gray-900', 'stays-dark'], ['.set-position-ring', 'white', 'stays-white']],
    '_site-search.scss': [['.ss-sheet', 'white', 'raised'], ['.ss-field &:focus-within', 'white', 'field'], ['.ss-thumb-logo', 'white', 'logo-ground']],
    '_tom-select.scss': [
        ['.ts-control, .ts-wrapper.single.input-active .ts-control', 'white', 'field'],
        ['.full .ts-control', 'white', 'field'],
        ['.ts-dropdown', 'white', 'raised'],
        ['.ts-dropdown, .ts-dropdown.form-control, .ts-dropdown.form-select', 'white', 'raised'],
        ['.ts-dropdown .optgroup-header', 'white', 'raised'],
        ['.ts-create-last .ts-dropdown-content > .create.create--new', 'white', 'raised'],
        ['.ts-create-last .ts-dropdown-content > .create.create--new.active', 'white', 'raised'],
    ],
    '_variables.scss': [['$offcanvas-bg-color', 'white', 'raised']],
    '_window.scss': [['.modal-dialog-scrollable .modal-body', 'white', 'raised'], ['.modal-dialog-scrollable .modal-body', 'gray-300', 'line']],
    'components/_field.scss': [['.field-choice--android.field-choice--switch > .form-check-input &:checked &::after', 'white', 'stays-white']],
    'components/_forms.scss': [['.result-photos-edit', 'gray-900', 'stays-dark']],
    'components/_gallery.scss': [['.msp-photo-viewer-menu', 'white', 'raised']],
    'components/_image-editor.scss': [['.image-editor-frame', 'gray-900', 'stays-dark']],
    'participants_sheet/_core.scss': [
        ['.sheet-listbox', 'white', 'raised'],
        ['.sheet-listbox-status', 'white', 'raised'],
        ['.sheet-toast', 'white', 'raised'],
        ['.sheet-toast &.is-anchored &::before', 'white', 'raised'],
        ['.sheet-editor', 'white', 'raised'],
        ['.sheet-editor-error', 'white', 'raised'],
        ['.sheet-editor-notice', 'white', 'raised'],
    ],
    'participants_sheet/_people.scss': [
        ['.sheet-cell-menu', 'white', 'raised'],
        ['.sheet-person', 'white', 'raised'],
        ['.sheet-person-head', 'white', 'raised'],
        ['.claim-link-dialog__qr', 'white', 'stays-white'],
    ],
    'players/_card.scss': [['.players-card-dialog', 'white', 'raised']],
};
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
    card: 'a card or a list; $page = the page itself, $raised = a window or an open list, $field = a field, $switch-piece = the chosen piece of a switch, $logo-ground = under a logo, $stays-white = white in the dark too (a QR code, a switch\'s knob)',
    button: 'a white button, see-through in the dark; over a photo $raised',
    off: 'switched off, locked',
    dim: 'the page behind a window',
    fill: 'a grey tile, a chip, a row under the mouse; $back = a grey page with cards on it, $off = switched off',
    track: 'the empty part of a bar, a shape while loading; $line when it is a line drawn as a ground',
    toast: 'the short message, a small hint; $stays-dark = the same dark blue in every look, the stage behind a picture',
    behind: 'the gap round something, in the colour of what is behind it; never a ring or a tick, they stay $white',
    'shadow-tone': 'the colour of a shadow; better a shared one, $shadow-card …',
    veil: 'sets off a little from what lies under it',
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

/** The selectors a place stands in, from the outside in: `.a, .b { &:hover { ... } }` = ['.a, .b', '&:hover'] */
function selectorsAt(source, mask, at) {
    const found = [];
    let depth = 0;

    for (let i = at - 1; i >= 0; i--) {
        if (mask[i] === '}') {
            depth++;
        } else if (mask[i] === '{') {
            if (depth > 0) {
                depth--;
                continue;
            }

            let from = i;

            while (from > 0 && !';{}'.includes(mask[from - 1])) {
                from--;
            }

            // From the first word of code: a comment before the rule is blank in the mask
            const code = mask.slice(from, i);
            const start = from + (code.length - code.trimStart().length);
            const selector = source.slice(start, i).replace(/\s+/g, ' ').trim();

            if (!selector.startsWith('@')) {
                found.unshift(selector);
            }
        }
    }

    return found;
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

/** `btn-active-bg: shade-color($x, 15%); btn-active-border-color: shade-color($x, 15%)`: the edge of a filled button goes with its ground */
function isEdgeOfItsGround(source, mask, at) {
    const sum = /^[\w-]+\([^()]*\)/.exec(source.slice(at))?.[0];
    const from = Math.max(mask.lastIndexOf('{', at), mask.lastIndexOf('}', at)) + 1;
    const to = Math.min(...['{', '}'].map((end) => mask.indexOf(end, at)).map((end) => (end === -1 ? source.length : end)));

    return sum !== undefined && source.slice(from, to).split(';').some((line) => /bg\s*:|background[\w-]*\s*:/.test(line) && line.includes(sum));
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

/** White that is no ground and no gap: a ring of the keyboard and a tick stand on coral, on a photo, on a dark plate */
function staysWhite(job, property, source) {
    return job === 'word' || property.name === 'outline' || /^border\s*:\s*solid \$white\s*$/.test(source.slice(property.from, property.to));
}

function newName(old, job, property, source, at, exceptions) {
    if (exceptions.length > 0 && !(old === 'white' && job === 'word')) {
        const place = selectorsAt(source, masked(source), at).join(' ') || property.name;
        const exception = exceptions.find(({ selector, from }) => from === old && place.endsWith(selector) && !/[\w-]$/.test(place.slice(0, -selector.length)));

        if (exception !== undefined) {
            exception.found = true;

            return exception.to;
        }
    }

    if (job === null || (old === 'white' && staysWhite(job, property, source))) {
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

function rename(source, exceptions = []) {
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

        if (property === null || better === null || (/btn-[\w-]*border-color$/.test(property.name) && isEdgeOfItsGround(source, mask, at))) {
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
        const better = property === null ? null : newName(old, job, property, text, at, exceptions);
        const line = text.slice(0, at).split('\n').length;

        if (better === null) {
            if (!(old === 'white' && property !== null && staysWhite(job, property, text))) {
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
    const result = { changes: {}, left: {}, unused: [] };

    const seen = new Set();

    for (const file of filesOf(root)) {
        const name = path.relative(root, file).split(path.sep).join('/');

        if (name === `${STYLES}_colours.scss`) {
            continue;
        }

        const exceptions = (EXCEPTIONS[name.slice(STYLES.length)] ?? []).map(([selector, from, to]) => ({ selector, from, to, found: false }));
        const { source, changes, left } = rename(fs.readFileSync(file, 'utf8'), exceptions);
        seen.add(name.slice(STYLES.length));
        result.unused.push(...exceptions.filter(({ found }) => !found).map(({ selector, from }) => `${name}: ${selector} ($${from})`));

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

    result.unused.push(...Object.keys(EXCEPTIONS).filter((file) => !seen.has(file)).map((file) => `${STYLES}${file}: the file is gone`));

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
    const result = require(day).run(root, true);
    const { changes } = result;

    if (result.unused.length > 0) {
        warnUnused(result);
        console.error('Your branch moved or removed these: look at the names there yourself.');
    }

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

const warnUnused = ({ unused }) => console.error(`EXCEPTIONS that find no place any more:\n    ${unused.join('\n    ')}`);

if (require.main === module) {
    const options = process.argv.slice(2).filter((argument) => argument.startsWith('--'));
    const folder = process.argv.slice(2).find((argument) => !argument.startsWith('--'));
    const root = folder === undefined ? execFileSync('git', ['rev-parse', '--show-toplevel'], { encoding: 'utf8' }).trim() : path.resolve(folder);

    if (options.includes('--catch-up')) {
        catchUp(root);
    } else {
        const renamedAlready = fs.existsSync(path.join(root, LEFT_FILE));
        const result = run(root, options.includes('--write'));

        if (!renamedAlready && result.unused.length > 0) {
            warnUnused(result);
            process.exitCode = 1;
        }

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
