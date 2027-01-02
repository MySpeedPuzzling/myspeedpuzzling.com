/**
 * The evening of an online venue (docs/features/online-competitions/load-test.md §1, §3.1 - Run A): every client of a
 * round at once, as their pages behave -
 *
 * - participants: N phones through the round (lib/phone.js) with the venue's reads (lib/venue.js: lobby board every
 *   20 s, the board's unspread read at GO, the board while running, people, stage, messages, venue), each with its
 *   Mercure stream (lib/subscriber.js); after the end of a round of an event with more rounds beats every 3 s again;
 * - second devices: SECONDS of them pair with their participant's phone by code (the pairing page) and become its Done
 *   button - the phone then films only (venue.md §4); both devices run in one VU;
 * - hosts: HOSTS × HOST_TABS control-room tabs (live.json every 2.5 s, 1 s in the countdown) - signed in once in
 *   setup() with HOST_EMAIL / HOST_PASSWORD (a maintainer of the test event; never a real person's account);
 * - spectators: SPECTATORS "Watch the stage" pages of the event day (the state every 15 s and after the board's pushes,
 *   the stage meeting's key once, people every 60 s - lib/roles.js) + their EventSource. Only while the event's "Allow
 *   spectators" is on and the day has live video (else every page is a 404, counted as `stage_watch_closed`). A draft
 *   event's stage is for its editors only: WATCH_SIGNED_IN=1 gives every spectator the host's session.
 *
 * The organiser starts the round (Start in 10 s / Start at) - this script never does. Inputs (-e NAME=value):
 *   TARGET, BASE_URL, NAME_PREFIX, ALLOW_PRODUCTION   lib/target.js - local by default; production only with the flag and
 *                  inside 05:00-07:00 Prague time for the whole run (it also stops itself at 07:00)
 *   ROSTER         seed.mjs's roster (/input/roster.json): the round id and the personal links; LINKS instead of it
 *                  takes a links CSV (then ROUND_ID for hosts, COMPETITION_ID for spectators)
 *   N, OFFSET      how many participants, from which link on (all / 0)
 *   SECONDS        how many of them get a second device (0); MORE_ROUNDS=1: the event has another round (1)
 *   HOSTS, HOST_TABS   control-room tabs = HOSTS × HOST_TABS (0, 4); SPECTATORS (0), WATCH_SIGNED_IN (0)
 *   UPLOADS        full = presign → PUT to the store the server names → media.uploaded (default) | off = no picture
 *                  is sent (counted as `uploads_skipped`) - for a run that must not touch object storage
 *   BOARD_RUNNING  the board's cadence while the round runs (3s - the pushes' worst case)
 *   CALL_AFTER_GO  1 = every device reads `people` once more 10-15 s after GO (0); SHOW_EVERY: "Show to everybody" so
 *                  often after GO, 5m = at 5, 10, 15 … minutes, every device within 2 s (off) - the puzzlers' call
 *   DURATION, JOIN_SPREAD, PROFILE, FINISH_*, UNDO_SHARE, SSE, PAGE, SPOOF_IPS, PHOTO, BURST, BURST_MANIFEST, OUT
 *                  as participants.js (README.md)
 */

import { sleep } from 'k6';
import { SharedArray } from 'k6/data';
import exec from 'k6/execution';
import { open as openFile, SeekMode } from 'k6/experimental/fs';
import { parseLinks } from './lib/links.js';
import * as metrics from './lib/metrics.js';
import { count, duration, fraction, moment, PROFILES, share } from './lib/options.js';
import { Phone, START_WINDOW_MS } from './lib/phone.js';
import { buildReport } from './lib/report.js';
import { host, pairSecondDevice, signIn, spectator, spectatorStream, useCookies } from './lib/roles.js';
import { subscribe } from './lib/subscriber.js';
import { resolveTarget } from './lib/target.js';
import { VenueReader } from './lib/venue.js';

const env = __ENV;
const profile = env.PROFILE || 'steady';

if (!PROFILES[profile]) {
    throw new Error(`PROFILE must be one of ${Object.keys(PROFILES).join(', ')}`);
}

const runMs = duration(env.DURATION, 5 * 60000);
const site = resolveTarget({
    target: env.TARGET,
    baseUrl: env.BASE_URL,
    prefix: env.NAME_PREFIX,
    allowProduction: env.ALLOW_PRODUCTION,
    // The whole run with k6's own stop margins
    durationMs: runMs + 90000,
    spoofIps: env.SPOOF_IPS === '1',
});

