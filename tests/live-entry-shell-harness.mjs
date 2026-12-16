// Runs the live result entry's offline copy (competition toolkit C5: assets/live_entry_route.js, live_entry_shell.js)
// through its scenarios and prints {scenario: "ok" | error} as JSON - tests/LiveEntryShellScriptsTest.php asserts every
// one is "ok". Route parsing (and the scanner's reading of every tag kind, toolkit C8, with the entry it means) of every live entry URL the service worker may answer with the copy, the round the copy
// shows from the device's snapshots (the current-round port shares its cases with LiveResultsCurrentRoundTest), the
// neutral screens, and the way back to the live page.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { parseLiveEntryRoute } from '../assets/live_entry_route.js';
import { currentRound, liveUrlOnceLive, loginUrlWithReturn, returnQuery, shellPlan, snapshotOfTag } from '../assets/live_entry_shell.js';
import { entryOfTag, lineupIdOf, tagPath, uuid5 } from '../assets/live_entry_tag.js';
import { resolveLanding } from '../assets/live_entry_page.js';
import { createMemorySnapshotStorage, SnapshotStore } from '../assets/live_entry_snapshot.js';
import { parseCompetitionTagUrl, parseNameTagUrl, ZBAR_SOURCES } from '../assets/official_results_scan.js';
import { prepareOfflineCopy } from '../assets/live_entry_offline_ready.js';

const ANNA = '018d0020-0000-0000-0000-00000000a001';
const COMPETITION = '018d0020-0000-0000-0000-000000000c01';
const OTHER_COMPETITION = '018d0020-0000-0000-0000-000000000c02';
const ROUND_A = '018d0020-0000-0000-0000-000000000101';
const ROUND_B = '018d0020-0000-0000-0000-000000000102';
const ROUND_C = '018d0020-0000-0000-0000-000000000103';
const PARTICIPANT = '018d0020-0000-0000-0000-0000000000f1';
const NOW = Date.parse('2026-11-21T12:00:00Z');

function round(id, name, startsAt, status = null, startedAt = null, resultsPublished = false) {
    return { id, name, startsAt, stopwatch: { status, startedAt, stoppedAt: null }, resultsPublished };
}

function snapshot(roundId, competitionId, roundState, { entries = [], savedAt = NOW - 60000 } = {}) {
    return {
        key: `${ANNA}:${roundId}`,
        playerId: ANNA,
        roundId,
        competitionId,
        savedAt,
        clockOffsetMs: -400,
        clockMeasuredAt: savedAt,
        state: {
            competition: { id: competitionId, name: 'Cup', isOnline: false },
            round: roundState,
            rounds: [],
            entries,
            viewer: { playerId: ANNA, organiser: false },
        },
        eventPeople: [],
    };
}

const morning = snapshot(ROUND_A, COMPETITION, round(ROUND_A, 'Group A', '2026-11-21T09:00:00Z', 'stopped', '2026-11-21T09:00:00Z'));
const running = snapshot(ROUND_B, COMPETITION, round(ROUND_B, 'Group B', '2026-11-21T11:30:00Z', 'running', '2026-11-21T11:31:00Z'), {
    entries: [{ ref: 'participant_round:x', participantId: '018d0020-0000-0000-0000-0000000000f2', name: 'Someone' }],
});
const later = snapshot(ROUND_C, COMPETITION, round(ROUND_C, 'Final', '2026-11-21T16:00:00Z'), {
    entries: [{ ref: 'participant_round:y', participantId: PARTICIPANT, name: 'Tagged' }],
});
const foreign = snapshot('018d0020-0000-0000-0000-000000000201', OTHER_COMPETITION, round('018d0020-0000-0000-0000-000000000201', 'Elsewhere', '2026-11-21T10:00:00Z'));
const PARTNER_A = '018d0020-0000-0000-0000-0000000000f3';
const PARTNER_B = '018d0020-0000-0000-0000-0000000000f4';
const TEAM = '018d0020-0000-0000-0000-0000000000e1';
const TEAM_ROUND = '018d0020-0000-0000-0000-000000000104';
const teamRound = snapshot(TEAM_ROUND, COMPETITION, round(TEAM_ROUND, 'Pairs', '2026-11-21T08:00:00Z', 'stopped', '2026-11-21T08:00:00Z'), {
    entries: [
        { ref: 'participant_round:q', id: 'q', participantId: PARTICIPANT, name: 'Solo', tableNumber: 3, members: [] },
        { ref: `team:${TEAM}`, id: TEAM, kind: 'team', participantId: null, name: null, tableNumber: 7, members: [{ participantId: PARTNER_A, name: 'A' }, { participantId: PARTNER_B.toUpperCase(), name: 'B' }] },
    ],
});

