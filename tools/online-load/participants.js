/**
 * Load test of an online competition round (docs/features/online-competitions/spikes.md S5): N participants of one
 * round, each a phone that goes through the round end to end on the public participant API (lib/phone.js) plus its
 * live stream through Mercure (lib/subscriber.js). Run it with run.sh - README.md has every option and how to read
 * the report.
 *
 * Inputs (k6 --env / -e):
 *   TARGET         local (default) | sandbox | production - lib/target.js: production only with ALLOW_PRODUCTION=yes
 *                  and inside 05:00-07:00 Prague time for the whole DURATION
 *   BASE_URL       the local stack, e.g. http://online-load-web:8080 (default http://<NAME_PREFIX>-web:8080); the
 *                  sandbox and production have their fixed address
 *   LINKS          the round's personal links - the links page's CSV, or one link / token per line (/input/links.csv)
 *   N, OFFSET      how many participants, from which link on (all / 0)
 *   DURATION       the whole run (5m); JOIN_SPREAD: the phones open their links within this (30s)
 *   START_AT       the expected start (ISO 8601 or epoch ms) - for the report; the phones learn the real one from the
 *                  state like every phone (the organiser schedules it: "Start in 10 s" / "Start at …")
 *   PROFILE        steady | start_burst | finish_wave (steady)
 *   FINISH_SHARE   share of the participants tapping Finished (steady 0.5, start_burst 0, finish_wave 0.3)
 *   FINISH_AFTER   the first taps this long after GO (steady 60s, finish_wave 120s); FINISH_WINDOW: the wave's length
 *                  (finish_wave 60s; steady: until a minute before the run ends)
 *   UNDO_SHARE     share of the finishers taking their tap back within 10 s, tapping again later (0.1)
 *   SSE            1 = every phone also holds its live stream (1)
 *   PAGE           0 = the phone starts from the state, not from the page's HTML - a run through the bot-blocker (1)
 *   SPOOF_IPS      1 = every phone sends its own X-Forwarded-For - the local stack only (0)
 *   PHOTO, BURST, BURST_MANIFEST   the evidence files (make-media.php: /input/photo.jpg, burst.bin, burst.json)
 *   OUT            where report.md and summary.json go (/out)
 */

import { sleep } from 'k6';
import { SharedArray } from 'k6/data';
import exec from 'k6/execution';
import { open as openFile, SeekMode } from 'k6/experimental/fs';
import { parseLinks } from './lib/links.js';
import * as metrics from './lib/metrics.js';
import { Phone, START_WINDOW_MS } from './lib/phone.js';
import { buildReport } from './lib/report.js';
import { subscribe } from './lib/subscriber.js';
import { duration, fraction, moment, PROFILES, share } from './lib/options.js';
import { resolveTarget } from './lib/target.js';

const env = __ENV;
const profile = env.PROFILE || 'steady';

if (!PROFILES[profile]) {
    throw new Error(`PROFILE must be one of ${Object.keys(PROFILES).join(', ')}`);
}

// Where it goes - refused before anything is read or sent (production: the flag and the 05:00-07:00 window)
const site = resolveTarget({
    target: env.TARGET,
    baseUrl: env.BASE_URL,
    prefix: env.NAME_PREFIX,
    allowProduction: env.ALLOW_PRODUCTION,
    durationMs: duration(env.DURATION, 5 * 60000) + 90000,
    spoofIps: env.SPOOF_IPS === '1',
});

const tokens = new SharedArray('tokens', () => parseLinks(open(env.LINKS || '/input/links.csv')));
const offset = Number(env.OFFSET || 0);
const participants = Math.min(Number(env.N || tokens.length - offset), tokens.length - offset);

if (!(participants > 0)) {
    throw new Error(`No links to use: ${tokens.length} links, OFFSET ${offset}, N ${env.N}`);
}

const burstFrames = new SharedArray('burstFrames', () => JSON.parse(open(env.BURST_MANIFEST || '/input/burst.json')));
// Shared by every VU; a phone reads them into memory when it first uploads (the stream VUs never do)
const photoFile = await openFile(env.PHOTO || '/input/photo.jpg');
const burstFile = await openFile(env.BURST || '/input/burst.bin');