const roster = env.LINKS ? null : JSON.parse(open(env.ROSTER || '/input/roster.json'));
const tokens = new SharedArray('tokens', () => (roster === null ? parseLinks(open(env.LINKS)) : parseLinks(roster.links.map((link) => link.url).join('\n'))));
const roundId = env.ROUND_ID || roster?.roundId || null;
const competitionId = env.COMPETITION_ID || roster?.competitionId || null;
const offset = count(env.OFFSET, 0);
const participants = Math.min(count(env.N, tokens.length - offset), tokens.length - offset);
const seconds = Math.min(count(env.SECONDS, 0), participants);
const hostTabs = count(env.HOSTS, 0) * count(env.HOST_TABS, 4);
const spectators = count(env.SPECTATORS, 0);
const watchSignedIn = env.WATCH_SIGNED_IN === '1';
const uploads = env.UPLOADS || 'full';

if (!(participants > 0)) {
    throw new Error(`No links to use: ${tokens.length} links, OFFSET ${offset}, N ${env.N}`);
}

if (!['full', 'off'].includes(uploads)) {
    throw new Error('UPLOADS must be full or off');
}

if (hostTabs > 0 && roundId === null) {
    throw new Error('Hosts need the round: ROSTER (seed.mjs) or ROUND_ID');
}

// Spectators watch the event day's Stage (the round's studio takes none since 2026-12)
if (spectators > 0 && competitionId === null) {
    throw new Error('Spectators need the event: ROSTER (seed.mjs) or COMPETITION_ID');
}

if ((hostTabs > 0 || watchSignedIn) && (!env.HOST_EMAIL || !env.HOST_PASSWORD)) {
    throw new Error('Hosts (and WATCH_SIGNED_IN) need HOST_EMAIL and HOST_PASSWORD of the test event\'s maintainer account');
}

const burstFrames = new SharedArray('burstFrames', () => JSON.parse(open(env.BURST_MANIFEST || '/input/burst.json')));
const photoFile = await openFile(env.PHOTO || '/input/photo.jpg');
const burstFile = await openFile(env.BURST || '/input/burst.bin');

const joinSpreadMs = duration(env.JOIN_SPREAD, 30000);
const finishShare = share(env.FINISH_SHARE, PROFILES[profile].finishShare);
const finishAfterMs = duration(env.FINISH_AFTER, PROFILES[profile].finishAfterMs);
const finishWindowMs = env.FINISH_WINDOW ? duration(env.FINISH_WINDOW) : PROFILES[profile].finishWindowMs;
const undoShare = share(env.UNDO_SHARE, 0.1);
const withSse = (env.SSE ?? '1') !== '0';
const withPage = (env.PAGE ?? '1') !== '0';
const spoofIps = env.SPOOF_IPS === '1';
const moreRounds = (env.MORE_ROUNDS ?? '1') !== '0';
const boardRunningMs = duration(env.BOARD_RUNNING, 3000);
const callAfterGo = env.CALL_AFTER_GO === '1';
const showEveryMs = duration(env.SHOW_EVERY, 0);

// Each show takes 2 s and a page reads at most every 3 s
if (showEveryMs !== 0 && showEveryMs < 10000) {
    throw new Error('SHOW_EVERY is at least 10s');
}

const out = env.OUT || '/out';

const maxDuration = `${Math.ceil(runMs / 1000) + 60}s`;
const scenarios = {
    participants: { executor: 'per-vu-iterations', exec: 'participant', vus: participants, iterations: 1, maxDuration, gracefulStop: '30s' },
};

if (withSse) {
    // One stream per device: the phone's, and the second device's own
    scenarios.streams = { executor: 'per-vu-iterations', exec: 'stream', vus: participants + seconds, iterations: 1, maxDuration: `${Math.ceil(runMs / 1000)}s`, gracefulStop: '0s' };
}

if (hostTabs > 0) {
    scenarios.hosts = { executor: 'per-vu-iterations', exec: 'hostTab', vus: hostTabs, iterations: 1, maxDuration, gracefulStop: '10s' };
}

if (spectators > 0) {
    scenarios.spectators = { executor: 'per-vu-iterations', exec: 'watcher', vus: spectators, iterations: 1, maxDuration, gracefulStop: '10s' };
    scenarios.spectatorStreams = { executor: 'per-vu-iterations', exec: 'watcherStream', vus: spectators, iterations: 1, maxDuration: `${Math.ceil(runMs / 1000)}s`, gracefulStop: '0s' };
}

