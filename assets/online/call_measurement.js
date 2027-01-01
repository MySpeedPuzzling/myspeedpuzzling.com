/**
 * The measuring page of the puzzlers' call: what a filming phone still manages while it also receives pictures of others.
 * Pure (no DOM, no WebRTC): the plan of steps, the counting and the result as text. Run under node by
 * tests/online-call-measurement-harness.mjs.
 *
 * - measurementPlan(): the steps of a run; at(ms) says which step a moment belongs to and whether it is judged (the first
 *   seconds of a step are not: pictures come and go, the bandwidth estimate settles).
 * - MeasurementLog: everything seen, summed per step. It is plain JSON all the time (toJSON() / fromJSON()), so the page
 *   can save it every few seconds and a reload goes on with it - and is counted.
 * - resultRows() / resultText(): plain results. What a browser does not tell is null and said as "not told", never 0.
 */

export const RING_EVERY_MS = 100;
export const RING_LATE_MS = 300;
export const TIMELAPSE_EVERY_MS = 3000;
export const TIMELAPSE_LATE_MS = 500;
export const LAG_LONG_MS = 500;
// Kept of each kind of moment, so that one that comes all the time does not fill the result
export const MOMENTS_AT_MOST = 60;
const HISTOGRAM_BUCKET_MS = 10;
const HISTOGRAM_BUCKETS = 200;

/** What no browser tells: typed or chosen on the page, kept with the log under these names (MeasurementLog.tell()) */
export const TYPED = {
    phone: 'Phone (typed)',
    batteryBefore: 'Battery at the start (typed)',
    batteryAfter: 'Battery at the end (typed)',
    warmth: 'Warmth of the phone (chosen)',
};

const VIEW = { small: 0, big: false, keep: false, ownRules: false, watchVoice: false, maxFps: null, smallLayerOnly: false, onlyIn: null };

export const STEPS = {
    none: { ...VIEW, label: 'No pictures received' },
    small1: { ...VIEW, label: '1 small', small: 1 },
    small4: { ...VIEW, label: '4 small', small: 4 },
    small9: { ...VIEW, label: '9 small', small: 9 },
    big4: { ...VIEW, label: '1 big + 4 small', small: 4, big: true },
    none_again: { ...VIEW, label: 'No pictures again (is the phone slower when warm?)' },
    big4_fps15: { ...VIEW, label: '1 big + 4 small, sending 15 a second', small: 4, big: true, maxFps: 15 },
    big4_fps10: { ...VIEW, label: '1 big + 4 small, sending 10 a second', small: 4, big: true, maxFps: 10 },
    big4_small_layer: { ...VIEW, label: '1 big + 4 small, sending the small size only', small: 4, big: true, smallLayerOnly: true },
    big4_keep: { ...VIEW, label: '1 big + 4 small, the big one asked for with "keep"', small: 4, big: true, keep: true, onlyIn: 'sizes' },
    big1: { ...VIEW, label: '1 big alone', big: true, onlyIn: 'sizes' },
    big4_rules: { ...VIEW, label: '1 big + 4 small with "keep", our own rules step down', small: 4, big: true, keep: true, ownRules: true, watchVoice: true, onlyIn: 'rules' },
    big4_thin: { ...VIEW, label: '1 big + 4 small as today, on a thin line', small: 4, big: true, watchVoice: true, onlyIn: 'thin' },
    big4_two: { ...VIEW, label: '1 big + 4 small, the phone sends two sizes', small: 4, big: true, onlyIn: 'two' },
    big4_three: { ...VIEW, label: '1 big + 4 small, the phone sends three sizes', small: 4, big: true, onlyIn: 'three' },
};
const EVERY_STEP = Object.keys(STEPS).filter((key) => STEPS[key].onlyIn === null);

