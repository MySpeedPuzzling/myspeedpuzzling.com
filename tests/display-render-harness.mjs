// Runs assets/displays/render.js in jsdom (competition toolkit D4, D-displays-overlays.md §11.2): every element type of
// the v1 catalogue, the phases, timer formats, results source gating per element, puzzles only once revealed, QR,
// leaderboard diffing, the XSS corpus of tests/fixtures/display-design-cases.json (no element or attribute injection),
// and a source scan for innerHTML in the display scripts.
// Prints {"<scenario>": "ok" | "<what failed>"} as JSON (DisplayRenderScriptTest).

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import {
    bracketColumns, bracketEntrantText, bracketPath, createRenderer, formatDuration, qrPath, resultsFor, safeImageUrl, statusText, tableText, timerText,
} from '../assets/displays/render.js';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const COMPETITION = '018d0004-0000-0000-0000-00000000c0de';
const IMAGE = `competition-displays/${COMPETITION}/018d0004-0000-0000-0000-000000000001.png`;
const IMAGE2 = `competition-displays/${COMPETITION}/018d0004-0000-0000-0000-000000000002.png`;
const START = 1_763_380_000_000;
const results = {};

function check(name, run) {
    try {
        const outcome = run();
        results[name] = outcome === undefined || outcome === true ? 'ok' : String(outcome);
    } catch (error) {
        results[name] = `threw ${error?.stack ?? error}`;
    }
}