const scenarios = {
    async 'another round keeps the way back, never the first round\'s table or entry'() {
        assert.equal(returnQuery('?table=3&return=%2Fen%2Fmanage-league%2Fx&return_title=Frost+Pairs&entry=team%3Ax'), '?return=%2Fen%2Fmanage-league%2Fx&return_title=Frost+Pairs');
        assert.equal(returnQuery('?table=3&return_title=Nowhere'), '');
        assert.equal(returnQuery(''), '');
    },

    async 'live_results in every locale'() {
        assert.deepEqual(parseLiveEntryRoute(`/en/live-results/${ROUND_A}`), { kind: 'round', roundId: ROUND_A, locale: 'en' });
        assert.deepEqual(parseLiveEntryRoute(`/zadavani-vysledku/${ROUND_A}`), { kind: 'round', roundId: ROUND_A, locale: 'cs' });

        for (const locale of ['es', 'ja', 'fr', 'de']) {
            assert.deepEqual(parseLiveEntryRoute(`https://myspeedpuzzling.com/${locale}/live-results/${ROUND_A}?entrant=${PARTICIPANT}`), { kind: 'round', roundId: ROUND_A, locale });
        }

        // Upper case ids, a trailing slash
        assert.deepEqual(parseLiveEntryRoute(`/en/live-results/${ROUND_A.toUpperCase()}/`), { kind: 'round', roundId: ROUND_A, locale: 'en' });
        // cs has no prefixed English path
        assert.equal(parseLiveEntryRoute(`/cs/live-results/${ROUND_A}`), null);
    },

    async 'live_results_event in every locale'() {
        assert.deepEqual(parseLiveEntryRoute(`/en/live-results/event/${COMPETITION}`), { kind: 'event', competitionId: COMPETITION, locale: 'en' });
        assert.deepEqual(parseLiveEntryRoute(`/zadavani-vysledku-udalosti/${COMPETITION}`), { kind: 'event', competitionId: COMPETITION, locale: 'cs' });
        assert.deepEqual(parseLiveEntryRoute(`/de/live-results/event/${COMPETITION}`), { kind: 'event', competitionId: COMPETITION, locale: 'de' });
    },

    async 'the printed name tag is read as it always was'() {
        for (const locale of ['en', 'cs', 'es', 'ja', 'fr', 'de']) {
            const url = `https://myspeedpuzzling.com/${locale}/live/${COMPETITION}/p/${PARTICIPANT}`;

            assert.deepEqual(parseLiveEntryRoute(url), { kind: 'participant', competitionId: COMPETITION, id: PARTICIPANT, locale });
            // The scanner's own reading of it is unchanged
            assert.deepEqual(parseNameTagUrl(url), { competitionId: COMPETITION, participantId: PARTICIPANT });
        }

        // The name tag route always has a locale
        assert.equal(parseLiveEntryRoute(`/live/${COMPETITION}/p/${PARTICIPANT}`), null);
    },

    async 'the frozen new tags, with and without a locale'() {
        const lineup = '018d0020-0000-5000-8000-0000000000aa';

        assert.deepEqual(parseLiveEntryRoute(`/live/${COMPETITION}/g/${lineup}`), { kind: 'lineup', competitionId: COMPETITION, id: lineup, locale: null });
        assert.deepEqual(parseLiveEntryRoute(`/fr/live/${COMPETITION}/g/${lineup}`), { kind: 'lineup', competitionId: COMPETITION, id: lineup, locale: 'fr' });
        assert.deepEqual(parseLiveEntryRoute(`/live/${COMPETITION}/t/12`), { kind: 'table', competitionId: COMPETITION, id: 12, locale: null });
        assert.deepEqual(parseLiveEntryRoute(`/cs/live/${COMPETITION}/t/9999`), { kind: 'table', competitionId: COMPETITION, id: 9999, locale: 'cs' });
        assert.deepEqual(parseLiveEntryRoute(`http://other.host/live/${COMPETITION}/e/${ROUND_A}`), { kind: 'entry', competitionId: COMPETITION, id: ROUND_A, locale: null });
        assert.deepEqual(parseLiveEntryRoute(`/ja/live/${COMPETITION}/e/${ROUND_A}`), { kind: 'entry', competitionId: COMPETITION, id: ROUND_A, locale: 'ja' });

        // Tables 1-9999 only
        for (const table of ['0', '10000', '012', 'a', '-1', '1.5']) {
            assert.equal(parseLiveEntryRoute(`/live/${COMPETITION}/t/${table}`), null, table);
        }

        // The rejected `/r/{rid}/e/…` of the design, an unknown kind, an unknown locale
        assert.equal(parseLiveEntryRoute(`/live/${COMPETITION}/r/${ROUND_A}/e/${ROUND_B}`), null);
        assert.equal(parseLiveEntryRoute(`/live/${COMPETITION}/x/${ROUND_A}`), null);
        assert.equal(parseLiveEntryRoute(`/it/live/${COMPETITION}/g/${lineup}`), null);
    },

    async 'garbage and other pages are no live entry URL'() {
        for (const text of [
            '', null, undefined, 'not a url', 'http://[', '/en/live-results-shell', '/zadavani-vysledku-shell', '/en/hub',
            `/en/live-results/${ROUND_A}/extra`, '/en/live-results/not-a-uuid', `/en/live-results/event/${COMPETITION}/x`,
            `/en/official-results/rounds/${ROUND_A}`, `/live/${COMPETITION}`, `/live/not-a-uuid/t/1`,
        ]) {
            assert.equal(parseLiveEntryRoute(text), null, String(text));
        }
    },

    async 'the service worker\'s live paths are exactly these (shared cases, toolkit C6)'() {
        // tests/fixtures/live-entry-routes.json is run against public/service-worker.js too (ServiceWorkerLiveShellTest):
        // the worker answers its offline copy for exactly the URLs this module reads, in the same locale
        const routes = JSON.parse(readFileSync(new URL('./fixtures/live-entry-routes.json', import.meta.url), 'utf8'));

        assert.ok(routes.live.length >= 20 && routes.notLive.length >= 20);

        for (const { path, locale } of routes.live) {
            const route = parseLiveEntryRoute(path);

            assert.notEqual(route, null, path);
            assert.equal(route.locale, locale, path);
        }

        for (const path of routes.notLive) {
            assert.equal(parseLiveEntryRoute(path), null, path);
        }
    },

    async 'ready offline: the worker is asked to store the copy of the page locale and answers (toolkit C6)'() {
        function container({ answer, controller = true }) {
            const listeners = new Set();
            const posted = [];
            const worker = {
                postMessage: (message) => {
                    posted.push(message);

                    if (answer !== null) {
                        // Another locale's answer first: not this page's
                        queueMicrotask(() => listeners.forEach((listener) => listener({ data: { type: 'live-shell:ready', locale: 'xx', storedAt: 1 } })));
                        queueMicrotask(() => listeners.forEach((listener) => listener({ data: { ...answer, locale: message.locale } })));
                    }
                },
            };

            return {
                posted,
                listeners,
                serviceWorker: {
                    ready: Promise.resolve({ active: worker }),
                    controller: controller ? worker : null,
                    addEventListener: (type, listener) => listeners.add(listener),
                    removeEventListener: (type, listener) => listeners.delete(listener),
                },
            };
        }

        const ready = container({ answer: { type: 'live-shell:ready', storedAt: 1763380000000 } });
        assert.deepEqual(await prepareOfflineCopy({ serviceWorker: ready.serviceWorker, locale: 'cs', scanner: true }), { storedAt: 1763380000000 });
        assert.deepEqual(ready.posted, [{ type: 'live-shell:prepare', locale: 'cs', scanner: true }]);
        assert.equal(ready.listeners.size, 0, 'the listener goes');

        const failed = container({ answer: { type: 'live-shell:failed' } });
        assert.equal(await prepareOfflineCopy({ serviceWorker: failed.serviceWorker, locale: 'en' }), null);
        assert.deepEqual(failed.posted, [{ type: 'live-shell:prepare', locale: 'en', scanner: false }]);

        // First visit: the page is not controlled yet, the active worker is asked
        const fresh = container({ answer: { type: 'live-shell:ready', storedAt: 5 }, controller: false });
        assert.deepEqual(await prepareOfflineCopy({ serviceWorker: fresh.serviceWorker, locale: 'en' }), { storedAt: 5 });

        // No answer: given up after the timeout
        const silent = container({ answer: null });
        assert.equal(await prepareOfflineCopy({ serviceWorker: silent.serviceWorker, locale: 'en', setTimer: (callback) => { queueMicrotask(callback); return 1; }, clearTimer: () => {} }), null);

        // No worker at all (native apps, old browsers)
        assert.equal(await prepareOfflineCopy({ serviceWorker: undefined, locale: 'en' }), null);
    },

    async 'the QR decoder comes from our server first, the CDN second (toolkit C6)'() {
        assert.deepEqual(ZBAR_SOURCES.map((source) => source.name), ['self', 'cdn']);

        // The very files the service worker stores for the page and the EAN scanner loads
        const worker = readFileSync(new URL('../public/service-worker.js', import.meta.url), 'utf8');
        const ean = readFileSync(new URL('../assets/controllers/barcode_scanner_controller.js', import.meta.url), 'utf8');

        for (const file of [ZBAR_SOURCES[0].wasm, ...ZBAR_SOURCES[0].scripts.map((script) => script.src)]) {
            assert.ok(file.startsWith('/barcode-scanner/zbar-wasm-0.9.15/'), file);
            assert.ok(worker.includes(`'${file}'`), `the worker stores ${file}`);
            assert.ok(ean.includes(`'${file}'`), `the EAN scanner loads ${file}`);
        }
    },

    async 'the current-round port picks what PHP picks (shared cases)'() {
        const cases = JSON.parse(readFileSync(new URL('./fixtures/live-current-round-cases.json', import.meta.url), 'utf8'));

        assert.ok(cases.length >= 10);

        for (const testCase of cases) {
            const rounds = testCase.rounds.map((item) => round(item.name.toLowerCase(), item.name, item.startsAt, item.status, item.startedAt, item.published === true));
            const picked = currentRound(rounds, Date.parse(testCase.now));

            assert.equal(picked?.name ?? null, testCase.expected, testCase.case);
        }
    },

    async 'no player on the device: the signed-out screen, nothing of anybody'() {
        for (const player of [null, '', undefined]) {
            assert.deepEqual(shellPlan({ route: parseLiveEntryRoute(`/en/live-results/${ROUND_B}`), player, snapshots: [running], nowMs: NOW }), { screen: 'signedOut' });
        }
    },

    async 'a round URL renders its own snapshot'() {
        const plan = shellPlan({ route: parseLiveEntryRoute(`/en/live-results/${ROUND_A.toUpperCase()}`), player: ANNA, snapshots: [running, morning, later], nowMs: NOW });

        assert.equal(plan.screen, 'round');
        assert.equal(plan.snapshot.roundId, ROUND_A);
        assert.equal(plan.landing, null);
    },

    async 'a round without a snapshot: the no-copy screen, the round asked for, the event first among the others'() {
        const plan = shellPlan({ route: parseLiveEntryRoute(`/en/live-results/${'018d0020-0000-0000-0000-000000000999'}`), player: ANNA, snapshots: [foreign, morning], nowMs: NOW });

        assert.equal(plan.screen, 'noCopy');
        assert.equal(plan.roundId, '018d0020-0000-0000-0000-000000000999');
        assert.deepEqual(plan.others.map((item) => item.roundId), [foreign.roundId, ROUND_A]);

        const event = shellPlan({ route: parseLiveEntryRoute(`/en/live-results/event/${COMPETITION}`), player: ANNA, snapshots: [foreign], nowMs: NOW });

        assert.equal(event.screen, 'noCopy');
        assert.equal(event.roundId, null);

        const ofEvent = shellPlan({ route: parseLiveEntryRoute(`/en/live-results/event/${OTHER_COMPETITION}`), player: ANNA, snapshots: [morning, foreign], nowMs: NOW });

        assert.equal(ofEvent.screen, 'round');

        const nothing = shellPlan({ route: null, player: ANNA, snapshots: [morning, foreign], nowMs: NOW });

        assert.equal(nothing.screen, 'noCopy');
        assert.deepEqual(nothing.others.map((item) => item.roundId), [ROUND_A, foreign.roundId]);
    },

    async 'an event URL renders its current round, a round picked by hand within 12 hours wins'() {
        const route = parseLiveEntryRoute(`/en/live-results/event/${COMPETITION}`);
        const plan = shellPlan({ route, player: ANNA, snapshots: [morning, running, later, foreign], nowMs: NOW });

        assert.equal(plan.snapshot.roundId, ROUND_B);

        const asked = [];
        const picked = shellPlan({
            route,
            player: ANNA,
            snapshots: [morning, running, later],
            nowMs: NOW,
            remembered: (competitionId) => {
                asked.push(competitionId);

                return { roundId: ROUND_C, at: NOW - 3600000 };
            },
        });

        assert.equal(picked.snapshot.roundId, ROUND_C);
        assert.deepEqual(asked, [COMPETITION]);

        // Picked yesterday: the current round again
        assert.equal(shellPlan({ route, player: ANNA, snapshots: [morning, running, later], nowMs: NOW, remembered: () => ({ roundId: ROUND_C, at: NOW - 13 * 3600000 }) }).snapshot.roundId, ROUND_B);
    },

    async 'a name tag opens the entrant in their own round, else the current one says they are not in it'() {
        const route = parseLiveEntryRoute(`/en/live/${COMPETITION}/p/${PARTICIPANT}`);
        const plan = shellPlan({ route, player: ANNA, snapshots: [morning, running, later], nowMs: NOW });

        assert.equal(plan.snapshot.roundId, ROUND_C);
        assert.deepEqual(plan.landing, { kind: 'entrant', participantId: PARTICIPANT });

        const elsewhere = shellPlan({ route, player: ANNA, snapshots: [morning, running], nowMs: NOW });

        assert.equal(elsewhere.snapshot.roundId, ROUND_B);
        assert.deepEqual(elsewhere.landing, { kind: 'entrant', participantId: PARTICIPANT });
    },

    // ---- Tags of every kind (toolkit C8: official_results_scan.js parseCompetitionTagUrl(), live_entry_tag.js) ----

    async 'the scanner reads every tag kind, with or without a locale, from any host'() {
        const lineup = '018d0020-0000-5000-8000-0000000000aa';

        assert.deepEqual(parseCompetitionTagUrl(`https://myspeedpuzzling.com/live/${COMPETITION}/g/${lineup}`), { competitionId: COMPETITION, kind: 'lineup', id: lineup });
        assert.deepEqual(parseCompetitionTagUrl(`https://myspeedpuzzling.com/de/live/${COMPETITION.toUpperCase()}/g/${lineup.toUpperCase()}/`), { competitionId: COMPETITION, kind: 'lineup', id: lineup });
        assert.deepEqual(parseCompetitionTagUrl(`http://localhost:8080/live/${COMPETITION}/t/12`), { competitionId: COMPETITION, kind: 'table', id: 12 });
        assert.deepEqual(parseCompetitionTagUrl(`  https://sandbox.myspeedpuzzling.com/cs/live/${COMPETITION}/t/9999?x=1#y  `), { competitionId: COMPETITION, kind: 'table', id: 9999 });
        assert.deepEqual(parseCompetitionTagUrl(`https://other.example/live/${COMPETITION}/e/${ROUND_A}`), { competitionId: COMPETITION, kind: 'entry', id: ROUND_A });
        assert.deepEqual(parseCompetitionTagUrl(`https://myspeedpuzzling.com/en/live/${COMPETITION}/p/${PARTICIPANT}`), { competitionId: COMPETITION, kind: 'participant', id: PARTICIPANT });

        // The name tag wrapper sees only name tags
        assert.equal(parseNameTagUrl(`https://myspeedpuzzling.com/live/${COMPETITION}/t/12`), null);
        assert.equal(parseNameTagUrl(`https://myspeedpuzzling.com/live/${COMPETITION}/e/${ROUND_A}`), null);
    },

    async 'the printed name tag reads exactly as before C8 (also without a locale, any two letters)'() {
        // The old regex: an optional two-letter segment - kept for tags printed in any way it accepted
        for (const path of [`/en/live/${COMPETITION}/p/${PARTICIPANT}`, `/live/${COMPETITION}/p/${PARTICIPANT}`, `/xx/live/${COMPETITION}/p/${PARTICIPANT}/`]) {
            assert.deepEqual(parseNameTagUrl(`https://myspeedpuzzling.com${path}`), { competitionId: COMPETITION, participantId: PARTICIPANT }, path);
            assert.equal(parseCompetitionTagUrl(`https://myspeedpuzzling.com${path}`).kind, 'participant', path);
        }
    },

    async 'garbage is no tag'() {
        for (const text of [
            '', null, undefined, 'not a url', '4005555011897', 'http://[', `/live/${COMPETITION}/t/12`,
            `javascript:alert(1)//live/${COMPETITION}/t/12`, `ftp://x.test/live/${COMPETITION}/t/12`,
            `https://x.test/en/live-results/${ROUND_A}`, `https://x.test/en/live-results/event/${COMPETITION}`,
            `https://x.test/live/${COMPETITION}/t/0`, `https://x.test/live/${COMPETITION}/t/10000`,
            `https://x.test/live/${COMPETITION}/r/${ROUND_A}/e/${ROUND_B}`, `https://x.test/it/live/${COMPETITION}/t/1`,
            `https://x.test/live/${COMPETITION}/g/not-a-uuid`, `https://x.test/en/puzzle/${COMPETITION}`,
        ]) {
            assert.equal(parseCompetitionTagUrl(text), null, String(text));
        }
    },

    async 'the line-up id is the one PHP prints (shared cases with CompetitionLineupIdTest)'() {
        const { cases } = JSON.parse(readFileSync(new URL('./fixtures/competition-lineup-id-cases.json', import.meta.url), 'utf8'));

        assert.ok(cases.length >= 5);

        for (const testCase of cases) {
            assert.equal(lineupIdOf(testCase.competitionId, testCase.members), testCase.lineupId, testCase.case);
        }

        // RFC 4122 appendix B / Python's uuid.uuid5(NAMESPACE_DNS, 'python.org')
        assert.equal(uuid5('6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'python.org'), '886313e1-3b8a-5372-9b90-0c9aee199e5d');
    },

    async 'each kind finds its entry in the round, or says it is not there'() {
        const pairId = lineupIdOf(COMPETITION, [PARTNER_B, PARTNER_A]);
        const entries = teamRound.state.entries;
        const tag = (kind, id) => ({ competitionId: COMPETITION, kind, id });

        assert.equal(entryOfTag(entries, tag('lineup', pairId))?.ref, `team:${TEAM}`);
        assert.equal(entryOfTag(entries, tag('lineup', pairId.toUpperCase()))?.ref, `team:${TEAM}`);
        assert.equal(entryOfTag(entries, tag('lineup', lineupIdOf(COMPETITION, [PARTNER_A]))), null, 'one member is another line-up');
        assert.equal(entryOfTag(entries, tag('lineup', lineupIdOf(OTHER_COMPETITION, [PARTNER_A, PARTNER_B]))), null, 'the pair at another event');
        // A member on the waitlist: the round state lists only the going one, its `lineupId` (the server's, over every
        // member not removed - the tag route's rule) still matches the printed tag; the listed members alone do not
        const WAITING = '018d0020-0000-0000-0000-0000000002ff';
        const withWaiting = lineupIdOf(COMPETITION, [PARTNER_A, PARTNER_B, WAITING]);
        const waitlisted = [{ ...entries.find((entry) => entry.ref === `team:${TEAM}`), lineupId: withWaiting.toUpperCase() }];
        assert.equal(entryOfTag(waitlisted, tag('lineup', withWaiting))?.ref, `team:${TEAM}`, 'the state\'s lineupId');
        assert.equal(entryOfTag(waitlisted, tag('lineup', pairId)), null, 'the going members alone are another line-up');
        assert.equal(entryOfTag(entries, tag('table', 7))?.ref, `team:${TEAM}`);
        assert.equal(entryOfTag(entries, tag('table', 8)), null);
        assert.equal(entryOfTag(entries, tag('entry', TEAM))?.ref, `team:${TEAM}`);
        assert.equal(entryOfTag([{ ref: `participant_round:${TEAM}` }], tag('entry', TEAM))?.ref, `participant_round:${TEAM}`, 'an entry without its id: the ref');
        assert.equal(entryOfTag(entries, tag('entry', ROUND_A)), null);
        assert.equal(entryOfTag(entries, tag('participant', PARTNER_B))?.ref, `team:${TEAM}`);
        assert.equal(entryOfTag(entries, null), null);

        // What the page says (resolveLanding - the scanner's and the offline copy's words)
        assert.deepEqual(resolveLanding({ kind: 'tag', tag: tag('table', 7) }, entries, null, 'Pairs'), { open: `team:${TEAM}` });
        assert.deepEqual(resolveLanding({ kind: 'tag', tag: tag('table', 8) }, entries, null, 'Pairs'), { notice: 'tableEmpty', parameters: { '%number%': 8, '%round%': 'Pairs' } });
        assert.deepEqual(resolveLanding({ kind: 'tag', tag: tag('lineup', ROUND_A) }, entries, null, 'Pairs'), { notice: 'lineupNotInRound', parameters: { '%round%': 'Pairs' } });
        assert.deepEqual(resolveLanding({ kind: 'tag', tag: tag('entry', ROUND_A) }, entries, null, 'Pairs'), { notice: 'entryNotInRound', parameters: { '%round%': 'Pairs' } });

        assert.equal(tagPath(tag('lineup', pairId)), `/live/${COMPETITION}/g/${pairId}`);
        assert.equal(tagPath(tag('table', 7)), `/live/${COMPETITION}/t/7`);
        assert.equal(tagPath(tag('entry', TEAM)), `/live/${COMPETITION}/e/${TEAM}`);
        assert.equal(tagPath(tag('participant', PARTNER_A)), null);
    },

    async 'offline: a line-up, table or entry tag opens its round from the snapshots'() {
        const pairId = lineupIdOf(COMPETITION, [PARTNER_A, PARTNER_B]);
        const snapshots = [morning, running, teamRound, foreign];
        const plan = (path) => shellPlan({ route: parseLiveEntryRoute(path), player: ANNA, snapshots, nowMs: NOW, remembered: () => ({ roundId: ROUND_A, at: NOW }) });

        // In a round that is not the current one (Group B runs): that round, the entry opens there
        for (const path of [`/live/${COMPETITION}/g/${pairId}`, `/live/${COMPETITION}/t/7`, `/en/live/${COMPETITION}/e/${TEAM}`]) {
            const found = plan(path);

            assert.equal(found.screen, 'round', path);
            assert.equal(found.snapshot.roundId, TEAM_ROUND, path);
            assert.equal(resolveLanding(found.landing, found.snapshot.state.entries, null, 'Pairs').open, `team:${TEAM}`, path);
        }

        // Unknown here: the event's current round, which says so
        for (const [path, notice] of [[`/live/${COMPETITION}/g/${ROUND_C}`, 'lineupNotInRound'], [`/live/${COMPETITION}/t/99`, 'tableEmpty'], [`/live/${COMPETITION}/e/${ROUND_C}`, 'entryNotInRound']]) {
            const missing = plan(path);

            assert.equal(missing.snapshot.roundId, ROUND_B, path);
            assert.equal(resolveLanding(missing.landing, missing.snapshot.state.entries, null, 'Group B').notice, notice, path);
        }

        // A tag of an event this phone has no copy of: the no-copy screen
        assert.equal(shellPlan({ route: parseLiveEntryRoute(`/live/${OTHER_COMPETITION}/t/7`), player: ANNA, snapshots: [morning, teamRound], nowMs: NOW }).screen, 'noCopy');

        // The current round wins among the rounds a table plays in; a round-entry tag keeps its own round
        const laterTable = snapshot(ROUND_C, COMPETITION, round(ROUND_C, 'Final', '2026-11-21T11:45:00Z', 'running', '2026-11-21T11:50:00Z'), {
            entries: [{ ref: 'participant_round:z', id: 'z', tableNumber: 7 }],
        });
        assert.equal(snapshotOfTag([teamRound, laterTable], { competitionId: COMPETITION, kind: 'table', id: 7 }, NOW).roundId, ROUND_C);
        assert.equal(snapshotOfTag([laterTable, teamRound], { competitionId: COMPETITION, kind: 'entry', id: TEAM }, NOW).roundId, TEAM_ROUND);
        assert.equal(snapshotOfTag([laterTable], { competitionId: COMPETITION, kind: 'entry', id: TEAM }, NOW), null);
    },

    async 'the shell finds the snapshots the live page stored, never another player\'s'() {
        let cookiePlayer = ANNA;
        const store = new SnapshotStore({
            storage: createMemorySnapshotStorage(),
            playerId: ANNA,
            devicePlayer: () => cookiePlayer,
            now: () => NOW,
            delayMs: 0,
        });

        await store.saveNow({ roundId: ROUND_B, state: { ...running.state, mercure: { token: 'secret' } } });

        const plan = shellPlan({ route: parseLiveEntryRoute(`/en/live-results/${ROUND_B}`), player: ANNA, snapshots: await store.list(), nowMs: NOW });

        assert.equal(plan.screen, 'round');
        assert.equal(plan.snapshot.state.round.name, 'Group B');
        assert.equal(plan.snapshot.state.mercure, undefined);

        // The cookie names somebody else now: nothing to show
        cookiePlayer = '018d0020-0000-0000-0000-00000000b002';
        assert.equal(shellPlan({ route: parseLiveEntryRoute(`/en/live-results/${ROUND_B}`), player: cookiePlayer, snapshots: await store.list(), nowMs: NOW }).screen, 'noCopy');
    },

    async 'sign-in comes back to the URL asked for'() {
        assert.equal(loginUrlWithReturn('/en/login', `/en/live/${COMPETITION}/p/${PARTICIPANT}`), `/en/login?return=${encodeURIComponent(`/en/live/${COMPETITION}/p/${PARTICIPANT}`)}`);
        assert.equal(loginUrlWithReturn('/prihlaseni?x=1', '/zadavani-vysledku/a?b=c'), '/prihlaseni?x=1&return=%2Fzadavani-vysledku%2Fa%3Fb%3Dc');
        // Never another site
        assert.equal(loginUrlWithReturn('/en/login', '//evil.example'), '/en/login');
        assert.equal(loginUrlWithReturn('/en/login', 'https://evil.example/'), '/en/login');
    },

    async 'going live: the address becomes the round live URL'() {
        assert.equal(liveUrlOnceLive(`https://x.test/en/live-results/event/${COMPETITION}`, `/en/live-results/${ROUND_B}`), `/en/live-results/${ROUND_B}`);
        assert.equal(liveUrlOnceLive(`https://x.test/live/${COMPETITION}/t/4`, `/en/live-results/${ROUND_B}`), `/en/live-results/${ROUND_B}`);
        assert.equal(liveUrlOnceLive(`https://x.test/en/live-results/${ROUND_B}?entrant=x`, `/en/live-results/${ROUND_B}`), null);
        assert.equal(liveUrlOnceLive('not a url', `/en/live-results/${ROUND_B}`), null);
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