const MODES = {
    // 9 steps of 160 s = 24 minutes
    short: { settleMs: 20000, steps: EVERY_STEP.map((key) => [key, 160000]) },
    long: { settleMs: 20000, steps: [['none', 180000], ['big4', 3240000], ['none_again', 180000]] },
    quick: { settleMs: 6000, steps: EVERY_STEP.map((key) => [key, 20000]) },
    // Why the big picture comes small half of the time: our request, or the line
    sizes: { settleMs: 20000, steps: ['big4', 'big4_keep', 'big1'].map((key) => [key, 180000]) },
    // How long until our own rules step down (call_plan.js), and what is seen until then: for a line made thin by hand
    rules: { settleMs: 20000, steps: [['big4_rules', 180000]] },
    // The same line, and the video service steps down by itself as on every page today
    thin: { settleMs: 20000, steps: [['big4_thin', 180000]] },
    // What a third, middle size costs the phone: one run after the other, the sizes are said when it joins
    two: { settleMs: 20000, steps: [['big4_two', 240000]] },
    three: { settleMs: 20000, steps: [['big4_three', 240000]] },
};

export const hasMiddleSize = (mode) => mode === 'three';

export function measurementPlan(mode = 'short', { stepMs = null, settleMs = null } = {}) {
    const chosen = MODES[mode] ?? MODES.short;
    let from = 0;

    const steps = chosen.steps.map(([key, ms]) => {
        const lasts = stepMs ?? ms;
        const step = { key, ...STEPS[key], fromMs: from, untilMs: from + lasts };
        from += lasts;

        return step;
    });

    return {
        mode: MODES[mode] ? mode : 'short',
        settleMs: settleMs ?? chosen.settleMs,
        steps,
        totalMs: from,
    };
}

/**
 * @returns {{step: object, index: number, judged: boolean, leftMs: number}|null} null = the run is over
 */
export function stepAt(plan, elapsedMs) {
    const index = plan.steps.findIndex((step) => elapsedMs < step.untilMs);

    if (index === -1) {
        return null;
    }

    const step = plan.steps[index];

    return { step, index, judged: elapsedMs - step.fromMs >= plan.settleMs, leftMs: step.untilMs - elapsedMs };
}

function emptyGaps() {
    return { count: 0, sumMs: 0, maxMs: 0, late: 0, buckets: {} };
}

function addGap(gaps, ms, late) {
    const bucket = Math.min(HISTOGRAM_BUCKETS, Math.floor(ms / HISTOGRAM_BUCKET_MS));
    gaps.count += 1;
    gaps.sumMs += ms;
    gaps.maxMs = Math.max(gaps.maxMs, ms);
    gaps.late += late ? 1 : 0;
    gaps.buckets[bucket] = (gaps.buckets[bucket] ?? 0) + 1;
}

// A reading of the other side: {fps, size}, null = it told none
function addTold(told, reading) {
    if (typeof reading?.fps !== 'number') {
        return;
    }

    const size = reading.size ?? 'size not told';
    told.count += 1;
    told.fpsSum += reading.fps;
    told.fpsMin = Math.min(told.fpsMin ?? reading.fps, reading.fps);
    told.sizes[size] = (told.sizes[size] ?? 0) + 1;
}

function toldText(told) {
    if (told.count === 0) {
        return 'not told';
    }

    const sizes = Object.entries(told.sizes).map(([size, count]) => `${size} ${Math.round((count / told.count) * 100)} %`).join(', ');

    return `${number(told.fpsSum / told.count)} a second, at least ${number(told.fpsMin)}; ${sizes}`;
}

/**
 * The gap 95 of 100 stay within (upper edge of its 10 ms bucket; from 2 s on the longest gap).
 */
export function gapWithin95(gaps) {
    let left = Math.ceil(gaps.count * 0.95);

    for (let bucket = 0; bucket <= HISTOGRAM_BUCKETS; bucket += 1) {
        left -= gaps.buckets[bucket] ?? 0;

        if (gaps.count > 0 && left <= 0) {
            return bucket === HISTOGRAM_BUCKETS ? gaps.maxMs : (bucket + 1) * HISTOGRAM_BUCKET_MS;
        }
    }

    return null;
}