function assert(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

function equal(actual, expected, message) {
    if (JSON.stringify(actual) !== JSON.stringify(expected)) {
        throw new Error(`${message}: ${JSON.stringify(actual)} !== ${JSON.stringify(expected)}`);
    }
}

function dom() {
    const window = new JSDOM('<!doctype html><html><body><div id="root"></div></body></html>').window;

    return { window, document: window.document, root: window.document.getElementById('root') };
}

function element(id, type, props = {}, extra = {}) {
    return { id, type, frame: { x: 10, y: 20, w: 30, h: 10 }, props, ...extra };
}

function stopwatch(status, startedAtMs, minutesLimit = 60, stoppedAtMs = null) {
    return { roundId: 'r1', status, startedAtMs, stoppedAtMs, minutesLimit, asOfMs: START };
}

function baseState(overrides = {}) {
    return {
        kind: 'screen',
        locale: 'en',
        designVersion: 1,
        competition: { name: 'Results Cup', logoUrl: 'https://img.example/logo.png', seriesLogoUrl: null, organizationLogoUrl: null, location: 'Prague', dateFrom: '2026-11-20', dateTo: '2026-11-21' },
        round: { id: 'r1', name: 'Final', category: 'solo', badge: { bg: '#123456', fg: '#ffffff' }, minutesLimit: 60, startsAtMs: START, timezone: 'Europe/Prague', resultsPublished: false },
        stopwatch: stopwatch(null, null),
        puzzles: [],
        anyPuzzleRevealed: false,
        results: null,
        images: { [IMAGE]: 'https://img.example/a.png', [IMAGE2]: 'https://img.example/b.png' },
        qr: {},
        texts: {
            startsIn: 'Starts in %time%', timesUp: "Time's up", stopped: 'Paused', notStarted: 'Not started', finished: 'finished', piecesPlaced: '%count% pieces', table: 'Table %number%', pieces: '%count% pieces', category: 'Solo', invalid: 'No longer valid',
            standingProvisional: 'Provisional', standingRoundsOf: '%scored% of %count% rounds', standingRoundShort: 'R%number%', standingTotal: 'Total',
            standingFinal: { 3: 'Final - all 3 rounds' }, standingMissing: { 50: '50 pieces missing' },
            bracketStatus: { upcoming: 'Upcoming', live: 'Live now', finished: 'Results coming', published: 'Results' }, bracketTop: 'Top places', bracketMore: '+ %count% more',
        },
        ...overrides,
    };
}

function render(elements, state, now = START, extra = {}) {
    const { document, root, window } = dom();
    const design = { schema: 1, elements, ...extra };
    const renderer = createRenderer({ document, root, design, competitionId: COMPETITION, kind: state.kind ?? 'screen' });
    renderer.render(state, now);

    return { renderer, root, document, window, node: (id) => root.querySelectorAll('.msp-el')[elements.findIndex((item) => item.id === id)] };
}

const visible = (node) => node.style.display !== 'none';
const text = (node) => node.textContent;

// ---- pure formatting

check('durations: auto drops hours, hh:mm:ss, mm:ss keeps minutes past 59, rounding', () => {
    equal(formatDuration(65_000, 'auto'), '01:05', 'auto');
    equal(formatDuration(3_725_000, 'auto'), '1:02:05', 'auto with hours');
    equal(formatDuration(65_000, 'hh:mm:ss'), '00:01:05', 'hh:mm:ss');
    equal(formatDuration(4_512_000, 'mm:ss'), '75:12', 'mm:ss');
    equal(formatDuration(1_001, 'auto', 'ceil'), '00:02', 'ceil');
    equal(formatDuration(-5_000, 'auto'), '00:00', 'never negative');
});

check('timer modes per phase', () => {
    const limit = 3_600_000;
    const props = { mode: 'auto', format: 'auto', idleText: 'dashes' };
    equal(timerText(props, { phase: 'idle', elapsedMs: 0, countdownMs: 0, limitMs: limit }), '--:--', 'idle dashes');
    equal(timerText({ ...props, idleText: 'zero' }, { phase: 'idle', elapsedMs: 0, countdownMs: 0, limitMs: limit }), '00:00', 'idle zero');
    equal(timerText({ ...props, idleText: 'blank' }, { phase: 'idle', elapsedMs: 0, countdownMs: 0, limitMs: limit }), '', 'idle blank');
    equal(timerText(props, { phase: 'scheduled', elapsedMs: 0, countdownMs: 9_200, limitMs: limit }), '00:10', 'countdown rounds up');
    equal(timerText(props, { phase: 'running', elapsedMs: 61_900, countdownMs: 0, limitMs: limit }), '01:01', 'elapsed');
    equal(timerText({ ...props, mode: 'elapsed' }, { phase: 'scheduled', elapsedMs: 0, countdownMs: 9_000, limitMs: limit }), '--:--', 'elapsed before start = idle');
    equal(timerText({ ...props, mode: 'remaining' }, { phase: 'scheduled', elapsedMs: 0, countdownMs: 9_000, limitMs: limit }), '1:00:00', 'remaining before start = limit');
    equal(timerText({ ...props, mode: 'remaining' }, { phase: 'running', elapsedMs: 61_500, countdownMs: 0, limitMs: limit }), '58:59', 'remaining');
    equal(timerText({ ...props, mode: 'remaining' }, { phase: 'times_up', elapsedMs: limit, countdownMs: 0, limitMs: limit }), '00:00', 'remaining at times up');
    equal(timerText({ ...props, mode: 'remaining' }, { phase: 'running', elapsedMs: 61_500, countdownMs: 0, limitMs: 0 }), '01:01', 'no limit = elapsed');
    equal(timerText(props, { phase: 'stopped', elapsedMs: 125_000, countdownMs: 0, limitMs: limit }), '02:05', 'stopped');
});

check('status texts and organiser overrides', () => {
    const texts = baseState().texts;
    equal(statusText({ texts: {} }, { phase: 'scheduled', countdownMs: 9_000 }, texts), 'Starts in 0:00:09', 'starts in');
    equal(statusText({ texts: {} }, { phase: 'running', countdownMs: 0 }, texts), '', 'running blank');
    equal(statusText({ texts: { times_up: 'Hands up!' } }, { phase: 'times_up', countdownMs: 0 }, texts), 'Hands up!', 'override');
    equal(statusText({ texts: { scheduled: 'Go in %time%' } }, { phase: 'scheduled', countdownMs: 5_000 }, texts), 'Go in 0:00:05', 'override with time');
});

check('picture URLs: http(s) only', () => {
    equal(safeImageUrl('https://img.example/a.png'), 'https://img.example/a.png', 'https');
    for (const bad of ['javascript:alert(1)', 'data:image/svg+xml;base64,PHN2Zz4=', '//evil.example/x.png', ' https://x', 'vbscript:x', null, 7]) {
        equal(safeImageUrl(bad), null, `refused ${bad}`);
    }
});

// ---- every element type

check('every element type of the v1 catalogue renders', () => {
    const elements = [
        element('el000000', 'timer'),
        element('el000001', 'status'),
        element('el000002', 'progress'),
        element('el000003', 'text', { text: 'Hello\nhall' }),
        element('el000004', 'field', { field: 'competition_name', prefix: '» ' }),
        element('el000005', 'round_badge'),
        element('el000006', 'image', { source: 'upload', path: IMAGE }),
        element('el000007', 'rotator', { images: [{ path: IMAGE }, { path: IMAGE2 }], seconds: 5 }),
        element('el000008', 'clock', { seconds: true }),
        element('el000009', 'puzzle', { show: ['image', 'name', 'brand', 'pieces'] }),
        element('el000010', 'finished_count', { source: 'live' }),
        element('el000011', 'leaderboard', { source: 'live', columns: ['rank', 'flag', 'name', 'members', 'result', 'table'] }),
        element('el000012', 'ticker', { source: 'live' }),
        element('el000013', 'qr'),
        element('el000014', 'box', {}, { style: { background: '#ff0000' } }),
    ];
    const row = { key: 'k1', rank: 1, name: 'Anna Fast', members: [], countries: ['cz'], resultSeconds: 3600, piecesPlaced: null, didNotFinish: false, tableNumber: 4, enteredAtMs: START - 60_000 };
    const state = baseState({
        stopwatch: stopwatch('running', START - 61_000),
        puzzles: [{ name: 'Revealed One', brand: 'Ravensburger', pieces: 500, imageUrl: 'https://img.example/p.jpg' }],
        anyPuzzleRevealed: true,
        results: { published: false, finished: 3, total: 10, top: [row], latest: [row] },
        qr: { el000013: { size: 21, rows: Array.from({ length: 21 }, (_, y) => '1'.repeat(y % 2 === 0 ? 21 : 0).padEnd(21, '0')) } },
    });
    const { node, root } = render(elements, state);

    equal(root.querySelectorAll('.msp-el').length, 15, 'one node per element');
    equal(text(node('el000000')), '01:01', 'timer');
    equal(text(node('el000001')), '', 'status while running');
    assert(node('el000002').querySelector('.msp-el__bar').style.width !== '', 'progress bar width');
    equal(text(node('el000003')), 'Hello\nhall', 'text');
    equal(text(node('el000004')), '» Results Cup', 'field');
    equal(text(node('el000005')), 'Final', 'round badge');
    equal(node('el000005').querySelector('.msp-el__badge').style.backgroundColor, 'rgb(18, 52, 86)', 'badge colours');
    equal(node('el000006').querySelector('img').getAttribute('src'), 'https://img.example/a.png', 'image');
    equal(node('el000007').querySelectorAll('img').length, 2, 'rotator pictures');
    assert(/\d{2}:\d{2}:\d{2}/.test(text(node('el000008'))), `clock ${text(node('el000008'))}`);
    assert(text(node('el000009')).includes('Revealed One') && text(node('el000009')).includes('500 pieces'), 'puzzle');
    equal(text(node('el000010')), '3 / 10 finished', 'finished count');
    assert(text(node('el000011')).includes('Anna Fast') && text(node('el000011')).includes('1:00:00'), 'leaderboard');
    equal(node('el000011').querySelector('.fi').className, 'fi fi-cz', 'flag');
    equal(text(node('el000012')), 'Table 4 · Anna Fast · 1:00:00', 'ticker');
    assert(node('el000013').querySelector('svg path').getAttribute('d').startsWith('M4 4h21'), 'qr');
    equal(node('el000014').querySelector('.msp-el__body').style.backgroundColor, 'rgb(255, 0, 0)', 'box');
    equal(node('el000000').style.left, '10%', 'frame in % of the canvas');
});

check('field values: limit, category, dates, location, an empty value drops its prefix', () => {
    const fields = ['round_limit', 'round_category', 'event_date', 'location', 'round_start'];
    const elements = fields.map((field, index) => element(`fi00000${index}`, 'field', { field, prefix: 'P ' }));
    const { node } = render(elements, baseState());
    equal(text(node('fi000000')), 'P 60 min', 'limit');
    equal(text(node('fi000001')), 'P Solo', 'category');
    equal(text(node('fi000002')), 'P 20 November 2026 – 21 November 2026', 'dates');
    equal(text(node('fi000003')), 'P Prague', 'location');
    assert(/^P \d{2}:\d{2}$/.test(text(node('fi000004'))), `start ${text(node('fi000004'))}`);
    const none = render([element('fi000009', 'field', { field: 'round_name', prefix: 'P ' })], baseState({ round: null, stopwatch: null }));
    equal(text(none.node('fi000009')), '', 'no round');
});

// ---- phases

check('visibility per phase follows the stopwatch', () => {
    const elements = [
        element('ph000001', 'text', { text: 'before' }, { when: { phases: ['idle', 'scheduled'] } }),
        element('ph000002', 'text', { text: 'during' }, { when: { phases: ['running'] } }),
        element('ph000003', 'text', { text: 'after' }, { when: { phases: ['times_up', 'stopped'] } }),
        element('ph000004', 'text', { text: 'never' }, { when: { phases: [] } }),
        element('ph000005', 'text', { text: 'hidden' }, { hidden: true }),
    ];
    const cases = [
        [stopwatch(null, null), [true, false, false]],
        [stopwatch('scheduled', START + 30_000), [true, false, false]],
        [stopwatch('scheduled', START - 1_000), [false, true, false]],
        [stopwatch('running', START - 1_000), [false, true, false]],
        [stopwatch('running', START - 3_601_000), [false, false, true]],
        [stopwatch('stopped', START - 100_000, 60, START - 50_000), [false, false, true]],
    ];

    for (const [watch, expected] of cases) {
        const { node } = render(elements, baseState({ stopwatch: watch }));
        equal(['ph000001', 'ph000002', 'ph000003'].map((id) => visible(node(id))), expected, `phase of ${JSON.stringify(watch)}`);
        assert(!visible(node('ph000004')) && !visible(node('ph000005')), 'never / hidden');
    }
});

check('results and puzzle conditions', () => {
    const elements = [
        element('co000001', 'text', { text: 'a' }, { when: { results: 'published' } }),
        element('co000002', 'text', { text: 'b' }, { when: { results: 'not_published' } }),
        element('co000003', 'text', { text: 'c' }, { when: { puzzle: 'revealed' } }),
        element('co000004', 'text', { text: 'd' }, { when: { puzzle: 'not_revealed' } }),
    ];
    let { node } = render(elements, baseState());
    equal(['co000001', 'co000002', 'co000003', 'co000004'].map((id) => visible(node(id))), [false, true, false, true], 'before');
    ({ node } = render(elements, baseState({ round: { ...baseState().round, resultsPublished: true }, anyPuzzleRevealed: true })));
    equal(['co000001', 'co000002', 'co000003', 'co000004'].map((id) => visible(node(id))), [true, false, true, false], 'after');
});

check('the timer: countdown, big last seconds, warning colour, times up colour', () => {
    const timer = element('tm000001', 'timer', { bigCountdown: 10, warningSeconds: 300, phaseColors: { warning: '#ff0000', times_up: '#00ff00' } }, { style: { fontSize: 100 } });
    let { node } = render([timer], baseState({ stopwatch: stopwatch('scheduled', START + 65_000) }));
    equal(text(node('tm000001')), '01:05', 'countdown');
    ({ node } = render([timer], baseState({ stopwatch: stopwatch('scheduled', START + 7_500) })));
    equal(text(node('tm000001')), '8', 'big number');
    equal(node('tm000001').querySelector('.msp-el__body').style.fontSize, '103px', 'big but inside the frame (10 % of 1080 px)');
    ({ node } = render([timer], baseState({ stopwatch: stopwatch('running', START - 3_400_000) })));
    equal(node('tm000001').querySelector('.msp-el__body').style.color, 'rgb(255, 0, 0)', 'warning');
    equal(text(node('tm000001')), '56:40', 'elapsed');
    ({ node } = render([timer], baseState({ stopwatch: stopwatch('running', START - 3_700_000) })));
    equal(node('tm000001').querySelector('.msp-el__body').style.color, 'rgb(0, 255, 0)', 'times up');
    equal(text(node('tm000001')), '1:00:00', 'times up = limit');
});

check('progress: fill, drain, no limit hidden, warning bar', () => {
    let { node } = render([element('pg000001', 'progress', { warningSeconds: 60, warningColor: '#ff0000', barColor: '#00ff00' })], baseState({ stopwatch: stopwatch('running', START - 1_800_000) }));
    equal(node('pg000001').querySelector('.msp-el__bar').style.width, '50%', 'half');
    equal(node('pg000001').querySelector('.msp-el__bar').style.backgroundColor, 'rgb(0, 255, 0)', 'bar colour');
    ({ node } = render([element('pg000001', 'progress', { direction: 'drain' })], baseState({ stopwatch: stopwatch('running', START - 900_000) })));
    equal(node('pg000001').querySelector('.msp-el__bar').style.width, '75%', 'drain');
    ({ node } = render([element('pg000001', 'progress', { warningSeconds: 60, warningColor: '#ff0000' })], baseState({ stopwatch: stopwatch('running', START - 3_570_000) })));
    equal(node('pg000001').querySelector('.msp-el__bar').style.backgroundColor, 'rgb(255, 0, 0)', 'warning');
    ({ node } = render([element('pg000001', 'progress')], baseState({ stopwatch: { ...stopwatch('running', START - 1_000), minutesLimit: 0 } })));
    equal(node('pg000001').querySelector('.msp-el__track').style.visibility, 'hidden', 'no limit');
});

// ---- results

const ROW = (key, rank, name, extra = {}) => ({ key, rank, name, members: [], countries: [], resultSeconds: 3000 + rank, piecesPlaced: null, didNotFinish: false, tableNumber: rank, enteredAtMs: START - 100_000, ...extra });

check('results: each element honours its own source against published', () => {
    const elements = [
        element('rs000001', 'leaderboard', { source: 'published', whenUnpublished: 'text', unpublishedText: 'Results soon' }),
        element('rs000002', 'leaderboard', { source: 'live' }),
        element('rs000003', 'finished_count', { source: 'published' }),
        element('rs000004', 'ticker', { source: 'published' }),
    ];
    // The server sends rows because another element (rs000002) is live
    const unpublished = { published: false, finished: 2, total: 5, top: [ROW('a', 1, 'Gina Quick')], latest: [ROW('a', 1, 'Gina Quick')] };
    let { node } = render(elements, baseState({ results: unpublished }));
    equal(text(node('rs000001')), 'Results soon', 'published leaderboard waits');
    assert(text(node('rs000002')).includes('Gina Quick'), 'live leaderboard shows');
    equal(text(node('rs000003')), '', 'published count waits');
    equal(text(node('rs000004')), '', 'published ticker waits');
    ({ node } = render(elements, baseState({ results: { ...unpublished, published: true } })));
    assert(text(node('rs000001')).includes('Gina Quick'), 'published now');
    equal(text(node('rs000003')), '2 / 5 finished', 'count now');
    equal(resultsFor({ source: 'live' }, { results: null }).results, null, 'no results at all');
});

check('leaderboard: rows diffed by key - nodes reused and moved, removed rows gone, unfinished as pieces', () => {
    const { document, root } = dom();
    const elements = [element('lb000001', 'leaderboard', { source: 'live', columns: ['rank', 'name', 'members', 'result'], rows: 3 })];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    const state = (top) => baseState({ results: { published: false, finished: null, total: null, top, latest: [] } });
    renderer.render(state([ROW('a', 1, 'A'), ROW('b', 2, 'B'), ROW('c', 3, 'C', { members: ['C1', 'C2'] })]), START);
    const rows = () => [...root.querySelectorAll('.msp-el__row')];
    const before = Object.fromEntries(rows().map((row) => [row.querySelector('.msp-el__name').textContent, row]));
    equal(rows()[2].querySelector('.msp-el__members').textContent, 'C1, C2', 'members');
    renderer.render(state([ROW('c', 1, 'C'), ROW('a', 2, 'A'), ROW('d', 3, 'D', { didNotFinish: true, piecesPlaced: 850, resultSeconds: 5400 })]), START);
    equal(rows().map((row) => row.querySelector('.msp-el__name').textContent), ['C', 'A', 'D'], 'order');
    assert(rows()[0] === before.C && rows()[1] === before.A, 'nodes reused');
    assert(!root.contains(before.B), 'removed');
    equal(rows()[2].querySelector('.msp-el__cell--result').textContent, '850 pieces', 'unfinished');
    // The highlight of a just added row ends by itself
    renderer.render(state([ROW('e', 1, 'E', { enteredAtMs: START - 2_000 })]), START);
    assert(rows()[0].style.boxShadow !== '', 'highlighted');
    equal(renderer.nextChangeMs(state([ROW('e', 1, 'E', { enteredAtMs: START - 2_000 })]), START), 8_005, 'next change at the highlight end');
});

// The extra time after the limit (docs/features/online-competitions/extra-time.md): the server ranks, the row says so
check('leaderboard: a result in the extra time is tagged after the time or the pieces, the others as ever', () => {
    const { document, root } = dom();
    const elements = [element('lb000001', 'leaderboard', { source: 'live', columns: ['rank', 'name', 'result'], rows: 3 })];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    const state = baseState({ results: { published: false, finished: null, total: null, top: [
        ROW('a', 1, 'A', { resultSeconds: 3540 }),
        ROW('b', 2, 'B', { resultSeconds: 3720, inExtraTime: true }),
        ROW('c', 3, 'C', { didNotFinish: true, piecesPlaced: 850, resultSeconds: null, inExtraTime: true }),
    ], latest: [] } });
    state.texts = { ...state.texts, extraTime: 'Extra time' };
    renderer.render(state, START);
    const cells = [...root.querySelectorAll('.msp-el__row .msp-el__cell--result')].map((cell) => cell.textContent);
    equal(cells, ['59:00', '1:02:00 · Extra time', '850 pieces · Extra time'], 'tagged');
});

// An online round's extra time after the limit (extra-time.md "As built: the displays"): the clock counts on, the status
// line is the Stopwatch screen's "Extra time m:ss · N still going", then "Time's up" - only with `extraEndsAtMs`
const EXTRA_TEXTS = { extraTimeLeft: 'Extra time %time%', stillGoing: { message: '{1}1 still going|[0,Inf[%count% still going', locale: 'en' } };

function extraState(nowOffsetMs, { extra = true, stillGoing = null, texts = EXTRA_TEXTS } = {}) {
    // Started 61 minutes before START: one minute past the 60-minute limit, 10 minutes of extra time
    const startedAtMs = START - 61 * 60_000 + nowOffsetMs;
    const clock = { ...stopwatch('running', startedAtMs, 60), ...(extra ? { extraEndsAtMs: startedAtMs + 70 * 60_000 } : {}) };
    const state = baseState({ stopwatch: clock, ...(stillGoing === null ? {} : { stillGoing }) });
    state.texts = { ...state.texts, ...texts };

    return state;
}

check('extra time: the timer counts on, the line says the time left and who is still going, every second', () => {
    const elements = [
        element('ex000001', 'timer', { mode: 'auto', format: 'auto' }),
        element('ex000002', 'status'),
        element('ex000003', 'timer', { mode: 'remaining', format: 'auto' }),
        element('ex000004', 'text', { text: 'after the limit' }, { when: { phases: ['times_up'] } }),
        element('ex000005', 'text', { text: 'while running' }, { when: { phases: ['running'] } }),
    ];
    const { renderer, node } = render(elements, extraState(0));
    equal(text(node('ex000001')), '1:01:00', 'the total time');
    equal(text(node('ex000002')), 'Extra time 9:00', 'no number before an answer');
    equal(text(node('ex000003')), '00:00', 'remaining stays at the end of the limit');
    equal([visible(node('ex000004')), visible(node('ex000005'))], [true, false], 'the phase stays times_up');
    equal(renderer.nextChangeMs(extraState(0), START), 1_005, 'every second');

    renderer.render(extraState(0, { stillGoing: 3 }), START + 1_500);
    equal(text(node('ex000001')), '1:01:01', 'counting on');
    equal(text(node('ex000002')), 'Extra time 8:59\u00a0· 3 still going', 'with the number');
    equal(renderer.nextChangeMs(extraState(0, { stillGoing: 3 }), START + 1_500), 505, 'the next whole second');
    renderer.render(extraState(0, { stillGoing: 1 }), START);
    equal(text(node('ex000002')), 'Extra time 9:00\u00a0· 1 still going', 'one');
    renderer.render(extraState(0, { stillGoing: 0 }), START);
    equal(text(node('ex000002')), 'Extra time 9:00\u00a0· 0 still going', 'nobody any more');
});

check('extra time: over at its end - "Time\'s up", the clock stays at the end and stands still', () => {
    const elements = [element('ex000011', 'timer', { mode: 'elapsed', format: 'auto' }), element('ex000012', 'status')];
    const state = extraState(0, { stillGoing: 2 });
    const end = START + 9 * 60_000;
    const { renderer, node } = render(elements, state, end - 1);
    equal(text(node('ex000012')), 'Extra time 0:01\u00a0· 2 still going', 'the last second');
    renderer.render(state, end);
    equal(text(node('ex000011')), '1:10:00', 'at the end of the extra time');
    equal(text(node('ex000012')), "Time's up", 'over');
    renderer.render(state, end + 600_000);
    equal(text(node('ex000011')), '1:10:00', 'and stays there');
    equal(renderer.nextChangeMs(state, end + 600_000), null, 'nothing moves');
});

check('extra time: the line wins over an own times_up text during it, which comes back after; languages pick their plural', () => {
    const props = { texts: { times_up: 'Hands up!' } };
    const view = { phase: 'times_up', countdownMs: 0, inExtraTime: true, extraLeftMs: 107_500 };
    equal(statusText(props, view, EXTRA_TEXTS, 4), 'Extra time 1:48\u00a0· 4 still going', 'the line');
    equal(statusText(props, { ...view, inExtraTime: false, extraLeftMs: 0 }, EXTRA_TEXTS, 4), 'Hands up!', 'the own text after it');
    const czech = { extraTimeLeft: 'Prodloužení %time%', stillGoing: { message: '{1}1 pokračuje|[2,4]%count% pokračují|[0,Inf[%count% pokračuje', locale: 'cs' } };
    equal([1, 3, 5].map((count) => statusText({}, view, czech, count)), ['Prodloužení 1:48\u00a0· 1 pokračuje', 'Prodloužení 1:48\u00a0· 3 pokračují', 'Prodloužení 1:48\u00a0· 5 pokračuje'], 'Czech');
    const japanese = { extraTimeLeft: '延長時間 %time%', stillGoing: { message: '%count%人が続行中', locale: 'ja' } };
    equal(statusText({}, view, japanese, 2), '延長時間 1:48\u00a0· 2人が続行中', 'Japanese');
    // A state without the texts (never sent without the extra time) keeps "Time's up"
    equal(statusText({}, view, { timesUp: "Time's up" }, 4), "Time's up", 'no texts');
});

check('extra time: the line shrinks to fit a narrow status (an overlay\'s), and gets its own size back after', () => {
    const elements = [element('ex000031', 'status', {}, { style: { fontSize: 32 } })];
    const state = extraState(0, { stillGoing: 2 });
    const { renderer, node } = render(elements, state);
    const body = node('ex000031').querySelector('.msp-el__body');
    // jsdom has no layout: a frame of 300 px holding a line 600 px wide
    Object.defineProperty(body, 'clientWidth', { configurable: true, get: () => 300 });
    Object.defineProperty(body, 'scrollWidth', { configurable: true, get: () => 600 });
    renderer.render(state, START + 1_000);
    equal(body.style.fontSize, '16px', 'shrunk to fit');
    equal(body.style.fontVariantNumeric, 'tabular-nums', 'digits of one width while it counts down');
    renderer.render(state, START + 9 * 60_000);
    equal(text(node('ex000031')), "Time's up", 'over');
    equal(body.style.fontSize, '32px', 'its own size again');
    equal(body.style.fontVariantNumeric, '', 'and its own digits');
});

check('extra time: a plural message the helper cannot read keeps the time alone - the clock never stops', () => {
    const view = { phase: 'times_up', countdownMs: 0, inExtraTime: true, extraLeftMs: 107_500 };
    // A message whose getter throws stands for a browser without what the helper needs (an old TV)
    const texts = { extraTimeLeft: 'Extra time %time%', stillGoing: { get message() { throw new Error('old engine'); }, locale: 'en' } };
    equal(statusText({}, view, texts, 3), 'Extra time 1:48', 'the time alone');
});

check('extra time: a round without it keeps "Time\'s up" at the limit and a clock that stands still', () => {
    const elements = [element('ex000021', 'timer', { mode: 'auto', format: 'auto' }), element('ex000022', 'status')];
    const state = extraState(0, { extra: false, texts: {} });
    const { renderer, node } = render(elements, state);
    equal(text(node('ex000021')), '1:00:00', 'the limit');
    equal(text(node('ex000022')), "Time's up", 'time is up');
    equal(renderer.nextChangeMs(state, START), null, 'nothing moves');
    // A host's stop inside the extra time: stopped there, as any stop
    const stopped = extraState(0);
    stopped.stopwatch = { ...stopped.stopwatch, status: 'stopped', stoppedAtMs: START - 30_000, extraEndsAtMs: START - 30_000 };
    renderer.render(stopped, START);
    equal([text(node('ex000021')), text(node('ex000022'))], ['1:00:30', 'Paused'], 'a stop inside it');
});

check('when results are in (has_rows): a panel box, its title and the list stay off until a row is in', () => {
    const { document, root } = dom();
    const elements = [
        element('hr000001', 'box', {}, { when: { results: 'has_rows' } }),
        element('hr000002', 'text', { text: 'Just finished' }, { when: { results: 'has_rows' } }),
        element('hr000003', 'ticker', { source: 'live' }, { when: { results: 'has_rows' } }),
        element('hr000004', 'text', { text: 'Always' }),
    ];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'overlay' });
    const nodes = () => [...root.querySelectorAll('.msp-el')];
    const state = (results) => baseState({ kind: 'overlay', results });
    renderer.render(state(null), START);
    equal(nodes().map(visible), [false, false, false, true], 'no results at all');
    renderer.render(state({ published: false, finished: 0, total: 10, top: [], latest: [] }), START);
    equal(nodes().map(visible), [false, false, false, true], 'results, but no row yet');
    renderer.render(state({ published: false, finished: 1, total: 10, top: [], latest: [ROW('a', null, 'Anna')] }), START);
    equal(nodes().map(visible), [true, true, true, true], 'a row is in');
    // Only rows a list of this design shows count: `top` rows are no ticker's
    renderer.render(state({ published: false, finished: 1, total: 10, top: [ROW('b', 1, 'Ben')], latest: [] }), START);
    equal(nodes().map(visible), [false, false, false, true], 'rows of another list');
});