export const options = {
    scenarios,
    thresholds: metrics.thresholds(),
    summaryTrendStats: ['min', 'med', 'avg', 'p(95)', 'p(99)', 'max', 'count'],
    userAgent: 'msp-online-load/1 (k6)',
    noVUConnectionReuse: false,
    setupTimeout: '60s',
};

export function setup() {
    const startedAtMs = Date.now();
    // Production: never past 07:00 Prague time, whatever DURATION says
    const endAtMs = Math.min(startedAtMs + runMs, site.windowEndMs ?? Infinity);
    const cookies = hostTabs > 0 || watchSignedIn ? signIn({ baseUrl: site.baseUrl, email: env.HOST_EMAIL, password: env.HOST_PASSWORD }) : null;

    return { startedAtMs, endAtMs, cookies };
}

function config(data) {
    return {
        baseUrl: site.baseUrl,
        page: withPage,
        spoofIps,
        moreRounds,
        uploads,
        endAtMs: data.endAtMs,
        finishPlan(index) {
            if (fraction(index, 1) >= finishShare) {
                return null;
            }

            return { at: fraction(index, 2), undo: fraction(index, 3) < undoShare };
        },
        finishAt(plan, startedAtMs) {
            const from = startedAtMs + finishAfterMs;
            const window = finishWindowMs ?? Math.max(0, data.endAtMs - 60000 - from);

            return from + plan.at * window;
        },
        inFinishWave(view, serverNowMs) {
            if (profile !== 'finish_wave' || view.startedAtMs === null) {
                return false;
            }

            const from = view.startedAtMs + finishAfterMs;

            return serverNowMs >= from && serverNowMs <= from + finishWindowMs + 30000;
        },
    };
}

async function readAll(file) {
    const info = await file.stat();
    const buffer = new Uint8Array(info.size);
    await file.seek(0, SeekMode.Start);
    let read = 0;

    while (read < info.size) {
        const n = await file.read(buffer.subarray(read));

        if (n === null || n === 0) {
            break;
        }

        read += n;
    }

    return buffer.buffer;
}

function sleepUntil(epochMs) {
    const wait = epochMs - Date.now();

    if (wait > 0) {
        sleep(wait / 1000);
    }
}

function joinDelayMs(index) {
    return fraction(index, 4) * joinSpreadMs;
}

function stopAtWindowEnd() {
    if (site.windowEndMs !== null && Date.now() >= site.windowEndMs) {
        exec.test.abort('07:00 Prague time - the production window is over');
    }
}

export async function participant(data) {
    const index = exec.scenario.iterationInTest;
    const media = { photo: await readAll(photoFile), burst: await readAll(burstFile), burstFrames };
    const settings = config(data);
    const token = tokens[offset + index];
    const paired = index < seconds;
    const phone = new Phone({ index, token, config: settings, media, role: paired ? 'camera' : 'both', reader: new VenueReader({ boardRunningMs, callAfterGo, showEveryMs, metrics }) });

    sleepUntil(data.startedAtMs + joinDelayMs(index));
    phone.start();

    const devices = [phone];
    // Some seconds later the person picks up the second phone and types the code the first one shows
    let pairAt = paired ? Date.now() + 5000 + Math.random() * 25000 : null;

    while (Date.now() < data.endAtMs) {
        stopAtWindowEnd();

        if (pairAt !== null && Date.now() >= pairAt) {
            pairAt = null;
            const controls = new Phone({ index, token, config: settings, media, role: 'controls', reader: new VenueReader({ boardRunningMs, callAfterGo, showEveryMs, metrics }) });

            if (pairSecondDevice({ baseUrl: site.baseUrl, token, cameraDeviceId: phone.deviceId, controlsDeviceId: controls.deviceId, headers: phone.headers })) {
                controls.start();
                devices.push(controls);
            }
        }

        for (const device of devices) {
            device.tick();
        }

        const due = Math.min(...devices.map((device) => device.nextDue()), pairAt ?? Infinity);
        const wait = Math.min(due - Date.now(), 1000, data.endAtMs - Date.now());

        if (wait > 0) {
            sleep(wait / 1000);
        }
    }

    for (const device of devices) {
        device.wrapUp();
    }
}