function emptyStep(key) {
    return {
        key,
        judgedMs: 0,
        // Summed differences of WebRTC's counters, by name; a name that never came stays missing = not told
        counters: {},
        // Seconds during which a counter group was watched, by name (`receiverMs` counts every received picture's own time)
        spans: {},
        // The time a value was seen, by "name=value": sizes, limits, encoders
        seen: {},
        ring: emptyGaps(),
        timelapse: emptyGaps(),
        timelapseMissed: 0,
        pictures: {},
        lagMaxMs: 0,
        lagLong: 0,
        rttSumMs: 0,
        rttCount: 0,
        voiceSamples: 0,
        voiceHeard: 0,
        detector: null,
        // How the host's side gets this phone's camera, as the pictures' computer tells it
        judge: { count: 0, fpsSum: 0, fpsMin: null, sizes: {} },
        // What the pictures' computer really sent of the big picture: a big one it did not send is not the phone's fault
        source: { count: 0, fpsSum: 0, fpsMin: null, sizes: {} },
        batteryFrom: null,
        batteryTo: null,
        batteryCharging: null,
    };
}

export class MeasurementLog {
    constructor({ runId, plan, startedAtMs, saved = null }) {
        this.data = saved ?? {
            runId,
            mode: plan.mode,
            startedAtMs,
            boots: 1,
            steps: Object.fromEntries(plan.steps.map((step) => [step.key, emptyStep(step.key)])),
            events: {},
            environment: {},
            moments: [],
        };
        // Saved by a page before moments were kept
        this.data.moments ??= [];
        this.plan = plan;
        // Not saved on purpose: after a reload every counter starts anew and the gap over it is no picture's lateness
        this.lastCounters = new Map();
        this.lastSampleAt = null;
        this.lastRingAt = null;
        this.lastTimelapseAt = null;
    }

    static fromJSON(saved, plan) {
        return new MeasurementLog({ plan, saved: { ...saved, boots: saved.boots + 1 } });
    }

    toJSON() {
        return this.data;
    }

    current(atMs) {
        const now = stepAt(this.plan, atMs - this.data.startedAtMs);

        return now === null || !now.judged ? null : this.data.steps[now.step.key];
    }

    /**
     * One reading of the connection (call_measurement_peers.js): `groups` = one entry per outgoing layer, received picture,
     * transport ... with its WebRTC counters. The first reading of an id only starts it. A counter that went down belongs
     * to a new connection: it starts again.
     */
    sample(atMs, { groups = [], lagMs = null, rttMs = null, voiceHeard = null, detector = null, judge = null, source = null, battery = null } = {}) {
        const step = this.current(atMs);
        const sinceLast = this.lastSampleAt === null ? null : atMs - this.lastSampleAt;
        this.lastSampleAt = atMs;
        const now = new Map();
        const spans = new Map();

        for (const group of groups) {
            const before = this.lastCounters.get(group.id);
            now.set(group.id, { atMs, counters: group.counters });

            if (before === undefined) {
                continue;
            }

            this.#froze(atMs, group, before);

            if (step === null) {
                continue;
            }

            const spanMs = atMs - before.atMs;
            // `packetsLost` may go down by itself: a packet that came late after all
            const restarted = Object.entries(group.counters).some(([name, value]) => name !== 'packetsLost' && value < (before.counters[name] ?? 0));

            if (restarted) {
                continue;
            }

            // One span per kind of group: two layers of one camera are watched during the same seconds
            spans.set(group.kind, Math.max(spans.get(group.kind) ?? 0, spanMs));

            if (group.each) {
                step.spans[`${group.kind}Each`] = (step.spans[`${group.kind}Each`] ?? 0) + spanMs;
            }

            for (const [name, value] of Object.entries(group.counters)) {
                const key = `${group.kind}.${name}`;
                step.counters[key] = (step.counters[key] ?? 0) + value - (before.counters[name] ?? value);
            }

            for (const [name, value] of Object.entries(group.values ?? {})) {
                if (value !== null && value !== undefined && value !== '') {
                    const key = `${group.kind}.${name}=${value}`;
                    step.seen[key] = (step.seen[key] ?? 0) + spanMs;
                }
            }
        }

        this.lastCounters = now;

        if (step === null) {
            return;
        }

        step.judgedMs += sinceLast ?? 0;

        for (const [kind, ms] of spans) {
            step.spans[kind] = (step.spans[kind] ?? 0) + ms;
        }

        if (lagMs !== null) {
            step.lagMaxMs = Math.max(step.lagMaxMs, lagMs);
            step.lagLong += lagMs >= LAG_LONG_MS ? 1 : 0;
        }

        if (rttMs !== null) {
            step.rttSumMs += rttMs;
            step.rttCount += 1;
        }

        if (voiceHeard !== null) {
            step.voiceSamples += 1;
            step.voiceHeard += voiceHeard ? 1 : 0;
        }

        if (detector !== null) {
            step.detector = detector;
        }

        addTold(step.judge, judge);
        addTold(step.source, source);

        if (battery !== null) {
            step.batteryFrom ??= battery.level;
            step.batteryTo = battery.level;
            step.batteryCharging = battery.charging;
        }
    }