check('when results are in: a published-only list counts once published', () => {
    const elements = [
        element('hp000001', 'box', {}, { when: { results: 'has_rows' } }),
        element('hp000002', 'leaderboard', { source: 'published' }),
    ];
    const before = render(elements, baseState({ results: { published: false, finished: 1, total: 10, top: [ROW('c', 1, 'Cid')], latest: [] } }));
    equal(visible(before.node('hp000001')), false, 'not published yet');
    const after = render(elements, baseState({ results: { published: true, finished: 1, total: 10, top: [ROW('c', 1, 'Cid')], latest: [] } }));
    equal(visible(after.node('hp000001')), true, 'published');
});

check('field puzzle_label: the label of the round puzzle at its position, nothing without labels', () => {
    const elements = [
        element('pl000001', 'field', { field: 'puzzle_label', position: 2 }),
        element('pl000002', 'field', { field: 'puzzle_label' }),
        element('pl000003', 'field', { field: 'puzzle_label', position: 4 }),
    ];
    const shown = render(elements, baseState({ puzzleLabels: { 1: 'Challenge 3', 2: 'Challenge 4' } }));
    equal(text(shown.node('pl000001')), 'Challenge 4', 'position 2');
    equal(text(shown.node('pl000002')), 'Challenge 3', 'no position = the first');
    equal(text(shown.node('pl000003')), '', 'no such puzzle');
    const none = render(elements, baseState());
    equal(text(none.node('pl000001')), '', 'a state without labels');
});

