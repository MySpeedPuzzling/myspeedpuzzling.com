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
 * - spectators: the event day's "Watch the stage" page (a hidden viewer of the day's public stage meeting, never the hall -
 *   only while the event's "Allow spectators" is on: else the page answers 404, which fails the spectator);
 * - stage hosts (--stage): signed in like a host (STAGE_HOST_EMAIL / STAGE_HOST_PASSWORD, else HOST_*), the event day's
 *   Stage page (the normal kind: no scenes, no Go live - joining is going on air): "Join the stage" (fake camera = the
 *   clip, fake microphone = --stage-audio - an input; the browser's output stays muted), then on air = listed on the
 *   stage + "Hosts on air" + its own camera in the preview - its camera and voice go to every page of the day
 *   (venue-parts.md §3 "As built: A - Stage");
 * - lounge viewers (--lounge): a personal link on a computer-sized window (16 tiles a page), joins as a camera, taps
 *   Finished --lounge-after seconds after the start and opens the lounge's Puzzle wall (--lounge-tab wall: the round's
 *   cameras still solving; Everyone = the lounge's cameras) - every tile's painted frames and height are read.
 *
 * Every page's RTCPeerConnections are read with getStats() every 5 s (stats.mjs): outgoing fps per layer, frame
 * height, qualityLimitationReason, received fps, loss, connection state; join time; console errors, the video
 * keys' errors and RealtimeKit's 1206 (meeting full) wherever it shows. out/<name>/report.json + report.html.
 *
 * Every voice's packets are read once a second while one is heard (voice.mjs, --voice-every 1000, 0 = never): holes over
 * 0.5 s per page and minute, the longest, and whether they come on all pages at the same moment.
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
 * pressed, or after every browser is open), --stage N, --stage-audio input/tone.wav, --lounge N, --lounge-after 60,
 * --lounge-tab wall|everyone|speaker, --lounge-min-tiles 1 (Run B: 16), --shots (a picture of a page whose step did not
 * work, local and sandbox; locally also of every page at the end; refused on production - without it no screenshots).
 * Exit code 3: the run was cut at 07:00 Prague time.
 * Production: ALLOW_PRODUCTION=yes and the 05:00-07:00 Prague window for the whole run (lib/target.js).
 */

