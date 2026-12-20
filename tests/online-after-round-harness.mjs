// Runs the two panels of "After a round" (README §5.4) - assets/online/next_round_panel.js and earlier_rounds_panel.js -
// through their scenarios and prints {scenario: "ok" | error} as JSON: tests/OnlineAfterRoundPanelsScriptTest.php asserts
// every one is "ok". Pure: a fake document and fake timers, no DOM, no waits.

import assert from 'node:assert/strict';
import { ASK_AFTER_MS, ASK_AGAIN_MS, ASK_SPREAD_MS, createNextRoundPanel, isFromBeforeTheEnd, startsWhen } from '../assets/online/next_round_panel.js';
import { createEarlierRoundsPanel, earlierRounds, resultLine } from '../assets/online/earlier_rounds_panel.js';
import { SPREAD_MS } from '../assets/online/paced_reader.js';
import { POLL_FOR_MS } from '../assets/online/timelapse_video_panel.js';
import { fill, goesOnByItself, isInTheMiddle } from '../assets/online/compete_flow.js';
import { chooseTranslation } from '../assets/translation_choice.js';
import { panelTexts, registeredPanels } from '../assets/online/panels.js';

process.env.TZ = 'Europe/Prague';

const NOW = Date.UTC(2026, 9, 14, 12, 0, 0);
const HOUR = 3_600_000;