check('leaderboard name lines: long names wrap only on an element that asks for it', () => {
    const long = 'Hanna Longname-Fastpuzzler & Ingrid Evenlongername';
    const state = baseState({ results: { published: false, finished: 1, total: 2, top: [ROW('a', 1, long)], latest: [] } });
    const wrapped = render([element('nl000001', 'leaderboard', { source: 'live', nameLines: 2 })], state);
    const row = wrapped.root.querySelector('.msp-el__row');
    assert(row.classList.contains('msp-el__row--wrap'), 'wrap class');
    equal(row.style.getPropertyValue('--msp-name-lines'), '2', 'line count');
    equal(row.querySelector('.msp-el__name').textContent, long, 'the whole name');
    const plain = render([element('nl000002', 'leaderboard', { source: 'live' })], state);
    const plainRow = plain.root.querySelector('.msp-el__row');
    assert(!plainRow.classList.contains('msp-el__row--wrap') && plainRow.getAttribute('style') !== null && !plainRow.getAttribute('style').includes('--msp-name-lines'), 'one line as before');
});

check('views: a division / challenge element shows its own rows, a plain one the whole round, gating per element', () => {
    const DIVISION = '018d0004-0000-0000-0000-00000000d1d1';
    const elements = [
        element('vw000001', 'leaderboard', { source: 'live', columns: ['rank', 'name', 'result'] }),
        element('vw000002', 'leaderboard', { source: 'live', columns: ['rank', 'name', 'result'], division: DIVISION }),
        element('vw000003', 'leaderboard', { source: 'live', columns: ['rank', 'name', 'result'], challenge: 2, rows: 1 }),
        element('vw000004', 'ticker', { source: 'live', division: DIVISION }),
        element('vw000005', 'leaderboard', { source: 'published', division: DIVISION, whenUnpublished: 'text', unpublishedText: 'Soon' }),
    ];
    const whole = [ROW('a', 1, 'Ann'), ROW('b', 2, 'Ben'), ROW('c', 3, 'Cid')];
    const live = {
        published: false,
        finished: null,
        total: null,
        top: whole,
        latest: whole,
        views: {
            vw000002: [ROW('b', 1, 'Ben')],
            vw000003: [ROW('c', 1, 'Cid', { resultSeconds: 1500 }), ROW('a', 2, 'Ann', { resultSeconds: 1600 })],
            vw000004: [ROW('b', 1, 'Ben')],
        },
    };
    const names = (node) => [...node.querySelectorAll('.msp-el__name')].map((item) => item.textContent);
    let { node } = render(elements, baseState({ results: live }));
    equal(names(node('vw000001')), ['Ann', 'Ben', 'Cid'], 'plain leaderboard = the whole round');
    equal(names(node('vw000002')), ['Ben'], 'division leaderboard = its own rows');
    equal(text(node('vw000002').querySelector('.msp-el__cell--rank')), '1.', 'division rank');
    equal(names(node('vw000003')), ['Cid'], 'challenge rows, cut to the element rows');
    equal(text(node('vw000003').querySelector('.msp-el__cell--result')), '25:00', 'challenge own time');
    assert(text(node('vw000004')).includes('Ben') && !text(node('vw000004')).includes('Ann'), 'division ticker');
    equal(text(node('vw000005')), 'Soon', 'a published view element waits like any other');
    // Without its own rows (the editor's sample data, an element not saved yet) a view element shows the whole round
    ({ node } = render(elements, baseState({ results: { ...live, views: undefined } })));
    equal(names(node('vw000002')), ['Ann', 'Ben', 'Cid'], 'sample fallback');
    // Evil view data is plain text and no rows from a non-list
    ({ node } = render(elements, baseState({ results: { ...live, views: { vw000002: [ROW('x', 1, '<img src=x onerror=alert(1)>')], vw000003: 'nope' } } })));
    equal(names(node('vw000002')), ['<img src=x onerror=alert(1)>'], 'plain text');
    assert(node('vw000002').querySelector('img') === null, 'no element injected');
    equal(names(node('vw000003')), ['Ann'], 'a non-list view falls back to the whole round');
});

// ---- puzzles

check('puzzles: none before the reveal (hidden text), every revealed one up to max', () => {
    const elements = [element('pz000001', 'puzzle', { whenHidden: 'text', hiddenText: 'Revealed at the start', max: 2, show: ['name'] })];
    let { node } = render(elements, baseState());
    equal(text(node('pz000001')), 'Revealed at the start', 'hidden');
    equal(node('pz000001').querySelectorAll('.msp-el__puzzle').length, 0, 'no puzzle node');
    const puzzles = ['One', 'Two', 'Three'].map((name) => ({ name, brand: 'B', pieces: 500, imageUrl: null }));
    ({ node } = render(elements, baseState({ puzzles, anyPuzzleRevealed: true })));
    equal([...node('pz000001').querySelectorAll('.msp-el__puzzle-name')].map((item) => item.textContent), ['One', 'Two'], 'revealed up to max');
    assert(!visible(node('pz000001').querySelector('.msp-el__body > .msp-el__line')), 'hidden text gone');
});

// ---- QR, images, background, scale, invalid

check('QR: modules → one path, quiet zone, bad modules draw nothing', () => {
    equal(qrPath({ rows: ['110', '011', '000'] }, 0), { path: 'M0 0h2v1h-2zM1 1h2v1h-2z', size: 3 }, 'path');
    equal(qrPath({ rows: ['1'] }, 4).size, 9, 'quiet zone');
    equal(qrPath({ rows: ['1<script>', '11'] }, 0), null, 'not digits');
    equal(qrPath({ rows: ['10', '1'] }, 0), null, 'not square');
    const { node } = render([element('qr000001', 'qr', { fg: '#112233' })], baseState({ qr: { qr000001: { rows: ['"/><script>', 'x'] } } }));
    equal(node('qr000001').querySelector('svg'), null, 'nothing drawn');
});

check('canvas: background colour / transparent / chroma / image, scaled 16:9 with letterbox', () => {
    let rendered = render([], baseState(), START, { canvas: { background: { type: 'image', color: '#101010', image: { path: IMAGE, fit: 'contain', opacity: 0.5 } } } });
    equal(rendered.root.querySelector('.msp-display__background-image').getAttribute('src'), 'https://img.example/a.png', 'image');
    equal(rendered.root.querySelector('.msp-display__stage').style.backgroundColor, 'rgb(16, 16, 16)', 'colour');
    rendered = render([], baseState({ kind: 'overlay' }), START, { canvas: { background: { type: 'transparent' } } });
    equal(rendered.root.querySelector('.msp-display__stage').style.backgroundColor, 'transparent', 'transparent');
    rendered = render([], baseState(), START, { canvas: { background: { type: 'chroma', chroma: '#00ff00' } } });
    equal(rendered.root.querySelector('.msp-display__stage').style.backgroundColor, 'rgb(0, 255, 0)', 'chroma');
    rendered.renderer.fit(1000, 1000);
    equal(rendered.root.querySelector('.msp-display__stage').style.transform, 'translate(0px, 219px) scale(0.5208333333333334)', 'letterbox');
});

check('invalid link: a screen says so, an overlay shows nothing', () => {
    let rendered = render([element('iv000001', 'text', { text: 'x' })], baseState());
    rendered.renderer.showInvalid('No longer valid');
    equal(rendered.root.querySelector('.msp-display__invalid').textContent, 'No longer valid', 'screen text');
    equal(rendered.root.querySelector('.msp-display__stage').style.display, 'none', 'stage hidden');
    rendered.renderer.showInvalid(null);
    equal(rendered.root.querySelector('.msp-display__stage').style.display, '', 'back');
    rendered = render([element('iv000001', 'text', { text: 'x' })], baseState({ kind: 'overlay' }));
    rendered.renderer.showInvalid('No longer valid');
    equal(rendered.root.querySelector('.msp-display__invalid').style.display, 'none', 'overlay empty');
});

check('next change: every second while running or counting down, nothing while idle', () => {
    const elements = [element('nc000001', 'timer')];
    const { renderer } = render(elements, baseState());
    equal(renderer.nextChangeMs(baseState(), START), null, 'idle');
    equal(renderer.nextChangeMs(baseState({ stopwatch: stopwatch('running', START - 61_300) }), START), 705, 'running');
    equal(renderer.nextChangeMs(baseState({ stopwatch: stopwatch('scheduled', START + 9_200) }), START), 205, 'countdown');
    equal(renderer.nextChangeMs(baseState({ stopwatch: stopwatch('stopped', START - 9_000, 60, START - 1_000) }), START), null, 'stopped');
});

check('design swap: the old elements are gone, the element count is the new design', () => {
    const { renderer, root } = render([element('ds000001', 'text', { text: 'a' }), element('ds000002', 'timer')], baseState());

    for (let i = 0; i < 200; i += 1) {
        renderer.setDesign({ schema: 1, elements: [element('ds000003', 'leaderboard', { source: 'live' })] });
        renderer.setDesign({ schema: 1, elements: [element('ds000001', 'text', { text: 'a' }), element('ds000002', 'timer')] });
    }

    equal(root.querySelectorAll('.msp-el').length, 2, 'two elements');
    equal(renderer.elementCount, 2, 'count');
});

// ---- XSS corpus

const ALLOWED_TAGS = ['DIV', 'SPAN', 'IMG', 'svg', 'rect', 'path'];
const ALLOWED_ATTRIBUTES = ['class', 'style', 'src', 'alt', 'viewBox', 'preserveAspectRatio', 'shape-rendering', 'width', 'height', 'fill', 'd', 'stroke', 'stroke-width', 'vector-effect'];
const CLASS_PATTERN = /^(msp-[a-z0-9_-]+|fi|fi-[a-z]{2})$/;
const EVIL = '<img src=x onerror=alert(1)></script><script>alert(1)</script>"\'><svg onload=alert(1)>javascript:alert(1) expression(alert(1)) url(javascript:x)';

function evilStanding() {
    const score = { status: EVIL, scoreSeconds: EVIL, missingPieces: EVIL };
    const row = { key: EVIL, rank: EVIL, complete: EVIL, name: EVIL, members: [EVIL], countries: [EVIL, 'cz" onload="x', 'CZ', 'cz'], totalSeconds: EVIL, totalTimeSeconds: EVIL, totalMissingPieces: EVIL, totalPenaltySeconds: EVIL, roundsScored: EVIL, perRound: [score, EVIL, null], stageName: EVIL };

    return { name: EVIL, category: EVIL, provisional: EVIL, final: EVIL, roundsCounted: EVIL, roundsTotal: EVIL, rounds: [{ name: EVIL, counted: EVIL }, EVIL, null], rows: [row, { ...row, key: 'second' }, EVIL] };
}

