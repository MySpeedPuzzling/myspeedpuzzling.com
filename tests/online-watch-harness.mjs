// Runs assets/online/watch_view.js - the plain part of the public watch page of a round's studio
// (assets/controllers/online_watch_controller.js) - without a browser: the waits before trying again, what a refused
// token request means, the studio's tiles and sounds and their order, the grid, the number watching, the curtain, the
// round's clock and the sound button. Prints {scenario: "ok" | error} as JSON; tests/OnlineWatchScriptTest.php asserts
// every one is "ok".

import assert from 'node:assert/strict';
import {
    attemptsAfterLoss,
    clockLine,
    CONNECTED,
    CONNECTING,
    curtainFor,
    FULL,
    FULL_RETRY_MS,
    GONE,
    gridColumns,
    gridHeight,
    isLive,
    jittered,
    JITTER,
    LIMITED_RETRY_MS,
    LIMITED_SPREAD_MS,
    RETRY_MS,
    retryDelayMs,
    RETRYING,
    secondsUntil,
    soundButtonWanted,
    STABLE_MS,
    studioTiles,
    tileWidth,
    tokenRefusal,
    UNAVAILABLE,
    UNAVAILABLE_RETRY_MS,
    watchingCount,
} from '../assets/online/watch_view.js';
import { deriveView } from '../assets/online/round_state.js';
import OnlineWatch from '../assets/controllers/online_watch_controller.js';
import { createWatchPuzzle } from '../assets/online/watch_puzzle.js';
import { createHostPuzzle } from '../assets/online/host_puzzle.js';
import { revealClock, zoneWords } from '../assets/online/round_puzzle.js';
import { fill } from '../assets/online/compete_flow.js';

const HOST = 'm:018d0000-0000-0000-0000-000000000003';
const CO_HOST = 'm:018d0000-0000-0000-0000-000000000004';
const GUEST = 'p:018d0050-0000-0000-0000-000000000201';
const OTHER_GUEST = 'p:018d0050-0000-0000-0000-000000000202';

const low = () => 0;
const high = () => 0.999999;
const middle = () => 0.5;

function publication(sid, { muted = false } = {}) {
    return { trackSid: sid, isMuted: muted };
}

function participant(identity, kind, { name = '', camera = null, microphone = null, screen = null } = {}) {
    return { identity, name, kind, id: identity.slice(2), camera, microphone, screen, participant: {} };
}

// The puzzle card of the watch page (assets/online/watch_puzzle.js): a fake card, a fake clock, a fake read
function fakeCard() {
    const element = (attributes = {}) => {
        const attrs = { ...attributes };

        return {
            hidden: true,
            textContent: '',
            complete: false,
            naturalWidth: 0,
            classList: { add() {}, remove() {} },
            getAttribute: (key) => attrs[key] ?? null,
            setAttribute: (key, value) => { attrs[key] = String(value); },
            removeAttribute: (key) => { delete attrs[key]; },
        };
    };
    const parts = { box: element(), image: element(), name: element(), meta: element() };
    const root = { hidden: true, parts, querySelector: (selector) => parts[/data-puzzle-card="(\w+)"/.exec(selector)?.[1]] ?? null };

    return root;
}

function fakeTimers() {
    let now = 1_000_000;
    let id = 0;
    const due = new Map();

    return {
        now: () => now,
        set: (task, ms) => { id += 1; due.set(id, { at: now + ms, task }); return id; },
        clear: (timer) => { due.delete(timer); },
        pending: () => [...due.values()].map((entry) => entry.at - now).sort((a, b) => a - b),
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const next = [...due.entries()].filter(([, entry]) => entry.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (!next) {
                    break;
                }

                due.delete(next[0]);
                now = next[1].at;
                next[1].task();
                // Let the read's promises settle
                for (let i = 0; i < 5; i += 1) {
                    await Promise.resolve();
                }
            }

            now = until;
        },
    };
}

const PUZZLE_TEXTS = {
    puzzle_secret: 'Secret puzzle',
    puzzle_reveal_go: 'Revealed at GO',
    puzzle_reveal_at: 'Revealed at %time%',
    puzzle_reveal_later: 'Revealed later',
    puzzle_picture_go: 'Picture at GO',
    puzzle_picture_at: 'Picture at %time%',
    puzzle_picture_later: 'Picture later',
    puzzle_pieces: '%count% pieces',
};

function watchPuzzleWith(answers, timers) {
    const root = fakeCard();
    const asked = [];
    const paints = [];
    const puzzle = createWatchPuzzle({
        root,
        painted: () => paints.push(root.hidden),
        url: '/en/online-rounds/r/watch/puzzle',
        t: (key, params = {}) => fill(PUZZLE_TEXTS[key] ?? '', params),
        time: () => '17:34',
        streamLive: () => true,
        fetchImpl: async (url) => {
            asked.push(url);
            const answer = answers.shift();

            return answer === null ? { ok: false } : { ok: true, json: async () => answer };
        },
        timers: { set: timers.set, clear: timers.clear },
        now: timers.now,
        random: () => 0,
    });

    return { root, asked, paints, puzzle };
}