function fakeTimers() {
    let now = NOW;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set: (task, ms) => {
            tasks.set(next, { at: now + Math.max(0, ms), task });

            return next++;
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
    for (let i = 0; i < 12; i++) {
        await Promise.resolve();
    }
}

const scrolls = [];
const doc = { documentElement: { lang: 'en' }, createElement: (tag) => fakeElement(tag), defaultView: { scrollTo: (to) => scrolls.push(to) } };

function fakeElement(tag) {
    const listeners = {};
    const attributes = {};

    return {
        ownerDocument: doc,
        tagName: tag,
        children: [],
        className: '',
        textContent: '',
        disabled: false,
        open: false,
        attributes,
        setAttribute: (name, value) => { attributes[name] = String(value); },
        addEventListener: (type, fn) => { listeners[type] = fn; },
        fire: (type) => listeners[type]?.(),
        append(...nodes) { this.children.push(...nodes); },
        replaceChildren(...nodes) { this.children = [...nodes]; },
        all(predicate, out = []) {
            if (predicate(this)) {
                out.push(this);
            }

            this.children.forEach((child) => child.all(predicate, out));

            return out;
        },
        text() { return [this.textContent, ...this.children.map((child) => child.text())].filter(Boolean).join('|'); },
    };
}

// The page's own rules for placeholders and plurals (panelTexts()), so a parameter named wrongly shows
const { t, tc } = panelTexts({
    next_round_title: 'next_round_title %round%', next_round_today: 'next_round_today %time%', next_round_day: 'next_round_day %date% %time%',
    next_round_soon: 'next_round_soon', next_round_unknown: 'next_round_unknown', next_round_help: 'next_round_help', next_round_button: 'next_round_button %round%', next_round_failed: 'next_round_failed',
    earlier_rounds_place: 'earlier_rounds_place %place%', board_pieces: { message: 'board_pieces one|board_pieces %count%', locale: 'en' },
}, () => ({}), { fill, choose: chooseTranslation });
const TOPICS = { topics: ['/round-stopwatch/r1', '/round-stopwatch/r2', '/online-entry/e1'] };
// The solo round ended a minute ago; the state was read since then
const over = (extra = {}) => ({ asOfMs: NOW, round: { id: 'r1', startedAtMs: NOW - HOUR, stoppedAtMs: NOW - 60_000, minutesLimit: 90 }, mercure: TOPICS, ...extra });
const NEXT = { id: 'r2', name: 'Pairs', startsAtMs: NOW + 2 * HOUR, staysUntilMs: NOW + 100 * 60_000 };

function nextRound({ answer = { kind: 'ok', data: { goesOn: true } }, preview = false, onRefresh = () => {} } = {}) {
    const timers = fakeTimers();
    const element = fakeElement('div');
    const log = { asked: [], refreshed: 0, wentOn: 0, notices: [] };
    const panel = createNextRoundPanel({ timers, random: () => 0.5 });
    panel.mount(element, {
        api: { nextRound: async (body) => { log.asked.push(body); return answer; } },
        clock: { serverNow: timers.now },
        t,
        tc,
        preview,
        notify: (text, level) => log.notices.push([text, level]),
        refresh: async () => { log.refreshed += 1; onRefresh(panel, log.refreshed); },
        goOn: async () => { log.wentOn += 1; log.refreshed += 1; onRefresh(panel, log.refreshed); },
    });

    return { panel, element, timers, log, button: () => element.all((node) => node.tagName === 'button')[0] };
}

const ROUND = { id: 'r1', name: 'Solo', endedAtMs: NOW - HOUR, result: { state: 'official', place: 3, seconds: 1234, pieces: null }, timelapse: true, resultsUrl: '/en/events/cup/results/solo' };

function earlier({ answers = [{ rounds: [ROUND] }] } = {}) {
    const timers = fakeTimers();
    const element = fakeElement('div');
    const log = { reads: 0, videos: [], videoReads: [] };
    const queue = [...answers];
    const panel = createEarlierRoundsPanel({
        readerOptions: { now: timers.now, random: () => 0.5, timers },
        createVideo: (options) => {
            const video = { options, states: [], unmounted: false, mount: (node, context) => { video.context = context; }, update: (state) => video.states.push(state), unmount: () => { video.unmounted = true; } };
            log.videos.push(video);

            return video;
        },
    });
    panel.mount(element, {
        api: {
            earlierRounds: async () => {
                log.reads += 1;
                const next = queue.length > 1 ? queue.shift() : queue[0];

                return next === 'offline' ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
            timelapseVideo: async (...args) => { log.videoReads.push(args); return { kind: 'ok', data: { video: null } }; },
        },
        clock: { serverNow: timers.now },
        t,
        tc,
    });

    return { panel, element, timers, log, rows: () => element.all((node) => node.tagName === 'details') };
}

const scenarios = {
    'both panels are on the page, the next round on the screens of a round that is over': () => {
        const panels = registeredPanels().list();
        assert.deepEqual([...panels.find((panel) => panel.name === 'next_round').screens].sort(), ['after', 'not_entered', 'timeup']);
        const rounds = panels.find((panel) => panel.name === 'earlier_rounds');
        assert.deepEqual([...rounds.screens].sort(), ['after', 'checklist', 'not_entered', 'timeup', 'waiting', 'welcome'], 'never while a round counts down or runs');
        assert.equal(rounds.applies('welcome', { earlierRounds: true }), true);
        assert.equal(rounds.applies('welcome', {}), false);
        assert.equal(rounds.applies('welcome', null), false);
    },

    'when it starts, in the device\'s own time': () => {
        assert.deepEqual(startsWhen(NOW + 2 * HOUR, NOW, 'en-GB'), { day: 'today', date: 'Wednesday 14 October', time: '16:00' });
        assert.deepEqual(startsWhen(NOW + 12 * HOUR, NOW, 'en-GB'), { day: 'other', date: 'Thursday 15 October', time: '2:00' }, 'the next day there');
        assert.equal(startsWhen(NOW, NOW, 'en').day, 'soon');
        assert.equal(startsWhen(undefined, NOW, 'en').day, 'soon');
        assert.equal(startsWhen(null, NOW, 'en').day, 'unknown', 'not set yet: nothing is made up');
    },

    'a next round without a start says so': () => {
        const { panel, element } = nextRound();
        panel.update(over({ nextRound: { ...NEXT, startsAtMs: null } }));
        assert.match(element.text(), /next_round_title Pairs\|next_round_unknown\|/);
    },

    'the page goes on by itself only when it was time to get ready - and only that may wait': () => {
        const held = over({ nextRound: NEXT });
        const waiting = { round: { id: 'r2', status: 'waiting' } };
        const at = (serverNowMs, incoming = waiting, called = false, state = held) => goesOnByItself(state, incoming, { serverNowMs, called });
        assert.equal(at(NEXT.staysUntilMs), true);
        assert.equal(at(NEXT.staysUntilMs - 60_000), false, 'before its time somebody called: the host, or a tap on another device');
        assert.equal(at(NEXT.staysUntilMs, waiting, true), false, 'the host\'s button, the own tap');
        assert.equal(at(NEXT.staysUntilMs, { round: { id: 'r2', status: 'scheduled' } }), false, 'a countdown never waits');
        assert.equal(at(NEXT.staysUntilMs, { round: { id: 'r2', status: 'running' } }), false);
        assert.equal(at(NEXT.staysUntilMs, { round: { id: 'r1', status: 'ended' } }), false, 'the same round');
        assert.equal(at(NEXT.staysUntilMs, waiting, false, over()), false);
        assert.equal(at(NEXT.staysUntilMs, waiting, false, over({ nextRound: { ...NEXT, staysUntilMs: undefined } })), false);
    },

    'in the middle of something: a window open on the page, or a field with words in it': () => {
        const page = ({ open = false, field = null, inside = true } = {}) => ({
            querySelector: () => (open ? {} : null),
            contains: () => inside,
            ownerDocument: { activeElement: field },
        });
        const field = (value, writes = true) => ({ value, matches: () => writes });
        assert.equal(isInTheMiddle(page()), false);
        assert.equal(isInTheMiddle(page({ open: true })), true);
        assert.equal(isInTheMiddle(page({ field: field('Well done, ') })), true);
        assert.equal(isInTheMiddle(page({ field: field(' ') })), false, 'sent: the focus alone holds nothing');
        assert.equal(isInTheMiddle(page({ field: field('x', false) })), false, 'a button');
        assert.equal(isInTheMiddle(page({ field: field('x'), inside: false })), false);
    },

    'the line and the button, once per change, gone with the next round': () => {
        const { panel, element, button, timers } = nextRound();
        panel.update(over({ nextRound: NEXT }));
        assert.match(element.text(), /next_round_title Pairs\|next_round_today 16:00\|next_round_help\|next_round_button Pairs/);
        const drawn = button();
        panel.update(over({ nextRound: NEXT }));
        assert.equal(button(), drawn, 'not drawn anew under a finger');
        assert.equal(timers.pending(), 0);
        panel.update(over());
        assert.equal(element.children.length, 0);
    },

    'the page that goes on starts at its top - only where the card stood': () => {
        scrolls.length = 0;
        const { panel } = nextRound();
        panel.update(over(), { screen: 'after' });
        panel.unmount();
        assert.deepEqual(scrolls, [], 'no next round: the page is left as it is');

        const second = nextRound();
        second.panel.update(over({ nextRound: NEXT }), { screen: 'after' });
        assert.deepEqual(scrolls, []);
        second.panel.unmount();
        assert.deepEqual(scrolls, [{ top: 0, behavior: 'instant' }], 'at once, never the site\'s smooth scrolling');
    },

    'an organiser\'s preview says it without the button': () => {
        const { panel, element, button } = nextRound({ preview: true });
        panel.update(over({ nextRound: NEXT }));
        assert.match(element.text(), /next_round_title Pairs/);
        assert.equal(button(), undefined);
    },

    'the tap tells the server, then asks for the state - again when an older read was under way': async () => {
        const { panel, log, button } = nextRound({ onRefresh: (self, times) => { if (times === 2) { self.update({ asOfMs: NOW, round: { id: 'r2' } }); } } });
        panel.update(over({ nextRound: NEXT }));
        button().fire('click');
        button().fire('click');
        assert.equal(button().disabled, true);
        await flush();
        assert.deepEqual(log.asked, [{ roundId: 'r2' }], 'one tap');
        assert.equal(log.refreshed, 2);
        assert.equal(log.wentOn, 1, 'their own word: nothing holds the page');
        assert.deepEqual(log.notices, []);
    },

    'the page was held by an open window and the link is at the next round already: the tap goes on all the same': async () => {
        const { panel, log, button } = nextRound({ answer: { kind: 'ok', data: { goesOn: false } } });
        panel.update(over({ nextRound: NEXT }));
        button().fire('click');
        await flush();
        assert.equal(log.wentOn, 1);
        assert.deepEqual(log.notices, []);
    },

    'a tap that did not reach the server says so and can be tapped again': async () => {
        const { panel, log, button } = nextRound({ answer: { kind: 'offline' } });
        panel.update(over({ nextRound: NEXT }));
        button().fire('click');
        await flush();
        assert.equal(log.refreshed, 0);
        assert.deepEqual(log.notices, [['next_round_failed', 'warning']]);
        assert.equal(button().disabled, false);
    },

    'the page went while the tap was under way: nothing breaks': async () => {
        const { panel, log, button } = nextRound();
        panel.update(over({ nextRound: NEXT }));
        button().fire('click');
        panel.unmount();
        await flush();
        assert.deepEqual(log.notices, []);
    },

    'after End now the state from before is asked for again by itself - once while it answers, every ASK_AGAIN_MS while not': async () => {
        const before = over({ asOfMs: NOW - HOUR });
        const quiet = nextRound();
        quiet.panel.update(before);
        quiet.panel.update(before);
        assert.equal(quiet.timers.pending(), 1);
        await quiet.timers.advance(ASK_AFTER_MS + ASK_SPREAD_MS * 0.5 - 1);
        assert.equal(quiet.log.refreshed, 0);
        await quiet.timers.advance(1);
        assert.equal(quiet.log.refreshed, 1);
        await quiet.timers.advance(ASK_AGAIN_MS + ASK_SPREAD_MS);
        assert.equal(quiet.log.refreshed, 2, 'no answer yet');
        quiet.panel.update(over({ nextRound: NEXT }));
        await quiet.timers.advance(ASK_AGAIN_MS + ASK_SPREAD_MS);
        assert.equal(quiet.log.refreshed, 2);
        assert.equal(quiet.timers.pending(), 0);

        const gone = nextRound();
        gone.panel.update(before);
        gone.panel.unmount();
        assert.equal(gone.timers.pending(), 0);
    },

    'who is asked again: only a state from before the end, in an event with more rounds, not while the page is held': () => {
        const before = over({ asOfMs: NOW - HOUR });
        assert.equal(isFromBeforeTheEnd(before, NOW), true);
        assert.equal(isFromBeforeTheEnd(over(), NOW), false, 'read since the end');
        assert.equal(isFromBeforeTheEnd({ ...before, mercure: { topics: ['/round-stopwatch/r1', '/online-entry/e1'] } }, NOW), false, 'one round');
        assert.equal(isFromBeforeTheEnd({ ...before, nextRound: NEXT }, NOW), false);
        assert.equal(isFromBeforeTheEnd({ ...before, round: { ...before.round, heldForEnd: true } }, NOW), false, 'the page asks every 5 s by itself');
        assert.equal(isFromBeforeTheEnd({ ...before, round: { ...before.round, stoppedAtMs: null } }, NOW), false, 'still running');
        assert.equal(isFromBeforeTheEnd(null, NOW), false);
    },

    'a result in one line': () => {
        const say = (result) => resultLine(result, { t, tc });
        assert.equal(say({ state: 'official', place: 3, seconds: 1234, pieces: null }), '00:20:34 · earlier_rounds_place 3');
        assert.equal(say({ state: 'unfinished', place: 9, seconds: null, pieces: 480 }), 'board_pieces 480 · earlier_rounds_place 9');
        assert.equal(say({ state: 'waiting', place: null, seconds: 1234, pieces: null }), '00:20:34 · board_waiting');
        assert.equal(say({ state: 'no_result', place: null, seconds: null, pieces: null }), 'earlier_rounds_no_result');
        assert.equal(say(null), '');
    },

    'a row per round, read once; its time-lapse is asked for only when the row is opened': async () => {
        const { panel, element, timers, log, rows } = earlier();
        panel.update({ round: { id: 'r2' }, earlierRounds: true, participant: { timelapseOffered: true, timelapse: false } });
        await timers.advance(SPREAD_MS / 2 - 1);
        assert.equal(log.reads, 0, 'spread: a whole round goes on at one moment');
        await timers.advance(1);
        assert.match(element.text(), /earlier_rounds_title\|Solo\|00:20:34 · earlier_rounds_place 3\|earlier_rounds_timelapse/);
        assert.equal(element.all((node) => node.tagName === 'a')[0].href, ROUND.resultsUrl);
        assert.equal(log.videos.length, 0);
        await timers.advance(10 * 60_000);
        assert.equal(log.reads, 1, 'never by the clock');

        const [row] = rows();
        row.open = true;
        row.fire('toggle');
        assert.equal(log.videos.length, 1);
        assert.deepEqual(log.videos[0].options, { pollForMs: POLL_FOR_MS - HOUR - 10 * 60_000 - SPREAD_MS / 2, shareId: 'compete-timelapse-share-r1' });
        assert.equal(log.videos[0].states[0].participant.timelapse, true, 'whatever the switch says for the next round');
        await log.videos[0].context.api.timelapseVideo();
        await log.videos[0].context.api.timelapseVideo({ shared: true });
        assert.deepEqual(log.videoReads, [[null, { roundId: 'r1' }], [{ shared: true }, { roundId: 'r1' }]]);

        // Closed and opened again: the same video, the row stays through the read
        row.fire('toggle');
        await timers.advance(60_000);
        assert.equal(log.videos.length, 1);
        assert.equal(rows()[0], row);

        panel.unmount();
        assert.equal(log.videos[0].unmounted, true);
        assert.equal(element.children.length, 0);
        assert.equal(timers.pending(), 0);
    },

    'a failed read is tried again; the page at another round reads anew': async () => {
        const { panel, timers, log, rows } = earlier({ answers: ['offline', { rounds: [ROUND] }, { rounds: [{ ...ROUND, id: 'r2', name: 'Pairs', timelapse: false, resultsUrl: null }, ROUND] }] });
        panel.update({ round: { id: 'r2' } });
        await timers.advance(SPREAD_MS / 2);
        assert.equal(rows().length, 0);
        await timers.advance(10_000);
        assert.equal(rows().length, 1);
        panel.update({ round: { id: 'r3' } });
        await timers.advance(10_000);
        assert.equal(log.reads, 3);
        assert.equal(rows().length, 2);
        assert.equal(rows()[0].all((node) => node.tagName === 'a').length, 0);

        // Nothing to open in a round without a time-lapse
        rows()[0].open = true;
        rows()[0].fire('toggle');
        assert.equal(log.videos.length, 0);
        panel.unmount();
    },

    'nothing to show, nothing drawn; what does not read is left out': async () => {
        const { element, timers, panel } = earlier({ answers: [{ rounds: [] }] });
        await timers.advance(0);
        assert.equal(element.children.length, 0);
        panel.unmount();
        assert.deepEqual(earlierRounds(null), []);
        assert.deepEqual(earlierRounds({ rounds: [{ id: 5 }, null, ROUND] }), [ROUND]);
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
