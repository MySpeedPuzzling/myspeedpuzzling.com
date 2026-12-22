// Runs "Add my result to my profile" (assets/online/profile_panel.js, venue-parts.md §1 "As built: B") through its
// scenarios and prints {scenario: "ok" | error} as JSON - tests/OnlineProfilePanelScriptTest.php asserts every one is
// "ok": the Get ready switch (on as the server answers it, nothing stored by itself, an answer kept), a guest's sentence,
// the window after Done (status, the link, first try with nothing preselected, the photo with Remove and Show to others,
// a burst's frame sliced), the reads (every POLL_MS while on its way, never after), never in an organiser's preview.
// Pure: a fake document and fake timers, no DOM, no waits.

import assert from 'node:assert/strict';
import { createProfilePanel, POLL_MS, statusOf, switchShowsOn } from '../assets/online/profile_panel.js';
import { registeredPanels } from '../assets/online/panels.js';
import { LENT } from '../assets/online/result_panel.js';

function fakeTimers() {
    let now = 0;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set: (task, ms) => {
            const id = next++;
            tasks.set(id, { at: now + Math.max(0, ms), task });

            return id;
        },
        clear: (id) => tasks.delete(id),
        pending: () => tasks.size,
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...tasks.entries()].filter(([, t]) => t.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (due === undefined) {
                    break;
                }

                tasks.delete(due[0]);
                now = due[1].at;
                due[1].task();
                await flush();
            }

            now = until;
            await flush();
        },
    };
}

async function flush() {
    for (let i = 0; i < 8; i++) {
        await Promise.resolve();
    }
}

function fakeElement(tag) {
    const listeners = {};
    const attributes = {};

    return {
        tagName: tag,
        children: [],
        dataset: {},
        className: '',
        textContent: '',
        checked: false,
        disabled: false,
        src: '',
        setAttribute: (name, value) => { attributes[name] = String(value); },
        getAttribute: (name) => attributes[name] ?? null,
        addEventListener: (type, fn) => { listeners[type] = fn; },
        fire: (type) => listeners[type]?.(),
        append(...nodes) {
            this.children.push(...nodes);
        },
        replaceChildren(...nodes) {
            this.children = [...nodes];
        },
        find(predicate) {
            if (predicate(this)) {
                return this;
            }

            for (const child of this.children) {
                const found = typeof child === 'object' ? child.find?.(predicate) : null;

                if (found) {
                    return found;
                }
            }

            return null;
        },
        findAll(predicate, found = []) {
            if (predicate(this)) {
                found.push(this);
            }

            for (const child of this.children) {
                if (typeof child === 'object') {
                    child.findAll?.(predicate, found);
                }
            }

            return found;
        },
    };
}

globalThis.document = { createElement: (tag) => fakeElement(tag) };

const t = (key) => key;
const ON_ITS_WAY = { offered: true, on: true, result: null, firstTry: null, photo: null };
const ADDED = { offered: true, on: true, result: { status: 'added', url: '/en/result/abc', showsAtMs: null, reason: null }, firstTry: null, photo: null };
const PHOTO = { url: 'https://r2.example/burst.bin?sig=1', offset: 2000, length: 1500, kept: true, public: false };

function setUp({ answers = [ON_ITS_WAY], preview = false, ready = null, timers = fakeTimers() } = {}) {
    const element = fakeElement('div');
    const calls = [];
    const slices = [];
    const queue = [...answers];
    let readyAt = ready;
    const panel = createProfilePanel({
        schedule: timers.set,
        cancel: timers.clear,
        now: timers.now,
        sliceUrl: async (url, offset, length) => {
            slices.push([url, offset, length]);

            return `blob:${offset}-${length}`;
        },
    });
    const api = {
        named: [],
        profile: async (body = null, round = undefined) => {
            api.named.push(round);
            calls.push(body);
            const next = queue.length > 1 ? queue.shift() : queue[0];

            return { kind: 'ok', data: typeof next === 'function' ? await next(body) : next };
        },
    };
    panel.mount(element, { api, preview, t, notify: () => {}, readyTappedAt: () => readyAt });

    return { panel, element, api, calls, slices, timers, tapReady: () => { readyAt = 123; } };
}