function evilBracket() {
    const round = { name: EVIL, status: EVIL, current: EVIL, showsTop: true, entrants: [{ rank: EVIL, name: EVIL, qualified: EVIL }, EVIL, null], more: EVIL };

    return { category: EVIL, stages: [{ rounds: [round, EVIL, null] }, EVIL, { rounds: [{ ...round, status: 'live', current: true }] }], gaps: [[{ fromY: EVIL, toY: 'M0 0 L9 9' }, { fromY: 1, toY: 2 }, EVIL]] };
}

function evilState(standingIds = []) {
    const evilRow = { key: EVIL, rank: 1, name: EVIL, members: [EVIL], countries: [EVIL, 'cz" onload="x', 'CZ', 'cz'], resultSeconds: EVIL, piecesPlaced: EVIL, didNotFinish: false, tableNumber: EVIL, tableLabel: EVIL, enteredAtMs: EVIL };

    return baseState({
        locale: EVIL,
        competition: { name: EVIL, logoUrl: 'javascript:alert(1)', seriesLogoUrl: 'data:text/html,<script>alert(1)</script>', organizationLogoUrl: EVIL, location: EVIL, dateFrom: EVIL, dateTo: EVIL },
        round: { id: 'r1', name: EVIL, category: EVIL, badge: { bg: 'red;background:url(javascript:x)', fg: EVIL }, minutesLimit: 60, startsAtMs: START, timezone: EVIL, resultsPublished: true },
        stopwatch: stopwatch('running', START - 1_000),
        puzzles: [{ name: EVIL, brand: EVIL, pieces: EVIL, imageUrl: 'javascript:alert(1)' }],
        anyPuzzleRevealed: true,
        results: { published: true, finished: EVIL, total: EVIL, top: [evilRow], latest: [evilRow] },
        images: { [IMAGE]: 'javascript:alert(1)', [IMAGE2]: EVIL },
        qr: Object.fromEntries(Array.from({ length: 60 }, (_, index) => [`xss${String(index).padStart(5, '0')}`, { rows: [EVIL] }])),
        texts: Object.fromEntries(Object.keys(baseState().texts).map((key) => [key, EVIL])),
        standings: Object.fromEntries(standingIds.map((id) => [id, evilStanding()])),
        bracket: Object.fromEntries(standingIds.map((id) => [id, evilBracket()])),
        control: { message: EVIL, spotlight: evilRow },
    });
}

function injected(root) {
    for (const node of root.querySelectorAll('*')) {
        if (!ALLOWED_TAGS.includes(node.tagName)) {
            return `element ${node.tagName}`;
        }

        for (const attribute of node.getAttributeNames()) {
            if (!ALLOWED_ATTRIBUTES.includes(attribute)) {
                return `attribute ${attribute} on ${node.tagName}`;
            }
        }

        for (const token of (node.getAttribute('class') ?? '').split(/\s+/).filter(Boolean)) {
            if (!CLASS_PATTERN.test(token)) {
                return `class ${token}`;
            }
        }

        const style = node.getAttribute('style') ?? '';

        if (/url\(|javascript|expression|behavior|<|>/i.test(style)) {
            return `style ${style}`;
        }

        if (node.tagName === 'IMG' && node.hasAttribute('src') && !/^https?:\/\//.test(node.getAttribute('src'))) {
            return `img src ${node.getAttribute('src')}`;
        }
    }

    return null;
}

const corpus = JSON.parse(readFileSync(new URL('./fixtures/display-design-cases.json', import.meta.url), 'utf8'));

for (const testCase of corpus.cases) {
    check(`xss corpus: ${testCase.name}`, () => {
        const input = JSON.parse(JSON.stringify(testCase.input ?? null));
        const { document, root } = dom();
        const renderer = createRenderer({ document, root, design: input, competitionId: corpus.competitionId, kind: 'screen' });
        const ids = (Array.isArray(input?.elements) ? input.elements : []).map((item) => item?.id).filter((id) => typeof id === 'string');
        renderer.render(evilState(ids), START);
        renderer.render(baseState(), START);
        renderer.render(evilState(ids), START + 5_000);
        const problem = injected(root);

        return problem === null ? true : problem;
    });
}

check('xss: every element type fed evil data in every string', () => {
    const types = ['timer', 'status', 'progress', 'text', 'field', 'round_badge', 'image', 'rotator', 'clock', 'puzzle', 'finished_count', 'leaderboard', 'ticker', 'qr', 'box'];
    const elements = [];
    types.forEach((type, index) => {
        elements.push(element(`xss${String(index).padStart(5, '0')}`, type, {
            text: EVIL, prefix: EVIL, suffix: EVIL, texts: { running: EVIL }, source: 'live', path: IMAGE, images: [{ path: IMAGE }, { path: IMAGE2 }],
            columns: ['rank', 'flag', 'name', 'members', 'result', 'table'], whenHidden: 'text', hiddenText: EVIL, show: ['image', 'name', 'brand', 'pieces'],
        }));
    });
    ['competition_name', 'round_name', 'round_category', 'round_limit', 'round_start', 'location', 'event_date'].forEach((field, index) => {
        elements.push(element(`fld${String(index).padStart(5, '0')}`, 'field', { field, prefix: EVIL }));
    });
    elements.push(element('lgo00001', 'image', { source: 'competition_logo' }), element('lgo00002', 'image', { source: 'series_logo' }), element('lgo00003', 'image', { source: 'organization_logo' }));
    const { document, root, window } = dom();
    const renderer = createRenderer({ document, root, design: { schema: 1, elements, canvas: { background: { type: 'image', image: { path: IMAGE } } } }, competitionId: COMPETITION, kind: 'screen' });
    renderer.render(evilState(), START);
    const problem = injected(root);
    assert(problem === null, problem);
    assert(root.textContent.includes('<img src=x onerror=alert(1)>'), 'shown as text');
    assert(window.document.querySelectorAll('script').length === 0, 'no script');
    // Countries: only the valid lowercase code becomes a flag class
    equal([...root.querySelectorAll('.fi')].map((flag) => flag.className), ['fi fi-cz'], 'flags');
});

// ---- standings (competition toolkit v2 S2)

const SCORE = (seconds, status = 'finished', missingPieces = 0) => ({ status, scoreSeconds: seconds, missingPieces });
const NOT_COUNTED = { status: 'not_counted', scoreSeconds: null, missingPieces: 0 };
const STANDING_ROW = (key, rank, name, totalSeconds, extra = {}) => ({
    key, rank, complete: true, name, members: [], countries: ['cz'], totalSeconds, totalTimeSeconds: totalSeconds, totalMissingPieces: 0, totalPenaltySeconds: 0, roundsScored: 2,
    perRound: [SCORE(totalSeconds - 1000), SCORE(1000), NOT_COUNTED], ...extra,
});
const STANDING = (rows, extra = {}) => ({
    name: 'World Series - Solo', category: 'solo', provisional: true, final: false, roundsCounted: 2, roundsTotal: 3,
    rounds: [{ name: 'Solo 1', counted: true }, { name: 'Solo 2', counted: true }, { name: 'Solo 3', counted: false }], rows, ...extra,
});
const standingRows = (root) => [...root.querySelectorAll('.msp-standings__rows .msp-standings__row')];

check('standings: title, provisional badge, ranks with podium, rounds, T6 total + missing pieces, incomplete rows', () => {
    const columns = ['rank', 'flag', 'name', 'members', 'total', 'rounds', 'missing'];
    const standing = STANDING([
        STANDING_ROW('a', 1, 'Dora', 2400),
        STANDING_ROW('b', 2, 'Bob', 4900, { totalTimeSeconds: 4800, totalMissingPieces: 50, totalPenaltySeconds: 100, perRound: [SCORE(1300, 'unfinished', 50), SCORE(3600), NOT_COUNTED] }),
        STANDING_ROW('c', 3, 'Team Cyril', 5400, { members: ['Cyril', 'Eve'], countries: ['cz', 'sk'] }),
        STANDING_ROW('d', 4, 'Alice', 6000),
        // A status this renderer does not know yet (no_show) - its score shows
        STANDING_ROW('e', 5, 'Eva', 7200, { perRound: [SCORE(3600, 'no_show'), SCORE(3600), NOT_COUNTED] }),
        STANDING_ROW('f', null, 'Filip', 1500, { complete: false, roundsScored: 1, perRound: [SCORE(1500), { status: 'did_not_start', scoreSeconds: null, missingPieces: 0 }, NOT_COUNTED] }),
    ]);
    const { root, node } = render([element('st000001', 'standings', { columns, rows: 10, title: true })], baseState({ standings: { st000001: standing } }));
    const el = node('st000001');
    equal(el.querySelector('.msp-standings__name').textContent, 'World Series - Solo', 'name');
    equal(el.querySelector('.msp-standings__badge').textContent, 'Provisional', 'badge');
    equal(el.querySelector('.msp-standings__subtitle-text').textContent, '2 of 3 rounds', 'subtitle');
    const rows = standingRows(root);
    equal(rows.map((row) => row.querySelector('.msp-standings__rank').textContent), ['1', '2', '3', '4', '5', '–'], 'ranks');
    equal(rows.slice(0, 4).map((row) => row.querySelector('.msp-standings__rank').className), ['msp-standings__rank msp-standings__rank--1', 'msp-standings__rank msp-standings__rank--2', 'msp-standings__rank msp-standings__rank--3', 'msp-standings__rank'], 'podium');
    equal(rows.map((row) => row.querySelector('.msp-standings__total').textContent), ['40:00', '1:21:40', '1:30:00', '1:40:00', '2:00:00', '25:00'], 'penalised totals');
    equal(rows[1].querySelector('.msp-standings__missing').textContent, '50 pieces missing', 'missing pieces');
    assert(rows[0].querySelector('.msp-standings__missing').style.display === 'none', 'nothing missing = no line');
    equal([...rows[1].querySelectorAll('.msp-standings__cell--round')].map(text), ['21:40*', '1:00:00', '–'], 'rounds: unfinished starred, not counted dashed');
    equal(rows[4].querySelector('.msp-standings__cell--round').textContent, '1:00:00', 'an unknown status shows its score');
    equal(rows[2].querySelector('.msp-standings__sub').textContent, 'Cyril, Eve', 'members');
    equal(rows[5].querySelector('.msp-standings__sub').textContent, '1 of 2 rounds', 'incomplete');
    equal([...rows[2].querySelectorAll('.fi')].map((flag) => flag.className), ['fi fi-cz', 'fi fi-sk'], 'flags');
    const head = el.querySelector('.msp-standings__row--head');
    assert(visible(head), 'head shown with the rounds column');
    equal([...head.querySelectorAll('.msp-standings__cell--round')].map(text), ['R1', 'R2', 'R3'], 'round labels');
    equal(head.querySelector('.msp-standings__total').textContent, 'Total', 'total label');
    // Row and head cells line up: the same fixed widths
    equal(head.querySelector('.msp-standings__cell--total').style.width, rows[0].querySelector('.msp-standings__cell--total').style.width, 'aligned');
});

check('standings: final subtitle, default columns, rows cut, no head without rounds', () => {
    const standing = STANDING([STANDING_ROW('a', 1, 'A', 100), STANDING_ROW('b', 2, 'B', 200), STANDING_ROW('c', 3, 'C', 300)], { provisional: false, final: true, roundsCounted: 3 });
    const { root, node } = render([element('st000001', 'standings', { rows: 2 })], baseState({ standings: { st000001: standing } }));
    const el = node('st000001');
    assert(!visible(el.querySelector('.msp-standings__badge')), 'no badge');
    equal(el.querySelector('.msp-standings__subtitle-text').textContent, 'Final - all 3 rounds', 'final');
    equal(standingRows(root).length, 2, 'rows cut');
    assert(!visible(el.querySelector('.msp-standings__row--head')), 'no head');
    assert(el.querySelector('.msp-standings__cell--round') === null, 'no round cells');
    assert(standingRows(root)[0].querySelector('.msp-standings__missing').style.display === 'none', 'no missing column');
});

check('standings: count the best N - dropped scores struck through, an incomplete row counts against roundsRequired', () => {
    const columns = ['rank', 'name', 'total', 'rounds'];
    const standing = STANDING([
        STANDING_ROW('a', 1, 'A', 100, { perRound: [SCORE(40), { ...SCORE(90), dropped: true }, NOT_COUNTED] }),
        STANDING_ROW('b', null, 'B', 50, { complete: false, roundsScored: 0, perRound: [{ status: 'did_not_start', scoreSeconds: null, missingPieces: 0 }, { status: 'did_not_start', scoreSeconds: null, missingPieces: 0 }, NOT_COUNTED] }),
    ], { roundsRequired: 1 });
    const { root } = render([element('st000001', 'standings', { columns, rows: 10 })], baseState({ standings: { st000001: standing } }));
    const rows = standingRows(root);
    equal([...rows[0].querySelectorAll('.msp-standings__cell--round')].map((cell) => cell.style.textDecoration), ['', 'line-through', ''], 'dropped struck');
    equal(rows[1].querySelector('.msp-standings__sub').textContent, '0 of 1 rounds', 'x of roundsRequired');
});

check('standings: no standing = whenEmpty (nothing or the own text), a later standing replaces it', () => {
    const { document, root } = dom();
    const elements = [element('st000001', 'standings', { whenEmpty: 'text', emptyText: 'Standings after round 1' }), element('st000002', 'standings')];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'overlay' });
    renderer.render(baseState({ standings: { st000001: null, st000002: null } }), START);
    const [first, second] = root.querySelectorAll('.msp-el');
    equal(first.querySelector('.msp-standings__empty').textContent, 'Standings after round 1', 'own text');
    assert(!visible(first.querySelector('.msp-standings__title')), 'no title');
    assert(!visible(second.querySelector('.msp-standings__empty')), 'nothing');
    equal(second.querySelectorAll('.msp-standings__rows .msp-standings__row').length, 0, 'no rows');
    // No `standings` in the state at all (an old answer) - the same
    renderer.render(baseState(), START);
    assert(visible(first.querySelector('.msp-standings__empty')), 'still the text');
    renderer.render(baseState({ standings: { st000001: STANDING([STANDING_ROW('a', 1, 'A', 100)]), st000002: null } }), START);
    assert(!visible(first.querySelector('.msp-standings__empty')), 'text gone');
    equal(first.querySelectorAll('.msp-standings__rows .msp-standings__row').length, 1, 'row shown');
    // An unpublished standing afterwards - empty again
    renderer.render(baseState({ standings: { st000001: null, st000002: null } }), START);
    equal(first.querySelectorAll('.msp-standings__rows .msp-standings__row').length, 0, 'rows gone');
    assert(visible(first.querySelector('.msp-standings__empty')), 'text back');
});