    /**
     * A picture of the ten a second kept around a finish.
     */
    ring(atMs, bytes = 0) {
        this.#gap('ring', atMs, RING_LATE_MS);
        this.lastRingAt = atMs;
        this.#picture(atMs, 'ring', bytes, null);
    }

    timelapse(atMs, { bytes = 0, size = null } = {}) {
        const step = this.current(atMs);

        if (this.lastTimelapseAt !== null && atMs - this.lastTimelapseAt > TIMELAPSE_EVERY_MS + TIMELAPSE_LATE_MS) {
            this.moment(atMs, 'a late time-lapse picture', `a late time-lapse picture, ${Math.round(atMs - this.lastTimelapseAt)} ms`);
        }

        if (step !== null && this.lastTimelapseAt !== null) {
            const gap = atMs - this.lastTimelapseAt;
            addGap(step.timelapse, gap, gap > TIMELAPSE_EVERY_MS + TIMELAPSE_LATE_MS);
            step.timelapseMissed += Math.max(0, Math.round(gap / TIMELAPSE_EVERY_MS) - 1);
        }

        this.lastTimelapseAt = atMs;
        this.#picture(atMs, 'timelapse', bytes, size);
    }

    /**
     * A regular proof picture or a full one ("photo", "still").
     */
    picture(atMs, kind, { bytes = 0, size = null } = {}) {
        this.#picture(atMs, kind, bytes, size);
    }

    /**
     * The voice's lost packets of one second, of 100; null = no voice came
     */
    voiceSecond(atMs, lostShare) {
        this.data.voiceLost ??= {};
        this.data.voiceLost[Math.round((atMs - this.data.startedAtMs) / 1000)] = lostShare === null ? null : Math.round(lostShare);
    }

    /**
     * When something happened, in seconds since the start - what the sums of a step cannot say
     */
    moment(atMs, kind, what = kind) {
        const kept = this.data.moments;
        const before = kept.filter((moment) => moment.kind === kind).length;

        if (before < MOMENTS_AT_MOST) {
            kept.push({ s: Math.round((atMs - this.data.startedAtMs) / 1000), kind, what: before === MOMENTS_AT_MOST - 1 ? `${what} (later ones are not kept)` : what });
        }
    }

    /**
     * Something that happened to the whole run: a hidden page, a lost camera, a new connection ...
     */
    event(name, ms = 0, atMs = Date.now()) {
        this.moment(atMs, name, ms > 0 ? `${name}, ${Math.round(ms / 100) / 10} s` : name);
        const event = this.data.events[name] ?? { count: 0, ms: 0 };
        this.data.events[name] = { count: event.count + 1, ms: event.ms + ms };

        if (name === 'hidden') {
            // A hidden page takes no pictures: told as such, not as lateness
            this.lastRingAt = null;
            this.lastTimelapseAt = null;
        }
    }

    tell(name, value) {
        this.data.environment[name] = value;
    }

    // A freeze is told once the picture moves again, within the seconds since the reading before
    #froze(atMs, { counters, values = {} }, before) {
        const times = counters.freezeCount - before.counters.freezeCount;

