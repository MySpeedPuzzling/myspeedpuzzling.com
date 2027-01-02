/**
 * How a phone follows a stopwatch where everybody has their own time (docs/features/stopwatch.md "Own pace"): it asks
 * /api/stopwatch/{id}/party. The live topic only says "ask now", so a phone with and one without it go the same way.
 *
 * A message can be lost while the connection is open (the hub did not answer when it was sent, the page's cookie is older than the
 * topic), and a lost one must not leave somebody at 0:00. So it also asks by itself: slowly while the connection is open, every few
 * seconds while it is not, and not at all while nobody looks at the page or after MAX_ASKING_MS.
 *
 * No DOM: what it needs is handed in (tests/stopwatch-party-harness.mjs).
 */

// Nobody is connected: this is how long a start takes to be seen
export const ASK_MS = 3000;
// Spread, so the phones of one table do not ask together
export const ASK_LIVE_MIN_MS = 17_000;
export const ASK_LIVE_MAX_MS = 23_000;
// The server does not answer: slower each time, never slower than with the connection
export const ASK_FAILED_MAX_MS = ASK_LIVE_MIN_MS;
// As long as somebody can join (StopwatchKind::HOURS_TO_JOIN). Looking at the page again begins anew
export const MAX_ASKING_MS = 12 * 3_600_000;
export const REQUEST_TIMEOUT_MS = 10_000;
// The sign-in page instead of an answer, so many times one after another: then it is said
export const SAY_SIGNED_OUT_AFTER = 3;
// A sample of the server's clock is forgotten after that: the phone's own may have been set meanwhile
const SAMPLE_MAX_AGE_MS = 15 * 60_000;

/**
 * The common start on this phone's clock. How long ago it was is true only when the server draws the element, and Turbo's Back shows the
 * same one again much later: so the moment stays on it. Drawn anew (a morph) it has another number and counts from its own moment.
 *
 * @param {HTMLElement} element
 * @param {number} runsForMs what the server wrote on it
 * @param {number} nowMs
 * @return {number}
 */
export function beganAt(element, runsForMs, nowMs) {
    const { dataset } = element;

    if (dataset.beganFor !== String(runsForMs)) {
        dataset.beganFor = String(runsForMs);
        dataset.beganAt = String(nowMs - runsForMs);
    }

    return Number(dataset.beganAt);
}

/**
 * The server's clock less the phone's. The quickest answer knows it best: it is at most half its way off
 *
 * @param {{read: function(): object[], write: function(object[]): void}} [kept] where the samples stay from page to page
 */
export function createServerClock(kept = null) {
    let samples = kept === null ? [] : kept.read();

    const best = (nowMs) => {
        samples = samples.filter((sample) => nowMs - sample.at < SAMPLE_MAX_AGE_MS && nowMs >= sample.at);

        return samples.length === 0 ? null : samples.reduce((one, sample) => (sample.way <= one.way ? sample : one)).offsetMs;
    };

    return {
        /** @returns {?number} null: no answer yet, or too long ago */
        offsetMs: best,
        /** @returns {number} */
        heard(serverNowMs, sentAt, heardAt) {
            samples.push({ at: heardAt, way: heardAt - sentAt, offsetMs: serverNowMs - (sentAt + heardAt) / 2 });
            const offsetMs = best(heardAt);
            kept?.write(samples);

            return offsetMs;
        },
    };
}

/**
 * @param {object} options
 * @param {function(): string} options.url           asked anew each time: "Back to 0:00" goes on with another stopwatch
 * @param {function(string, object): Promise<Response>} options.fetchFn
 * @param {function(): number} options.now           the phone's clock (Date.now)
 * @param {function(): boolean} options.isLive       is the live connection open
 * @param {function(): boolean} options.isHidden
 * @param {function(): number} options.random        0 to 1
 * @param {number} [options.askMs]                  without the connection
 * @param {number[]} [options.liveMs]               with it, from and to
 * @param {object} [options.serverClock]             createServerClock(), for a page that asks in other ways too
 * @param {function(object): void} options.onState   the answer, with `offsetMs`: the server's clock less the phone's, and `sentAt`: when
 *                                                  it was asked for
 * @param {function(): void} options.onGone          it is not there for this player. Asks no more
 * @param {function(boolean): void} [options.onSignedOut] true: their session is over, false: it answers again. Goes on asking, somebody
 *                                                  may sign in on another page
 */