const runMs = duration(env.DURATION, 5 * 60000);
const joinSpreadMs = duration(env.JOIN_SPREAD, 30000);
const finishShare = share(env.FINISH_SHARE, PROFILES[profile].finishShare);
const finishAfterMs = duration(env.FINISH_AFTER, PROFILES[profile].finishAfterMs);
const finishWindowMs = env.FINISH_WINDOW ? duration(env.FINISH_WINDOW) : PROFILES[profile].finishWindowMs;
const undoShare = share(env.UNDO_SHARE, 0.1);
const withSse = (env.SSE ?? '1') !== '0';
const withPage = (env.PAGE ?? '1') !== '0';
const spoofIps = env.SPOOF_IPS === '1';
const out = env.OUT || '/out';

// The phones end by themselves at the run's end; a stream is held by its VU until k6 interrupts it there (Mercure's
// keep-alive comments carry no event, so a quiet stream gives the script no moment to close it)
const scenarios = {
    participants: {
        executor: 'per-vu-iterations',
        exec: 'participant',
        vus: participants,
        iterations: 1,
        maxDuration: `${Math.ceil(runMs / 1000) + 60}s`,
        gracefulStop: '30s',
    },
};

if (withSse) {
    scenarios.streams = {
        executor: 'per-vu-iterations',
        exec: 'stream',
        vus: participants,
        iterations: 1,
        maxDuration: `${Math.ceil(runMs / 1000)}s`,
        gracefulStop: '0s',
    };
}

export const options = {
    scenarios,
    thresholds: metrics.thresholds(),
    summaryTrendStats: ['min', 'med', 'avg', 'p(95)', 'p(99)', 'max', 'count'],
    userAgent: 'msp-online-load/1 (k6)',
    // A phone opens a few connections and keeps them (browsers do): VUs reuse theirs
    noVUConnectionReuse: false,
    setupTimeout: '60s',
};

export function setup() {
    const startedAtMs = Date.now();

    // Production: never past 07:00 Prague time, whatever DURATION says or however long the VUs took to start
    return { startedAtMs, endAtMs: Math.min(startedAtMs + runMs, site.windowEndMs ?? Infinity) };
}

function stopAtWindowEnd() {
    if (site.windowEndMs !== null && Date.now() >= site.windowEndMs) {
        exec.test.abort('07:00 Prague time - the production window is over');
    }
}

function config(data) {
    return {
        baseUrl: site.baseUrl,
        page: withPage,
        spoofIps,
        endAtMs: data.endAtMs,
        // Who taps Finished, and whether they take it back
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

            // The wave and the uploads trailing it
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

function joinDelayMs(index) {
    return fraction(index, 4) * joinSpreadMs;
}

export async function participant(data) {
    const index = exec.scenario.iterationInTest;
    const media = { photo: await readAll(photoFile), burst: await readAll(burstFile), burstFrames };
    const phone = new Phone({ index, token: tokens[offset + index], config: config(data), media });

    sleepUntil(data.startedAtMs + joinDelayMs(index));
    stopAtWindowEnd();
    phone.run(data.endAtMs);
    stopAtWindowEnd();
}

export function stream(data) {
    const index = exec.scenario.iterationInTest;

    // The stream opens with its page
    sleepUntil(data.startedAtMs + joinDelayMs(index) + 500);
    stopAtWindowEnd();
    subscribe({ index, token: tokens[offset + index], config: config(data), endAt: data.endAtMs });
}

function sleepUntil(epochMs) {
    const wait = epochMs - Date.now();

    if (wait > 0) {
        sleep(wait / 1000);
    }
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
    });

    return {
        stdout: `\n${report}\n`,
        [`${out}/report.md`]: `${report}\n`,
        // Without setup()'s data: nothing secret in it here, but the summary never carries a session (evening.js)
        [`${out}/summary.json`]: JSON.stringify({ ...data, setup_data: undefined }, null, 2),
    };
}