        if (times > 0) {
            const lasted = counters.totalFreezesDuration - before.counters.totalFreezesDuration;
            const size = values.size ?? 'size not told';
            this.moment(atMs, `a received picture froze (${size})`, `a received picture froze (${size}) ${times} times${Number.isFinite(lasted) ? `, ${lasted.toFixed(1)} s together` : ''}`);
        }
    }

    #gap(kind, atMs, lateFrom) {
        const step = this.current(atMs);

        if (this.lastRingAt !== null && atMs - this.lastRingAt > lateFrom) {
            this.moment(atMs, 'a gap in the pictures around a finish', `a gap in the pictures around a finish, ${Math.round(atMs - this.lastRingAt)} ms`);
        }

        if (step !== null && this.lastRingAt !== null) {
            const gap = atMs - this.lastRingAt;
            addGap(step[kind], gap, gap > lateFrom);
        }
    }

    #picture(atMs, kind, bytes, size) {
        const step = this.current(atMs);

        if (step === null) {
            return;
        }

        const seen = step.pictures[kind] ?? { count: 0, bytes: 0, sizes: {} };
        seen.count += 1;
        seen.bytes += bytes;

        if (size !== null) {
            seen.sizes[size] = (seen.sizes[size] ?? 0) + 1;
        }

        step.pictures[kind] = seen;
    }
}

function perSecond(step, counter, span) {
    const count = step.counters[counter];
    const ms = step.spans[span];

    return count === undefined || !ms ? null : count / (ms / 1000);
}

/** How long the phone worked on its own camera, all sizes together, of every second */
function encodeMs(step) {
    return perSecond(step, 'camera.encodeMs', 'camera');
}

function share(part, whole) {
    return part === undefined || whole === undefined || part + whole === 0 ? null : (part / (part + whole)) * 100;
}

/**
 * How long each value of `name` was seen, in shares of 100, the longest first.
 */
export function sharesOf(step, name) {
    const found = Object.entries(step.seen).filter(([key]) => key.startsWith(`${name}=`));
    const total = found.reduce((sum, [, ms]) => sum + ms, 0);

    return found
        .map(([key, ms]) => ({ value: key.slice(name.length + 1), share: Math.round((ms / total) * 100) }))
        .sort((a, b) => b.share - a.share);
}

function limitedShare(step) {
    const shares = sharesOf(step, 'camera.limit');

    return shares.length === 0 ? null : shares.filter(({ value }) => value !== 'none').reduce((sum, { share: part }) => sum + part, 0);
}

/**
 * How much of the time the big picture really was a big one: the video service sends the small size instead when it thinks
 * that the line is thin. Null = no big picture in this step, or no size told.
 */
function reallyBigShare(step) {
    const sizes = Object.entries(step.seen).filter(([key]) => key.startsWith('received.size='));

    if (!STEPS[step.key].big || sizes.length === 0 || !step.spans.received) {
        return null;
    }

    const bigMs = sizes.filter(([key]) => Math.min(...key.slice('received.size='.length).split('x').map(Number)) > 180).reduce((sum, [, ms]) => sum + ms, 0);

    return Math.min(100, (bigMs / step.spans.received) * 100);
}

/**
 * @returns {Array<object>} one row of numbers per judged step; null = this browser does not tell it
 */