// A hosts' page with the card's box (templates/online_rounds/_host_puzzle.html.twig): the read's url or none (stage tab)
function hostPage({ url = '', zone = 'Europe/Prague' } = {}) {
    const root = fakeCard();
    const attributes = {
        'data-host-puzzle-url': url,
        'data-host-puzzle-zone': zone,
        'data-host-puzzle-texts': JSON.stringify({ ...PUZZLE_TEXTS, puzzle_time_in_zone: '%time% (%zone%)' }),
    };
    const box = { getAttribute: (key) => attributes[key] ?? null, querySelector: (selector) => (selector === '[data-puzzle-card="card"]' ? root : null) };

    return { root, page: { querySelector: (selector) => (selector === '[data-host-puzzle]' ? box : null) } };
}

const scenarios = {
    async 'the watch page paints the secret puzzle as a puzzler sees it, and the picture at its moment'() {
        const timers = fakeTimers();
        const revealAt = timers.now() + 60_000;
        const secret = { round: { puzzle: null, puzzleReveal: { held: 'name', atMs: revealAt, atGo: false, pieces: 500 }, startedAtMs: null }, serverNowMs: timers.now() };
        const shown = { round: { puzzle: { name: 'Lighthouse by the Sea', brand: 'Trefl', pieces: 500, imageUrl: 'https://img/l.jpg' }, puzzleReveal: null, startedAtMs: null }, serverNowMs: revealAt + 300 };
        const { root, asked, paints, puzzle } = watchPuzzleWith([secret, shown], timers);

        puzzle.start();
        await timers.advance(0);
        assert.equal(asked.length, 1, 'read at load');
        assert.equal(root.hidden, false);
        assert.equal(root.parts.name.textContent, 'Secret puzzle');
        assert.equal(root.parts.meta.textContent, '500 pieces · Revealed at 17:34');
        assert.equal(root.parts.box.hidden, false, 'the calm placeholder');
        assert.equal(root.parts.image.getAttribute('src'), null);

        // Read again just after the moment the answer names - no push needed
        await timers.advance(60_000 + 250);
        assert.equal(asked.length, 2, 'read at the reveal');
        assert.equal(root.parts.name.textContent, 'Lighthouse by the Sea');
        assert.equal(root.parts.meta.textContent, 'Trefl · 500 pieces');
        assert.equal(root.parts.image.getAttribute('data-url'), 'https://img/l.jpg');
        assert.deepEqual(paints, [false, false], 'the page measures its stage after every paint');
        puzzle.stop();
        assert.deepEqual(timers.pending(), [], 'stop() leaves no timer');
    },

    async 'the reveal push reads the card again, spread; a failed read keeps what is shown'() {
        const timers = fakeTimers();
        const atGo = { round: { puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: true, pieces: 1000 }, startedAtMs: null }, serverNowMs: timers.now() };
        const { root, asked, puzzle } = watchPuzzleWith([atGo, null], timers);

        puzzle.start();
        await timers.advance(0);
        assert.equal(root.parts.meta.textContent, '1000 pieces · Revealed at GO');

        await timers.advance(5000);
        puzzle.signal();
        await timers.advance(2000);
        assert.equal(asked.length, 2, 'the push reads');
        assert.equal(root.parts.name.textContent, 'Secret puzzle', 'a failed read changes nothing');
        assert.equal(root.hidden, false);
        puzzle.stop();
    },

    async 'several puzzles or none: no card at all'() {
        const timers = fakeTimers();
        const { root, puzzle } = watchPuzzleWith([{ round: { puzzle: null, puzzleReveal: null, startedAtMs: null }, serverNowMs: 0 }], timers);

        puzzle.start();
        await timers.advance(0);
        assert.equal(root.hidden, true);
        puzzle.stop();
    },

    async 'an answer still holding the puzzle back after its moment is read once more, never every 3 s'() {
        const timers = fakeTimers();
        const atMs = timers.now() + 1000;
        const held = (nowMs) => ({ round: { puzzle: null, puzzleReveal: { held: 'name', atMs, atGo: false, pieces: 500 }, startedAtMs: null }, serverNowMs: nowMs });
        const { asked, puzzle } = watchPuzzleWith([held(timers.now()), held(atMs + 300), held(atMs + 4000), held(atMs + 8000)], timers);

        puzzle.start();
        await timers.advance(0);
        // Just after the moment - the reader keeps its 3 s between reads
        await timers.advance(3000);
        assert.equal(asked.length, 2, 'the read at the moment');
        await timers.advance(15_000);
        assert.equal(asked.length, 2, 'no loop - the push or the poll reads next');
        puzzle.stop();
    },

    async 'a reveal pushed while the stream was down: the card reads again when the stream opens again'() {
        const before = { window: globalThis.window, EventSource: globalThis.EventSource };
        const streams = [];
        globalThis.window = { location: { href: 'http://localhost/en/online-rounds/r/watch' } };
        globalThis.EventSource = class {
            constructor(url) {
                this.url = String(url);
                this.listeners = {};
                streams.push(this);
            }

            addEventListener(type, listener) {
                (this.listeners[type] ??= []).push(listener);
            }

            fire(type, event = {}) {
                for (const listener of this.listeners[type] ?? []) {
                    listener(event);
                }
            }
        };

        try {
            const timers = fakeTimers();
            const secret = { round: { puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: false, pieces: 500 }, startedAtMs: null }, serverNowMs: timers.now() };
            const shown = { round: { puzzle: { name: 'Lighthouse by the Sea', brand: 'Trefl', pieces: 500, imageUrl: null }, puzzleReveal: null, startedAtMs: null }, serverNowMs: timers.now() };
            const { root, asked, puzzle } = watchPuzzleWith([secret, secret, shown], timers);
            let polling = false;
            const page = Object.assign(Object.create(OnlineWatch.prototype), {
                mercureUrlValue: 'http://localhost/.well-known/mercure',
                topicValue: '/round-stopwatch/r',
                puzzle,
                startPolling: () => { polling = true; },
                stopPolling: () => { polling = false; },
                refreshStopwatch() {},
            });

            puzzle.start();
            await timers.advance(0);
            page.startRoundStream();
            const stream = streams[0];
            stream.fire('open');
            await timers.advance(5000);
            assert.equal(asked.length, 2, 'the first open reads too (spread)');
            assert.equal(root.parts.name.textContent, 'Secret puzzle');

            // The stream drops, the host reveals meanwhile - the push is lost
            stream.fire('error');
            assert.equal(polling, true);
            await timers.advance(5000);
            assert.equal(asked.length, 2);

            stream.fire('open');
            await timers.advance(5000);
            assert.equal(asked.length, 3, 'read again on the reopen');
            assert.equal(root.parts.name.textContent, 'Lighthouse by the Sea');
            puzzle.stop();
        } finally {
            globalThis.window = before.window;
            globalThis.EventSource = before.EventSource;
        }
    },

    async 'the control room\'s card reads the public answer, and again on a signal'() {
        const timers = fakeTimers();
        const { root, page } = hostPage({ url: '/en/online-rounds/r/watch/puzzle' });
        const asked = [];
        const answers = [
            { round: { puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: false, pieces: 1000 }, startedAtMs: null }, serverNowMs: timers.now() },
            { round: { puzzle: { name: 'Harbour Lights', brand: 'Ravensburger', pieces: 1000, imageUrl: null }, puzzleReveal: null, startedAtMs: null }, serverNowMs: timers.now() },
        ];
        let painted = 0;
        const puzzle = createHostPuzzle(page, {
            streamLive: () => true,
            painted: () => { painted += 1; },
            fetchImpl: async (url) => { asked.push(url); return { ok: true, json: async () => answers.shift() }; },
            timers: { set: timers.set, clear: timers.clear },
            now: timers.now,
            random: () => 0,
            lang: 'en',
        });

        puzzle.start();
        await timers.advance(0);
        assert.deepEqual(asked, ['/en/online-rounds/r/watch/puzzle']);
        assert.equal(root.hidden, false);
        assert.equal(root.parts.name.textContent, 'Secret puzzle');
        assert.match(root.parts.meta.textContent, /1000 pieces/);
        // Nothing of the puzzle but its count while it is secret
        assert.doesNotMatch(JSON.stringify(root.parts), /Harbour|Ravensburger/);

        // The `online.puzzle` push after the host's reveal
        await timers.advance(3000);
        puzzle.signal();
        await timers.advance(5000);
        assert.equal(asked.length, 2);
        assert.equal(root.parts.name.textContent, 'Harbour Lights');
        assert.equal(painted, 2);
        puzzle.took({ puzzle: null });
        assert.equal(root.parts.name.textContent, 'Harbour Lights', 'a page with a read never paints from a state');
        puzzle.stop();
    },

    'the stage tab\'s card follows its state: the day\'s round now, another round\'s card whole'() {
        const { root, page } = hostPage();
        const puzzle = createHostPuzzle(page, { lang: 'en', viewerZone: 'Europe/Prague' });
        const at = Date.UTC(2026, 11, 22, 19, 21);

        puzzle.start();
        puzzle.took({ serverNowMs: at - 60_000, puzzle: { roundId: 'r1', round: { puzzle: null, puzzleReveal: { held: 'name', atMs: at, atGo: false, pieces: 500 }, startedAtMs: null } } });
        assert.equal(root.hidden, false);
        assert.equal(root.parts.name.textContent, 'Secret puzzle');
        assert.match(root.parts.meta.textContent, /500 pieces/);
        assert.match(root.parts.meta.textContent, /Revealed at 20:21$/, 'in the round\'s zone: the time alone');

        // The next round of the day is the round now: its card, nothing of the last one
        puzzle.took({ serverNowMs: at, puzzle: { roundId: 'r2', round: { puzzle: { name: 'Harbour Lights', brand: 'Ravensburger', pieces: 1000, imageUrl: null }, puzzleReveal: null, startedAtMs: null } } });
        assert.equal(root.parts.name.textContent, 'Harbour Lights');
        assert.doesNotMatch(root.parts.meta.textContent, /Secret|500|Revealed/);

        // A state without the key (an old answer) leaves the card; several puzzles = no card
        puzzle.took({ serverNowMs: at });
        assert.equal(root.parts.name.textContent, 'Harbour Lights');
        puzzle.took({ serverNowMs: at, puzzle: { roundId: 'r2', round: { puzzle: null, puzzleReveal: null, startedAtMs: null } } });
        assert.equal(root.hidden, true);

        // A viewer elsewhere: their own zone named
        const away = hostPage();
        const theirs = createHostPuzzle(away.page, { lang: 'en', viewerZone: 'America/New_York' });
        theirs.took({ serverNowMs: at - 60_000, puzzle: { roundId: 'r1', round: { puzzle: null, puzzleReveal: { held: 'name', atMs: at, atGo: false, pieces: 500 }, startedAtMs: null } } });
        assert.match(away.root.parts.meta.textContent, /Revealed at 14:21 \(Eastern Time\)$/);

        // The zone of the round shown wins over the element's (the day's first round): a round planned in New York,
        // the same viewer = the time alone; a viewer in Prague gets their zone named
        theirs.took({ serverNowMs: at - 60_000, puzzle: { roundId: 'r3', zone: 'America/New_York', round: { puzzle: null, puzzleReveal: { held: 'name', atMs: at, atGo: false, pieces: 500 }, startedAtMs: null } } });
        assert.match(away.root.parts.meta.textContent, /Revealed at 14:21$/);
        puzzle.took({ serverNowMs: at - 60_000, puzzle: { roundId: 'r3', zone: 'America/New_York', round: { puzzle: null, puzzleReveal: { held: 'name', atMs: at, atGo: false, pieces: 500 }, startedAtMs: null } } });
        assert.match(root.parts.meta.textContent, /Revealed at 20:21 \(.+\)$/);

        // A page without the box (no live video): no card, nothing to do
        assert.equal(createHostPuzzle({ querySelector: () => null }), null);
        assert.equal(createHostPuzzle(null), null);
    },

    'a reveal moment is written as the site writes times: 24 hours in English too'() {
        const at = Date.UTC(2026, 11, 22, 16, 34);
        assert.match(revealClock(at, 'en'), /^\d{2}:34$/);
        assert.doesNotMatch(revealClock(at, 'en'), /AM|PM/);
        assert.equal(revealClock(NaN, 'en'), '');
        assert.equal(revealClock(NaN, 'en', 'Europe/Prague', 'America/New_York'), '');
    },

    'the reveal time names the viewer\'s zone only when their clock is not the round\'s'() {
        const at = Date.UTC(2026, 11, 22, 19, 21);
        // A viewer in New York watching a Prague round: their time, their zone named
        assert.equal(revealClock(at, 'en', 'Europe/Prague', 'America/New_York'), '14:21 (Eastern Time)');
        // In the round's zone, or one whose clock reads the same: the time alone
        assert.equal(revealClock(at, 'en', 'Europe/Prague', 'Europe/Prague'), '20:21');
        assert.equal(revealClock(at, 'en', 'Europe/Prague', 'Europe/Berlin'), '20:21');
        // A page without the round's zone (the compete page): the time alone
        assert.equal(revealClock(at, 'en', null, 'America/New_York'), '14:21');
        // The locale's own way of writing it (ja: full-width brackets)
        assert.match(revealClock(at, 'ja', 'Europe/Prague', 'America/New_York', '%time%（%zone%）'), /^14:21（.+）$/);
        assert.doesNotMatch(revealClock(at, 'en'), /\(/);
        // Hours under ten with two digits, like every time of the site ("02:06" planned start), in every locale
        const early = Date.UTC(2026, 11, 22, 5, 22);
        for (const locale of ['en', 'cs', 'de', 'es', 'fr', 'ja']) {
            assert.equal(revealClock(early, locale, null, 'Europe/Prague'), '06:22', locale);
        }
        assert.equal(revealClock(early, 'en', 'Europe/Prague', 'America/New_York'), '00:22 (Eastern Time)');
        // Another calendar day for the viewer than the round's: the day said, as an event's "your time" does
        const words = zoneWords({ puzzle_time_in_zone: '%time% (%zone%)', puzzle_time_in_zone_next_day: '%time% next day (%zone%)', puzzle_time_in_zone_previous_day: '%time% previous day (%zone%)' });
        assert.match(revealClock(at, 'en', 'Europe/Prague', 'Asia/Tokyo', words), /^04:21 next day \(.+\)$/);
        assert.match(revealClock(early, 'en', 'Europe/Prague', 'America/Los_Angeles', words), /^21:22 previous day \(.+\)$/);
        assert.equal(revealClock(at, 'en', 'Europe/Prague', 'America/New_York', words), '14:21 (Eastern Time)', 'the same day: no day said');
        // Words without the day's (an old page's texts): the same-day words
        assert.match(revealClock(at, 'en', 'Europe/Prague', 'Asia/Tokyo', zoneWords({ puzzle_time_in_zone: '%time% (%zone%)' })), /^04:21 \(.+\)$/);
        assert.match(revealClock(at, 'ja', 'Europe/Prague', 'Asia/Tokyo', zoneWords({ puzzle_time_in_zone: '%time%（%zone%）', puzzle_time_in_zone_next_day: '翌日%time%（%zone%）' })), /^翌日04:21（.+）$/);
    },

    async 'without a card on the page (OBS) nothing is read'() {
        const timers = fakeTimers();
        const asked = [];
        const puzzle = createWatchPuzzle({ root: null, url: '/x', t: () => '', time: () => '', fetchImpl: async (url) => { asked.push(url); return { ok: false }; }, timers: { set: timers.set, clear: timers.clear }, now: timers.now });

        puzzle.start();
        await timers.advance(30_000);
        assert.deepEqual(asked, []);
    },

    'the waits after a failure grow to a minute and stay there'() {
        assert.deepEqual([0, 1, 2, 3, 4, 5, 6, 40].map((attempt) => retryDelayMs(attempt, middle)), [...RETRY_MS, 60000, 60000]);
        assert.equal(retryDelayMs(-3, middle), RETRY_MS[0]);
        assert.equal(retryDelayMs(null, middle), RETRY_MS[0]);
        assert.equal(RETRY_MS[RETRY_MS.length - 1], 60000);
    },

    'every wait is spread by the jitter, never beyond it'() {
        assert.equal(jittered(10000, low), Math.round(10000 * (1 - JITTER)));
        assert.equal(jittered(10000, high), Math.round(10000 * (1 + JITTER * 0.999998)));
        assert.equal(jittered(10000, middle), 10000);
        // A broken random source counts as the middle
        assert.equal(jittered(10000, () => Number.NaN), 10000);
        assert.equal(jittered(10000, () => 7), Math.round(10000 * (1 + JITTER)));

        for (let i = 0; i < 200; i++) {
            const wait = retryDelayMs(2);
            assert.ok(wait >= RETRY_MS[2] * (1 - JITTER) && wait <= RETRY_MS[2] * (1 + JITTER), String(wait));
        }
    },

    'a full studio is tried again in about a minute'() {
        const outcome = tokenRefusal({ status: 409, error: 'studio_full' }, 3, middle);
        assert.deepEqual(outcome, { state: FULL, retryInMs: FULL_RETRY_MS });
        assert.ok(tokenRefusal({ status: 409, error: 'studio_full' }, 0, low).retryInMs >= FULL_RETRY_MS * (1 - JITTER));
    },

    'live video switched off is asked about again rarely'() {
        assert.deepEqual(tokenRefusal({ status: 409, error: 'video_unavailable' }, 0, middle), { state: UNAVAILABLE, retryInMs: UNAVAILABLE_RETRY_MS });
    },

    'a watch page that is gone is never tried again'() {
        assert.deepEqual(tokenRefusal({ status: 404, error: 'not_found' }), { state: GONE, retryInMs: null });
        assert.deepEqual(tokenRefusal({ status: 404, error: 'round_not_online' }), { state: GONE, retryInMs: null });
    },

    'too many requests wait for the server\'s Retry-After'() {
        assert.deepEqual(tokenRefusal({ status: 429, error: 'rate_limited', retryAfter: '12' }, 0, low), { state: RETRYING, retryInMs: 12000, limited: true });
        assert.equal(tokenRefusal({ status: 429, retryAfter: '12' }, 0, high).retryInMs, 12000 + Math.round(LIMITED_SPREAD_MS * 0.999999));
        // Without one (or a nonsense one): a minute
        assert.equal(tokenRefusal({ status: 429 }, 0, low).retryInMs, LIMITED_RETRY_MS);
        assert.equal(tokenRefusal({ status: 429, retryAfter: 'soon' }, 0, low).retryInMs, LIMITED_RETRY_MS);
    },

    'online again ends only the wait after a failure, not one the server asked for'() {
        const before = globalThis.window;
        globalThis.window = { setTimeout: () => 7, clearTimeout() {} };

        try {
            const triesAfter = (outcome) => {
                let joins = 0;
                const page = Object.assign(Object.create(OnlineWatch.prototype), {
                    attempts: 0,
                    retryTimer: null,
                    waitEndsOnline: false,
                    setState() {},
                    render() {},
                    join: () => { joins += 1; },
                });
                page.networkIsBack();
                assert.equal(joins, 0, 'nothing waits');
                page.refused(outcome);
                page.networkIsBack();
                page.networkIsBack();

                return joins;
            };

            assert.equal(triesAfter(tokenRefusal({ status: 0 })), 1, 'at once, and once');
            assert.equal(triesAfter({ state: RETRYING, retryInMs: 5000 }), 1, 'a lost connection');
            assert.equal(triesAfter(tokenRefusal({ status: 409, error: 'studio_full' })), 0);
            assert.equal(triesAfter(tokenRefusal({ status: 409, error: 'video_unavailable' })), 0);
            assert.equal(triesAfter(tokenRefusal({ status: 429, retryAfter: '12' })), 0);
            assert.equal(triesAfter(tokenRefusal({ status: 404 })), 0);
        } finally {
            globalThis.window = before;
        }
    },

    'anything else - offline, a server error, an odd answer - backs off'() {
        assert.deepEqual(tokenRefusal({ status: 0 }, 0, middle), { state: RETRYING, retryInMs: RETRY_MS[0] });
        assert.deepEqual(tokenRefusal({ status: 503 }, 2, middle), { state: RETRYING, retryInMs: RETRY_MS[2] });
        assert.deepEqual(tokenRefusal({ status: 409, error: 'something_new' }, 9, middle), { state: RETRYING, retryInMs: 60000 });
        assert.deepEqual(tokenRefusal({ status: 200 }, 1, middle), { state: RETRYING, retryInMs: RETRY_MS[1] });
    },

    'a connection that held a minute starts the waits over'() {
        assert.equal(attemptsAfterLoss(4, STABLE_MS), 0);
        assert.equal(attemptsAfterLoss(4, STABLE_MS - 1), 4);
        assert.equal(attemptsAfterLoss(undefined, 5), 0);
        assert.equal(attemptsAfterLoss(2, Number.NaN), 2);
    },

    'the studio: a shared screen first, then the hosts, then the guests'() {
        const studio = studioTiles([
            participant(GUEST, 'participant', { name: 'Olivia', camera: publication('g1'), microphone: publication('g2') }),
            participant(HOST, 'moderator', { name: 'Jan', camera: publication('h1'), microphone: publication('h2'), screen: publication('h3') }),
        ]);

        assert.deepEqual(studio.tiles.map((tile) => [tile.key, tile.role, tile.source, tile.name]), [
            [`${HOST}#screen`, 'host', 'screen', 'Jan'],
            [`${HOST}#camera`, 'host', 'camera', 'Jan'],
            [`${GUEST}#camera`, 'guest', 'camera', 'Olivia'],
        ]);
        assert.deepEqual(studio.tiles.map((tile) => tile.publication.trackSid), ['h3', 'h1', 'g1']);
        // Every microphone is heard - the guest came first
        assert.deepEqual(studio.sounds.map((sound) => [sound.key, sound.publication.trackSid]), [[`${GUEST}#microphone`, 'g2'], [`${HOST}#microphone`, 'h2']]);
        assert.equal(isLive(studio), true);
    },

    'a tile keeps its place when somebody else comes or goes'() {
        let studio = studioTiles([
            participant(OTHER_GUEST, 'participant', { camera: publication('b') }),
            participant(GUEST, 'participant', { camera: publication('a') }),
        ]);
        // participantsOf() sorts by identity - the order of coming on air is the caller's map
        assert.deepEqual(studio.tiles.map((tile) => tile.identity), [OTHER_GUEST, GUEST]);

        studio = studioTiles([
            participant(GUEST, 'participant', { camera: publication('a') }),
            participant(OTHER_GUEST, 'participant', { camera: publication('b') }),
            participant(CO_HOST, 'moderator', { camera: publication('c') }),
        ], studio.seen);
        assert.deepEqual(studio.tiles.map((tile) => tile.identity), [CO_HOST, OTHER_GUEST, GUEST]);

        // The first guest leaves and comes back - back to their place, not to the end
        studio = studioTiles([participant(GUEST, 'participant', { camera: publication('a') }), participant(CO_HOST, 'moderator', { camera: publication('c') })], studio.seen);
        studio = studioTiles([
            participant(GUEST, 'participant', { camera: publication('a') }),
            participant(OTHER_GUEST, 'participant', { camera: publication('b2') }),
            participant(CO_HOST, 'moderator', { camera: publication('c') }),
        ], studio.seen);
        assert.deepEqual(studio.tiles.map((tile) => tile.identity), [CO_HOST, OTHER_GUEST, GUEST]);
    },

    'a voice without a camera gets a tile of its own, a camera turned off says so'() {
        const studio = studioTiles([
            participant(HOST, 'moderator', { name: 'Jan', microphone: publication('h2') }),
            participant(GUEST, 'participant', { name: 'Olivia', camera: publication('g1', { muted: true }) }),
        ]);

        assert.deepEqual(studio.tiles.map((tile) => [tile.key, tile.source, tile.muted, tile.publication?.trackSid ?? null]), [
            [`${HOST}#voice`, 'voice', false, null],
            [`${GUEST}#camera`, 'camera', true, 'g1'],
        ]);
        assert.equal(studio.sounds.length, 1);

        // OBS: the video alone - the voice is heard, not drawn
        const obs = studioTiles([participant(HOST, 'moderator', { microphone: publication('h2') })], new Map(), { voiceTiles: false });
        assert.deepEqual(obs.tiles, []);
        assert.equal(obs.sounds.length, 1);
        assert.equal(isLive(obs), true);
    },

    'nobody else is ever on screen'() {
        const studio = studioTiles([
            participant('s:00000000000000a1', 'spectator', { camera: publication('x') }),
            participant(`${GUEST}:screen`, 'screen', { camera: publication('y') }),
            participant('egress-1', 'unknown', { camera: publication('z') }),
            // In the studio, publishing nothing (a guest whose time on air ended)
            participant(OTHER_GUEST, 'participant'),
            null,
            { kind: 'moderator' },
        ]);

        assert.deepEqual(studio.tiles, []);
        assert.deepEqual(studio.sounds, []);
        assert.equal(studio.seen.size, 0);
        assert.equal(isLive(studio), false);
        assert.equal(isLive(null), false);
        assert.deepEqual(studioTiles(undefined).tiles, []);
    },

    'the grid: stacked on a phone held upright, side by side on a wide screen'() {
        // A phone, 375 wide and ~550 left for the stage
        assert.equal(gridColumns(1, 375, 551), 1);
        assert.equal(gridColumns(2, 375, 551), 1);
        assert.equal(tileWidth(2, 375, 551), 375);
        assert.equal(gridHeight(2, 1, 375), Math.ceil(2 * 375 / (16 / 9)));
        // A laptop
        assert.equal(gridColumns(2, 1280, 600), 2);
        assert.equal(tileWidth(2, 1280, 600), 640);
        assert.equal(gridColumns(3, 1280, 600), 2);
        assert.equal(gridColumns(4, 1280, 600), 2);
        // Five or six on a 16:9 screen: the same size as 2 × 3, spread out as 3 × 2
        assert.equal(gridColumns(5, 1920, 1080), 3);
        assert.equal(gridColumns(6, 1920, 1080), 3);
        // ... and stacked in an upright box
        assert.equal(gridColumns(2, 400, 800), 1);
        // Host + co-host (commentator) in the studio: side by side on a 16:9 OBS canvas, the gap included - stacked on a phone
        assert.equal(gridColumns(2, 1920, 1080, { gap: 8 }), 2);
        assert.equal(gridColumns(2, 1280, 720, { gap: 8 }), 2);
        // ... also where stacking would be a little larger (16:10 windows: ≥ 0.9 of the stacked size)
        assert.equal(gridColumns(2, 1440, 820, { gap: 8 }), 2);
        assert.equal(gridColumns(2, 1440, 900, { gap: 8 }), 2);
        assert.equal(gridColumns(2, 1680, 1050), 2);
        // ... but stacked where side by side would shrink them a lot: 4:3 and square boxes (396 px against ~700 px)
        assert.equal(gridColumns(2, 1024, 768, { gap: 8 }), 1);
        assert.equal(gridColumns(2, 800, 600), 1);
        assert.equal(gridColumns(2, 800, 800, { gap: 8 }), 1);
        assert.equal(tileWidth(2, 800, 800, { gap: 8 }), 704);
        assert.equal(gridColumns(2, 390, 700, { gap: 8 }), 1);
        // A single tile never needs more
        assert.equal(gridColumns(1, 3000, 300), 1);
        assert.equal(tileWidth(1, 1920, 1080), 1920);
        assert.equal(tileWidth(1, 1920, 540), 960);
        // The gaps are taken off first
        assert.equal(tileWidth(2, 1280, 600, { gap: 10 }), 635);
        assert.equal(gridHeight(2, 2, 635, { gap: 10 }), Math.ceil(635 / (16 / 9)));
        assert.equal(gridHeight(3, 2, 400, { gap: 10 }), Math.ceil(2 * 225 + 10));
        // A box of unknown size: no more than two columns, no width
        assert.equal(gridColumns(4, 0, 0), 2);
        assert.equal(tileWidth(2, 0, 500), null);
        assert.equal(tileWidth(2, 800, 0), 400);
        assert.equal(gridHeight(0, 1, 800), 0);
    },

    'the number watching: the room\'s count less who is on screen, never below this page'() {
        assert.equal(watchingCount(undefined, 0), null);
        assert.equal(watchingCount(0, 0), null);
        // A host, a guest and 37 spectators (this page among them)
        assert.equal(watchingCount(39, 2), 37);
        assert.equal(watchingCount(1, 0), 1);
        // The count lags behind who arrived
        assert.equal(watchingCount(2, 3), 1);
        assert.equal(watchingCount(5, Number.NaN), 5);
    },

    'the curtain says why the studio is not on screen'() {
        assert.equal(curtainFor({ state: CONNECTING }), 'connecting');
        assert.equal(curtainFor({ state: CONNECTED, live: true, screen: 'running' }), null);
        assert.equal(curtainFor({ state: CONNECTED, live: false, screen: 'waiting' }), 'not_live');
        assert.equal(curtainFor({ state: CONNECTED, live: false, screen: 'scheduled' }), 'not_live');
        assert.equal(curtainFor({ state: CONNECTED, live: false, screen: 'countdown' }), 'not_live');
        assert.equal(curtainFor({ state: CONNECTED, live: false, screen: 'running' }), 'quiet');
        assert.equal(curtainFor({ state: CONNECTED, live: false, screen: 'ended' }), 'off_air');
        assert.equal(curtainFor({ state: FULL }), 'full');
        // After failed joins in a row: "can't reach the video server" while it waits and while it tries again
        assert.equal(curtainFor({ state: CONNECTING, unreachable: true }), 'unreachable');
        assert.equal(curtainFor({ state: RETRYING, unreachable: true }), 'unreachable');
        assert.equal(curtainFor({ state: FULL, unreachable: true }), 'full');
        assert.equal(curtainFor({ state: CONNECTED, live: true, unreachable: true }), null);
        assert.equal(curtainFor({ state: UNAVAILABLE }), 'unavailable');
        assert.equal(curtainFor({ state: GONE }), 'gone');
        assert.equal(curtainFor({ state: RETRYING, live: true }), 'lost');
        assert.equal(curtainFor(), 'connecting');
        // The SDK reconnecting by itself: a veil over the frozen picture, whatever was on air
        assert.equal(curtainFor({ state: CONNECTED, live: true, screen: 'running', reconnecting: true }), 'reconnecting');
        assert.equal(curtainFor({ state: CONNECTED, live: false, screen: 'waiting', reconnecting: true }), 'reconnecting');
        assert.equal(curtainFor({ state: FULL, reconnecting: true }), 'full');
    },

    'the round\'s clock as the phones show it'() {
        const start = Date.UTC(2026, 10, 10, 17, 0, 0);
        const round = (fields) => ({ roundId: 'r', status: 'running', minutesLimit: 60, asOfMs: start, ...fields });

        assert.deepEqual(clockLine(deriveView(round({ startedAtMs: null, status: null }), start)), { state: 'waiting', time: null, left: null });
        assert.deepEqual(clockLine(deriveView(round({ startedAtMs: start }), start - 3723000)), { state: 'starts_in', time: '01:02:03', left: null });
        assert.deepEqual(clockLine(deriveView(round({ startedAtMs: start }), start - 7500)), { state: 'starts_in', time: '00:08', left: null });
        // An hour or less: MM:SS, what is left rounded up
        assert.deepEqual(clockLine(deriveView(round({ startedAtMs: start }), start + 754300)), { state: 'running', time: '12:34', left: '47:26' });
        // Longer: HH:MM:SS
        assert.deepEqual(
            clockLine(deriveView(round({ startedAtMs: start, minutesLimit: 120 }), start + 754300)),
            { state: 'running', time: '00:12:34', left: '01:47:26' },
        );
        // Ended by the time limit, or by "End now"
        assert.deepEqual(clockLine(deriveView(round({ startedAtMs: start }), start + 3700000)), { state: 'ended', time: '60:00', left: null });
        assert.deepEqual(clockLine(deriveView(round({ startedAtMs: start, stoppedAtMs: start + 1800000 }), start + 3700000)), { state: 'ended', time: '30:00', left: null });
        // No limit: nothing left to show
        assert.deepEqual(clockLine(deriveView(round({ startedAtMs: start, minutesLimit: 0 }), start + 5000)), { state: 'running', time: '00:00:05', left: null });
        assert.deepEqual(clockLine(null), { state: 'waiting', time: null, left: null });
    },

    'the sound button asks for a tap only when the browser refused and there is sound'() {
        assert.equal(soundButtonWanted({ canPlaybackAudio: false, sounds: 1 }), true);
        assert.equal(soundButtonWanted({ canPlaybackAudio: true, sounds: 1 }), false);
        assert.equal(soundButtonWanted({ canPlaybackAudio: false, sounds: 0 }), false);
        // OBS plays without a tap - and nobody could tap it there
        assert.equal(soundButtonWanted({ canPlaybackAudio: false, sounds: 2, obs: true }), false);
        assert.equal(soundButtonWanted(), false);
    },

    'trying again in whole seconds'() {
        assert.equal(secondsUntil(10500, 0), 11);
        assert.equal(secondsUntil(10000, 0), 10);
        assert.equal(secondsUntil(0, 500), 0);
        assert.equal(secondsUntil(null, 0), null);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
