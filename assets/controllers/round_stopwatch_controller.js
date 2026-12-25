/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import {
    BIG_COUNTDOWN_MS,
    clockParts,
    countdownSeconds,
    createServerClock,
    formatCountdown,
    isNewerState,
    monotonicNow,
    startedAtMs,
    stopwatchView,
} from '../round_stopwatch_clock.js';
import { extraTimeText, stopwatchExtra } from '../round_stopwatch_extra.js';
import { chooseTranslation } from '../translation_choice.js';

const POLL_FALLBACK_MS = 3000;
// Before the start the state is asked for even while the live updates look fine: a half-open connection looks alive and
// delivers nothing. Only on an organiser's page (with a start form - the projector is one): a hall of visitors on one
// Wi-Fi shares the website's requests per minute, the organiser's own Start included
// (docs/features/online-competitions/start-precision.md)
const POLL_BEFORE_START_MS = 5000;
// Around a scheduled start the state is asked for again - a cancel whose live update got lost is seen before the start,
// and the clock offset is fresh for the moment that counts
const CHECK_BEFORE_START_MS = 2000;
const CHECK_AFTER_START_MS = 1000;
// setTimeout() takes 32-bit milliseconds - a start further ahead is checked again on the way
const MAX_TIMEOUT_MS = 2 ** 31 - 1;
// How often the extra time's "N still going" is asked for while it runs (the board's own cache is 2 s)
const STILL_GOING_POLL_MS = 5000;

/**
 * The round stopwatch's clock (docs/features/competitions-management/README.md "Round Stopwatch") on the projector page
 * (templates/round_stopwatch.html.twig) and the stopwatch control page (templates/manage_round_stopwatch.html.twig):
 * the state the page was rendered with (RoundStopwatchState), kept current by the round's public Mercure topic, with
 * polling while that is down. The time shown comes from the server's clock: the offset of the state fetch with the
 * shortest round trip (round_stopwatch_clock.js).
 *
 * Before a scheduled start it counts down ("Starts in 0:00:09" - the `countdown` and `status` targets, the last ten
 * seconds big in `bigCountdown` on the projector) and runs from that moment on by itself. Elements with
 * `data-stopwatch-when="idle scheduled running times_up stopped"` (any of them) are shown only in those phases - the
 * control page's buttons and badges.
 *
 * An online round's extra time after the limit (docs/features/online-competitions/extra-time.md - the state's
 * `extraEndsAtMs`, only then): the phase stays `times_up` (every `data-stopwatch-when` keeps its meaning), and beside it
 * the control room's phase (round_stopwatch_extra.js: control_rows.js extraPhase() over round_state.js deriveView()) - while it is `extra` the clock
 * runs on as the total time and the time's-up words say "Extra time 1:48 · 3 still going" (m:ss left as the control room
 * says it; the number = the live board's `counts.stillGoing`, asked every 5 s from `stillGoingUrl`). After its end the
 * clock stays at the extra time's end and the words are "Time's up" again.
 */
export default class extends Controller {
    static targets = ['clock', 'hours', 'minutes', 'seconds', 'status', 'bigCountdown', 'countdown', 'timesUp'];

    static values = {
        state: Object,
        serverNowMs: Number,
        mercureUrl: String,
        topic: String,
        stateUrl: String,
        // How many are still going in an online round's extra time (RoundStopwatchStillGoingController) - only for one
        stillGoingUrl: String,
    };