check('standings: rows diffed by key (nodes reused and moved), another round count rebuilds the cells', () => {
    const { document, root } = dom();
    const elements = [element('st000001', 'standings', { columns: ['rank', 'name', 'total', 'rounds'] })];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    const state = (rows, extra = {}) => baseState({ standings: { st000001: STANDING(rows, extra) } });
    renderer.render(state([STANDING_ROW('a', 1, 'A', 100), STANDING_ROW('b', 2, 'B', 200), STANDING_ROW('c', 3, 'C', 300)]), START);
    const before = Object.fromEntries(standingRows(root).map((row) => [row.querySelector('.msp-standings__entrant').textContent, row]));
    renderer.render(state([STANDING_ROW('c', 1, 'C', 90), STANDING_ROW('a', 2, 'A', 100)]), START);
    equal(standingRows(root).map((row) => row.querySelector('.msp-standings__entrant').textContent), ['C', 'A'], 'order');
    assert(standingRows(root)[0] === before.C && standingRows(root)[1] === before.A, 'nodes reused');
    assert(!root.contains(before.B), 'removed');
    equal(standingRows(root)[0].querySelector('.msp-standings__rank').textContent, '1', 'rank updated');
    // A fourth round added to the standing: every row gets its cells again
    const rounds = [...STANDING([]).rounds, { name: 'Solo 4', counted: false }];
    renderer.render(state([STANDING_ROW('c', 1, 'C', 90, { perRound: [SCORE(40), SCORE(50), NOT_COUNTED, NOT_COUNTED] })], { rounds, roundsTotal: 4 }), START);
    equal(standingRows(root)[0].querySelectorAll('.msp-standings__cell--round').length, 4, 'four round cells');
    equal(root.querySelectorAll('.msp-standings__row--head .msp-standings__cell--round').length, 4, 'four labels');
    // The standing changes nothing by itself - no timer for it
    equal(renderer.nextChangeMs(state([STANDING_ROW('c', 1, 'C', 90)]), START), null, 'no next change');
});

// ---- a `stages` standing (competition toolkit v2 S5b): the final classification across the bracket

const STAGES_TEXTS = { ...baseState().texts, standingStagesOf: 'after %counted% of %count% stages' };
const STAGE_ROW = (key, rank, stageRank, name, seconds, stage, stageName, extra = {}) => ({
    key, rank, complete: true, name, members: [], countries: ['cz'], totalSeconds: seconds, totalTimeSeconds: seconds, totalMissingPieces: 0, totalPenaltySeconds: 0, roundsScored: 1,
    perRound: [SCORE(seconds), NOT_COUNTED, NOT_COUNTED], stage, stageName, stageRank, ...extra,
});
const STAGES_STANDING = (rows, stages, extra = {}) => ({
    name: 'Final classification', category: 'solo', provisional: true, final: false, roundsCounted: 2, roundsTotal: 3, stages,
    rounds: [{ name: 'Group A', counted: true }, { name: 'Group B', counted: true }, { name: 'Final', counted: false }], rows, ...extra,
});
const stagesState = (standing) => baseState({ standings: { st000001: standing }, texts: STAGES_TEXTS });

check('standings: a stages standing - the stage place, qualified without one, no round columns, "after 1 of 2 stages"', () => {
    // The groups classified, the final not: the qualified are one group without a place, the others keep their group's
    const standing = STAGES_STANDING([
        STAGE_ROW('a', null, null, 'Anna', 3000, 2, '✓ Final', { complete: false }),
        STAGE_ROW('b', null, null, 'Ben', 3100, 2, '✓ Final', { complete: false }),
        STAGE_ROW('c', null, 2, 'Cara', 3300, 1, 'Group A / Group B'),
        STAGE_ROW('d', null, 4, 'Dan', 3600, 1, 'Group A / Group B', { totalMissingPieces: 20, perRound: [SCORE(3600, 'unfinished', 20), NOT_COUNTED, NOT_COUNTED] }),
        STAGE_ROW('i', null, 3, 'Ivan', 3400, 1, 'Group A / Group B'),
    ], { classified: 1, total: 2, numbered: false });
    const columns = ['rank', 'name', 'stage', 'rounds', 'total', 'missing'];
    const { root, node } = render([element('st000001', 'standings', { columns, rows: 10, title: true })], stagesState(standing));
    const el = node('st000001');
    equal(el.querySelector('.msp-standings__badge').textContent, 'Provisional', 'badge');
    equal(el.querySelector('.msp-standings__subtitle-text').textContent, 'after 1 of 2 stages', 'subtitle by stages');
    const rows = standingRows(root);
    equal(rows.map((row) => row.querySelector('.msp-standings__rank').textContent), ['–', '–', '2', '4', '3'], 'the stage places');
    // A group's 2nd is no podium - only the last stage has one
    equal(rows.map((row) => row.querySelector('.msp-standings__rank').className), Array(5).fill('msp-standings__rank'), 'no podium outside the last stage');
    equal(rows.map((row) => row.querySelector('.msp-standings__cell--stage').textContent), ['✓ Final', '✓ Final', 'Group A / Group B', 'Group A / Group B', 'Group A / Group B'], 'stage column');
    assert(el.querySelector('.msp-standings__cell--round') === null, 'no round columns');
    equal(rows.map((row) => row.querySelector('.msp-standings__total').textContent), ['50:00', '51:40', '55:00', '1:00:00', '56:40'], 'the result in the stage round');
    // Not numbered: the place is in the place column already - no "(n.)"; the missing pieces still show
    equal(rows.map((row) => row.querySelector('.msp-standings__missing').textContent), ['', '', '', '−20', ''], 'missing only (no text for 20 in this state - the fallback)');
    // Qualified rows are not "incomplete" - no "0 of 2 rounds" under their name
    equal(rows.map((row) => row.querySelector('.msp-standings__sub').textContent), ['', '', '', '', ''], 'no incomplete text');
    const head = el.querySelector('.msp-standings__row--head');
    assert(visible(head), 'head shown with the stage column');
    equal(head.querySelectorAll('.msp-standings__cell--round').length, 0, 'no round labels');
    // Its stages clash (none): the badge alone
    const clash = render([element('st000001', 'standings', { title: true })], stagesState(STAGES_STANDING([], { classified: 0, total: 0, numbered: false })));
    equal(clash.node('st000001').querySelector('.msp-standings__subtitle-text').textContent, '', 'no stages - no count');
});