export function createPartyAsker({ url, fetchFn, now, setTimer, clearTimer, isLive, isHidden, random, serverClock = createServerClock(), onState, onGone, onSignedOut = () => {}, askMs = ASK_MS, liveMs = [ASK_LIVE_MIN_MS, ASK_LIVE_MAX_MS] }) {
    let timer = null;
    let asking = null;
    let askAgain = false;
    let failures = 0;
    let signedOut = 0;
    let since = 0;
    let isOn = false;

    const wait = () => {
        if (failures > 0) {
            return Math.min(Math.max(ASK_FAILED_MAX_MS, askMs), askMs * 2 ** (failures - 1));
        }

        return isLive() ? liveMs[0] + random() * (liveMs[1] - liveMs[0]) : askMs;
    };

    const cancel = () => {
        if (timer !== null) {
            clearTimer(timer);
            timer = null;
        }
    };

    const plan = () => {
        cancel();

        if (isOn && !isHidden() && now() - since < MAX_ASKING_MS) {
            timer = setTimer(() => {
                timer = null;
                ask();
            }, wait());
        }
    };

    const request = async () => {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timeout = setTimer(() => controller?.abort(), REQUEST_TIMEOUT_MS);
        const sentAt = now();

        try {
            const response = await fetchFn(url(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
                // The sign-in page is no answer
                redirect: 'manual',
                signal: controller?.signal,
            });
            const heardAt = now();

            // An address behind the sign-in sends there without a session (status 0 with `manual`; what an app's own fetch followed)
            if (response.type === 'opaqueredirect' || response.redirected || response.status === 401) {
                return { signedOut: true };
            }

            if (response.status === 404) {
                return { gone: true };
            }

            const data = response.ok ? await response.json() : null;

            if (typeof data?.stopwatchId !== 'string' || typeof data.serverNowMs !== 'number') {
                return null;
            }

            return { ...data, sentAt, offsetMs: serverClock.heard(data.serverNowMs, sentAt, heardAt) };
        } catch {
            return null;
        } finally {
            clearTimer(timeout);
        }
    };

    // One at a time. Asked while an answer is on its way: that answer may be from before the change, so once more after it
    async function ask() {
        if (!isOn) {
            return;
        }

        if (asking !== null) {
            askAgain = true;

            return;
        }

        cancel();
        asking = request();
        const answer = await asking;
        asking = null;

        if (!isOn) {
            return;
        }

        if (answer === null) {
            failures++;
        } else if (answer.signedOut) {
            failures++;

            if (++signedOut === SAY_SIGNED_OUT_AFTER) {
                onSignedOut(true);
            }
        } else if (answer.gone) {
            stop();
            onGone();

            return;
        } else {
            failures = 0;

            if (signedOut >= SAY_SIGNED_OUT_AFTER) {
                onSignedOut(false);
            }

            signedOut = 0;
            onState(answer);
        }

        if (askAgain) {
            askAgain = false;
            ask();
        } else {
            plan();
        }
    }

    const askNow = () => {
        failures = 0;
        since = now();
        ask();
    };

    function stop() {
        isOn = false;
        askAgain = false;
        cancel();
    }

    return {
        /** @param {boolean} [atOnce] false: the page has just been told everything */
        start({ atOnce = true } = {}) {
            isOn = true;
            since = now();

            if (atOnce) {
                ask();
            } else {
                plan();
            }
        },
        stop,
        /** Something happened, or the page is looked at again */
        askNow,
        /** The page is hidden, or the connection was lost: another rhythm from now on */
        rhythmChanged: plan,
    };
}
