#!/usr/bin/env node
/**
 * The video load of the online venue in real browsers (load-test.md §3.2 - Run B, and the calibration of §5 step 1):
 * headless Chromium with a fake camera (a looping synthetic y4m clip) opens the real pages -
 *
 * - cameras: a participant's personal link, the welcome's button, "I'm ready" - the page joins the hall's video by
 *   itself and sends the puzzle camera (two layers);
 * - second devices: the camera's page asks for a pairing code (the call its "Connect a second device" makes), the second
 *   browser opens /pair#CODE and is sent to the personal link as the Done button (venue.md §4);
 * - hosts: sign in (HOST_EMAIL / HOST_PASSWORD - a maintainer of the test event, never a real person's account), the
 *   control room; host 1 presses "Start in 10 s" --start-in seconds after the last device joined;
 * - spectators: the round's watch page (a hidden viewer).
 *
 * Every page's RTCPeerConnections are read with getStats() every 5 s (stats.mjs): outgoing fps per layer, frame
 * height, qualityLimitationReason, received fps, loss, connection state; join time; console errors, the video
 * keys' errors and RealtimeKit's 1206 (meeting full) wherever it shows. out/<name>/report.json + report.html.
 *
 * Every Chromium gets --mute-audio, always (it is not an option): the pages beep and play voices.
 *
 *   node browsers/run.mjs --name walk1 --cameras 3 --seconds 1 --hosts 1 --spectators 1 --start-in 30
 *   node browsers/run.mjs --name calib --calibrate --step 5 --step-every 120 --max-browsers 60
 *
 * Options: --target (TARGET; must match the roster's), --roster input/roster.json (seed.mjs), --offset 0 (the first
 * link), --duration seconds from the moment every browser is open (default: until 60 s after the round's planned end,
 * 5-30 min), --start-in seconds after that (host 1 presses "Start in 10 s"), --clip input/clip.y4m,
 * --audio input/silence.wav (make-clip.sh), --launch-gap 2000 ms between browser starts (the sandbox's /build is rate-
 * limited), --max-browsers 8 (a shared Mac; a CCX63 takes ~30), --max-cpu 0.75 and --min-healthy 0.9 (calibration: the
 * step's cameras' samples with the main layer ≥ 21.6 fps, pooled), --rejoin N
 * --rejoin-after 480 (drop and rejoin: N camera pages closed and opened again that many seconds after the start was
 * pressed, or after every browser is open).
 * Production: ALLOW_PRODUCTION=yes and the 05:00-07:00 Prague window for the whole run (lib/target.js).
 */