export function resultRows(data, plan) {
    return plan.steps.map((planned) => data.steps[planned.key]).filter((step) => step.judgedMs > 0).map((step) => {
        const bytesPerMinute = (name) => {
            const rate = perSecond(step, `transport.${name}`, 'transport');

            return rate === null ? null : (rate * 60) / 1e6;
        };

        return {
            key: step.key,
            label: STEPS[step.key].label,
            judgedSeconds: Math.round(step.judgedMs / 1000),
            cameraFps: perSecond(step, 'source.frames', 'source'),
            sentLargeFps: perSecond(step, 'camera.framesLarge', 'camera'),
            sentMiddleFps: perSecond(step, 'camera.framesMiddle', 'camera'),
            encodeMs: encodeMs(step),
            sentSmallFps: perSecond(step, 'camera.framesSmall', 'camera'),
            sentSizes: sharesOf(step, 'camera.size'),
            limitedShare: limitedShare(step),
            limits: sharesOf(step, 'camera.limit'),
            encoders: sharesOf(step, 'camera.encoder'),
            receivedFps: perSecond(step, 'received.framesDecoded', 'receivedEach'),
            droppedShare: share(step.counters['received.framesDropped'], step.counters['received.framesDecoded']),
            freezes: step.counters['received.freezeCount'] ?? null,
            lostShare: share(step.counters['received.packetsLost'], step.counters['received.packetsReceived']),
            decoders: sharesOf(step, 'received.decoder'),
            ringPerSecond: step.ring.count === 0 ? null : 1000 / (step.ring.sumMs / step.ring.count),
            ringWithin95Ms: gapWithin95(step.ring),
            ringMaxMs: step.ring.count === 0 ? null : step.ring.maxMs,
            ringLate: step.ring.late,
            timelapseMaxMs: step.timelapse.count === 0 ? null : step.timelapse.maxMs,
            timelapseLate: step.timelapse.late,
            timelapseMissed: step.timelapseMissed,
            pictures: Object.fromEntries(Object.entries(step.pictures).map(([kind, seen]) => [kind, {
                count: seen.count,
                averageKb: seen.count === 0 ? null : seen.bytes / seen.count / 1000,
                sizes: seen.sizes,
            }])),
            upMbPerMinute: bytesPerMinute('bytesSent'),
            downMbPerMinute: bytesPerMinute('bytesReceived'),
            rttMs: step.rttCount === 0 ? null : step.rttSumMs / step.rttCount,
            lagMaxMs: step.lagMaxMs,
            lagLong: step.lagLong,
            voiceHeardShare: step.voiceSamples === 0 ? null : (step.voiceHeard / step.voiceSamples) * 100,
            detector: step.detector,
            judge: step.judge,
            source: step.source,
            receivedSizes: sharesOf(step, 'received.size'),
            reallyBigShare: reallyBigShare(step),
            batteryPerHour: step.batteryFrom === null || step.batteryCharging === true
                ? null
                : ((step.batteryFrom - step.batteryTo) * 100 * 3600000) / step.judgedMs,
        };
    });
}

function number(value, digits = 1, unit = '') {
    return value === null || value === undefined ? 'not told' : `${value.toFixed(digits)}${unit}`;
}

function sharesText(shares) {
    return shares.length === 0 ? 'not told' : shares.map(({ value, share: part }) => `${value} ${part} %`).join(', ');
}

const percent = (value) => (Number.isInteger(value) && value >= 0 && value <= 100 ? value : null);
const typedPercent = (value) => (/^\d+$/.test(String(value ?? '').trim()) ? percent(Number(value)) : null);

/**
 * A finished run as our server keeps it (SaveCallMeasurementResultController): null = neither told by the browser nor typed
 *
 * @param {object} data  MeasurementLog.toJSON()
 * @param {?number} endedAtMs  the last time the run was saved while it went on; null = it went to its end
 */
export function resultToSave(data, plan, { endedAtMs = null } = {}) {
    const steps = plan.steps.map((planned) => data.steps[planned.key]);
    const told = (level) => (typeof level === 'number' ? percent(Math.round(level * 100)) : null);
    const lastedMs = Math.min(plan.totalMs, (endedAtMs ?? Infinity) - data.startedAtMs);

    return {
        runId: data.runId,
        mode: data.mode,
        codec: data.environment.Codec ?? 'VP8',
        detection: data.environment['Hands-up detection'] !== 'off',
        startedAtMs: data.startedAtMs,
        durationSeconds: Math.max(0, Math.round(lastedMs / 1000)),
        text: resultText(data, plan),
        phoneName: data.environment[TYPED.phone] || null,
        batteryBefore: told(steps.find((step) => typeof step?.batteryFrom === 'number')?.batteryFrom) ?? typedPercent(data.environment[TYPED.batteryBefore]),
        batteryAfter: told(steps.filter((step) => typeof step?.batteryTo === 'number').pop()?.batteryTo) ?? typedPercent(data.environment[TYPED.batteryAfter]),
        warmth: data.environment[TYPED.warmth] || null,
    };
}