    connect() {
        this.rafId = null;
        this.pollId = null;
        this.eventSource = null;
        this.startTimers = [];
        this.lastPhase = null;
        this.lastTexts = new Map();
        // The extra time's "N still going" - null until an answer said it
        this.stillGoing = null;
        this.stillGoingPoll = null;

        // On the monotonic clock: a change of the device's clock moves no stopwatch; a sleep or a change seen asks for a
        // fresh sample (reliability hardening F1, D2)
        this.clock = createServerClock({ onJump: () => this.refetch() });
        // The page's own server time - no round trip known yet; the first state fetch refines it
        if (this.serverNowMsValue) {
            this.clock.hint(this.serverNowMsValue - monotonicNow());
        }

        this.state = this.stateValue ?? {};
        this.applied();

        this.connectMercure();
        this.startPolling();
        // Two quick samples for the clock offset - the shortest round trip wins
        this.refetch();
        this.secondSample = setTimeout(() => this.refetch(), 1500);

        this.onVisibility = () => {
            if (document.visibilityState === 'visible') {
                this.clock.shown();
                this.refetch();
            } else {
                this.clock.hidden();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);

        const organiserPage = this.element.querySelector('[data-stopwatch-start]') !== null;
        this.waitingPoll = setInterval(() => {
            if (organiserPage && this.pollId === null && this.lastPhase === 'idle' && document.visibilityState === 'visible') {
                this.refetch();
            }
        }, POLL_BEFORE_START_MS);

        // Once the form's data is made - after the reveal's confirm() dialog, right as the request goes
        this.onFormData = (event) => this.addClickedAt(event);
        this.element.addEventListener('formdata', this.onFormData);
    }

    disconnect() {
        this.stopRaf();
        this.stopPolling();
        this.stopStillGoing();
        this.clearStartTimers();
        clearTimeout(this.secondSample);
        clearInterval(this.waitingPoll);
        this.element.removeEventListener('formdata', this.onFormData);

        if (this.eventSource) {
            this.eventSource.close();
            this.eventSource = null;
        }

        document.removeEventListener('visibilitychange', this.onVisibility);
    }

    /**
     * A start form (`data-stopwatch-start`) says when its button was pressed, on the server's clock: the server starts
     * the round from that moment, however long the request took (ClickMoment) - nothing before the first clock sample.
     */
    addClickedAt(event) {
        if (event.target instanceof HTMLFormElement && 'stopwatchStart' in event.target.dataset && this.clock.bestRttMs() !== null) {
            event.formData.set('clicked_at', String(Math.round(this.serverNow())));
        }
    }

    connectMercure() {
        if (!this.mercureUrlValue || !this.topicValue) {
            return;
        }

        const url = new URL(this.mercureUrlValue);
        url.searchParams.append('match', this.topicValue);
        this.eventSource = new EventSource(url);

        this.eventSource.addEventListener('open', () => {
            // Live again: no polling, and one fetch for whatever happened while the connection was down
            this.stopPolling();
            this.refetch();
        });

        this.eventSource.addEventListener('message', (event) => {
            try {
                this.apply(JSON.parse(event.data));
            } catch {
                this.refetch();
            }
        });

        this.eventSource.addEventListener('error', () => {
            // Dropped or refused - the browser retries on its own, polling keeps the page current meanwhile
            this.startPolling();
        });
    }

    startPolling() {
        // Nothing re-arms on a page that is gone (disconnect() cleared everything)
        if (this.pollId !== null || !this.element.isConnected) {
            return;
        }

        this.pollId = setInterval(() => {
            if (document.visibilityState === 'visible') {
                this.refetch();
            }
        }, POLL_FALLBACK_MS);
    }

    stopPolling() {
        if (this.pollId !== null) {
            clearInterval(this.pollId);
            this.pollId = null;
        }
    }

    async refetch() {
        if (!this.stateUrlValue) {
            return;
        }

        const sentAtMs = monotonicNow();

        try {
            const response = await fetch(this.stateUrlValue, { cache: 'no-store' });
            const receivedAtMs = monotonicNow();

            if (!response.ok) {
                return;
            }

            const data = await response.json();

            // Answered after the page was left - nothing to apply, nothing to re-arm
            if (!this.element.isConnected) {
                return;
            }

            if (typeof data.serverNowMs === 'number') {
                this.clock.observe({ sentAtMs, receivedAtMs, serverNowMs: data.serverNowMs });
            } else if (data.serverNow) {
                this.clock.observe({ sentAtMs, receivedAtMs, serverNowMs: Date.parse(data.serverNow) });
            }

            this.apply(data);
        } catch {
            // The next signal (a live update, the tab shown again, a poll) tries again
        }
    }

    apply(data) {
        if (!this.element.isConnected) {
            return;
        }

        if (!data || typeof data !== 'object' || !('status' in data) || !isNewerState(this.state, data)) {
            return;
        }

        this.state = data;
        this.applied();
    }

    applied() {
        this.scheduleStartChecks();
        this.lastTexts.clear();
        this.render();
    }

    serverNow() {
        return this.clock.serverNow();
    }

    /**
     * Fetches the state shortly before and after a scheduled start.
     */
    scheduleStartChecks() {
        this.clearStartTimers();

        if (!this.element.isConnected || this.state?.status !== 'scheduled') {
            return;
        }

        const start = startedAtMs(this.state);

        if (start === null) {
            return;
        }

        for (const at of [start - CHECK_BEFORE_START_MS, start + CHECK_AFTER_START_MS]) {
            const delay = at - this.serverNow();

            if (delay > 0) {
                this.startTimers.push(setTimeout(() => {
                    if (delay > MAX_TIMEOUT_MS) {
                        this.scheduleStartChecks();
                    } else {
                        this.refetch();
                    }
                }, Math.min(delay, MAX_TIMEOUT_MS)));
            }
        }
    }

    clearStartTimers() {
        this.startTimers.forEach((timer) => clearTimeout(timer));
        this.startTimers = [];
    }

    render() {
        if (!this.element.isConnected) {
            return;
        }

        const nowMs = this.serverNow();
        const view = { ...stopwatchView(this.state, nowMs), ...stopwatchExtra(this.state, nowMs) };

        this.renderClock(view);
        this.renderCountdown(view);
        this.renderStatus(view);
        this.renderTimesUp(view);
        this.followStillGoing(view);

        if (view.phase !== this.lastPhase) {
            this.lastPhase = view.phase;
            this.element.dataset.stopwatchPhase = view.phase;
            this.element.querySelectorAll('[data-stopwatch-when]').forEach((element) => {
                element.hidden = !element.dataset.stopwatchWhen.split(' ').includes(view.phase);
            });
        }

        // Counting down, running or in the extra time: the next frame - anything else stands still until the state changes
        if (view.phase === 'scheduled' || view.phase === 'running' || view.inExtraTime) {
            this.startRaf();
        } else {
            this.stopRaf();
        }
    }

    renderClock(view) {
        if (!this.hasHoursTarget) {
            return;
        }

        // Time's up with extra time: the total time, on until the extra time's end
        const parts = clockParts(view.phase === 'times_up' && Number.isFinite(view.totalMs) ? view.totalMs : view.elapsedMs);
        this.setText(this.hoursTarget, parts.hours);
        this.setText(this.minutesTarget, parts.minutes);
        this.setText(this.secondsTarget, parts.seconds);
    }

    renderCountdown(view) {
        const counting = view.phase === 'scheduled';
        const big = counting && view.countdownMs <= BIG_COUNTDOWN_MS && view.countdownMs > 0;

        if (this.hasBigCountdownTarget) {
            this.bigCountdownTarget.hidden = !big;

            if (big) {
                this.setText(this.bigCountdownTarget, String(countdownSeconds(view.countdownMs)));
            }

            if (this.hasClockTarget) {
                this.clockTarget.hidden = big;
            }
        }

        if (this.hasCountdownTarget) {
            this.setText(this.countdownTarget, counting ? this.startsInText(view) : '');
        }
    }

    renderStatus(view) {
        if (!this.hasStatusTarget) {
            return;
        }

        const labels = this.statusTarget.dataset;
        const texts = {
            idle: labels.labelNotStarted ?? '',
            scheduled: this.startsInText(view),
            running: labels.labelRunning ?? '',
            times_up: labels.labelTimesUp ?? '',
            stopped: labels.labelStopped ?? '',
        };
        const colours = { idle: 'text-muted', scheduled: 'text-primary', running: 'text-success', times_up: 'text-danger', stopped: 'text-warning', extra: 'text-warning' };
        const shown = view.inExtraTime ? 'extra' : view.phase;

        if (view.inExtraTime) {
            this.setExtraLine(this.statusTarget, view);
        } else {
            this.setText(this.statusTarget, texts[view.phase] ?? '');
        }

        if (this.statusTarget.dataset.phase !== shown) {
            this.statusTarget.dataset.phase = shown;
            this.statusTarget.classList.remove(...Object.values(colours));
            this.statusTarget.classList.add(colours[shown] ?? 'text-muted');
        }
    }

    /**
     * The control page's "Time's up" badge - the extra time's line while it runs
     */
    renderTimesUp(view) {
        if (!this.hasTimesUpTarget) {
            return;
        }

        if (view.inExtraTime) {
            this.setExtraLine(this.timesUpTarget, view);
        } else {
            this.setText(this.timesUpTarget, this.timesUpTarget.dataset.labelTimesUp ?? '');
        }

        this.timesUpTarget.classList.toggle('is-over', !view.inExtraTime);
    }

    /**
     * "Extra time 1:48 · 3 still going" - a line of facts (the dot never stands alone where it wraps); the number only once
     * an answer said it
     */
    setExtraLine(element, view) {
        const time = extraTimeText(this.element.dataset.labelExtraTime, view.extraLeftMs);
        const going = this.stillGoingText();
        const key = `extra\u0000${time}\u0000${going ?? ''}`;

        if (this.lastTexts.get(element) === key) {
            return;
        }

        this.lastTexts.set(element, key);
        const line = document.createElement('span');
        line.className = 'facts-line justify-content-center';
        const first = document.createElement('span');
        first.textContent = time;
        line.append(first);

        if (going !== null) {
            const second = document.createElement('span');
            const dot = document.createElement('span');
            dot.className = 'facts-dot';
            dot.setAttribute('aria-hidden', 'true');
            dot.textContent = '·';
            second.append(dot, document.createTextNode(going));
            line.append(document.createTextNode(' '), second);
        }

        element.replaceChildren(line);
    }

    stillGoingText() {
        if (!Number.isInteger(this.stillGoing)) {
            return null;
        }

        let label = null;

        try {
            label = JSON.parse(this.element.dataset.labelStillGoing ?? 'null');
        } catch {
            label = null;
        }

        if (label === null || typeof label.message !== 'string') {
            return null;
        }

        return chooseTranslation(label.message, this.stillGoing, label.locale ?? 'en');
    }

    /**
     * Asks how many are still going while the extra time runs - and stops asking once it is over
     */
    followStillGoing(view) {
        if (!view.inExtraTime || !this.stillGoingUrlValue) {
            this.stopStillGoing();

            return;
        }

        if (this.stillGoingPoll !== null) {
            return;
        }

        this.fetchStillGoing();
        this.stillGoingPoll = setInterval(() => {
            if (document.visibilityState === 'visible') {
                this.fetchStillGoing();
            }
        }, STILL_GOING_POLL_MS);
    }

    stopStillGoing() {
        if (this.stillGoingPoll !== null) {
            clearInterval(this.stillGoingPoll);
            this.stillGoingPoll = null;
        }

        this.stillGoing = null;
    }

    async fetchStillGoing() {
        try {
            const response = await fetch(this.stillGoingUrlValue, { cache: 'no-store' });

            if (!response.ok || !this.element.isConnected) {
                return;
            }

            const data = await response.json();

            // Answered after the extra time ended (or the page was left): nothing to show
            if (this.stillGoingPoll === null) {
                return;
            }

            this.stillGoing = Number.isInteger(data?.stillGoing) ? data.stillGoing : null;
        } catch {
            // The next poll tries again - the line shows the time left meanwhile
        }
    }

    startsInText(view) {
        const template = this.element.dataset.labelStartsIn ?? '%time%';

        return template.replace('%time%', formatCountdown(view.countdownMs));
    }

    setText(element, text) {
        if (this.lastTexts.get(element) !== text) {
            this.lastTexts.set(element, text);
            element.textContent = text;
        }
    }

    startRaf() {
        if (this.rafId !== null) {
            return;
        }

        this.rafId = requestAnimationFrame(() => {
            this.rafId = null;
            this.render();
        });
    }

    stopRaf() {
        if (this.rafId !== null) {
            cancelAnimationFrame(this.rafId);
            this.rafId = null;
        }
    }
}