import { readFileSync, existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { cpus, loadavg } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { chromium } from 'playwright-core';
import { originOf, redactTokens, resolveTarget } from '../lib/target.js';
import { htmlReport } from './report.mjs';
import { calibrationStop, codes1206Of, COLLECT, cpuBusyBetween, kind1206, runVerdict, LAYER_MAX_FPS, HEALTHY_SHARE, layerOf, PEER_HOOK, quantile, summarise, TILE_HEALTHY_FPS, TILE_MIN_HEIGHT } from './stats.mjs';
import { voiceReport, VOICE_WATCH } from './voice.mjs';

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
        stage: { type: 'string', default: '0' },
        lounge: { type: 'string', default: '0' },
        'lounge-after': { type: 'string', default: '60' },
        'lounge-tab': { type: 'string', default: 'wall' },
        // The tiles a lounge viewer must show at once (Run B: 16, a full page)
        'lounge-min-tiles': { type: 'string', default: '1' },
        'stage-audio': { type: 'string', default: join(DIR, 'input', 'tone.wav') },
        // A picture of every page at the end (out/<name>/end-*.png) - the local stack only (made-up data, no links)
        shots: { type: 'boolean', default: false },
        'start-in': { type: 'string', default: '-1' },
        duration: { type: 'string' },
        clip: { type: 'string', default: join(DIR, 'input', 'clip.y4m') },
        audio: { type: 'string', default: join(DIR, 'input', 'silence.wav') },
        'launch-gap': { type: 'string', default: '2000' },
        // How often a page reads the packets of the voices it hears (voice.mjs), 0 = never
        'voice-every': { type: 'string', default: '1000' },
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
const counts = { cameras: whole('cameras'), seconds: whole('seconds'), hosts: whole('hosts'), spectators: whole('spectators'), stage: whole('stage'), lounge: whole('lounge') };
const browsersAsked = Object.values(counts).reduce((a, b) => a + b, 0);
const loungeAfterMs = whole('lounge-after') * 1000;
const loungeMinTiles = whole('lounge-min-tiles', 1);
const stageLogin = { email: process.env.STAGE_HOST_EMAIL || process.env.HOST_EMAIL, password: process.env.STAGE_HOST_PASSWORD || process.env.HOST_PASSWORD };
const offset = whole('offset');
const maxBrowsers = whole('max-browsers', 1);
const launchGapMs = whole('launch-gap');
const voiceEveryMs = whole('voice-every');
const startIn = Number(args['start-in']);
const roundEndsMs = Date.parse(roster.startsAt) + (roster.minutes ?? 15) * 60000;
const durationMs = args.duration ? Number(args.duration) * 1000 : Math.min(30 * 60000, Math.max(5 * 60000, roundEndsMs + 60000 - Date.now()));

let site;

try {
    // --duration counts from the moment every browser is open: the launch (≤ ~5 s a browser) comes on top
    const launchEstimateMs = browsersAsked * (Number(args['launch-gap']) + 5000);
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

if (args.shots && site.target === 'production') {
    fail('--shots is refused on production: a host\'s page shows the account');
}

// Every personal link must point at the target's own server - scheme, host and port (a roster edited by hand could
// send browsers elsewhere)
const siteOrigin = originOf(site.baseUrl);

for (const link of roster.links ?? []) {
    let linkOrigin;

    try {
        linkOrigin = originOf(link.url);
    } catch (e) {
        fail(`a roster link is not an http(s) address of ${siteOrigin} (${e.message.replace(/:.*$/, '')}) - refusing the whole roster`);
    }

    if (linkOrigin !== siteOrigin) {
        fail(`a roster link points at ${linkOrigin}, expected ${siteOrigin} (the target's) - refusing the whole roster`);
    }
}

const windowOver = () => site.windowEndMs !== null && Date.now() >= site.windowEndMs;

if (counts.seconds > counts.cameras) {
    fail('--seconds pairs with cameras: at most --cameras of them');
}

if (!args.calibrate && browsersAsked > maxBrowsers) {
    fail(`${browsersAsked} browsers > --max-browsers ${maxBrowsers}`);
}

// Links: the cameras from --offset, the lounge viewers right after them
if (offset + counts.cameras + counts.lounge > roster.links.length) {
    fail(`the roster has ${roster.links.length} links - not enough for --offset ${offset} + ${counts.cameras} cameras + ${counts.lounge} lounge viewers`);
}

if (args.calibrate && (counts.stage > 0 || counts.lounge > 0)) {
    fail('--calibrate grows cameras only - stage hosts and lounge viewers are for a round');
}

if (!['wall', 'everyone', 'speaker'].includes(args['lounge-tab'])) {
    fail('--lounge-tab is wall, everyone or speaker');
}

if (counts.lounge > 0 && Number(args['start-in']) < 0) {
    fail('lounge viewers tap Finished after the start: --start-in (and --hosts 1) is needed');
}

if (counts.hosts > 0 && (!process.env.HOST_EMAIL || !process.env.HOST_PASSWORD)) {
    fail('hosts need HOST_EMAIL and HOST_PASSWORD (the test event\'s maintainer account) in the environment');
}

if (counts.stage > 0 && (!stageLogin.email || !stageLogin.password)) {
    fail('stage hosts need STAGE_HOST_EMAIL / STAGE_HOST_PASSWORD (or HOST_EMAIL / HOST_PASSWORD) in the environment');
}

for (const file of [args.clip, args.audio, ...(counts.stage > 0 ? [args['stage-audio']] : [])]) {
    if (!existsSync(file)) {
        fail(`no ${file} - run make-clip.sh first`);
    }
}

// The clip's frame rate (its y4m header "F24:1"): what a camera fed by it can give at most
const clipFps = (() => {
    try {
        const head = readFileSync(args.clip, { encoding: 'latin1' }).slice(0, 200);
        const match = /\bF(\d+):(\d+)/.exec(head.split('\n')[0]);

        return match ? Number(match[1]) / Number(match[2]) : null;
    } catch (e) {
        return null;
    }
})();

const outDir = join(DIR, 'out', args.name);
mkdirSync(outDir, { recursive: true });

// The stage host's microphone is a tone (proof that sound goes out); everybody else's is silence. The browser's own
// output is muted for all (ALWAYS_ARGS)
const launchArgsFor = (role) => [
    ...ALWAYS_ARGS,
    `--use-file-for-fake-video-capture=${resolve(args.clip)}`,
    `--use-file-for-fake-audio-capture=${resolve(role === 'stage' ? args['stage-audio'] : args.audio)}`,
    // The local stack is plain http on the Docker network: camera and microphone need a secure origin
    ...(site.target === 'local' && site.baseUrl.startsWith('http://') ? [`--unsafely-treat-insecure-origin-as-secure=${site.baseUrl}`] : []),
];

const devices = [];
// Browsers launched but not yet devices (their context and page still opening)
const starting = new Set();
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
    if (stopping) {
        throw new Error('the run is stopping');
    }

    const browser = await chromium.launch({ headless: true, channel: 'chromium', args: launchArgsFor(role) });

    // Stopped while this one started (closeAll did not know it yet); until it is a device, closeAll finds it here
    if (stopping) {
        await browser.close().catch(() => {});
        throw new Error('the run is stopping');
    }

    starting.add(browser);

    // Computers: hosts, the stage, spectators and lounge viewers (the lounge shows 16 tiles a page from 768 px wide -
    // lounge_panel.js PAGE_TILES_WIDE); phones: cameras and second devices
    const computer = ['host', 'stage', 'spectator', 'lounge'].includes(role);
    const context = await browser.newContext({
        viewport: role === 'host' || role === 'stage' ? { width: 1440, height: 900 } : computer ? { width: 1280, height: 800 } : { width: 390, height: 844 },
        isMobile: !computer,
        hasTouch: !computer,
        permissions: ['camera', 'microphone'],
        userAgent: undefined,
    });
    await context.addInitScript(PEER_HOOK);

    if (voiceEveryMs > 0) {
        await context.addInitScript(VOICE_WATCH, { everyMs: voiceEveryMs });
    }

    const page = await context.newPage();
    const device = { role, label, browser, context, page, startedAtMs: Date.now(), samples: [], errors: [], codes: {}, joinedAtMs: null };
    attachListeners(device);
    devices.push(device);
    starting.delete(browser);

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
    // stats.mjs meeting1206(): "1206 + a full meeting's words" is the verdict's 1206. Any other 1206 where errors show
    // (a console error, a page error, a refused key, a text frame of the signalling socket - `inError`) is `1206_other`,
    // which fails the device too ("Failed to join: 1206" could be a full meeting); elsewhere (a console log line) it is
    // `1206_hint`, counted and shown in the report's head, never in the verdict. `noted`: the line is in the errors
    // already, so it is not written twice
    const count1206 = (text, { inError, noted = false }) => {
        const kind = kind1206(text, { inError });

        if (kind === 'full') {
            count('1206');
        } else if (kind !== null) {
            count(`1206_${kind}`);
        }

        if ((kind === 'full' || kind === 'other') && !noted) {
            note(`1206${kind === 'other' ? ' (meaning unknown)' : ''}: ${text}`);
        }
    };

    page.on('console', (message) => {
        const isError = message.type() === 'error';

        if (isError) {
            note(message.text());
        }

        count1206(message.text(), { inError: isError, noted: isError });
    });
    page.on('pageerror', (error) => {
        note(`pageerror: ${error.message}`);
        count1206(error.message, { inError: true, noted: true });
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

                note(`${response.status()} ${url}: ${body.slice(0, 200)}`);
                count1206(body, { inError: true, noted: body.length <= 200 });

                // The stage watch key's "stage full" (409) is the stage meeting's capacity, not a "not yet"
                if (body.includes('stage_full')) {
                    count('stage_full');
                }
            } catch (e) {
                // The page went away
            }
        }
    });
    // The signalling socket: any 1206 in a text frame is at least `1206_other`; a binary frame carrying the bytes
    // "1206" is `ws_1206` (an id or a number could contain them) - not in a device's verdict, but in the report's head
    // and in step 2's "no 1206 of any kind"
    page.on('websocket', (socket) => {
        socket.on('framereceived', ({ payload }) => {
            if (typeof payload === 'string') {
                count1206(payload, { inError: true });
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

// What the page showed when a step did not work: its screen name, and with --shots a picture (out/<name>/; a host's
// page shows the account, so never without the flag, and the flag is refused on production)
async function snapshot(device, why) {
    const screen = await device.page.locator('[data-screen]').first().getAttribute('data-screen').catch(() => null);
    let file = null;

    if (args.shots) {
        file = `${device.label.replace(/\W+/g, '-').toLowerCase()}.png`;
        await device.page.screenshot({ path: join(outDir, file), fullPage: true }).catch(() => {});
    }

    note(device, `${why} (screen ${screen ?? '?'}${file === null ? '' : `, ${file}`})`);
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

async function signIn(page, email, password) {
    await page.goto(`${site.baseUrl}/login`, { waitUntil: 'domcontentloaded' });
    await page.fill('#login-form input[name="email"]', email);
    await page.fill('#login-form input[name="password"]', password);
    await Promise.all([page.waitForURL((url) => !String(url).includes('/login'), { timeout: 30000 }), page.click('#login-form button[type="submit"]')]);
}

async function host(index) {
    const device = await openDevice('host', `Host ${index + 1}`);
    const { page } = device;
    await signIn(page, process.env.HOST_EMAIL, process.env.HOST_PASSWORD);
    await page.goto(`${site.baseUrl}/en/online-rounds/${roster.roundId}/control`, { waitUntil: 'domcontentloaded' });
    device.joinedAtMs = Date.now();
    log(`${device.label} in the control room`);

    return device;
}

const isShown = async (page, selector) => page.locator(selector).first().isVisible().catch(() => false);

/**
 * A host on the event day's Stage (templates/online_stage/page.html.twig, online_stage_controller.js; venue-parts.md §3
 * "As built: A0", "A - Stage"): the Stage of the normal kind has no scenes and no Go live - **joining is going on air**
 * (StageOnAir::forStage()). The host presses "Join the stage" (`start`): camera + microphone start in the day's hall and
 * the page joins the stage by itself. On air = what the page shows for it, all three at once: the host listed on the
 * stage (the bar's Hide button is not `is-off` = `me.onAir`), the badge "Hosts on air" (`liveBadge.is-live` = the
 * state's `live`) and the host's own camera in its preview (`selfVideo` shown = the camera published)
 */
async function stageHost(index) {
    const device = await openDevice('stage', `Stage host ${index + 1}`);
    const { page } = device;
    device.capFps = clipFps;
    await signIn(page, stageLogin.email, stageLogin.password);
    await page.goto(`${site.baseUrl}/en/online-competitions/${roster.competitionId}/stage?round=${roster.roundId}`, { waitUntil: 'domcontentloaded' });

    // "Join the stage" says error_not_connected until the hall's session is there: pressed again until the page shows
    // its call bar (Mute = camera and microphone run)
    const until = Date.now() + 90000;
    let started = false;

    while (!started && Date.now() < until && !stopping && !windowOver()) {
        if (await isShown(page, '[data-online-stage-target="start"]')) {
            await page.locator('[data-online-stage-target="start"]').first().click().catch(() => {});
        }

        await page.waitForTimeout(2000);
        started = await isShown(page, '[data-online-stage-target="mute"]');
    }

    if (!started) {
        await snapshot(device, 'the stage page did not start camera and microphone in 90 s');

        return device;
    }

    device.joinedAtMs = Date.now();

    const listed = '[data-online-stage-target="hide"]:not(.is-off)';
    const onAir = async () => (await isShown(page, listed))
        && (await isShown(page, '[data-online-stage-target="liveBadge"].is-live'))
        && (await isShown(page, '[data-online-stage-target="selfVideo"]'));
    const liveUntil = Date.now() + 30000;
    let pressedJoin = false;

    while (Date.now() < liveUntil && !stopping) {
        if (await onAir()) {
            device.onAirAtMs = Date.now();
            break;
        }

        // The page's own join after the start did not land (a refused act): the bar's button says "Join the stage" then
        if (!pressedJoin && Date.now() > device.joinedAtMs + 10000 && !(await isShown(page, listed)) && (await isShown(page, '[data-online-stage-target="hide"]'))) {
            pressedJoin = true;
            await page.locator('[data-online-stage-target="hide"]').first().click().catch(() => {});
        }

        await page.waitForTimeout(1000);
    }

    if (device.onAirAtMs === undefined) {
        await snapshot(device, 'the host did not get on air in 30 s (not listed on the stage, no "Hosts on air", or no own camera)');
    } else {
        log(`${device.label} on air (on the stage with camera and microphone)`);
    }

    const error = page.locator('[data-online-stage-target="error"]').first();

    if (await error.isVisible().catch(() => false)) {
        note(device, `stage page says: ${(await error.textContent().catch(() => '')).trim()}`);
    }

    return device;
}

async function loungeViewer(index) {
    const device = await openDevice('lounge', `Lounge ${index + 1}`);
    // Its link comes right after the cameras' (joinAsCamera reads offset + index)
    device.index = counts.cameras + index;
    device.minTiles = loungeMinTiles;
    await joinAsCamera(device);

    return device;
}

/**
 * Into the lounge: Finished on the running screen (its 10-s undo passes by itself - a review round makes no official
 * result), then the chosen view of the cameras. Tiles are judged from here on (device.loungeAtMs)
 */
async function goToLounge(device) {
    const { page } = device;
    const screenOf = () => page.locator('[data-screen]').first().getAttribute('data-screen').catch(() => null);
    const until = Date.now() + 60000;

    while (await screenOf() !== 'running' && Date.now() < until && !stopping) {
        await page.waitForTimeout(1000);
    }

    if (await screenOf() !== 'running') {
        await snapshot(device, 'not on the running screen - no Finished to tap');

        return;
    }

    await page.locator('[data-compete-screen="running"] .compete-finish, .compete-finish:visible').first().click().catch((e) => note(device, `Finished: ${e.message}`));

    // The result window (result_panel.js) comes over the page after Done: its "Go to the lounge" closes it and brings
    // the lounge's card into view; then the chosen view - pressed = aria-pressed true
    const tabUntil = Date.now() + 60000;
    const toLounge = page.locator('.compete-window__to-lounge').first();
    const tab = page.locator(`[data-lounge-tab="${args['lounge-tab']}"]`).first();

    while (Date.now() < tabUntil && !stopping) {
        if (await toLounge.isVisible().catch(() => false)) {
            await toLounge.click().catch(() => {});
            await page.waitForTimeout(1000);
        }

        if (await tab.isVisible().catch(() => false)) {
            await tab.click({ timeout: 3000 }).catch(() => {});

            if (await tab.getAttribute('aria-pressed').catch(() => null) === 'true') {
                device.loungeAtMs = Date.now();
                break;
            }
        }

        await page.waitForTimeout(1000);
    }

    if (device.loungeAtMs === undefined) {
        await snapshot(device, `no lounge "${args['lounge-tab']}" view within 60 s of Finished`);
    } else {
        log(`${device.label} in the lounge (${args['lounge-tab']}, screen ${await screenOf()})`);
    }
}

async function spectator(index) {
    const device = await openDevice('spectator', `Spectator ${index + 1}`);
    const response = await device.page.goto(`${site.baseUrl}/en/online-competitions/${roster.competitionId}/stage/watch`, { waitUntil: 'domcontentloaded' });

    // The closed page ("Allow spectators" off, no live video that day, a draft for a stranger) answers 404 and never asks
    // for a key: counted here, so the verdict says so
    if (response !== null && response.status() === 404) {
        device.codes['404'] = (device.codes['404'] ?? 0) + 1;
        device.errors.push('404 from the stage watch page - "Allow spectators" off or no live video that day?');
        log(`${device.label}: the stage is closed to spectators (404)`);

        return device;
    }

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

// All at once: one after another, 30 browsers would still be closing well after 07:00
async function closeAll() {
    stopping = true;

    const half = [...starting];
    starting.clear();

    await Promise.allSettled([
        ...devices.filter((device) => !device.closed).map((device) => {
            device.closed = true;

            return device.browser.close();
        }),
        ...half.map((browser) => browser.close()),
    ]);
}

process.on('SIGINT', () => {
    log('stopping - closing every browser (they leave their meetings)');
    closeAll().then(() => process.exit(130));
});

// Production: at 07:00 Prague time every browser closes, whatever step the run is in (a join can wait 90 s) - its own
// flag, not `stopping` (launchPaced sets that at the window too, and the browsers must close all the same). If the
// run has not ended WINDOW_GRACE_MS later, the process exits (non-zero; Playwright kills the browsers it started on exit)
const WINDOW_GRACE_MS = 20000;
let stoppedByWindow = false;
let hardExit = null;
const windowWatch = site.windowEndMs === null ? null : setInterval(() => {
    if (windowOver() && !stoppedByWindow) {
        stoppedByWindow = true;
        log('07:00 Prague time - closing every browser');
        closeAll();
        hardExit = setTimeout(() => {
            log(`still running ${WINDOW_GRACE_MS / 1000} s after 07:00 Prague time - exiting without a report`);
            process.exit(3);
        }, WINDOW_GRACE_MS);
    }
}, 1000);

async function runRound() {
    const sampler = setInterval(() => sampleAll().catch((e) => log(`sampling: ${e.message}`)), SAMPLE_EVERY_MS);

    // Watchers first (they see everybody arrive), then the cameras and their second devices, paced
    await launchPaced([...Array(counts.hosts).keys()].map((i) => () => host(i)));
    await launchPaced([...Array(counts.stage).keys()].map((i) => () => stageHost(i)));
    await launchPaced([...Array(counts.spectators).keys()].map((i) => () => spectator(i)));
    const cameras = await launchPaced([...Array(counts.cameras).keys()].map((i) => () => camera(i)));
    const loungeViewers = await launchPaced([...Array(counts.lounge).keys()].map((i) => () => loungeViewer(i)));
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
    // The lounge viewers tap Finished this long after the start was pressed (the round runs 10 s after it) - in the
    // background, the loop goes on sampling and rejoining
    const loungeAt = Date.now() + loungeAfterMs;
    let lounging = loungeViewers.length === 0 ? Promise.resolve() : null;

    while (Date.now() < endAt && !stopping) {
        if (lounging === null && Date.now() >= loungeAt) {
            log(`${loungeViewers.length} lounge viewers tap Finished`);
            lounging = Promise.all(loungeViewers.map((device) => goToLounge(device).catch((e) => note(device, `lounge: ${e.message}`))));
        }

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

    if (lounging !== null && !stopping) {
        await lounging;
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
// The participants' pages (cameras, lounge viewers) that painted the stage card's picture / received sound at least once
function stageReach(summaries) {
    const pages = summaries.filter((summary) => summary.role === 'camera' || summary.role === 'lounge');

    return `picture on ${pages.filter((summary) => summary.received.stageSamples > 0).length} of ${pages.length} pages, sound on ${pages.filter((summary) => summary.received.heardSamples > 0).length} of ${pages.length}`;
}

log(`target ${site.target} (${site.baseUrl}), round ${roster.roundId}, ${args.calibrate ? 'calibration' : `${counts.cameras} cameras + ${counts.seconds} second devices + ${counts.hosts} hosts + ${counts.spectators} spectators + ${counts.stage} stage hosts + ${counts.lounge} lounge viewers`}`);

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
    const voice = voiceEveryMs > 0 ? voiceReport(summaries) : null;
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
            clipFps,
            cpus: cgroupCores ?? cpus().length,
            cpuMeasure: cgroupCores !== null ? 'container cap (cgroup)' : lastStat !== null ? '/proc/stat' : 'load average',
            // With a stage host on air: how many of the participants' pages painted the stage's picture and got sound
            ...(counts.stage > 0 ? { stageReached: stageReach(summaries) } : {}),
            codes1206: codes1206Of(summaries),
        },
        thresholds: { layerMaxFps: LAYER_MAX_FPS, healthyFps: LAYER_MAX_FPS.h * HEALTHY_SHARE, tileMinHeight: TILE_MIN_HEIGHT, tileHealthyFps: TILE_HEALTHY_FPS },
        // Devices, then every 1206 of the run, the ones no device's verdict counts too (log lines, binary frames)
        verdict: `${runVerdict(summaries)}${stoppedByWindow ? '; stopped at 07:00 Prague time' : ''}`,
        // Beside the verdict, never in it: a hole is a finding to read, not a broken device
        voice,
        devices: summaries,
        timeline,
        calibration,
        errors: Object.fromEntries(devices.map((device) => [device.label, device.errors.slice(0, 50)])),
    };

    if (args.shots && site.target === 'local' && !stopping) {
        for (const device of devices.filter((one) => !one.closed)) {
            await device.page.screenshot({ path: join(outDir, `end-${device.label.replace(/\W+/g, '-').toLowerCase()}.png`), fullPage: true }).catch(() => {});
        }
    }

    writeFileSync(join(outDir, 'report.json'), `${JSON.stringify(report, null, 2)}\n`);
    writeFileSync(join(outDir, 'report.html'), htmlReport(report));
    await closeAll();

    if (windowWatch !== null) {
        clearInterval(windowWatch);
    }

    if (hardExit !== null) {
        clearTimeout(hardExit);
    }

    log(`${report.verdict}${calibration?.result ? ` - ${calibration.result}` : ''}`);
    if (voice !== null) {
        log(voice.line);
    }

    log(`report: out/${args.name}/report.html`);

    // A run cut at 07:00 is not a finished run
    if (stoppedByWindow) {
        process.exitCode = 3;
    }
}