const input = (element, id) => element.find((node) => node.tagName === 'input' && node.id === id);
const buttons = (element) => element.findAll((node) => node.tagName === 'button');
const statusLine = (element) => element.find((node) => node.className === 'compete-profile__status');

const scenarios = {
    'registered on Get ready and after Done, lent into the result window first': () => {
        const panel = registeredPanels().list().find((p) => p.name === 'profile');
        assert.ok(panel);
        assert.deepEqual([...panel.screens], ['checklist', 'waiting', 'finished', 'timeup', 'after']);
        assert.equal(LENT[0], 'profile');
    },

    'the switch shows on until answered; the status words follow the answer': () => {
        assert.equal(switchShowsOn({ on: null }), true);
        assert.equal(switchShowsOn({ on: true }), true);
        assert.equal(switchShowsOn({ on: false }), false);
        assert.equal(statusOf({ on: false, result: { status: 'added' } }), 'off');
        assert.equal(statusOf({ on: true, result: null }), 'on_its_way');
        assert.equal(statusOf({ on: true, result: { status: 'removed' } }), 'on_its_way');
        assert.equal(statusOf({ on: true, result: { status: 'hidden' } }), 'hidden');
    },

    'Get ready: on as the server answers it (never answered = on), nothing stored by itself; a turned-off switch stays off': async () => {
        const { panel, element, calls, tapReady } = setUp({ answers: [ON_ITS_WAY] });
        await flush();
        panel.update({}, { screen: 'checklist' });
        assert.equal(input(element, 'compete-profile-switch').checked, true);
        assert.equal(statusLine(element), null, 'no status before Done');
        tapReady();
        panel.update({}, { screen: 'waiting' });
        panel.update({}, { screen: 'finished' });
        await flush();
        assert.deepEqual(calls.filter((body) => body !== null), [], 'nothing stored by itself');

        const off = setUp({ answers: [{ ...ON_ITS_WAY, on: false }] });
        await flush();
        off.panel.update({}, { screen: 'checklist' });
        assert.equal(input(off.element, 'compete-profile-switch').checked, false);
        off.tapReady();
        off.panel.update({}, { screen: 'waiting' });
        await flush();
        assert.deepEqual(off.calls, [null], 'an answer is kept');

        // Turning it off: the server's answer decides
        const turn = setUp({ answers: [ON_ITS_WAY, { ...ON_ITS_WAY, on: false }] });
        await flush();
        turn.panel.update({}, { screen: 'checklist' });
        const box = input(turn.element, 'compete-profile-switch');
        box.checked = false;
        box.fire('change');
        await flush();
        assert.deepEqual(turn.calls[1], { on: false });
        assert.equal(input(turn.element, 'compete-profile-switch').checked, false);
    },

    'a guest gets nothing here - no card, no sentence, nothing to change (the welcome screen says it once)': async () => {
        const { panel, element, calls, tapReady } = setUp({ answers: [{ offered: false, on: null, result: null, firstTry: null, photo: null }] });
        await flush();
        panel.update({}, { screen: 'checklist' });
        const card = () => element.find((node) => String(node.className ?? '').includes('compete-profile')) ?? null;
        assert.equal(card(), null);
        assert.equal(input(element, 'compete-profile-switch'), null);
        tapReady();
        panel.update({}, { screen: 'waiting' });
        await flush();
        assert.equal(card(), null);
        assert.deepEqual(calls, [null]);
        panel.update({}, { screen: 'finished' });
        await flush();
        assert.equal(card(), null, 'not in the window after Done either');
    },

    'after Done: first try is asked with nothing preselected, Yes is sent and shown': async () => {
        const { panel, element, calls } = setUp({ answers: [ADDED, ADDED, { ...ADDED, firstTry: true }] });
        await flush();
        panel.update({}, { screen: 'finished' });
        await flush();
        const [yes, no] = buttons(element);
        assert.equal(yes.textContent, 'profile_yes');
        assert.deepEqual([yes.getAttribute('aria-pressed'), no.getAttribute('aria-pressed')], ['false', 'false'], 'never preselected');
        yes.fire('click');
        await flush();
        assert.deepEqual(calls.at(-1), { firstTry: true });
        assert.equal(buttons(element)[0].getAttribute('aria-pressed'), 'true');
        assert.equal(statusLine(element).dataset.status, 'added');
        assert.equal(element.find((node) => node.tagName === 'a')?.href, '/en/result/abc');
    },

    'on its way: read every POLL_MS until it is on the profile, then never again; nothing after unmount': async () => {
        const WAITING = { ...ON_ITS_WAY, on: true };
        const { panel, element, calls, timers } = setUp({ answers: [WAITING, WAITING, ADDED] });
        await flush();
        panel.update({}, { screen: 'finished' });
        await flush();
        assert.equal(statusLine(element).dataset.status, 'on_its_way');
        const reads = calls.length;
        await timers.advance(POLL_MS);
        assert.equal(calls.length, reads + 1);
        await timers.advance(POLL_MS);
        assert.equal(statusLine(element).dataset.status, 'added');
        const after = calls.length;
        await timers.advance(POLL_MS * 4);
        assert.equal(calls.length, after);
        panel.unmount();
        assert.equal(timers.pending(), 0);
    },

    'a host removed the official result: never "on your profile" with a link to it; there again, it is read again': async () => {
        const { panel, element, calls, timers } = setUp({ answers: [ADDED] });
        await flush();
        panel.update({ entry: {} }, { screen: 'finished' });
        await flush();
        assert.equal(statusLine(element).dataset.status, 'added');
        panel.update({ entry: { noResult: true } }, { screen: 'finished' });
        assert.equal(statusLine(element).dataset.status, 'on_its_way', '"once it is official"');
        assert.equal(element.find((node) => node.tagName === 'a'), null);
        const asksFirstTry = () => element.find((node) => node.className === 'compete-profile__first-try') !== null;
        assert.equal(asksFirstTry(), false, 'no first try of no result');
        const reads = calls.length;
        await timers.advance(POLL_MS * 4);
        assert.equal(calls.length, reads, 'nothing to ask for');
        panel.update({ entry: {} }, { screen: 'finished' });
        await flush();
        assert.equal(calls.length, reads + 1);
        assert.equal(statusLine(element).dataset.status, 'added');
        assert.equal(asksFirstTry(), true);
        panel.unmount();

        // Not asked for over and over while there is none, either
        const none = setUp({ answers: [{ ...ON_ITS_WAY, on: true }] });
        none.panel.update({ entry: { noResult: true } }, { screen: 'finished' });
        await flush();
        const asked = none.calls.length;
        await none.timers.advance(POLL_MS * 4);
        assert.equal(none.calls.length, asked);
        none.panel.unmount();
    },

    'the photo: the burst frame sliced, Remove and Show to others sent': async () => {
        const { panel, element, calls, slices } = setUp({ answers: [{ ...ADDED, photo: PHOTO }, { ...ADDED, photo: PHOTO }, { ...ADDED, photo: { ...PHOTO, kept: false } }] });
        await flush();
        panel.update({}, { screen: 'after' });
        await flush();
        assert.deepEqual(slices, [[PHOTO.url, 2000, 1500]], 'fetched and sliced once, however often it is drawn');
        assert.equal(element.find((node) => node.tagName === 'img')?.src, 'blob:2000-1500');
        assert.equal(input(element, 'compete-profile-photo-public').checked, false);
        element.find((node) => node.className.includes('compete-profile__remove')).fire('click');
        await flush();
        assert.deepEqual(calls.at(-1), { keepPhoto: false });
        assert.equal(element.find((node) => node.tagName === 'img'), null, 'removed = gone');
    },

    'on a teammate\'s profile: the sentence, no link, nothing to answer, not asked again': async () => {
        const { panel, element, calls, timers } = setUp({ answers: [{ ...ON_ITS_WAY, result: { status: 'teammates', url: null, showsAtMs: null, reason: null } }] });
        await flush();
        panel.update({}, { screen: 'finished' });
        await flush();
        assert.equal(statusLine(element).textContent, 'profile_status_teammates');
        assert.equal(element.find((node) => node.tagName === 'a'), null);
        assert.deepEqual(buttons(element), []);
        assert.equal(element.find((node) => node.id === 'compete-profile-switch'), null, 'it would say that the result goes to their own profile');
        const reads = calls.length;
        await timers.advance(POLL_MS * 2);
        assert.equal(calls.length, reads);
        // It decides about their next rounds: there again when they get ready for one, and while nobody has the result
        panel.update({}, { screen: 'checklist' });
        assert.equal(input(element, 'compete-profile-switch').checked, true);
        panel.update({ entry: { noResult: true } }, { screen: 'finished' });
        assert.equal(statusLine(element).dataset.status, 'on_its_way');
        assert.equal(input(element, 'compete-profile-switch').checked, true);

        // Turned off before: the same, nothing to turn on for this result
        const off = setUp({ answers: [{ ...ON_ITS_WAY, on: false, result: { status: 'teammates', url: null, showsAtMs: null, reason: null } }] });
        await flush();
        off.panel.update({}, { screen: 'finished' });
        assert.equal(statusLine(off.element).textContent, 'profile_status_teammates');
        assert.equal(off.element.find((node) => node.id === 'compete-profile-switch'), null);
    },

    'another round: what became of the last one\'s result is forgotten at once, also when the read fails or an old one comes late': async () => {
        const teammates = { ...ON_ITS_WAY, result: { status: 'teammates', url: null, showsAtMs: null, reason: null } };
        const offline = () => { throw new Error('offline'); };
        const { panel, element, calls, timers } = setUp({ answers: [teammates, teammates, offline] });
        await flush();
        panel.update({ round: { id: 'one' } }, { screen: 'finished' });
        await flush();
        assert.equal(statusLine(element).dataset.status, 'teammates', 'the first round known is no change');
        const reads = calls.length;
        panel.update({ round: { id: 'two' } }, { screen: 'finished' });
        assert.equal(statusLine(element).dataset.status, 'on_its_way');
        assert.equal(input(element, 'compete-profile-switch').checked, true, 'the switch is theirs in every round');
        await flush();
        assert.equal(calls.length, reads + 1, 'asked once');
        assert.equal(input(element, 'compete-profile-switch').checked, true);
        panel.unmount();
        assert.equal(timers.pending(), 0);

        // A read of the first round that comes back after the second began
        let late = null;
        const slow = setUp({ answers: [ON_ITS_WAY, () => new Promise((resolve) => { late = resolve; }), { ...ON_ITS_WAY, on: false }] });
        await flush();
        slow.panel.update({ round: { id: 'one' } }, { screen: 'finished' });
        await slow.timers.advance(POLL_MS);
        assert.ok(late !== null, 'the first round is being read');
        slow.panel.update({ round: { id: 'two' } }, { screen: 'checklist' });
        await flush();
        late(teammates);
        await flush();
        slow.panel.update({ round: { id: 'two' } }, { screen: 'finished' });
        assert.equal(statusLine(slow.element).dataset.status, 'off', 'the second round\'s answer stays');
        slow.panel.unmount();
    },

    'between two rounds: every read and answer names the round on the page': async () => {
        const { panel, element, api } = setUp({ answers: [ADDED] });
        panel.update({ round: { id: 'one' }, nextRound: { id: 'two' } }, { screen: 'after' });
        await flush();
        api.named.length = 0;
        input(element, 'compete-profile-switch').checked = false;
        input(element, 'compete-profile-switch').fire('change');
        await flush();
        assert.deepEqual(api.named, [{ roundId: 'one' }]);
        panel.update({ round: { id: 'two' } }, { screen: 'welcome' });
        await flush();
        assert.deepEqual(api.named, [{ roundId: 'one' }, undefined]);
        panel.unmount();
    },

    'an organiser\'s preview shows nothing': async () => {
        const { panel, element } = setUp({ preview: true, answers: [ADDED] });
        await flush();
        panel.update({}, { screen: 'finished' });
        assert.equal(element.children.length, 0);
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