import { readFileSync, existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { cpus, loadavg } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { chromium } from 'playwright-core';
import { hostOf, redactTokens, resolveTarget } from '../lib/target.js';
import { htmlReport } from './report.mjs';
import { calibrationStop, COLLECT, cpuBusyBetween, isMeetingFull, LAYER_MAX_FPS, HEALTHY_SHARE, layerOf, PEER_HOOK, quantile, summarise } from './stats.mjs';

const DIR = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const SAMPLE_EVERY_MS = 5000;
// Always: the pages beep, count down and play the hosts' voices (2026-12-21: a walk's alarm played on Jan's Mac)
const ALWAYS_ARGS = ['--mute-audio', '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', '--autoplay-policy=no-user-gesture-required', '--disable-dev-shm-usage'];

const { values: args } = parseArgs({
    options: {
        name: { type: 'string' },
        target: { type: 'string', default: process.env.TARGET || 'local' },
        roster: { type: 'string', default: join(DIR, 'input', 'roster.json') },
        offset: { type: 'string', default: '0' },
        cameras: { type: 'string', default: '0' },
        seconds: { type: 'string', default: '0' },
        hosts: { type: 'string', default: '0' },
        spectators: { type: 'string', default: '0' },
        'start-in': { type: 'string', default: '-1' },
        duration: { type: 'string' },
        clip: { type: 'string', default: join(DIR, 'input', 'clip.y4m') },
        audio: { type: 'string', default: join(DIR, 'input', 'silence.wav') },
        'launch-gap': { type: 'string', default: '2000' },
        'max-browsers': { type: 'string', default: '8' },
        rejoin: { type: 'string', default: '0' },
        'rejoin-after': { type: 'string', default: '480' },
        calibrate: { type: 'boolean', default: false },
        step: { type: 'string', default: '5' },
        'step-every': { type: 'string', default: '120' },
        'max-cpu': { type: 'string', default: '0.75' },
        // The share of the step's camera samples whose main layer must reach 21.6 fps (0.9)
        'min-healthy': { type: 'string', default: '0.9' },
    },
});

function fail(message) {
    console.error(`run.mjs: ${redactTokens(message)}`);
    process.exit(1);
}

function log(message) {
    console.log(`${new Date().toISOString().slice(11, 19)} ${redactTokens(message)}`);
}

const whole = (name, min = 0) => {
    const value = Number(args[name]);

    if (!Number.isInteger(value) || value < min) {
        fail(`--${name} must be a whole number ≥ ${min}`);
    }

    return value;
};

if (!args.name || !/^[a-zA-Z0-9_-]+$/.test(args.name)) {
    fail('--name <run name> ([a-zA-Z0-9_-]+) is required');
}

if (!existsSync(args.roster)) {
    fail(`no roster at ${args.roster} - seed.mjs create first`);
}

const roster = JSON.parse(readFileSync(args.roster, 'utf8'));
const counts = { cameras: whole('cameras'), seconds: whole('seconds'), hosts: whole('hosts'), spectators: whole('spectators') };
const offset = whole('offset');
const maxBrowsers = whole('max-browsers', 1);
const launchGapMs = whole('launch-gap');
const startIn = Number(args['start-in']);
const roundEndsMs = Date.parse(roster.startsAt) + (roster.minutes ?? 15) * 60000;
const durationMs = args.duration ? Number(args.duration) * 1000 : Math.min(30 * 60000, Math.max(5 * 60000, roundEndsMs + 60000 - Date.now()));

let site;

try {
    // --duration counts from the moment every browser is open: the launch (≤ ~5 s a browser) comes on top
    const launchEstimateMs = (counts.cameras + counts.seconds + counts.hosts + counts.spectators) * (Number(args['launch-gap']) + 5000);
    site = resolveTarget({ target: args.target, baseUrl: roster.baseUrl, prefix: process.env.NAME_PREFIX, allowProduction: process.env.ALLOW_PRODUCTION, durationMs: durationMs + launchEstimateMs + 60000 });
} catch (e) {
    fail(e.message);
}

if (roster.target !== site.target) {
    fail(`the roster was seeded on ${roster.target}, not on ${site.target}`);
}

// Calibration grows until a box gives up - it belongs on the sandbox and the rented boxes, never on production
if (args.calibrate && site.target === 'production') {
    fail('--calibrate is refused on production: calibrate against the sandbox');
}

// Every personal link must point at the target's own host (a roster edited by hand could send browsers elsewhere)
for (const link of roster.links ?? []) {
    let linkHost;

    try {
        linkHost = hostOf(link.url);
    } catch (e) {
        fail(`a roster link is not an address of ${site.host}`);
    }

    if (linkHost !== site.host) {
        fail(`a roster link points at ${linkHost}, not at ${site.host} - refusing the whole roster`);
    }
}

const windowOver = () => site.windowEndMs !== null && Date.now() >= site.windowEndMs;

if (counts.seconds > counts.cameras) {
    fail('--seconds pairs with cameras: at most --cameras of them');
}

if (!args.calibrate && counts.cameras + counts.seconds + counts.hosts + counts.spectators > maxBrowsers) {
    fail(`${counts.cameras + counts.seconds + counts.hosts + counts.spectators} browsers > --max-browsers ${maxBrowsers}`);
}

if (offset + counts.cameras > roster.links.length) {
    fail(`the roster has ${roster.links.length} links - not enough for --offset ${offset} + ${counts.cameras} cameras`);
}

if (counts.hosts > 0 && (!process.env.HOST_EMAIL || !process.env.HOST_PASSWORD)) {
    fail('hosts need HOST_EMAIL and HOST_PASSWORD (the test event\'s maintainer account) in the environment');
}

for (const file of [args.clip, args.audio]) {
    if (!existsSync(file)) {
        fail(`no ${file} - run make-clip.sh first`);
    }
}

const outDir = join(DIR, 'out', args.name);
mkdirSync(outDir, { recursive: true });

const launchArgs = [
    ...ALWAYS_ARGS,
    `--use-file-for-fake-video-capture=${resolve(args.clip)}`,
    `--use-file-for-fake-audio-capture=${resolve(args.audio)}`,
    // The local stack is plain http on the Docker network: camera and microphone need a secure origin
    ...(site.target === 'local' && site.baseUrl.startsWith('http://') ? [`--unsafely-treat-insecure-origin-as-secure=${site.baseUrl}`] : []),
];

const devices = [];
const timeline = [];
let stopping = false;

function tokenOf(url) {
    return String(url).replace(/[?#].*$/, '').replace(/\/+$/, '').split('/').pop();
}

async function openDevice(role, label) {
    if (devices.length >= maxBrowsers) {
        throw new Error(`--max-browsers ${maxBrowsers} reached`);
    }

    // The full Chromium in its new headless mode (channel `chromium`), not the headless shell: the shell ignores
    // --unsafely-treat-insecure-origin-as-secure (no camera on the local stack's http) and is further from a phone's
    // WebRTC (tried 2026-12-21)
    const browser = await chromium.launch({ headless: true, channel: 'chromium', args: launchArgs });
    const context = await browser.newContext({
        viewport: role === 'host' ? { width: 1440, height: 900 } : { width: 390, height: 844 },
        isMobile: role !== 'host' && role !== 'spectator',
        hasTouch: role !== 'host' && role !== 'spectator',
        permissions: ['camera', 'microphone'],
        userAgent: undefined,
    });
    await context.addInitScript(PEER_HOOK);
    const page = await context.newPage();
    const device = { role, label, browser, context, page, startedAtMs: Date.now(), samples: [], errors: [], codes: {}, joinedAtMs: null };
    attachListeners(device);
    devices.push(device);

    return device;
}

// Errors, the key endpoints' refusals and RealtimeKit's 1206 ("meeting full") wherever the page shows them
function attachListeners(device) {
    const { page } = device;
    const count = (code) => {
        device.codes[code] = (device.codes[code] ?? 0) + 1;
    };
    const note = (text) => {
        const line = redactTokens(text).slice(0, 300);

        if (device.errors.length < 200) {
            device.errors.push(line);
        }
    };

    // 1206 only in the shape of an error code (stats.mjs isMeetingFull) - "took 1206 ms" is no full meeting
    page.on('console', (message) => {
        if (message.type() === 'error') {
            note(message.text());
        }

        if (isMeetingFull(message.text())) {
            count('1206');
        }
    });
    page.on('pageerror', (error) => {
        note(`pageerror: ${error.message}`);

        if (isMeetingFull(error.message)) {
            count('1206');
        }
    });
    page.on('response', async (response) => {
        const url = response.url();

        if (!/video-token|watch\/token/.test(url)) {
            return;
        }

        if (response.status() >= 400) {
            count(String(response.status()));

            try {
                const body = await response.text();

                if (isMeetingFull(body)) {
                    count('1206');
                }

                note(`${response.status()} ${url}: ${body.slice(0, 200)}`);
            } catch (e) {
                // The page went away
            }
        }
    });
    // The signalling socket: a text frame with the error shape counts as the code; a binary frame carrying the bytes
    // "1206" only as a hint (ws_1206 - an id or a number could contain them), never in the verdict
    page.on('websocket', (socket) => {
        socket.on('framereceived', ({ payload }) => {
            if (typeof payload === 'string') {
                if (isMeetingFull(payload)) {
                    count('1206');
                }
            } else if (Buffer.from(payload).includes('1206')) {
                count('ws_1206');
            }
        });
    });
}

async function clickWhenEnabled(page, selector, timeoutMs) {
    const locator = page.locator(selector).first();
    await locator.waitFor({ state: 'visible', timeout: timeoutMs });
    const until = Date.now() + timeoutMs;

    while (Date.now() < until) {
        if (await locator.isEnabled()) {
            await locator.click();

            return true;
        }

        await page.waitForTimeout(500);
    }

    return false;
}

async function camera(index) {
    const device = await openDevice('camera', `Camera ${index + 1}`);
    device.index = index;
    await joinAsCamera(device);

    return device;
}

async function joinAsCamera(device) {
    const link = roster.links[offset + device.index];
    const { page } = device;
    await page.goto(link.url, { waitUntil: 'domcontentloaded' });

    // Follow the page's own screen (`data-screen`): the welcome's button is the consent, the checklist's "I'm ready"
    // waits for camera + clock; any other screen = the page is past both (a rejoin mid-round lands on the running one)
    const visibleEnabled = async (selector) => {
        const locator = page.locator(selector).first();

        return await locator.isVisible().catch(() => false) && await locator.isEnabled().catch(() => false);
    };
    const until = Date.now() + 90000;
    let screen = null;

    while (Date.now() < until) {
        screen = await page.locator('[data-screen]').first().getAttribute('data-screen').catch(() => null);

        if (screen === 'welcome') {
            const box = page.locator('[data-compete-target="consentBox"]').first();

            if (await box.isVisible().catch(() => false) && !await box.isChecked().catch(() => true)) {
                await box.check().catch(() => {});
            }

            if (await visibleEnabled('[data-compete-target="consentButton"]')) {
                await page.locator('[data-compete-target="consentButton"]').first().click().catch(() => {});
            }
        } else if (screen === 'checklist') {
            if (await visibleEnabled('[data-compete-target="readyButton"]')) {
                await page.locator('[data-compete-target="readyButton"]').first().click().catch(() => {});
            }
        } else if (screen !== null && !['no_round', 'not_entered', 'not_found', 'message'].includes(screen)) {
            break;
        }

        await page.waitForTimeout(500);
    }

    if (screen === null || ['welcome', 'checklist', 'no_round', 'not_entered', 'not_found', 'message'].includes(screen)) {
        await snapshot(device, 'not past the welcome and the checklist in 90 s');
    } else {
        device.joinedAtMs ??= Date.now();
        log(`${device.label} ready (${screen})`);
    }
}

// Drop and rejoin (§2.2): the page closes as a phone's browser would be killed, a new one opens the same link in the
// same browser (localStorage kept - the device id too, like a real phone)
async function dropAndRejoin(device) {
    const closedAt = Date.now();
    await device.page.close().catch(() => {});
    device.page = await device.context.newPage();
    attachListeners(device);
    await joinAsCamera(device);
    const readyAfterMs = Date.now() - closedAt;

    // Back in the hall = the new page sends camera frames again (§2.2: ≤ 15 s)
    let videoBackAfterMs = null;

    while (Date.now() - closedAt < 60000) {
        const sample = await device.page.evaluate(COLLECT).catch(() => null);

        if (sample?.rows.some((row) => row.t === 'out' && row.active && row.frames > 0)) {
            videoBackAfterMs = Date.now() - closedAt;
            break;
        }

        await device.page.waitForTimeout(500);
    }

    if (videoBackAfterMs === null || videoBackAfterMs > 15000) {
        note(device, `rejoin: camera frames ${videoBackAfterMs === null ? 'not back within 60 s' : `back only after ${Math.round(videoBackAfterMs / 1000)} s`}`);
    }

    device.rejoins = [...(device.rejoins ?? []), { closedAtMs: closedAt, readyAfterMs, videoBackAfterMs }];
}

function note(device, text) {
    device.errors.push(redactTokens(text));
}

// What the page showed when a step did not work: its screen name and a picture (out/<name>/, made-up data only)
async function snapshot(device, why) {
    const screen = await device.page.locator('[data-screen]').first().getAttribute('data-screen').catch(() => null);
    const file = `${device.label.replace(/\W+/g, '-').toLowerCase()}.png`;
    await device.page.screenshot({ path: join(outDir, file), fullPage: true }).catch(() => {});
    note(device, `${why} (screen ${screen ?? '?'}, ${file})`);
}

async function secondDevice(index, cameraDevice) {
    const link = roster.links[offset + index];
    const code = await cameraDevice.page.evaluate(async (token) => {
        const deviceId = window.localStorage.getItem('msp-online-device');
        const answer = await fetch(`/api/compete/${token}/pairing-code`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ deviceId }),
        });

        return answer.ok ? (await answer.json()).code : `HTTP ${answer.status}`;
    }, tokenOf(link.url));
    const device = await openDevice('second', `Second device ${index + 1}`);

    if (typeof code !== 'string' || code.startsWith('HTTP')) {
        note(device, `no pairing code: ${code}`);

        return device;
    }

    await device.page.goto(`${site.baseUrl}/en/pair#${code}`, { waitUntil: 'domcontentloaded' });
    await clickWhenEnabled(device.page, '[data-online-pair-target="submit"]', 20000);
    await device.page.waitForURL(/\/compete\//, { timeout: 20000 }).catch(() => note(device, 'the pairing page did not send this device to the link'));

    // The Done button's own "I'm ready", when its page asks for it
    const ready = device.page.locator('[data-compete-target="readyButton"]');

    if (await ready.count() > 0) {
        await clickWhenEnabled(device.page, '[data-compete-target="readyButton"]', 20000).catch(() => false);
    }

    device.joinedAtMs = Date.now();
    log(`${device.label} paired`);

    return device;
}

async function host(index) {
    const device = await openDevice('host', `Host ${index + 1}`);
    const { page } = device;
    await page.goto(`${site.baseUrl}/login`, { waitUntil: 'domcontentloaded' });
    await page.fill('#login-form input[name="email"]', process.env.HOST_EMAIL);
    await page.fill('#login-form input[name="password"]', process.env.HOST_PASSWORD);
    await Promise.all([page.waitForURL((url) => !String(url).includes('/login'), { timeout: 30000 }), page.click('#login-form button[type="submit"]')]);
    await page.goto(`${site.baseUrl}/en/online-rounds/${roster.roundId}/control`, { waitUntil: 'domcontentloaded' });
    device.joinedAtMs = Date.now();
    log(`${device.label} in the control room`);

    return device;
}

async function spectator(index) {
    const device = await openDevice('spectator', `Spectator ${index + 1}`);
    await device.page.goto(`${site.baseUrl}/en/online-rounds/${roster.roundId}/watch`, { waitUntil: 'domcontentloaded' });
    device.joinedAtMs = Date.now();
    log(`${device.label} watching`);

    return device;
}

let lastStat = existsSync('/proc/stat') ? readFileSync('/proc/stat', 'utf8') : null;
const cpuSamples = [];

// In a container with a CPU cap (node.sh on the Mac: BROWSERS_CPUS) /proc/stat is the whole VM's, so the cap's own
// use counts instead: cgroup v2 cpu.stat usage over the quota. A cloud box (NODE_SH_DIRECT) has no cap: /proc/stat.
const CGROUP_MAX = '/sys/fs/cgroup/cpu.max';
const cgroupCores = (() => {
    try {
        const [quota, period] = readFileSync(CGROUP_MAX, 'utf8').trim().split(/\s+/);

        return quota === 'max' ? null : Number(quota) / Number(period);
    } catch (e) {
        return null;
    }
})();
const cgroupUsageUs = () => Number(/usage_usec (\d+)/.exec(readFileSync('/sys/fs/cgroup/cpu.stat', 'utf8'))?.[1]);
let lastCgroup = cgroupCores === null ? null : { atUs: Date.now() * 1000, usageUs: cgroupUsageUs() };

function cpuNow() {
    if (lastCgroup !== null) {
        const now = { atUs: Date.now() * 1000, usageUs: cgroupUsageUs() };
        const busy = (now.usageUs - lastCgroup.usageUs) / Math.max(1, (now.atUs - lastCgroup.atUs) * cgroupCores);
        lastCgroup = now;

        return Math.min(1, busy);
    }

    if (lastStat === null) {
        // Not Linux: the load average per core as a rough stand-in
        return Math.min(1, loadavg()[0] / cpus().length);
    }

    const now = readFileSync('/proc/stat', 'utf8');
    const busy = cpuBusyBetween(lastStat, now);
    lastStat = now;

    return busy;
}

async function sampleAll() {
    const cpuBusy = cpuNow();
    cpuSamples.push({ atMs: Date.now(), cpuBusy });

    for (const device of devices) {
        if (device.closed) {
            continue;
        }

        try {
            device.samples.push(await device.page.evaluate(COLLECT));
        } catch (e) {
            note(device, `stats: ${e.message}`);
        }
    }

    // The cameras' main layer now
    const mainFps = devices.filter((device) => device.role === 'camera').map((device) => {
        const last = device.samples[device.samples.length - 1];
        const main = last?.rows.filter((row) => row.t === 'out' && row.active && layerOf(row, 'camera') === 'h' && Number.isFinite(row.fps)) ?? [];

        return main.length === 0 ? null : Math.max(...main.map((row) => row.fps));
    }).filter(Number.isFinite);

    timeline.push({ atMs: Date.now(), browsers: devices.length, cpuBusy, cameraFpsMedian: quantile(mainFps, 0.5), cameraFpsMin: mainFps.length === 0 ? null : Math.min(...mainFps) });
}

function cpuOver(sinceMs) {
    const values = cpuSamples.filter((sample) => sample.atMs >= sinceMs).map((sample) => sample.cpuBusy).filter(Number.isFinite);

    return values.length === 0 ? null : values.reduce((a, b) => a + b, 0) / values.length;
}

const sleep = (msValue) => new Promise((done) => setTimeout(done, msValue));

async function launchPaced(factories) {
    const opened = [];

    for (const factory of factories) {
        if (windowOver()) {
            stopping = true;
        }

        if (stopping) {
            break;
        }

        try {
            opened.push(await factory());
        } catch (e) {
            log(`a browser did not start: ${e.message}`);
        }

        await sleep(launchGapMs);
    }

    return opened;
}

async function closeAll() {
    stopping = true;

    for (const device of devices) {
        if (!device.closed) {
            device.closed = true;
            await device.browser.close().catch(() => {});
        }
    }
}

process.on('SIGINT', () => {
    log('stopping - closing every browser (they leave their meetings)');
    closeAll().then(() => process.exit(130));
});

// Production: at 07:00 Prague time every browser closes, whatever step the run is in (a join can wait 90 s)
const windowWatch = site.windowEndMs === null ? null : setInterval(() => {
    if (windowOver() && !stopping) {
        log('07:00 Prague time - closing every browser');
        closeAll();
    }
}, 1000);

async function runRound() {
    const sampler = setInterval(() => sampleAll().catch((e) => log(`sampling: ${e.message}`)), SAMPLE_EVERY_MS);

    // Watchers first (they see everybody arrive), then the cameras and their second devices, paced
    await launchPaced([...Array(counts.hosts).keys()].map((i) => () => host(i)));
    await launchPaced([...Array(counts.spectators).keys()].map((i) => () => spectator(i)));
    const cameras = await launchPaced([...Array(counts.cameras).keys()].map((i) => () => camera(i)));
    await launchPaced(cameras.slice(0, counts.seconds).map((device, i) => () => secondDevice(i, device)));
    // --duration counts from here: everybody in
    const endAt = Date.now() + durationMs;
    log(`${devices.length} browsers open - staying ${Math.round(durationMs / 1000)} s`);

    if (startIn >= 0 && counts.hosts > 0 && !stopping) {
        await sleep(startIn * 1000);
        const starter = devices.find((device) => device.role === 'host');
        const button = starter?.page.locator('[data-action="online-control#startInTen"]').first();

        if (stopping || windowOver() || !button) {
            log('no start pressed: the run is stopping');
        } else if (await button.isVisible().catch(() => false)) {
            await button.click();
            log('Host 1 pressed "Start in 10 s"');
        } else {
            note(starter, 'no "Start in 10 s" button in the control room');
        }
    }

    const rejoinCount = whole('rejoin');
    const rejoinAt = Date.now() + whole('rejoin-after') * 1000;
    let rejoined = rejoinCount === 0;

    while (Date.now() < endAt && !stopping) {
        if (!rejoined && Date.now() >= rejoinAt) {
            rejoined = true;
            const chosen = cameras.slice(0, rejoinCount);
            log(`drop and rejoin: ${chosen.length} cameras`);
            await Promise.all(chosen.map((device) => dropAndRejoin(device).catch((e) => note(device, `rejoin: ${e.message}`))));
        }

        if (windowOver()) {
            log('07:00 Prague time - stopping');
            break;
        }

        await sleep(1000);
    }

    clearInterval(sampler);

    if (!stopping) {
        await sampleAll();
    }

    return null;
}

async function runCalibration() {
    const step = whole('step', 1);
    // A step must outlast the new cameras' warm-up (20 s) plus the 30 s it is judged on
    const stepMs = whole('step-every', 60) * 1000;
    const maxCpu = Number(args['max-cpu']);
    const steps = [];
    const sampler = setInterval(() => sampleAll().catch((e) => log(`sampling: ${e.message}`)), SAMPLE_EVERY_MS);
    let next = 0;
    let result = null;

    while (!stopping) {
        if (windowOver()) {
            result = `stopped at ${devices.length} browsers: 07:00 Prague time`;
            break;
        }

        const stepStartedAt = Date.now();
        const room = Math.min(step, maxBrowsers - devices.length, roster.links.length - offset - next);

        if (room <= 0) {
            result = `stopped at ${devices.length} browsers: ${devices.length >= maxBrowsers ? '--max-browsers' : 'no more links in the roster'} - raise it to go on`;
            break;
        }

        await launchPaced([...Array(room).keys()].map((i) => () => camera(next + i)));
        next += room;

        // The step's wait, a second at a time - a stop (Ctrl-C, 07:00) never waits for it
        while (!stopping && !windowOver() && Date.now() - stepStartedAt < stepMs) {
            await sleep(1000);
        }

        if (stopping || windowOver()) {
            result = `stopped at ${devices.length} browsers before the step was judged`;
            break;
        }

        // This step's last 30 s: the box and every camera
        const since = Date.now() - 30000;
        const recent = devices.filter((device) => device.role === 'camera').map((device) => summarise(device, { sinceMs: since }));
        const cpuBusy = cpuOver(since);
        const stop = calibrationStop({ cpuBusy, cameras: recent, maxCpu, minHealthy: Number(args['min-healthy']) });
        steps.push({ browsers: devices.length, cpuBusy, stop });
        log(`calibration: ${devices.length} cameras, CPU ${Number.isFinite(cpuBusy) ? Math.round(cpuBusy * 100) : '-'} %${stop ? ` - stop: ${stop}` : ''}`);

        if (stop !== null) {
            const passed = steps.filter((s) => s.stop === null).pop();
            result = passed ? `this box holds ${passed.browsers} cameras (the last step that passed); ${devices.length} failed: ${stop}` : `even the first ${devices.length} cameras failed: ${stop}`;
            break;
        }
    }

    clearInterval(sampler);

    return { steps, result };
}

const startedAt = new Date().toISOString();
log(`target ${site.target} (${site.baseUrl}), round ${roster.roundId}, ${args.calibrate ? 'calibration' : `${counts.cameras} cameras + ${counts.seconds} second devices + ${counts.hosts} hosts + ${counts.spectators} spectators`}`);

let calibration = null;

try {
    calibration = args.calibrate ? await runCalibration() : await runRound();
} finally {
    const summaries = devices.map((device) => {
        const summary = summarise(device);
        const slowRejoin = (device.rejoins ?? []).some((rejoin) => rejoin.videoBackAfterMs === null || rejoin.videoBackAfterMs > 15000);

        if (!device.rejoins) {
            return summary;
        }

        const verdict = slowRejoin ? `${summary.verdict === 'ok' ? '' : `${summary.verdict}; `}rejoin: video not back within 15 s` : summary.verdict;

        return { ...summary, verdict, rejoins: device.rejoins };
    });
    const bad = summaries.filter((summary) => summary.verdict !== 'ok');
    const report = {
        run: {
            name: args.name,
            target: site.target,
            baseUrl: site.baseUrl,
            roundId: roster.roundId,
            startedAt,
            endedAt: new Date().toISOString(),
            mode: args.calibrate ? 'calibrate' : 'round',
            counts,
            clip: args.clip.split('/').pop(),
            cpus: cgroupCores ?? cpus().length,
            cpuMeasure: cgroupCores !== null ? 'container cap (cgroup)' : lastStat !== null ? '/proc/stat' : 'load average',
        },
        thresholds: { layerMaxFps: LAYER_MAX_FPS, healthyFps: LAYER_MAX_FPS.h * HEALTHY_SHARE },
        verdict: bad.length === 0 ? `ok - all ${summaries.length} devices` : `${bad.length} of ${summaries.length} devices with problems`,
        devices: summaries,
        timeline,
        calibration,
        errors: Object.fromEntries(devices.map((device) => [device.label, device.errors.slice(0, 50)])),
    };

    writeFileSync(join(outDir, 'report.json'), `${JSON.stringify(report, null, 2)}\n`);
    writeFileSync(join(outDir, 'report.html'), htmlReport(report));
    await closeAll();

    if (windowWatch !== null) {
        clearInterval(windowWatch);
    }
    log(`${report.verdict}${calibration?.result ? ` - ${calibration.result}` : ''}`);
    log(`report: out/${args.name}/report.html`);
}
