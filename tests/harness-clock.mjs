// A virtual clock for the jsdom harnesses (tests/*-harness.mjs): setTimeout / setInterval / requestAnimationFrame and
// Date.now run on virtual time, so a scenario that waits 11 s for a slow answer takes milliseconds - and the production
// module's own timeouts (LIST_TIMEOUT_MS, MIN_HIDDEN_MS, ...) run untouched, on that time.
//
// Time moves only when the harness says so: `advance(ms)` fires every timer due within `ms`, in time order (ties in the
// order they were set), and lets promise chains run between them - a few real event-loop turns (setImmediate) after
// each timer, so a fetch stub's answer, a Response body and Stimulus' MutationObserver callbacks run before the next one,
// as they would in the milliseconds between two real timers. `runUntil(promise)` lets time pass, timer by timer, until a
// promise the harness awaits has settled (what a real `await` of it does).
//
// `reset()` drops every pending timer: what a scenario left behind (a 60 s abort timer, a Turbo progress bar) never fires
// in the next one. An exception thrown by a timer's callback is kept in `errors` (a real timer's would end the process).

const realSetImmediate = globalThis.setImmediate;
const realDateNow = Date.now;

const FLUSH_TURNS = 3;
const FRAME_MS = 16;

class TimerHandle {
    constructor(clock, id) {
        this.clock = clock;
        this.id = id;
    }

    ref() {
        return this;
    }

    unref() {
        return this;
    }

    hasRef() {
        return true;
    }

    refresh() {
        this.clock.refresh(this.id);

        return this;
    }

    [Symbol.toPrimitive]() {
        return this.id;
    }
}

export function createVirtualClock(start = realDateNow()) {
    let now = start;
    let sequence = 0;
    let nextId = 1;
    const timers = new Map();
    const errors = [];

    const idOf = (handle) => (handle !== null && typeof handle === 'object' ? handle.id : handle);

    const add = (callback, delay, args, repeat) => {
        const id = nextId++;
        const ms = Math.max(0, Number(delay) || 0);
        if (typeof callback === 'function') {
            timers.set(id, { at: now + ms, delay: ms, sequence: ++sequence, callback, args, repeat });
        }

        return new TimerHandle(clock, id);
    };

    const earliest = (limit) => {
        let next = null;
        for (const [id, timer] of timers) {
            if (timer.at <= limit && (next === null || timer.at < next.timer.at || (timer.at === next.timer.at && timer.sequence < next.timer.sequence))) {
                next = { id, timer };
            }
        }

        return next;
    };

    const fire = ({ id, timer }) => {
        now = Math.max(now, timer.at);
        if (timer.repeat) {
            timer.at = now + Math.max(1, timer.delay);
            timer.sequence = ++sequence;
        } else {
            timers.delete(id);
        }
        try {
            timer.callback(...timer.args);
        } catch (error) {
            errors.push(error);
        }
    };

    const flush = async () => {
        for (let turn = 0; turn < FLUSH_TURNS; turn++) {
            await new Promise((resolve) => realSetImmediate(resolve));
        }
    };

    const clock = {
        errors,
        now: () => now,
        pending: () => timers.size,
        setTimeout: (callback, delay = 0, ...args) => add(callback, delay, args, false),
        setInterval: (callback, delay = 0, ...args) => add(callback, delay, args, true),
        clearTimeout: (handle) => {
            timers.delete(idOf(handle));
        },
        requestAnimationFrame: (callback) => idOf(add(() => callback(now), FRAME_MS, [], false)),
        cancelAnimationFrame: (handle) => {
            timers.delete(idOf(handle));
        },
        refresh(id) {
            const timer = timers.get(id);
            if (timer) {
                timer.at = now + timer.delay;
                timer.sequence = ++sequence;
            }
        },
        // Lets `ms` of virtual time pass
        async advance(ms = 0) {
            const target = now + Math.max(0, Number(ms) || 0);
            for (;;) {
                await flush();
                const next = earliest(target);
                if (next !== null) {
                    fire(next);
                    continue;
                }
                if (now < target) {
                    now = target;
                    continue;
                }
                break;
            }
        },
        // Lets time pass until `promise` has settled (at most `capMs`); its value, or its error thrown
        async runUntil(promise, capMs = 60000) {
            let settled = false;
            let failed = false;
            let outcome;
            Promise.resolve(promise).then((value) => {
                settled = true;
                outcome = value;
            }, (error) => {
                settled = true;
                failed = true;
                outcome = error;
            });
            const limit = now + capMs;
            for (;;) {
                await flush();
                if (settled) {
                    break;
                }
                const next = earliest(limit);
                if (next === null) {
                    throw new Error(`harness clock: a promise awaited by the harness never settled (${timers.size} timers pending)`);
                }
                fire(next);
            }
            if (failed) {
                throw outcome;
            }

            return outcome;
        },
        // Drops every pending timer and every kept error (between two scenarios)
        reset() {
            timers.clear();
            errors.length = 0;
        },
    };

    return clock;
}

// Puts the clock in place of the real timers on `globalThis` and on each of `targets` (jsdom windows): setTimeout,
// clearTimeout, setInterval, clearInterval, requestAnimationFrame, cancelAnimationFrame - and Date.now
export function installVirtualClock(clock, targets = []) {
    for (const target of [globalThis, ...targets]) {
        target.setTimeout = clock.setTimeout;
        target.clearTimeout = clock.clearTimeout;
        target.setInterval = clock.setInterval;
        target.clearInterval = clock.clearTimeout;
        target.requestAnimationFrame = clock.requestAnimationFrame;
        target.cancelAnimationFrame = clock.cancelAnimationFrame;
    }
    Date.now = clock.now;
}