check('standings: a stages standing numbered across the stages - the number, (n.) under the result, podium in the last stage, final', () => {
    const standing = STAGES_STANDING([
        STAGE_ROW('a', 1, 1, 'Anna', 3000, 2, 'Final'),
        STAGE_ROW('g', 2, 2, 'Gina', 3100, 2, 'Final'),
        STAGE_ROW('h', 3, 3, 'Hugo', 3300, 2, 'Final'),
        STAGE_ROW('b', 4, 2, 'Ben', 2900, 1, 'Group A / Group B'),
        STAGE_ROW('c', 4, 2, 'Cara', 2950, 1, 'Group A / Group B'),
        STAGE_ROW('d', null, null, 'Dan', 3600, 1, 'Group A / Group B'),
    ], { classified: 2, total: 2, numbered: true }, { provisional: false, final: true, roundsCounted: 3 });
    const { root, node } = render([element('st000001', 'standings', { columns: ['rank', 'name', 'total'], rows: 10, title: true })], stagesState(standing));
    const el = node('st000001');
    assert(!visible(el.querySelector('.msp-standings__badge')), 'no badge');
    equal(el.querySelector('.msp-standings__subtitle-text').textContent, 'Final - all 3 rounds', 'final as on the public page');
    const rows = standingRows(root);
    equal(rows.map((row) => row.querySelector('.msp-standings__rank').textContent), ['1', '2', '3', '4', '4', '–'], 'numbered across the stages');
    equal(rows.slice(0, 4).map((row) => row.querySelector('.msp-standings__rank').className), ['msp-standings__rank msp-standings__rank--1', 'msp-standings__rank msp-standings__rank--2', 'msp-standings__rank msp-standings__rank--3', 'msp-standings__rank'], 'podium in the final');
    equal(rows.map((row) => row.querySelector('.msp-standings__missing').textContent), ['(1.)', '(2.)', '(3.)', '(2.)', '(2.)', ''], 'the round place under the result');
    // No stage column: each stage named on its first row
    equal(rows.map((row) => row.querySelector('.msp-standings__sub').textContent), ['Final', '', '', 'Group A / Group B', '', ''], 'stage on its first row');
    assert(!visible(el.querySelector('.msp-standings__row--head')), 'no head without rounds or stage columns');
});

check('standings: a sum standing turning into a stages one (and back) rebuilds the cells', () => {
    const { document, root } = dom();
    const elements = [element('st000001', 'standings', { columns: ['rank', 'name', 'total', 'rounds'] })];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    renderer.render(baseState({ standings: { st000001: STANDING([STANDING_ROW('a', 1, 'A', 100)]) } }), START);
    equal(standingRows(root)[0].querySelectorAll('.msp-standings__cell--round').length, 3, 'sum: a cell per round');
    renderer.render(stagesState(STAGES_STANDING([STAGE_ROW('a', null, 5, 'A', 100, 1, 'Group A')], { classified: 1, total: 2, numbered: false })), START);
    equal(standingRows(root)[0].querySelectorAll('.msp-standings__cell--round').length, 0, 'stages: none');
    equal(standingRows(root)[0].querySelector('.msp-standings__rank').textContent, '5', 'the stage place');
    renderer.render(baseState({ standings: { st000001: STANDING([STANDING_ROW('a', 1, 'A', 100)]) } }), START);
    equal(standingRows(root)[0].querySelectorAll('.msp-standings__cell--round').length, 3, 'sum again');
    equal(standingRows(root)[0].querySelector('.msp-standings__rank').textContent, '1', 'its rank');
});

check('xss: a stages standing fed evil data in every string', () => {
    const { document, root, window } = dom();
    const elements = [element('st000001', 'standings', { columns: ['rank', 'flag', 'name', 'members', 'total', 'missing'], title: true }), element('st000002', 'standings', { columns: ['rank', 'name', 'stage', 'total'] })];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    const evil = () => ({ ...evilStanding(), stages: { classified: EVIL, total: EVIL, numbered: true }, rows: evilStanding().rows.map((row) => (typeof row === 'object' ? { ...row, stage: EVIL, stageRank: EVIL } : row)) });
    const state = evilState();
    state.standings = { st000001: evil(), st000002: { ...evil(), stages: EVIL } };
    renderer.render(state, START);
    const problem = injected(root);
    assert(problem === null, problem);
    assert(root.textContent.includes('<img src=x onerror=alert(1)>'), 'shown as text');
    assert(window.document.querySelectorAll('script').length === 0, 'no script');
});

check('xss: a standing fed evil data in every string', () => {
    const { document, root, window } = dom();
    const elements = [element('st000001', 'standings', { columns: ['rank', 'flag', 'name', 'members', 'total', 'rounds', 'missing', 'stage'], whenEmpty: 'text', emptyText: EVIL }), element('st000002', 'standings', { whenEmpty: 'text', emptyText: EVIL })];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    const state = evilState(['st000001']);
    state.standings.st000002 = EVIL;
    renderer.render(state, START);
    renderer.render(baseState(), START);
    renderer.render(state, START + 1_000);
    const problem = injected(root);
    assert(problem === null, problem);
    assert(root.textContent.includes('<img src=x onerror=alert(1)>'), 'shown as text');
    assert(window.document.querySelectorAll('script').length === 0, 'no script');
    equal([...root.querySelectorAll('.fi')].map((flag) => flag.className), ['fi fi-cz', 'fi fi-cz'], 'flags');
});

// ---- live control (competition toolkit v2 L1/L2)

check('message: the live message, else the own text, else nothing at all (not even the panel)', () => {
    const { document, root } = dom();
    const elements = [
        element('ms000001', 'message', { whenEmpty: 'text', emptyText: 'Enjoy the round', maxLines: 3 }, { style: { background: '#000000' } }),
        element('ms000002', 'message'),
    ];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'overlay' });
    const [first, second] = root.querySelectorAll('.msp-el');

    // An old answer without `control` and a cleared message look the same
    for (const state of [baseState(), baseState({ control: { message: null, spotlight: null } })]) {
        renderer.render(state, START);
        equal(first.textContent, 'Enjoy the round', 'own text');
        equal(first.style.visibility, '', 'shown');
        equal(second.textContent, '', 'nothing');
        equal(second.style.visibility, 'hidden', 'the panel too');
    }

    renderer.render(baseState({ control: { message: 'Break - next round 14:30', spotlight: null } }), START);
    equal(first.textContent, 'Break - next round 14:30', 'message');
    equal(second.textContent, 'Break - next round 14:30', 'message');
    equal(second.style.visibility, '', 'shown');
    equal(first.querySelector('.msp-el__message').style.overflow, 'hidden', 'cut at maxLines');
    equal(renderer.nextChangeMs(baseState({ control: { message: 'x', spotlight: null } }), START), null, 'no timer of its own');
});

const SPOT_ROW = { key: 'k12', rank: 2, name: 'Jane Doe', members: [], countries: ['cz'], resultSeconds: 3725, piecesPlaced: null, didNotFinish: false, tableNumber: 12, enteredAtMs: START - 5_000 };

check('spotlight chosen: the name always, the result and rank only as the source allows', () => {
    const { document, root } = dom();
    const elements = [
        element('sp000001', 'spotlight', { pick: 'chosen', show: ['rank', 'flag', 'name', 'table', 'result'] }),
        element('sp000002', 'spotlight', { pick: 'chosen', show: ['name', 'result'], source: 'live' }),
    ];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'overlay' });
    const [published, live] = root.querySelectorAll('.msp-el');
    const round = (resultsPublished) => ({ ...baseState().round, resultsPublished });

    // Not published: the published one shows who and where, the live one the time too
    renderer.render(baseState({ round: round(false), results: { published: false, finished: null, total: null, top: [], latest: [] }, control: { message: null, spotlight: SPOT_ROW } }), START);
    equal(published.querySelector('.msp-spotlight__name').textContent, 'Jane Doe', 'name');
    equal(published.querySelector('.msp-spotlight__detail').textContent, 'Table 12', 'table, no time');
    assert(!visible(published.querySelector('.msp-spotlight__rank')), 'no rank');
    equal(published.querySelector('.fi').className, 'fi fi-cz', 'flag');
    equal(live.querySelector('.msp-spotlight__detail').textContent, '1:02:05', 'live time');

    // Published: everything
    renderer.render(baseState({ round: round(true), results: { published: true, finished: null, total: null, top: [], latest: [] }, control: { message: null, spotlight: SPOT_ROW } }), START);
    equal(published.querySelector('.msp-spotlight__rank').textContent, '2.', 'rank');
    equal(published.querySelector('.msp-spotlight__detail').textContent, 'Table 12 · 1:02:05', 'table + time');

    // Cleared: nothing at all
    renderer.render(baseState({ control: { message: null, spotlight: null } }), START);
    equal(published.style.visibility, 'hidden', 'no panel');
});

check('table labels: a labelled row shows its label (leaderboard, ticker, spotlight), an unlabelled one its number', () => {
    const elements = [
        element('tl000001', 'leaderboard', { source: 'live', columns: ['rank', 'name', 'table'] }),
        element('tl000002', 'ticker', { source: 'live' }),
        element('tl000003', 'spotlight', { pick: 'chosen', show: ['name', 'table'] }),
    ];
    const labelled = { ...SPOT_ROW, key: 'kl', rank: 1, name: 'Ada Label', tableNumber: 7, tableLabel: 'A1-1' };
    const plain = { ...SPOT_ROW, key: 'kp', rank: 2, name: 'Bo Plain', tableNumber: 40 };
    const evil = { ...SPOT_ROW, key: 'ke', rank: 3, name: 'Cy Evil', tableNumber: 8, tableLabel: EVIL };
    const { node, root } = render(elements, baseState({
        results: { published: false, finished: null, total: null, top: [labelled, plain, evil], latest: [labelled] },
        control: { message: null, spotlight: labelled },
    }));
    equal([...node('tl000001').querySelectorAll('.msp-el__cell--table')].map((cell) => cell.textContent), ['A1-1', '40', EVIL], 'leaderboard table cells');
    equal(text(node('tl000002')), 'Table A1-1 · Ada Label · 1:02:05', 'ticker');
    equal(node('tl000003').querySelector('.msp-spotlight__detail').textContent, 'Table A1-1', 'spotlight');
    equal(tableText({ tableNumber: 5, tableLabel: '' }), '5', 'an empty label is no label');
    equal(tableText({ tableNumber: null }), null, 'no table');
    const problem = injected(root);
    assert(problem === null, problem);
});

check('spotlight latest finisher: the newest result, whenUnpublished before publishing, own text without one', () => {
    const { document, root } = dom();
    const elements = [
        element('sp000001', 'spotlight', { pick: 'latest_finisher', whenUnpublished: 'text', unpublishedText: 'Results soon', whenEmpty: 'text', emptyText: 'Nobody yet' }),
        element('sp000002', 'spotlight', { pick: 'latest_finisher', source: 'live' }),
    ];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'overlay' });
    const [first, second] = root.querySelectorAll('.msp-el');
    const latest = { ...SPOT_ROW, key: 'newest', name: 'Ben Steady', tableNumber: 3 };

    renderer.render(baseState({ results: { published: false, finished: null, total: null, top: [], latest: [latest] } }), START);
    equal(first.querySelector('.msp-spotlight__empty').textContent, 'Results soon', 'unpublished text');
    equal(second.querySelector('.msp-spotlight__name').textContent, 'Ben Steady', 'live: the newest');

    renderer.render(baseState({ results: { published: true, finished: null, total: null, top: [], latest: [] } }), START);
    equal(first.querySelector('.msp-spotlight__empty').textContent, 'Nobody yet', 'no result yet');
    equal(second.style.visibility, 'hidden', 'nothing');

    renderer.render(baseState({ results: { published: true, finished: null, total: null, top: [], latest: [latest] } }), START);
    equal(first.querySelector('.msp-spotlight__name').textContent, 'Ben Steady', 'published: the newest');
    assert(!visible(first.querySelector('.msp-spotlight__empty')), 'text gone');
});