export function resultText(data, plan) {
    const lines = [
        `Call measurement ${data.runId}, ${data.mode} run, started ${new Date(data.startedAtMs).toISOString()}`,
        ...Object.entries(data.environment).map(([name, value]) => `${name}: ${value === null || value === '' ? 'not told' : value}`),
        `Page loaded ${data.boots} times (1 = never reloaded)`,
        ...Object.entries(data.events).map(([name, { count, ms }]) => `${name}: ${count} times${ms > 0 ? `, ${Math.round(ms / 1000)} s together` : ''}`),
    ];

    for (const row of resultRows(data, plan)) {
        const pictures = Object.entries(row.pictures).map(([kind, seen]) => {
            const sizes = Object.keys(seen.sizes).join(' / ');

            return `${kind} ${seen.count} x ${number(seen.averageKb, 0, ' kB')}${sizes === '' ? '' : ` (${sizes})`}`;
        });

        const big = STEPS[row.key].big ? [`The big picture really was big ${number(row.reallyBigShare, 0, ' % of the time')}, else it came in the small size`] : [];

        lines.push(
            '',
            `== ${row.label} (${row.judgedSeconds} s judged)`,
            `Camera ${number(row.cameraFps)} a second; sent large ${number(row.sentLargeFps)}${row.sentMiddleFps === null ? '' : `, middle ${number(row.sentMiddleFps)}`}, small ${number(row.sentSmallFps)}; sizes: ${sharesText(row.sentSizes)}`,
            `Lowered by the browser: ${number(row.limitedShare, 0, ' % of the time')} (${sharesText(row.limits)}); made by: ${sharesText(row.encoders)}; making all sizes took ${number(row.encodeMs, 0, ' ms of every second')}`,
            `What a host sees of this phone: ${toldText(row.judge)}`,
            `The computer sent the big picture: ${toldText(row.source)}`,
            `Received per picture ${number(row.receivedFps)} a second; dropped ${number(row.droppedShare, 1, ' %')}; freezes ${number(row.freezes, 0)}; sizes: ${sharesText(row.receivedSizes)}; packets lost ${number(row.lostShare, 2, ' %')}; opened by: ${sharesText(row.decoders)}`,
            ...big,
            `Pictures around a finish: ${number(row.ringPerSecond)} a second; 95 of 100 gaps within ${number(row.ringWithin95Ms, 0, ' ms')}; longest ${number(row.ringMaxMs, 0, ' ms')}; over ${RING_LATE_MS} ms: ${row.ringLate}`,
            `Time-lapse: longest gap ${number(row.timelapseMaxMs, 0, ' ms')}; late ${row.timelapseLate}; missed ${row.timelapseMissed}`,
            `Pictures taken: ${pictures.length === 0 ? 'none' : pictures.join('; ')}`,
            `Data a minute: up ${number(row.upMbPerMinute, 1, ' MB')}, down ${number(row.downMbPerMinute, 1, ' MB')}; answer time ${number(row.rttMs, 0, ' ms')}`,
            `Page stood still at most ${number(row.lagMaxMs, 0, ' ms')}; over ${LAG_LONG_MS} ms: ${row.lagLong}; voice recognised ${number(row.voiceHeardShare, 0, ' % of the time')}`,
            `Hands-up detection: ${row.detector === null ? 'off' : JSON.stringify(row.detector)}; battery ${number(row.batteryPerHour, 0, ' % an hour')}`,
        );
    }

    if (data.voiceLost) {
        const last = Math.max(...Object.keys(data.voiceLost).map(Number));
        const seconds = Array.from({ length: last + 1 }, (_, s) => data.voiceLost[s] ?? '-');

        lines.push('', '== The voice: packets lost of 100, second by second from 0 (- = not read, or no voice)', seconds.join(' '));
    }

    if (data.moments?.length > 0) {
        lines.push(
            '',
            '== When it happened (seconds since the start; freezes are read every 5 s: at most that much earlier)',
            ...data.moments.map(({ s, what }) => `${s} s: ${what}`),
        );
    }

    return lines.join('\n');
}
