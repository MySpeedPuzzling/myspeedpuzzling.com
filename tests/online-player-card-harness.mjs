// Runs the player card (assets/online/player_card.js, venue-parts.md §1) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlineProfilePanelScriptTest.php asserts every one is "ok": a tap on a name
// with a card opens it from the server's answer, a 404 opens nothing, "Open the profile" stays away in the apps while
// the round runs, the board marks only a solo row with a card and a heart for whom the viewer follows; the compiled
// compete.scss gives the card's and the profile window's quiet texts colours that pass AA in light and dark.
// Pure: a fake document, no DOM.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { createPlayerCard, CARD_ATTRIBUTE } from '../assets/online/player_card.js';
import { boardView } from '../assets/online/board_panel.js';

function fakeElement(tag) {
    const attributes = {};
    const listeners = {};

    return {
        tagName: tag,
        children: [],
        className: '',
        textContent: '',
        open: false,
        setAttribute: (name, value) => { attributes[name] = String(value); },
        getAttribute: (name) => attributes[name] ?? null,
        addEventListener: (type, fn) => { listeners[type] = fn; },
        removeEventListener: (type) => { delete listeners[type]; },
        listeners,
        append(...nodes) { this.children.push(...nodes); },
        replaceChildren(...nodes) { this.children = [...nodes]; },
        showModal() { this.open = true; },
        close() { this.open = false; },
        querySelector(selector) { return selector === 'dialog' ? this.find((node) => node.tagName === 'dialog') : null; },
        closest(selector) { return selector === `[${CARD_ATTRIBUTE}]` && attributes[CARD_ATTRIBUTE] !== undefined ? this : null; },
        find(predicate) {
            if (predicate(this)) {
                return this;
            }

            for (const child of this.children) {
                const found = child.find?.(predicate);

                if (found) {
                    return found;
                }
            }

            return null;
        },
    };
}

const ID = '019b0000-0000-7000-8000-000000000001';
const CARD = { id: ID, name: 'Ann', country: 'cz', avatar: '/a.jpg', profileUrl: '/en/player-profile/p1', level: 7, rating: { pieces: 500, rating: 1234, rank: 5, total: 90 } };

async function flush() {
    for (let i = 0; i < 6; i++) {
        await Promise.resolve();
    }
}

function setUp({ answer = { kind: 'ok', data: CARD }, native = false } = {}) {
    const doc = fakeElement('document');
    doc.createElement = (tag) => fakeElement(tag);
    const element = fakeElement('div');
    const asked = [];
    const card = createPlayerCard({ root: () => doc, nativeApp: () => native });
    card.mount(element, { t: (key) => key, api: { personCard: async (id) => { asked.push(id); return answer; } } });

    return { card, element, doc, asked, tap: async (id) => {
        const name = fakeElement('span');
        name.setAttribute(CARD_ATTRIBUTE, id);
        doc.listeners.click({ type: 'click', target: name, preventDefault() {} });
        await flush();
    } };
}

const link = (element) => element.find((node) => node.tagName === 'a');