check('xss: a spotlight fed evil data', () => {
    const { document, root, window } = dom();
    const show = ['table', 'name', 'members', 'flag', 'result', 'rank'];
    const elements = [
        element('sp000001', 'spotlight', { pick: 'chosen', show, source: 'live', whenEmpty: 'text', emptyText: EVIL }),
        element('sp000002', 'spotlight', { pick: 'latest_finisher', show, whenUnpublished: 'text', unpublishedText: EVIL }),
    ];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    renderer.render(evilState(), START);
    renderer.render(baseState({ control: { message: null, spotlight: EVIL } }), START);
    renderer.render(evilState(), START + 1_000);
    const problem = injected(root);
    assert(problem === null, problem);
    assert(root.textContent.includes('<img src=x onerror=alert(1)>'), 'shown as text');
    assert(window.document.querySelectorAll('script').length === 0, 'no script');
    equal([...root.querySelectorAll('.fi')].map((flag) => flag.className), ['fi fi-cz', 'fi fi-cz'], 'flags');
});

check('xss: a message fed evil data', () => {
    const { document, root, window } = dom();
    const elements = [element('ms000001', 'message', { whenEmpty: 'text', emptyText: EVIL }), element('ms000002', 'message')];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    renderer.render(evilState(), START);
    renderer.render(baseState(), START);
    renderer.render(baseState({ control: EVIL }), START);
    renderer.render(evilState(), START + 1_000);
    const problem = injected(root);
    assert(problem === null, problem);
    assert(root.textContent.includes('<img src=x onerror=alert(1)>'), 'shown as text');
    assert(window.document.querySelectorAll('script').length === 0, 'no script');
});

// ---- bracket (competition toolkit v2 S6)

const BOX = (name, status, entrants = [], extra = {}) => ({ name, status, current: false, showsTop: false, entrants, more: 0, ...extra });
const BRACKET = () => ({
    category: 'solo',
    stages: [
        { rounds: [
            BOX('Group A', 'published', [{ rank: 1, name: 'Anna Fast', qualified: true }, { rank: 2, name: 'Ben Steady', qualified: true }], { more: 3 }),
            BOX('Group B', 'finished'),
        ] },
        { rounds: [BOX('Final', 'live', [], { current: true })] },
    ],
    gaps: [[{ fromY: 250, toY: 500 }, { fromY: 750, toY: 500 }]],
});

check('bracket pure helpers: columns, connector paths, entrant lines', () => {
    equal(bracketColumns(1), [{ left: 0, width: 100, gapLeft: 100, gapWidth: 0 }], 'one stage = the whole width');
    equal(bracketColumns(2).map((column) => [column.left, column.width, column.gapWidth]), [[0, 45, 10], [55, 45, 0]], 'two stages, a 10 % gap');
    equal(bracketColumns(4).map((column) => column.gapWidth), [10, 10, 10, 0], 'gaps of 10 %');
    equal(bracketColumns(7)[0].gapWidth, 5, 'narrower gaps with many stages');
    equal(bracketPath({ fromY: 250, toY: 500 }), 'M0 250 C50 250 50 500 100 500', 'BracketConnector::path()');
    equal([bracketPath({ fromY: -1, toY: 5 }), bracketPath({ fromY: 1001, toY: 5 }), bracketPath({ fromY: '1', toY: 5 }), bracketPath(null)], [null, null, null, null], 'anything else draws nothing');
    equal(bracketEntrantText({ rank: 2, name: 'Ben' }), '2. Ben', 'rank + name');
    equal([bracketEntrantText({ rank: 2 }), bracketEntrantText({ rank: '2', name: 'Ben' })], ['', 'Ben'], 'no name = nothing, a bad rank is left out');
});

check('bracket: stage columns, a box per round, connectors, qualified names with marks, + more, statuses, the shown round highlighted', () => {
    const { root, node } = render([element('br000001', 'bracket', { names: 3, status: true, lineColor: '#00ff00', highlightColor: '#ff0000', boxColor: '#123456' })], baseState({ bracket: { br000001: BRACKET() } }));
    const el = node('br000001');
    const stages = [...el.querySelectorAll('.msp-bracket__stage')];
    equal(stages.map((stage) => [stage.style.left, stage.style.width]), [['0%', '45%'], ['55%', '45%']], 'columns');
    equal(stages.map((stage) => [...stage.querySelectorAll('.msp-bracket__name')].map(text)), [['Group A', 'Group B'], ['Final']], 'boxes per stage');
    equal([...stages[0].querySelectorAll('.msp-bracket__slot')].map((slot) => [slot.style.top, slot.style.height]), [['0%', '50%'], ['50%', '50%']], 'equal slots');
    const groupA = stages[0].querySelectorAll('.msp-bracket__box')[0];
    equal([...groupA.querySelectorAll('.msp-bracket__entrant-name')].map(text), ['1. Anna Fast', '2. Ben Steady'], 'names');
    equal(groupA.querySelectorAll('.msp-bracket__mark').length, 2, 'qualified marks');
    equal(groupA.querySelector('.msp-bracket__more').textContent, '+ 3 more', 'more');
    equal(groupA.querySelector('.msp-bracket__status').textContent, 'Results', 'status text');
    equal(groupA.style.backgroundColor, 'rgb(18, 52, 86)', 'own box colour');
    const final = stages[1].querySelector('.msp-bracket__box');
    equal(final.className, 'msp-bracket__box msp-bracket__box--current', 'the shown round');
    equal(final.style.borderColor, 'rgb(255, 0, 0)', 'highlighted');
    equal(final.querySelector('.msp-bracket__status').className, 'msp-bracket__status msp-bracket__status--live', 'live');
    const svgs = [...el.querySelectorAll('svg.msp-bracket__lines')];
    equal(svgs.length, 1, 'one gap');
    equal([svgs[0].style.left, svgs[0].style.width], ['45%', '10%'], 'the gap between the columns');
    equal([...svgs[0].querySelectorAll('path')].map((path) => path.getAttribute('d')), ['M0 250 C50 250 50 500 100 500', 'M0 750 C50 750 50 500 100 500'], 'connectors');
    equal(svgs[0].querySelector('path').getAttribute('stroke'), '#00ff00', 'own line colour');
    assert(root.textContent.includes('Group B') && !root.textContent.includes('Top places'), 'no top label for qualified');
});

check('bracket: names 0 and status off show only the boxes, a top-3 box is labelled, no bracket = whenEmpty, unchanged = not rebuilt', () => {
    const top = BRACKET();
    top.stages[0].rounds[0] = { ...top.stages[0].rounds[0], showsTop: true };
    const { document, root } = dom();
    const elements = [element('br000001', 'bracket', { names: 0, status: false }), element('br000002', 'bracket', { whenEmpty: 'text', emptyText: 'Bracket after the groups' })];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    renderer.render(baseState({ bracket: { br000001: top, br000002: null } }), START);
    const [first, second] = root.querySelectorAll('.msp-el');
    equal(first.querySelectorAll('.msp-bracket__entrant').length, 0, 'no names');
    equal(first.querySelectorAll('.msp-bracket__status').length, 0, 'no status');
    equal(first.querySelectorAll('.msp-bracket__more').length, 0, 'no more without names');
    equal(second.querySelector('.msp-bracket__empty').textContent, 'Bracket after the groups', 'own text');
    assert(!visible(second.querySelector('.msp-bracket')), 'no board');

    renderer.render(baseState({ bracket: { br000001: top, br000002: top } }), START);
    const box = second.querySelector('.msp-bracket__box');
    equal(second.querySelector('.msp-bracket__label').textContent, 'Top places', 'top label');
    assert(!visible(second.querySelector('.msp-bracket__empty')), 'text gone');
    renderer.render(baseState({ bracket: { br000001: top, br000002: top } }), START + 1_000);
    assert(second.querySelector('.msp-bracket__box') === box, 'the same bracket is not built again');

    // No `bracket` in the state at all (an old answer), and an element without an own text: nothing, not even its panel
    renderer.render(baseState(), START);
    equal(first.style.visibility, 'hidden', 'nothing at all');
    assert(visible(second.querySelector('.msp-bracket__empty')), 'the own text again');
});

check('xss: a bracket fed evil data', () => {
    const { document, root, window } = dom();
    const elements = [
        element('br000001', 'bracket', { names: 8, status: true, whenEmpty: 'text', emptyText: EVIL, boxColor: EVIL, lineColor: EVIL, highlightColor: EVIL }),
        element('br000002', 'bracket', { names: 8 }),
    ];
    const renderer = createRenderer({ document, root, design: { schema: 1, elements }, competitionId: COMPETITION, kind: 'screen' });
    renderer.render(evilState(['br000001', 'br000002']), START);
    renderer.render(baseState({ bracket: EVIL }), START);
    renderer.render(baseState({ bracket: { br000001: EVIL, br000002: { stages: EVIL, gaps: EVIL } } }), START);
    renderer.render(evilState(['br000001', 'br000002']), START + 1_000);
    const problem = injected(root);
    assert(problem === null, problem);
    assert(root.textContent.includes('<img src=x onerror=alert(1)>'), 'shown as text');
    assert(window.document.querySelectorAll('script').length === 0, 'no script');
    // Only valid lines are drawn, statuses only from the known list
    equal([...root.querySelectorAll('svg path')].map((path) => path.getAttribute('d')), ['M0 1 C50 1 50 2 100 2', 'M0 1 C50 1 50 2 100 2'], 'lines');
    equal([...root.querySelectorAll('.msp-bracket__status')].map((line) => line.className), ['msp-bracket__status msp-bracket__status--live', 'msp-bracket__status msp-bracket__status--live'], 'statuses');
});

check('no innerHTML / outerHTML / insertAdjacentHTML / document.write in the display scripts', () => {
    const files = ['../assets/displays/render.js', '../assets/displays/runtime.js', '../assets/displays/schema.js', '../assets/display.js'];

    for (const file of files) {
        const source = readFileSync(new URL(file, import.meta.url), 'utf8');

        if (/\.(?:innerHTML|outerHTML)\b|insertAdjacentHTML\s*\(|document\.write|\beval\(|new Function/.test(source)) {
            return `${file} uses an HTML sink`;
        }
    }

    return true;
});

process.stdout.write(JSON.stringify(results));