export function stream(data) {
    const vu = exec.scenario.iterationInTest;
    // The phones' streams first, then the second devices' (each opens with its page)
    const index = vu < participants ? vu : vu - participants;
    const lateMs = vu < participants ? 500 : 30000;

    sleepUntil(data.startedAtMs + joinDelayMs(index) + lateMs);
    subscribe({ index, token: tokens[offset + index], config: config(data), endAt: data.endAtMs });
}

export function hostTab(data) {
    useCookies(site.baseUrl, data.cookies);
    host({ baseUrl: site.baseUrl, roundId, endAt: data.endAtMs, index: exec.scenario.iterationInTest });
}

/**
 * The moments (server ms) the board moves in this run - every planned finish, and the limit for whoever has none (their
 * pieces): a spectator's page reads its state 0-2 s after each `online.board` push (lib/roles.js spectator())
 */
function boardSignals(data) {
    const settings = config(data);

    return (startedAtMs, minutesLimit) => {
        const moments = [];
        let unfinished = false;

        for (let index = 0; index < participants; index++) {
            const plan = settings.finishPlan(index);

            if (plan === null) {
                unfinished = true;
            } else {
                moments.push(settings.finishAt(plan, startedAtMs));
            }
        }

        if (unfinished && Number.isFinite(minutesLimit)) {
            moments.push(startedAtMs + minutesLimit * 60000);
        }

        return moments;
    };
}

export function watcher(data) {
    const index = exec.scenario.iterationInTest;

    if (watchSignedIn) {
        useCookies(site.baseUrl, data.cookies);
    }

    sleepUntil(data.startedAtMs + fraction(index, 7) * joinSpreadMs);
    spectator({ baseUrl: site.baseUrl, competitionId, endAt: data.endAtMs, index, spoofIps, boardSignals: boardSignals(data) });
}

export function watcherStream(data) {
    const index = exec.scenario.iterationInTest;

    if (watchSignedIn) {
        useCookies(site.baseUrl, data.cookies);
    }

    sleepUntil(data.startedAtMs + fraction(index, 7) * joinSpreadMs + 500);
    spectatorStream({ baseUrl: site.baseUrl, competitionId, endAt: data.endAtMs, index, spoofIps });
}

export function handleSummary(data) {
    const report = buildReport(data, {
        baseUrl: site.baseUrl,
        profile,
        participants,
        offset,
        sse: withSse,
        spoofIps,
        joinSpreadMs,
        startedAtMs: data.setup_data?.startedAtMs ?? null,
        startAtMs: moment(env.START_AT),
        finishShare,
        finishAfterMs,
        finishWindowMs,
        undoShare,
        startWindowMs: START_WINDOW_MS,
        // Every device shows GO - the second devices too
        devices: participants + seconds,
        call: callAfterGo || showEveryMs > 0,
        evening: [
            ['Target', `${site.target}${site.windowEndMs !== null ? ' (stops at 07:00 Prague time)' : ''}`],
            ['Devices', `${participants} phones, ${seconds} of them with a second device`],
            ['Hosts', hostTabs === 0 ? 'none' : `${hostTabs} control-room tabs`],
            ['Spectators', spectators === 0 ? 'none' : `${spectators}${watchSignedIn ? ' (signed in as the host)' : ''}`],
            ...(callAfterGo || showEveryMs > 0 ? [["The puzzlers' call", `people read again after GO: ${callAfterGo ? 'yes' : 'no'}; "Show to everybody": ${showEveryMs > 0 ? `every ${showEveryMs / 1000} s` : 'never'}`]] : []),
            ['Uploads', uploads === 'off' ? 'off - no picture sent' : 'presign → PUT → media.uploaded'],
            ['Pairings', `${data.metrics.pairings?.values?.count ?? 0} paired, ${data.metrics.pairing_failures?.values?.count ?? 0} failed`],
            ['Stage keys', `${data.metrics.stage_watch_tokens?.values?.count ?? 0} given, ${data.metrics.stage_full?.values?.count ?? 0} stage_full, ${data.metrics.stage_watch_closed?.values?.count ?? 0} found the stage closed (404), ${data.metrics.stage_watch_unreadable?.values?.count ?? 0} got no stage page`],
        ],
    });

    return {
        stdout: `\n${report}\n`,
        [`${out}/report.md`]: `${report}\n`,
        // setup()'s data holds the host's session cookies - never written to a file
        [`${out}/summary.json`]: JSON.stringify({ ...data, setup_data: undefined }, null, 2),
    };
}