const scenarios = {
    'a tap on a name with a card opens it: name, flag, rating and place, level, the profile in a new tab': async () => {
        const { card, element, asked, tap } = setUp();
        card.update({}, { screen: 'after' });
        await tap(ID);
        assert.deepEqual(asked, [ID]);
        const dialog = element.find((node) => node.tagName === 'dialog');
        assert.equal(dialog.open, true);
        assert.equal(element.find((node) => node.className === 'compete-card__name').textContent, 'Ann');
        assert.ok(element.find((node) => node.className.includes('fi-cz')));
        assert.equal(link(element).href, CARD.profileUrl);
        assert.equal(link(element).target, '_blank');
        const values = [];
        element.find((node) => { if (node.tagName === 'dd') { values.push(node.textContent); } return false; });
        assert.deepEqual(values, ['card_rating_value', '7']);
    },

    'no card (404) or a broken id opens nothing': async () => {
        const { card, element, asked, tap } = setUp({ answer: { kind: 'error', status: 404 } });
        card.update({}, { screen: 'after' });
        await tap(ID);
        assert.equal(element.children.length, 0);
        await tap('<script>');
        assert.deepEqual(asked, [ID], 'never asked for what is not an id');
    },

    'in the apps the profile link waits until after the round': async () => {
        const running = setUp({ native: true });
        running.card.update({}, { screen: 'running' });
        await running.tap(ID);
        assert.equal(link(running.element), null);

        const after = setUp({ native: true });
        after.card.update({}, { screen: 'finished' });
        await after.tap(ID);
        assert.equal(link(after.element).href, CARD.profileUrl);
        assert.equal(link(after.element).target, undefined, 'over the page, not a new tab');
    },

    'unmount takes the listener away and closes the card': async () => {
        const { card, element, doc, tap } = setUp();
        card.update({}, { screen: 'after' });
        await tap(ID);
        const dialog = element.find((node) => node.tagName === 'dialog');
        card.unmount();
        assert.equal(dialog.open, false);
        assert.equal(doc.listeners.click, undefined);
    },

    'the board: a solo row with a card carries it, the heart for whom the viewer follows, never on the own row': () => {
        const people = {
            a: { name: 'Ann', card: true, following: true },
            b: { name: 'Bob', card: false, following: false },
            c: { name: 'Cid', card: true, following: false },
            me: { name: 'Me', card: true, following: false },
        };
        const view = boardView({ rows: [{ ids: ['a'] }, { ids: ['b'] }, { ids: ['c', 'b'] }, { ids: ['me'] }] }, { person: (id) => people[id] ?? null, self: 'me', full: true });
        assert.deepEqual(view.rows.map((row) => [row.card, row.following]), [['a', true], [null, false], [null, false], [null, false]]);
    },

    'the card\'s and the profile window\'s look (compete.scss): Close, the facts\' labels and the switch\'s help pass AA in light and dark': () => {
        const require = createRequire(import.meta.url);
        const css = require('sass').compile(new URL('../assets/styles/compete.scss', import.meta.url).pathname).css;
        const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selectors, body]) => ({ selectors: selectors.split(',').map((one) => one.trim()), body }));
        const darkAt = css.indexOf('@media (prefers-color-scheme: dark)');
        const tokens = (body) => Object.fromEntries([...body.matchAll(/--compete-([a-z-]+):\s*(#[0-9a-f]{6}|#[0-9a-f]{3})\b/gi)].map(([, name, value]) => [name, value.length === 4 ? `#${[...value.slice(1)].map((c) => c + c).join('')}` : value]));
        const light = tokens(rules.find((rule) => rule.selectors.includes('.compete') && rule.body.includes('--compete-surface')).body);
        const dark = tokens(css.slice(darkAt).match(/\.compete\s*\{([^{}]*)/)[1]);
        const luminance = (hex) => {
            const [r, g, b] = [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));

            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);
        // Outside any media query (light mode has it too), after the page's dark rule for the same element
        const outsideMediaQueries = (at) => css.slice(0, at).split('{').length === css.slice(0, at).split('}').length;
        const ruleOf = (selector) => {
            const found = css.lastIndexOf(`${selector} {`);
            assert.ok(found > 0, `${selector} is in the compiled styles`);
            assert.ok(outsideMediaQueries(found), `${selector}: in no media query, so light mode has it`);

            return { at: found, body: css.slice(found).match(/\{([^{}]*)\}/)[1] };
        };
        const tokenOf = (body, property) => body.match(new RegExp(`(?:^|;|\\s)${property}:\\s*var\\(--compete-([a-z-]+)\\)`))?.[1];
        const passes = (name, what) => {
            for (const [scheme, colours] of [['light', light], ['dark', dark]]) {
                assert.ok(colours[name] && colours.surface, `${scheme}: --compete-${name}`);
                assert.ok(contrast(colours[name], colours.surface) >= 4.5, `${scheme}: ${what} ${name} ${colours[name]} on surface ${colours.surface} = ${contrast(colours[name], colours.surface).toFixed(2)}`);
            }
        };

        // Both stand on the surface token
        assert.match(ruleOf('.compete-card').body, /background:\s*var\(--compete-surface\)/);
        assert.match(ruleOf('.compete-profile').body, /background:\s*var\(--compete-surface\)/);
        passes('text', 'the card\'s and window\'s text');

        // Close (a .btn-link): every colour Bootstrap's button reads, after the page's dark `.compete .btn-link`
        const close = ruleOf('.compete-card__actions .btn-link');
        assert.ok(close.at > css.lastIndexOf('.compete .btn-link'), 'Close\'s colour comes after the page\'s dark one');
        for (const property of ['color', '--cz-btn-color', '--cz-btn-hover-color', '--cz-btn-active-color']) {
            const name = tokenOf(close.body, property);
            assert.ok(name, `Close ${property} is a page token`);
            passes(name, `Close ${property}`);
        }

        // The facts' labels (Level, MSP Rating): not the site's fixed dark grey
        const label = tokenOf(ruleOf('.compete-card__facts dt').body, 'color');
        assert.ok(label, 'the facts\' labels take a page token');
        passes(label, 'the facts\' labels');

        // The switch's help: over Bootstrap's .form-text grey and the page's dark `.compete .form-text`
        const help = ruleOf('.compete .compete-profile .form-text');
        assert.ok(help.at > css.lastIndexOf('.compete .form-text {'), 'the help\'s colour comes after the page\'s dark one');
        const helpToken = tokenOf(help.body, 'color');
        assert.ok(helpToken, 'the help takes a page token');
        passes(helpToken, 'the switch\'s help');
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
}

process.stdout.write(JSON.stringify(results));
