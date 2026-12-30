/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { createClock, fetchServerTime } from '../online/clock_sync.js';
import { PUZZLE_MESSAGE, adoptRoundClock, adoptState, deriveView, formatClock } from '../online/round_state.js';
import { createHostPuzzle } from '../online/host_puzzle.js';
import { createSecretPuzzles, takeStartParts } from '../online/secret_puzzles.js';
import { KEEP_AFTER_GO_MS, countingDown, secretWords, startOf } from '../online/stage_clock.js';
import { keepHostsAwake } from '../online/hosts_awake.js';
import { formatDelay } from '../online/review_logic.js';
import { agoParts, countsOf, matchesFilter, participantView, photoChanged, startReach } from '../online/review_control.js';
import { paintPairsToConfirm } from '../online/pairs_to_confirm.js';
import { paintStayingPeople } from '../online/staying_people.js';
import { EXTRA, GROUP_DONE, endedLeadsTo, extraLeftText, extraPhase, freshness, offlineToCome, rowOrder, rowState, stillGoing, summaryOf, waitingForReview } from '../online/control_rows.js';
import { OfficialResultsEvents } from '../official_results_events.js';
import { officialResultsRequest } from '../official_results_api.js';
import { ask } from '../question.js';
import { chooseTranslation } from '../translation_choice.js';

// online_live while the page is shown
const POLL_MS = 2500;
// In the last seconds before GO: which phones have the start changes by the second
const COUNTDOWN_POLL_MS = 1000;
// A phone says it has the start within about a second - named as missing only after that
const NAME_MISSING_AFTER_MS = 3000;
const MISSING_NAMES = 5;
// The clock and the "seen … ago" lines
const RENDER_MS = 250;
const GRID_RENDER_MS = 1000;
// No answer for this long: the page says so
const STALE_AFTER_MS = 10000;
// Polls that failed in a row before the next one waits longer (5 s, 10 s, 20 s, at most 30 s)
const BACKOFF_MS = [5000, 10000, 20000, 30000];
// The rows stay where they are while one is open and this long after a touch - nothing moves under a finger
const HOLD_ORDER_MS = 3000;
// "Start in 10 s" and "Cancel the start" take each other's place: the new one rests this long, so the second half of a
// double tap never undoes the first - also when the start came from another host's page
const REST_MS = 1000;

/**
 * The control room of an online round (templates/online_rounds/control.html.twig, docs/features/online-competitions/
 * implementation-plan.md WP 1.7):
 *
 * - the round's clock: the server's time (clock_sync.js - `/-/time` and every poll's answer), the round's stopwatch
 *   topic (official_results_events.js with the state's subscription - a start, a cancel, an end arrive at once) and
 *   the polls; the newest clock wins by asOfMs (round_state.js adoptState / adoptRoundClock), the screen comes from
 *   deriveView() exactly as on the phones;
 * - the actions are the round stopwatch's own routes (schedule, cancel, stop) asked for JSON: their answer's stopwatch is
 *   taken at once, then the state is read again; every refusal is said on the page. "End now" asks first, in the page;
 * - online_live every POLL_MS while the page is shown (none while hidden; back on the page = at once): the grid, the
 *   counts and the filters (review_control.js). A photo changes only when there is another one - every answer signs its
 *   URL again, so the URL itself always differs.
 * - With live video (the `video` value, only when a media server is configured and the round's video is on) the grid
 *   becomes the moderators' console - the puzzle cameras, a spotlight, paging, the live sign, the studio's invitations
 *   (../online/console_video.js, its own chunk, loaded only then): it orders and pages the tiles (arrange()), decorates
 *   and updates each tile (updateTile()) and follows every drawing (afterGrid()). Without it nothing here changes.
 * - With live video the console also shows the round's puzzle as its puzzlers see it (../online/host_puzzle.js over the
 *   public read `online_watch_puzzle`): read again on the `online.puzzle` push, a clock change and a reopened stream.
 * - Without live video the people are rows (../online/control_rows.js): a name, one word of state and a time, the rest
 *   on a tap; whoever needs help first, the finished folded at the end, the order held while a row is open or touched.
 *   Drawing only - what is read and sent is the same with rows and with cards.
 * - On the hosts' Stage page (templates/online_stage/_clock.html.twig) the same controller has the clock and the start only:
 *   no `grid` target, so no list, counts or filters - one start logic for both pages. Its answer (`event_round_clock`) has
 *   nobody of the round in it: that page is shared on a screen.
 */
export default class extends Controller {
    static targets = ['initialState', 'statusBadge', 'clock', 'clockLine', 'startReach', 'startAt', 'notice', 'presence', 'counts', 'updated', 'grid', 'empty', 'endDialog', 'actionButton', 'revealCheckbox', 'bar', 'summary', 'reviewCount', 'endedPublish', 'endedReview', 'secretPuzzles', 'secretPlace', 'secretLine', 'testMark'];

    static values = {
        urls: Object,
        csrfToken: String,
        timezone: String,
        // The zone's name as the page's head says it ("Central European Time") - the countdown line uses the same
        zoneName: String,
        locale: String,
        texts: Object,
        video: Object,
        // false for a simple-timer round (`camera_mode` none): no photos, no camera marks, no "camera off" count
        camera: { type: Boolean, default: true },
        // false for a round without the "I'm ready" step (ready-step.md): before the start, who is here - not who is ready
        asksReady: { type: Boolean, default: true },
    };

    connect() {
        this.state = JSON.parse(this.initialStateTarget.textContent);
        this.letSleep = keepHostsAwake();

        // "Reveal … at GO" (only on a round with puzzles waiting for the stopwatch start) is set by the first
        // renderClock(): ticked on a page drawn in `waiting`, whatever a restored form left (giveRevealTickBack()).
        // A start refused for its reveal list: the tick stays off until a reload shows the list as it is now
        this.revealRefused = false;
        // The page was first drawn outside `waiting` (opened or reloaded during a countdown, a run): its reveal hash is
        // of that stopwatch state, which no start after a cancel matches. Until a cancel's own answer brings the hash of
        // the state after it (`revealHash`), the tick stays off and says "Reload the page" - never reloaded for the host
        // (the control room carries their live video and microphone)
        this.revealHashStale = false;
        // A ticked start of this page went through (`tickedStart`) and its clock passed start + the round's reveal
        // delay (`tickedStartRevealed`, seen on the running or ended screen): the puzzles are out. Back in `waiting`
        // (a Reset) nothing is left to reveal - `revealGone`: the tick and "Test start" go, as on a reload
        // (the server draws neither for a round with nothing waiting). A cancel, a stop or reset within the delay
        // and a test run leave the puzzles waiting: the tick comes back ticked. A start another page made is not
        // known here - its reveal shows as the server's `reveal_not_allowed` at the next ticked start (revealGone too)
        this.tickedStart = false;
        this.tickedStartRevealed = false;
        this.revealGone = false;
        this.filter = 'all';
        this.tiles = new Map();
        this.busy = false;
        this.resting = false;
        this.polling = null;
        this.failures = 0;
        this.lastAnswerAt = Date.now();
        // The server's time of the last answer: who is online is decided at it while the page has no fresh answer
        this.answeredServerNowMs = null;
        this.connection = 'ok';
        this.closed = false;
        this.lastGridRender = 0;
        this.shownScreen = null;
        // What the page draws: the screen, or `extra` while the extra time runs (control_rows.js extraPhase())
        this.shownPhase = null;
        this.phase = null;
        // Rows (without live video): which are open, whether the finished are unfolded, when the list was last touched
        this.rows = this.hasGridTarget && !this.hasVideoValue;
        this.openRows = new Set();
        this.doneUnfolded = false;
        this.touchedAt = 0;
        this.shownOrder = null;

        if (this.rows) {
            this.gridTarget.classList.add('online-control-rows');
            this.onGridTouch = () => {
                this.touchedAt = Date.now();
            };
            this.gridTarget.addEventListener('pointerdown', this.onGridTouch);
        }

        // The hosts' Stage page (online_stage/_clock.html.twig): the card with the clock and the start only
        this.onStage = this.element.dataset.onlineStageClock !== undefined;
        // This page's own start until the server's answer says the same (stage_clock.js startOf())
        this.ownStart = null;
        // The place of "Reveal … at GO": its height while it is there, and whether it is kept after the tap
        this.secretPlaceHeight = 0;
        this.secretPlaceKept = null;

        this.watchBar();

        this.clock = createClock({
            fetchTime: () => fetchServerTime(this.urlsValue.time),
            onChange: () => this.renderClock(),
        });
        this.clock.sync();

        this.events = new OfficialResultsEvents({
            subscription: this.state.mercure ?? null,
            refresh: () => this.poll(),
            onMessage: (data) => this.received(data),
            // A reveal pushed while the stream was down never comes again - nor one pushed between the page's render
            // and its first stream (the watch page reads on every open too): every open, the first one included, reads
            // the puzzle and the state once more
            refreshOnFirstOpen: true,
            onOpenAgain: () => this.puzzlesMayHaveChanged(),
        });
        this.events.start();

        // With live video: the round's puzzle as its puzzlers see it (../online/host_puzzle.js, the public read)
        this.puzzle = createHostPuzzle(this.element, { streamLive: () => this.events.isLive() });
        this.puzzle?.start();

        // The round's secret puzzles above the start, each with "Reveal now"
        this.secretPuzzles = createSecretPuzzles(this.hasSecretPuzzlesTarget ? this.secretPuzzlesTarget : null, {
            url: this.urlsValue.secrets ?? (this.hasSecretPuzzlesTarget ? this.secretPuzzlesTarget.dataset.url : null),
            streamLive: () => this.events.isLive(),
            taken: (answer) => this.takeSecretPuzzles(answer),
        });
        this.secretPuzzles?.start();

        this.onVisibility = () => {
            if (document.visibilityState === 'visible') {
                // A hidden tab is drawn rarely (browsers slow its timers down): right before it is seen, not a tick later
                this.render();
                this.clock.check();
                this.poll();
                this.puzzle?.resume();
                this.secretPuzzles?.resume();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);

        this.scheduleNextPoll(POLL_MS);
        this.renderTimer = window.setInterval(() => this.tick(), RENDER_MS);
        this.render();

        // Live video: the moderators' console over the grid
        this.video = null;

        if (this.hasVideoValue) {
            import(/* webpackChunkName: "online-console-video" */ '../online/console_video.js').then(({ ConsoleVideo }) => {
                if (this.closed) {
                    return;
                }

                this.video = new ConsoleVideo({
                    element: this.element,
                    grid: this.gridTarget,
                    config: this.videoValue,
                    t: (key, params) => this.t(key, params),
                    tc: (key, count, params) => this.tc(key, count, params),
                    participants: () => this.state?.participants ?? [],
                    serverNow: () => this.clock.serverNow(),
                    render: () => this.renderGrid(),
                    roundView: () => this.view(),
                });
                this.video.start();
                this.renderGrid();
            }).catch(() => {});
        }
    }

    disconnect() {
        this.closed = true;
        this.letSleep?.();
        this.video?.close();
        this.video = null;
        window.clearInterval(this.renderTimer);
        window.clearTimeout(this.pollTimer);
        window.clearTimeout(this.restTimer);
        document.removeEventListener('visibilitychange', this.onVisibility);
        this.puzzle?.stop();
        this.secretPuzzles?.stop();
        this.events.close();
        this.clock.close();
        this.modal()?.hide();
        this.barObserver?.disconnect();

        if (this.onGridTouch) {
            this.gridTarget.removeEventListener('pointerdown', this.onGridTouch);
        }
    }

    /**
     * The clock's bar stays at the top while the list scrolls - thinner then (`is-stuck`), the same elements
     */
    watchBar() {
        if (!this.hasBarTarget || typeof IntersectionObserver === 'undefined') {
            return;
        }

        const sentinel = document.createElement('div');
        sentinel.className = 'online-control-bar-sentinel';
        sentinel.setAttribute('aria-hidden', 'true');
        this.barTarget.before(sentinel);
        const top = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--header-height')) || 0;
        this.barObserver = new IntersectionObserver(([entry]) => {
            this.barTarget.classList.toggle('is-stuck', !entry.isIntersecting && entry.boundingClientRect.top < top + 1);
        }, { rootMargin: `-${Math.round(top) + 1}px 0px 0px 0px` });
        this.barObserver.observe(sentinel);
    }

    // ---------------------------------------------------------------- texts

    t(key, params = {}) {
        let text = this.textsValue[key];

        if (typeof text !== 'string') {
            return key;
        }

        for (const [name, value] of Object.entries(params)) {
            text = text.replaceAll(`%${name}%`, String(value));
        }

        return text;
    }

    tc(key, count, params = {}) {
        const message = this.textsValue[key];
        let text = message && typeof message === 'object' ? chooseTranslation(message.message, count, message.locale) : null;

        if (text === null) {
            text = typeof message === 'string' ? message : String(count);
        }

        for (const [name, value] of Object.entries({ count, ...params })) {
            text = text.replaceAll(`%${name}%`, String(value));
        }

        return text;
    }

    ago(ms) {
        const parts = agoParts(ms);

        return parts === null ? '' : this.t(`unit_${parts.unit}`, { count: parts.value });
    }

    // ---------------------------------------------------------------- the state

    scheduleNextPoll(ms) {
        window.clearTimeout(this.pollTimer);

        if (!this.closed) {
            this.pollTimer = window.setTimeout(() => {
                if (document.visibilityState === 'visible' || this.readsWhileHidden()) {
                    this.poll();
                } else {
                    this.scheduleNextPoll(POLL_MS);
                }
            }, ms);
        }
    }

    /**
     * The hosts' Stage behind the control room, on a page the push does not reach: nobody would tell it of a start, and the
     * host coming back would find "Not started" over a running round. Everywhere else a hidden page reads nothing
     */
    readsWhileHidden() {
        return this.onStage && !this.events.isLive();
    }

    /**
     * online_live once - one request at a time. Resolves to the answer's kind (OfficialResultsEvents' refresh contract).
     */
    poll() {
        if (this.closed) {
            return Promise.resolve('ok');
        }

        if (this.polling !== null) {
            return this.polling;
        }

        const t0 = performance.now();

        this.polling = officialResultsRequest(this.urlsValue.live).then((answer) => {
            const t1 = performance.now();

            if (answer.kind === 'ok' && answer.data && typeof answer.data === 'object') {
                if (Number.isFinite(answer.data.serverNowMs)) {
                    this.clock.observe({ t0, t1, serverNowMs: answer.data.serverNowMs });
                }

                this.adopt(answer.data);
                this.failures = 0;
                this.lastAnswerAt = Date.now();
                this.answeredServerNowMs = this.clock.serverNow();
                this.connection = 'ok';
            } else if (answer.kind === 'auth') {
                this.connection = 'sign_in';
            } else if (answer.kind === 'forbidden') {
                this.connection = 'forbidden';
            } else if (answer.kind === 'client' && answer.status === 404) {
                this.connection = 'gone';
            } else {
                this.failures += 1;
            }

            this.render();

            return answer.kind;
        }).finally(() => {
            this.polling = null;
            const every = this.view().screen === 'countdown' ? COUNTDOWN_POLL_MS : POLL_MS;
            const wait = this.failures === 0 ? every : BACKOFF_MS[Math.min(this.failures, BACKOFF_MS.length) - 1];
            this.scheduleNextPoll(this.connection === 'ok' ? wait : BACKOFF_MS[BACKOFF_MS.length - 1]);
        });

        return this.polling;
    }

    adopt(incoming) {
        const next = adoptState(this.state, incoming);

        if (next !== this.state) {
            this.state = next;
        }

        if (incoming.mercure) {
            this.events.update(incoming.mercure);
        }
    }

    received(data) {
        if (this.closed || data === null || typeof data !== 'object') {
            return;
        }

        this.video?.received(data);
        const next = adoptRoundClock(this.state, data);

        if (next !== this.state) {
            this.state = next;
            this.renderClock();
            // A start reveals at GO: the puzzle card reads again (spread)
            this.puzzlesMayHaveChanged();
        }

        if (data.type === PUZZLE_MESSAGE) {
            this.puzzlesMayHaveChanged();
        }

        // The phones react to the clock - their screens and taps follow on the next answers
        this.poll();
    }

    puzzlesMayHaveChanged() {
        this.puzzle?.signal();
        this.secretPuzzles?.signal();
    }

    // ---------------------------------------------------------------- the actions

    startInTen() {
        // A second press while the first one is on its way: no question, nothing sent (act() would drop it anyway)
        if (this.busy || this.resting) {
            return;
        }

        const reveal = this.revealFields();

        if (reveal !== null) {
            this.act(this.urlsValue.schedule, { countdown: '10', ...this.clickedAt(), ...reveal }, 'done_scheduled');
        }
    }

    scheduleAt(event) {
        event.preventDefault();

        if (this.busy || this.resting) {
            return;
        }

        const reveal = this.revealFields();

        if (reveal !== null) {
            this.act(this.urlsValue.schedule, { at: this.startAtTarget.value, ...reveal }, 'done_scheduled');
        }
    }

    /**
     * The moment of the press on the server's clock: the server counts the 10 seconds from it, however long the request
     * takes (ClickMoment) - nothing while this page's clock is not synced.
     */
    clickedAt() {
        return this.clock.quality().synced ? { clicked_at: String(Math.round(this.clock.serverNow())) } : {};
    }

    /**
     * "Test start (the puzzle stays secret)" - a start in 10 s that never sends the reveal, whatever the tick says,
     * after its own question (it says a Reset comes before the real start)
     */
    testStart(event) {
        if (this.busy || this.resting) {
            return;
        }

        const question = event.currentTarget.dataset.confirm;

        if (typeof question === 'string' && question !== '' && !window.confirm(question)) {
            return;
        }

        this.act(this.urlsValue.schedule, { countdown: '10', ...this.clickedAt() }, 'done_scheduled');
    }

    /**
     * "Reveal the puzzles" (only on a round with puzzles waiting for the stopwatch start, ticked on a page drawn in
     * `waiting`): the fields a start sends - none unticked, `reveal` + the list it confirmed ticked; null = the
     * organiser said no to the question naming the puzzles.
     */
    revealFields() {
        if (!this.hasRevealCheckboxTarget || !this.revealCheckboxTarget.checked || this.revealCheckboxTarget.disabled) {
            return {};
        }

        if (!window.confirm(this.revealCheckboxTarget.dataset.revealConfirm)) {
            return null;
        }

        return { reveal: '1', reveal_hash: this.revealCheckboxTarget.dataset.revealHash };
    }

    /**
     * "Reveal now" of one secret puzzle, asked once. The answer comes into the page: loading it again would drop the host's
     * live video and microphone.
     */
    async revealNow(event) {
        const button = event.currentTarget;

        if (this.busy) {
            return;
        }

        this.secretPuzzles.hold();
        const sure = await ask(button.dataset.revealQuestion, { yes: button.firstChild.textContent.trim(), opener: button });
        this.secretPuzzles.release();

        if (!sure || this.busy || this.closed) {
            return;
        }

        this.busy = true;
        this.renderBusy();
        const { data = null, error = 'failed' } = await this.send(button.dataset.revealUrl, { _token: button.dataset.revealToken });
        this.busy = false;
        this.renderBusy();

        if (typeof data?.puzzles === 'string') {
            this.noticeTarget.hidden = true;
            this.secretPuzzles.take(data);
        } else {
            this.notify(this.refusalText(error), 'danger');
            // Lost on its way back it may have been made all the same
            this.secretPuzzles.signal();
        }
    }

    /**
     * What a read of the secret puzzles says about the start: nothing waits for GO any more - the tick and "Test start" go -
     * or the list changed, then its words and its hash come together. The tick stays as the host has it; one that was kept off
     * because its list was not the one now comes back, the page shows the list of now.
     */
    takeSecretPuzzles(answer) {
        this.renderBusy();

        if (!this.hasRevealCheckboxTarget || this.closed) {
            return;
        }

        if (answer.atStart === null) {
            this.revealGone = true;
            this.giveRevealTickBack();

            return;
        }

        // The hash is of the stopwatch before a start
        if (typeof answer.atStart !== 'string' || answer.status !== 'waiting' || this.view().screen !== 'waiting' || this.busy) {
            return;
        }

        takeStartParts(this.element, answer.atStart);

        if (this.revealGone || this.revealRefused || this.revealHashStale) {
            this.revealGone = false;
            this.revealRefused = false;
            this.revealHashStale = false;

            for (const element of this.element.querySelectorAll('[data-online-control-reveal], [data-online-control-test-start]')) {
                element.hidden = false;
            }

            this.giveRevealTickBack();
        }
    }

    cancelStart() {
        this.act(this.urlsValue.cancel, {}, 'done_cancelled');
    }

    askToEnd() {
        // In the extra time (extra-time.md) the same stop ends it: the dialog says so in its own words
        const extra = extraPhase(this.view()) === EXTRA;

        for (const element of this.endDialogTarget.querySelectorAll('[data-extra-text]')) {
            element.dataset.roundText ??= element.textContent;
            element.textContent = extra ? element.dataset.extraText : element.dataset.roundText;
        }

        this.modal()?.show();
    }

    endNow() {
        const extra = extraPhase(this.view()) === EXTRA;
        this.modal()?.hide();
        this.act(this.urlsValue.stop, {}, extra ? 'done_extra_ended' : 'done_ended');
    }

    /**
     * A form POST asked for JSON: `{data}` as answered, or `{error}` with the reason in one word
     */
    async send(url, fields) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: new URLSearchParams(fields),
                credentials: 'same-origin',
                redirect: 'manual',
                cache: 'no-store',
            });

            if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400) || response.status === 401) {
                return { error: 'sign_in' };
            }

            let data = null;

            try {
                data = await response.json();
            } catch (e) {
                data = null;
            }

            return response.ok && data && typeof data === 'object'
                ? { data }
                : { error: typeof data?.error === 'string' ? data.error : (response.status === 403 ? 'forbidden' : 'failed') };
        } catch (e) {
            return { error: 'offline' };
        }
    }

    /**
     * One stopwatch action: a form POST of the stopwatch's routes asked for JSON (AbstractRoundStopwatchController) -
     * `{stopwatch}` taken at once, `{error}` said on the page; then the state again.
     */
    async act(url, fields, doneKey) {
        if (this.busy || this.resting) {
            return;
        }

        this.busy = true;
        this.renderBusy();

        const { data = null, error = 'failed' } = await this.send(url, { _token: this.csrfTokenValue, ...fields });
        const answer = data?.stopwatch
            ? { stopwatch: data.stopwatch, revealHash: typeof data.revealHash === 'string' && /^[0-9a-f]{64}$/.test(data.revealHash) ? data.revealHash : null }
            : { error };

        this.busy = false;

        if (this.hasRevealCheckboxTarget) {
            if (answer.error === 'reveal_not_allowed') {
                // Nothing waits for the stopwatch start any more (a start another page made revealed it): the tick and
                // "Test start" go, as on a reload - the next press starts without a reveal
                this.revealGone = true;
                this.giveRevealTickBack();
            } else if (answer.error === 'reveal_changed_meanwhile') {
                // A list that changed meanwhile is not confirmed again from this page: the organiser reloads it to see
                // the list as it is now (`revealRefused` stays until then)
                this.revealRefused = true;
                this.giveRevealTickBack();
            } else if (answer.stopwatch && doneKey === 'done_cancelled') {
                // The cancel's answer: the hash of the round as it is now - the one a start after the cancel confirms.
                // The cancel takes a ticked start's reveal back, so the tick is back ticked
                if (answer.revealHash) {
                    this.revealCheckboxTarget.dataset.revealHash = answer.revealHash;
                    this.revealHashStale = false;
                }

                this.giveRevealTickBack();
            } else if (answer.stopwatch && doneKey === 'done_scheduled') {
                // A start goes through once: away while it is scheduled, back by renderClock() once `waiting` again -
                // unless it was ticked and its clock passed the reveal moment (tickedStart)
                this.tickedStart = fields.reveal === '1';
                this.tickedStartRevealed = false;
                this.revealCheckboxTarget.checked = false;
                this.revealCheckboxTarget.disabled = true;
                this.renderTestRunMarks();
            }

            // Any other refusal (offline, a moment in the past, a scheduled start revealing wider): the tick stays as
            // the organiser left it - the retry is the same start, never a test run by accident
        }

        if (answer.stopwatch) {
            this.state = adoptRoundClock(this.state, answer.stopwatch);
            this.noteOwnStart(doneKey === 'done_scheduled', fields.reveal === '1');
            this.notify(this.t(doneKey), 'success');
        } else {
            this.notify(this.refusalText(answer.error), 'danger');
        }

        this.render();
        this.poll();
        // The clock moved, or a list was refused: who reveals what may read differently now
        this.secretPuzzles?.signal();
    }

    /**
     * "Reveal … at GO" as it stands whenever the round waits for a start (a page drawn in `waiting`, a cancelled start,
     * a reset after a run): ticked - unless the page's list was refused or its hash is of another stopwatch state, then
     * off with "Reload the page". A reset brings the stopwatch back to the state such a page was drawn in, and a list
     * that changed meanwhile is refused by the server (nothing starts).
     */
    giveRevealTickBack() {
        const usable = !this.revealGone && !this.revealRefused && !this.revealHashStale;
        this.revealCheckboxTarget.disabled = !usable;
        this.revealCheckboxTarget.checked = usable;
        this.renderRevealReload();
        this.renderTestRunMarks();
        this.renderRevealGone();
    }

    /**
     * Nothing left to reveal (`revealGone`): the tick and "Test start" hidden on every screen, as the server draws a
     * round without puzzles waiting for the stopwatch start
     */
    renderRevealGone() {
        if (!this.revealGone) {
            return;
        }

        for (const element of this.element.querySelectorAll('[data-online-control-reveal], [data-online-control-test-start]')) {
            element.hidden = true;
        }
    }

    /**
     * A ticked start of this page: its puzzles are out once the clock passed start + the round's reveal delay
     * (RoundPuzzleReveal::stopwatchRevealAt()) - running past it, or ended after it. A stop or reset before it takes
     * the reveal back on the server.
     */
    noteRevealMoment(view) {
        if ((view.screen !== 'running' && view.screen !== 'ended') || typeof view.startedAtMs !== 'number') {
            return;
        }

        const delayMinutes = Number(this.revealCheckboxTarget.dataset.revealDelayMinutes ?? 0);
        const revealAtMs = view.startedAtMs + (Number.isFinite(delayMinutes) ? delayMinutes : 0) * 60_000;
        // Ended: by a stop or by the time limit, whichever came first (deriveView())
        const reached = view.screen === 'ended' && typeof view.endedAtMs === 'number' ? view.endedAtMs : this.clock.serverNow();

        if (reached >= revealAtMs) {
            this.tickedStartRevealed = true;
        }
    }

    revealChanged() {
        this.renderTestRunMarks();
    }

    /**
     * " (test run)" after "Start in 10 s" and "Schedule" while the tick is off - nobody presses the solid button
     * believing it reveals when it does not
     */
    renderTestRunMarks() {
        if (!this.hasRevealCheckboxTarget) {
            return;
        }

        const reveals = this.revealCheckboxTarget.checked && !this.revealCheckboxTarget.disabled;

        for (const mark of this.element.querySelectorAll('[data-online-control-test-run]')) {
            // Nothing left to reveal: no start is a test run any more
            mark.hidden = reveals || this.revealGone;
        }

        // The help line under the tick follows it both ways: the real start while ticked, a test run while unticked by
        // hand - neither while the tick is kept off (counting down, or "Reload the page" under it)
        const keptOff = this.revealCheckboxTarget.disabled;

        for (const help of this.element.querySelectorAll('[data-online-control-reveal-help]')) {
            help.hidden = help.dataset.onlineControlRevealHelp === 'real' ? !reveals : (reveals || keptOff);
        }
    }

    /**
     * "Reload the page to reveal the puzzle at GO" under a tick kept off for its list (refused, or a hash of another
     * stopwatch state) - shown only with the tick (`waiting`), the page itself never reloads
     */
    renderRevealReload() {
        const hint = this.element.querySelector('[data-online-control-reveal-reload]');

        if (hint !== null && this.hasRevealCheckboxTarget) {
            hint.hidden = !(this.revealCheckboxTarget.disabled && (this.revealRefused || this.revealHashStale));
        }
    }

    refusalText(code) {
        if (typeof this.textsValue[`refused_${code}`] === 'string') {
            return this.t(`refused_${code}`);
        }

        return this.t(typeof this.textsValue[`error_${code}`] === 'string' ? `error_${code}` : 'error_failed');
    }

    notify(text, kind) {
        const notice = this.noticeTarget;
        const problem = notice.querySelector('[data-online-control-problem]');

        // The Stage page's card: only what went wrong, in the site's notice - a start that went through is its clock
        if (problem !== null) {
            problem.textContent = kind === 'success' ? '' : text;
            notice.hidden = kind === 'success';

            return;
        }

        notice.textContent = text;
        notice.className = `alert mt-3 mb-0 py-2 alert-${kind}`;
        notice.hidden = false;
        window.clearTimeout(this.noticeTimer);

        if (kind === 'success') {
            this.noticeTimer = window.setTimeout(() => {
                notice.hidden = true;
            }, 6000);
        }
    }

    modal() {
        return this.hasEndDialogTarget ? Modal.getOrCreateInstance(this.endDialogTarget) : null;
    }

    changeFilter(event) {
        this.filter = event.target.value;
        // Another filter is another list - its own order at once
        this.shownOrder = null;
        this.video?.releaseOrder();
        this.renderGrid();
    }

    // ---------------------------------------------------------------- rendering

    tick() {
        this.renderClock();

        if (Date.now() - this.lastGridRender >= GRID_RENDER_MS) {
            this.renderGrid();
            this.renderStatus();
        }
    }

    render() {
        this.renderClock();
        this.renderGrid();
        this.renderStatus();
        this.renderBusy();
    }

    view() {
        const view = deriveView(this.state, this.clock.serverNow());

        return this.onStage ? countingDown(view) : view;
    }

    renderClock() {
        if (this.closed) {
            return;
        }

        const view = this.view();
        const screen = view.screen;

        if (this.hasRevealCheckboxTarget && this.tickedStart && !this.tickedStartRevealed) {
            this.noteRevealMoment(view);
        }

        let revealDrawn = false;

        if (screen !== this.shownScreen) {
            if (this.hasRevealCheckboxTarget) {
                // First drawn outside `waiting`: the page's reveal hash is of another stopwatch state (revealHashStale)
                if (this.shownScreen === null && screen !== 'waiting') {
                    this.revealHashStale = true;
                }

                // Back in `waiting` after this page's ticked start: out if its clock passed the reveal moment (a Reset
                // after the run), else still waiting (cancelled, or stopped/reset within the delay)
                if (this.shownScreen !== null && screen === 'waiting' && this.tickedStart) {
                    this.revealGone = this.revealGone || this.tickedStartRevealed;
                    this.tickedStart = false;
                    this.tickedStartRevealed = false;
                }

                // Drawn in `waiting`, or back in it - a start cancelled here, on the Round Stopwatch or in another tab,
                // or a test run reset: "Reveal … at GO" ticked - unless refused or of another state, then off with
                // "Reload the page"; nothing left to reveal: gone
                if (this.shownScreen === null || screen === 'waiting') {
                    this.giveRevealTickBack();
                }
            }

            this.shownScreen = screen;
            revealDrawn = true;
        }

        // The extra time after the limit (extra-time.md) is a phase of its own here: the screen stays `ended`, as on the
        // phones, while who is not done keeps going - End now, Review and the counts of a running round stay
        const phase = extraPhase(view);

        if (phase !== this.shownPhase) {
            if (this.shownPhase !== null && (phase === 'waiting') !== (this.shownPhase === 'waiting')) {
                this.rest();
            }

            this.shownPhase = phase;
            this.statusBadgeTarget.textContent = this.t(`status_${phase}`);
            this.statusBadgeTarget.className = `mng-pill online-control-state online-control-state--${phase}`;
            this.element.dataset.screen = phase;

            for (const element of this.element.querySelectorAll('[data-online-control-when]')) {
                element.hidden = !element.dataset.onlineControlWhen.split(' ').includes(phase);
            }

            revealDrawn = true;
        }

        // After the parts of a phase are shown: the reveal's own say comes last
        if (revealDrawn) {
            this.renderRevealGone();
        }

        let clock = formatClock(view.elapsedMs);
        // A round without a time limit has no limit line - and a limit never reads as 0 minutes
        let line = view.limitMs === null ? '' : this.tc('limit', Math.max(1, Math.round(view.limitMs / 60000)));

        if (screen === 'scheduled' || screen === 'countdown') {
            clock = formatClock(view.countdownMs, { ceil: true });
            const startsAt = this.t('starts_at', { time: this.zoned(view.startedAtMs), zone: this.zoneNameValue || this.timezoneValue });
            // On the Stage's card the clock beside it counts down already
            line = this.onStage ? startsAt : `${this.t('starts_in', { time: clock })} · ${startsAt}`;
        } else if (screen === 'running') {
            line = view.remainingMs === null ? '' : this.t('left', { time: formatClock(view.remainingMs, { ceil: true }) });
        } else if (phase === EXTRA) {
            // The total time runs on, as on the phones; under it how long the extra time still runs
            clock = formatClock(view.totalMs);
            line = this.t('extra_left', { time: extraLeftText(view.extraLeftMs) });
        } else if (screen === 'ended' && Number.isFinite(view.extraEndsAtMs)) {
            clock = formatClock(view.totalMs);
            line = this.t('extra_ended', { time: formatClock(view.totalMs) });
        } else if (screen === 'ended') {
            const time = { time: formatClock(view.elapsedMs) };
            line = view.endedBy === 'stop' ? this.t('ended_by_stop', time) : this.t('ended_by_limit', time);
        }

        if (this.clockTarget.textContent !== clock) {
            this.clockTarget.textContent = clock;
        }

        if (this.clockLineTarget.textContent !== line) {
            this.clockLineTarget.textContent = line;
        }

        this.renderSecretPlace(view);
    }

    noteOwnStart(started, reveals) {
        const count = this.state.secretAtStart?.count;
        const startedAtMs = this.state.round?.startedAtMs;

        if (!this.onStage || !started || !count || !this.hasRevealCheckboxTarget || !Number.isFinite(startedAtMs)) {
            return;
        }

        const delayMs = Number(this.revealCheckboxTarget.dataset.revealDelayMinutes ?? 0) * 60_000;
        this.ownStart = { count, startedAtMs, revealAtMs: reveals ? startedAtMs + delayMs : null };
    }

    /**
     * On the Stage's card, what the start does with the secret puzzles: a test start is marked as one for as long as it
     * counts, and from the tap until ten seconds after GO one line stands in the place of "Reveal … at GO" - as high as that
     * was, so nothing below moves under the host's finger around GO.
     */
    renderSecretPlace(view) {
        if (!this.onStage) {
            return;
        }

        const start = startOf(view, [this.state.secretAtStart, this.ownStart]);
        this.testMarkTarget.hidden = start === null || start.revealAtMs !== null;

        if (!this.hasSecretPlaceTarget) {
            return;
        }

        const place = this.secretPlaceTarget;
        const nowMs = this.clock.serverNow();
        const before = view.screen === 'scheduled' || view.screen === 'countdown';

        if (before) {
            this.secretPlaceKept ??= !this.revealGone;
        } else if (view.screen !== 'running' || nowMs >= view.startedAtMs + KEEP_AFTER_GO_MS) {
            this.secretPlaceKept = null;
        }

        const kept = this.secretPlaceKept === true;
        const waiting = view.screen === 'waiting' && !this.revealGone;

        if (waiting && !place.hidden) {
            this.secretPlaceHeight = place.offsetHeight || this.secretPlaceHeight;
        }

        const words = kept && this.secretLineTarget.dataset.kept === undefined ? secretWords(start, nowMs) : null;
        const text = words === null ? '' : this.tc(words.key, start.count, { minutes: words.minutes });
        place.style.minHeight = kept ? `${this.secretPlaceHeight}px` : '';
        place.hidden = !kept && !waiting;
        this.secretLineTarget.hidden = text === '';

        if (this.secretLineTarget.textContent !== text) {
            this.secretLineTarget.textContent = text;
        }
    }

    /**
     * "12:11:44" in the round's zone, as the page's head writes times (24 hours); with the day only when it is not today
     */
    zoned(ms) {
        try {
            const zone = this.timezoneValue || undefined;
            const time = new Intl.DateTimeFormat(this.localeValue || undefined, {
                timeZone: zone, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
            }).format(new Date(ms));
            const day = (at) => new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(at);

            if (day(new Date(ms)) === day(new Date(this.clock.serverNow()))) {
                return time;
            }

            return `${new Intl.DateTimeFormat(this.localeValue || undefined, { timeZone: zone, day: 'numeric', month: 'short' }).format(new Date(ms))}, ${time}`;
        } catch (e) {
            return new Date(ms).toISOString();
        }
    }

    freshness() {
        if (this.answeredServerNowMs === null && this.clock) {
            this.answeredServerNowMs = this.clock.serverNow();
        }

        return freshness({
            nowMs: Date.now(),
            lastAnswerAt: this.lastAnswerAt,
            staleAfterMs: STALE_AFTER_MS,
            connection: this.connection,
            serverNowMs: this.clock.serverNow(),
            answeredServerNowMs: this.answeredServerNowMs,
        });
    }

    renderBusy() {
        for (const button of this.actionButtonTargets) {
            button.disabled = this.busy || this.resting;
        }
    }

    /** Another button stands in the place just pressed (REST_MS) */
    rest() {
        this.resting = true;
        this.renderBusy();
        window.clearTimeout(this.restTimer);
        this.restTimer = window.setTimeout(() => {
            this.resting = false;
            this.renderBusy();
        }, REST_MS);
    }

    renderStatus() {
        if (this.closed) {
            return;
        }

        let text = '';

        if (this.connection !== 'ok') {
            text = this.t(`status_${this.connection}`);
        } else {
            const since = Date.now() - this.lastAnswerAt;
            text = since > STALE_AFTER_MS ? this.t('stale', { time: this.ago(since) }) : this.t('updated', { time: this.ago(since) });
        }

        // Stale: the line turns into a warning beside the state and the clock greys (the rows keep their last picture)
        this.element.classList.toggle('is-stale', this.freshness().stale);

        if (this.updatedTarget.textContent !== text) {
            this.updatedTarget.textContent = text;
        }

        this.presenceTarget.hidden = this.state.presenceAvailable !== false;
    }

    renderGrid() {
        if (this.closed) {
            return;
        }

        this.lastGridRender = Date.now();
        const fresh = this.freshness();
        // Stale: everybody as the last answer saw them - never "Offline" because the organiser's own page lost its line
        const serverNowMs = fresh.viewNowMs;
        const round = this.view();
        // The extra time runs (extra-time.md): rows, the summary and "Offline" read it as the running round's
        const phase = extraPhase(round);
        this.phase = phase;
        const participants = Array.isArray(this.state.participants) ? this.state.participants : [];
        const views = participants.map((participant) => ({
            participant,
            view: participantView(participant, { serverNowMs, startedAtMs: round.startedAtMs, endedAtMs: round.endedAtMs, extraEndsAtMs: round.extraEndsAtMs ?? null, detection: this.state.detection ?? 'off' }),
        }));

        const counts = countsOf(views.map((item) => item.view));
        this.renderCounts(counts);
        this.renderSummary(counts, phase, views, fresh.stale);
        this.renderStartReach(round, views);
        paintPairsToConfirm(this.element, this.state);
        paintStayingPeople(this.element, this.state);

        // The Stage page's card: the clock and the start, no list
        if (!this.hasGridTarget) {
            return;
        }

        // "Offline" lists exactly the people the number beside the clock counts (still to come and gone)
        const shown = views.filter((item) => (this.filter === 'offline' ? offlineToCome(item.view, phase) : matchesFilter(item.view, this.filter)));
        // With live video: the console's order, one page of it - held while the host is at the grid, so a tile never
        // moves under the pointer (console_video.js arrange()); without it the rows' order
        const drawn = this.video ? this.video.arrange(shown, views) : (this.rows ? this.ordered(shown, phase) : shown);
        const seen = new Set();
        const elements = [];

        for (const { participant, view, state } of drawn) {
            const id = participant.participantId;
            seen.add(id);
            let tile = this.tiles.get(id);

            if (!tile) {
                tile = this.rows ? this.createRow(participant) : this.createTile(participant);
                this.tiles.set(id, tile);
            }

            if (this.rows) {
                this.updateRow(tile, participant, view, state);
            } else {
                this.updateTile(tile, participant, view);
            }

            elements.push(tile.element);
        }

        if (this.rows) {
            this.foldDone(drawn, elements);
        }

        // In the answer's order (by name; the console's with live video; the rows' without it) - moved only when out of
        // place
        let previous = null;

        for (const element of elements) {
            const expected = previous === null ? this.gridTarget.firstElementChild : previous.nextElementSibling;

            if (expected !== element) {
                this.gridTarget.insertBefore(element, expected);
            }

            previous = element;
        }

        for (const [id, tile] of this.tiles) {
            if (!seen.has(id)) {
                this.video?.dropTile(tile);
                tile.element.remove();
                this.tiles.delete(id);
                this.openRows.delete(id);
            }
        }

        if (this.rows && !elements.includes(this.foldToggle?.element)) {
            this.foldToggle?.element.remove();
        }

        this.video?.afterGrid();

        const empty = shown.length === 0;
        this.emptyTarget.hidden = !empty;

        if (empty) {
            this.emptyTarget.textContent = participants.length === 0 ? this.t('empty') : this.t('empty_filter');
        }
    }

    /**
     * Before GO: how many of the phones online hold the start, and who does not yet - time to cancel, or to call them
     */
    renderStartReach(round, views) {
        const counting = round.screen === 'scheduled' || round.screen === 'countdown';

        if (!counting) {
            this.startReachTarget.hidden = true;
            this.startKnown = null;

            return;
        }

        if (this.startKnown?.startedAtMs !== round.startedAtMs) {
            this.startKnown = { startedAtMs: round.startedAtMs, since: performance.now() };
        }

        // The Stage page's answer has the numbers alone (event_round_clock): no names there
        const reach = this.state.startReach ? { ...this.state.startReach, missing: [] } : startReach(views.map(({ participant, view }) => ({ name: participant.name, view })));
        let text = this.t('start_reach', { have: reach.have, present: reach.present });

        if (reach.missing.length > 0 && performance.now() - this.startKnown.since >= NAME_MISSING_AFTER_MS) {
            const more = reach.missing.length - MISSING_NAMES;
            const names = reach.missing.slice(0, MISSING_NAMES).join(', ') + (more > 0 ? ` +${more}` : '');
            text += ` · ${this.t('start_missing', { names })}`;
        }

        this.startReachTarget.hidden = reach.present === 0;

        if (this.startReachTarget.textContent !== text) {
            this.startReachTarget.textContent = text;
        }
    }

    renderCounts(counts) {
        if (!this.hasCountsTarget) {
            return;
        }

        const items = [
            this.tc('count_entered', counts.entered),
            this.t('count_seen', { count: counts.seen }),
            this.t('count_ready', { count: counts.ready }),
            this.t('count_online', { count: counts.online }),
            ...(this.cameraValue ? [this.t('count_camera_off', { count: counts.cameraOff })] : []),
            this.t('count_finished', { count: counts.finished }),
            this.t('count_reported', { count: counts.reported }),
            ...(counts.ahead > 0 ? [this.t('summary_ahead', { count: counts.ahead })] : []),
        ];
        const key = items.join('|');

        if (this.countsKey === key) {
            return;
        }

        this.countsKey = key;
        this.countsTarget.replaceChildren(...items.map((text, index) => {
            const item = document.createElement('li');
            item.className = `list-inline-item online-control-count${index === 0 ? ' fw-semibold' : ''}`;
            item.textContent = text;

            return item;
        }));
    }

    /**
     * Beside the clock: before the start who is ready, from the start who has finished, of everybody entered; who is
     * offline. "Review · N" = the finishes nobody has confirmed yet
     */
    renderSummary(counts, screen, views, stale = false) {
        if (this.hasSummaryTarget) {
            const summary = summaryOf(counts, screen, views.map((item) => item.view), { stale, asksReady: this.asksReadyValue });
            const items = [[summary.key, this.t(`summary_${summary.key}`, { count: summary.count, of: summary.of })]];

            if (summary.offline === null) {
                // Not known while this page has no fresh answer: grey, never red
                if (screen !== 'ended') {
                    items.push(['unknown', this.t('summary_offline', { count: '?' })]);
                }
            } else if (summary.offline > 0) {
                items.push(['offline', this.t('summary_offline', { count: summary.offline })]);
            }

            if (summary.ahead > 0) {
                items.push(['ahead', this.t('summary_ahead', { count: summary.ahead })]);
            }

            // The extra time (extra-time.md): how many are still going - nothing is over before its end
            if (Number.isInteger(summary.stillGoing)) {
                items.push(['still_going', this.t('summary_still_going', { count: summary.stillGoing })]);
            }

            const key = JSON.stringify(items);

            if (this.summaryKey !== key) {
                this.summaryKey = key;
                this.summaryTarget.replaceChildren(...items.map(([kind, text]) => {
                    const item = document.createElement('li');
                    item.className = `online-control-summary-item online-control-summary-item--${kind}`;
                    item.textContent = text;

                    return item;
                }));
            }
        }

        const waiting = waitingForReview(views.map((item) => item.view));

        for (const target of this.reviewCountTargets) {
            const text = waiting > 0 ? `· ${waiting}` : '';

            if (target.textContent !== text) {
                target.textContent = text;
            }

            target.hidden = waiting === 0;
        }

        // After the end: "Publish results" is the solid button once nothing waits for a review, "Review" an outline
        const publishFirst = endedLeadsTo(waiting) === 'publish';

        if (this.hasEndedPublishTarget) {
            this.endedPublishTarget.hidden = !publishFirst;
        }

        if (this.hasEndedReviewTarget) {
            this.endedReviewTarget.classList.toggle('btn-primary', !publishFirst);
            this.endedReviewTarget.classList.toggle('btn-outline-primary', publishFirst);
        }
    }

    /**
     * The rows' order: whoever needs help first, the finished last - held while a row is open or was just touched
     */
    ordered(shown, screen) {
        const items = shown.map((item) => ({ ...item, state: rowState(item.view, item.participant, { screen, camera: this.cameraValue }) }));
        const byId = new Map(items.map((item) => [item.participant.participantId, item]));
        const hold = this.openRows.size > 0 || Date.now() - this.touchedAt < HOLD_ORDER_MS;
        this.orderHeld = hold && this.shownOrder !== null;
        const order = rowOrder(items.map((item) => ({ id: item.participant.participantId, group: item.state.group, urgency: item.state.urgency })), hold ? this.shownOrder : null);
        this.shownOrder = order;

        return order.map((id) => byId.get(id));
    }

    /**
     * The finished and reported rows folded behind one line at the end: "Done: 9" - a tap shows them
     */
    foldDone(drawn, elements) {
        const done = drawn.filter((item) => item.state.group === GROUP_DONE).length;
        // Folded only in the whole list - "Finished" shows them all at once
        const foldable = this.filter === 'all' && done > 0;

        // While the order is held nothing folds away or moves: a row that finished meanwhile stays where it is, and an
        // open row is never folded
        if (!this.orderHeld) {
            for (const item of drawn) {
                const id = item.participant.participantId;
                this.tiles.get(id).element.hidden = foldable && item.state.group === GROUP_DONE && !this.doneUnfolded && !this.openRows.has(id);
            }

            this.foldAt = drawn.findIndex((item) => item.state.group === GROUP_DONE);
        }

        if (!foldable || this.foldAt === undefined || this.foldAt < 0) {
            return;
        }

        if (!this.foldToggle) {
            const element = document.createElement('button');
            element.type = 'button';
            element.className = 'online-row-fold';
            const label = document.createElement('span');
            const icon = document.createElement('i');
            icon.setAttribute('aria-hidden', 'true');
            element.append(label, icon);
            element.addEventListener('click', () => {
                this.doneUnfolded = !this.doneUnfolded;
                this.renderGrid();
            });
            this.foldToggle = { element, label, icon };
        }

        this.foldToggle.label.textContent = this.t('row_done', { count: done });
        this.foldToggle.icon.className = `bi ${this.doneUnfolded ? 'bi-chevron-up' : 'bi-chevron-down'}`;
        this.foldToggle.element.setAttribute('aria-expanded', this.doneUnfolded ? 'true' : 'false');
        elements.splice(Math.min(this.foldAt, elements.length), 0, this.foldToggle.element);
    }

    createRow(participant) {
        const id = participant.participantId;
        const element = document.createElement('article');
        element.className = 'online-row';
        element.dataset.participantId = id;

        const head = document.createElement('button');
        head.type = 'button';
        head.className = 'online-row-head';
        head.setAttribute('aria-expanded', 'false');
        const name = document.createElement('span');
        name.className = 'online-row-name';
        const state = document.createElement('span');
        const time = document.createElement('span');
        time.className = 'online-row-time';
        const chevron = document.createElement('i');
        chevron.className = 'bi bi-chevron-down online-row-chevron';
        chevron.setAttribute('aria-hidden', 'true');
        head.append(name, state, time, chevron);

        const more = document.createElement('div');
        more.className = 'online-row-more';
        more.id = `online-row-more-${id}`;
        more.hidden = true;
        head.setAttribute('aria-controls', more.id);
        const chips = document.createElement('ul');
        chips.className = 'online-tile-chips list-unstyled';
        const finish = document.createElement('p');
        finish.className = 'online-tile-finish';
        more.append(chips, finish);
        element.append(head, more);

        head.addEventListener('click', () => {
            const open = more.hidden;
            more.hidden = !open;
            head.setAttribute('aria-expanded', open ? 'true' : 'false');
            element.classList.toggle('is-open', open);

            if (open) {
                this.openRows.add(id);
            } else {
                this.openRows.delete(id);
            }
        });

        return { element, head, name, state, time, chips, finish, key: null };
    }

    updateRow(row, participant, view, state) {
        const { chips, finish, finishKind } = this.facts(participant, view);
        let time = '';

        if (view.finished && !view.finishAfterEnd && view.finishElapsedMs !== null) {
            time = formatClock(view.finishElapsedMs);
        } else if (view.online === false && view.lastSeenAgoMs !== null && view.lastSeenAgoMs !== undefined) {
            time = this.t('tile_last_seen', { time: this.ago(view.lastSeenAgoMs) });
        }

        const key = JSON.stringify([participant.name, participant.country, state, time, chips, finish, finishKind]);

        if (row.key === key) {
            return;
        }

        row.key = key;
        row.element.dataset.readiness = view.readiness;
        row.element.dataset.finished = view.finished ? 'true' : 'false';
        row.element.dataset.state = state.word;
        row.name.replaceChildren(...this.nameNodes(participant));
        row.state.className = `online-chip online-chip--${state.kind} online-row-state`;
        row.state.textContent = this.t(`row_${state.word}`, { round: participant.staysOn ?? '' });
        row.time.textContent = time;
        this.drawChips(row.chips, chips);
        this.drawFinish(row.finish, finish, finishKind);
    }

    createTile(participant) {
        const element = document.createElement('article');
        element.className = 'online-tile';
        element.dataset.participantId = participant.participantId;

        const photo = document.createElement('div');
        photo.className = 'online-tile-photo';
        const image = document.createElement('img');
        image.alt = this.t('tile_photo_alt', { name: participant.name });
        image.decoding = 'async';
        image.hidden = true;
        const placeholder = document.createElement('span');
        placeholder.className = 'online-tile-no-photo';
        placeholder.textContent = this.t('tile_no_photo');
        photo.append(image, placeholder);
        // The simple timer takes no photos - no "No photo yet" box on every tile
        photo.hidden = !this.cameraValue;

        const body = document.createElement('div');
        body.className = 'online-tile-body';
        const name = document.createElement('h3');
        name.className = 'online-tile-name h6';
        const chips = document.createElement('ul');
        chips.className = 'online-tile-chips list-unstyled';
        const finish = document.createElement('p');
        finish.className = 'online-tile-finish';
        body.append(name, chips, finish);
        element.append(photo, body);

        const tile = { element, image, placeholder, name, chips, finish, photo: null, key: null };

        image.addEventListener('load', () => {
            image.hidden = false;
            placeholder.hidden = true;
        });
        image.addEventListener('error', () => {
            if (tile.photo) {
                tile.photo.failed = true;
            }
        });

        return tile;
    }

    updateTile(tile, participant, view) {
        this.video?.updateTile(tile, participant, view);

        if (photoChanged(tile.photo, participant.photo)) {
            tile.photo = { mediaId: participant.photo.mediaId, failed: false };
            tile.image.src = participant.photo.url;
        }

        const { chips, finish, finishKind } = this.facts(participant, view);
        const key = JSON.stringify([participant.name, participant.country, chips, finish, finishKind]);

        if (tile.key === key) {
            return;
        }

        tile.key = key;
        tile.element.dataset.readiness = view.readiness;
        tile.element.dataset.finished = view.finished ? 'true' : 'false';
        tile.name.replaceChildren(...this.nameNodes(participant));
        this.drawChips(tile.chips, chips);
        this.drawFinish(tile.finish, finish, finishKind);
    }

    /**
     * What a card or a row says of one person: the chips ([kind, text]) and the finish line
     */
    facts(participant, view) {
        const chips = [];

        if (view.ahead !== null) {
            return { chips: [['muted', this.t(`row_${view.ahead}_ahead`)]], finish: '', finishKind: null };
        }

        if (view.readiness === 'staying') {
            return { chips: [['info', this.t('row_staying', { round: participant.staysOn })]], finish: '', finishKind: null };
        }

        chips.push([{ ready: 'ok', waiting: 'warn', not_seen: 'bad' }[view.readiness], this.t(`tile_${view.readiness}`)]);

        if (view.online === true) {
            chips.push(['ok', `${this.t('tile_online')} · ${this.t('tile_last_seen', { time: this.ago(view.lastSeenAgoMs) })}`]);
        } else if (view.online === false) {
            chips.push(['bad', `${this.t('tile_offline')} · ${this.t('tile_last_seen', { time: this.ago(view.lastSeenAgoMs) })}`]);
        }

        if (this.cameraValue && view.camera !== 'unknown') {
            chips.push(view.camera === 'ok' ? ['ok', this.t('tile_camera_ok')] : ['bad', this.t('tile_camera_off')]);
        }

        if (view.hidden) {
            chips.push(['bad', this.t('tile_page_hidden')]);
        }

        if (view.clockQuality !== 'unknown') {
            chips.push([
                { good: 'ok', fair: 'warn', poor: 'bad' }[view.clockQuality],
                view.clockQuality === 'poor' ? this.t('tile_clock_poor', { ms: view.clockErrorMs }) : this.t('tile_clock', { ms: view.clockErrorMs }),
            ]);
        }

        if (view.pendingUploads > 0) {
            chips.push(['warn', this.tc('tile_uploads_pending', view.pendingUploads)]);
        }

        // A second phone or a laptop open on the same link - not the device holding the entry. Two devices paired with a
        // code are nothing unusual (venue.md §4)
        if (view.otherDevice) {
            chips.push(view.otherDevicePaired ? ['muted', this.t('tile_two_devices')] : ['warn', this.t('tile_other_device')]);
        }

        // The phone's finish detector (detection shadow / on) - "button only" when it can not run there
        if (view.detector === 'ready') {
            chips.push(['ok', this.t('tile_detector_ready')]);
        } else if (view.detector === 'loading') {
            chips.push(['warn', this.t('tile_detector_loading')]);
        } else if (view.detector === 'button_only') {
            chips.push(['warn', this.t('tile_detector_button_only')]);
        }

        if (participant.resultRemoved === true) {
            chips.push(['muted', this.t('tile_removed')]);
        } else if (view.confirmed) {
            chips.push(['ok', this.t('tile_confirmed')]);
        }

        // Came too late to be recorded by itself (OnlineLateReport, venue.md §4) - somebody decides in the review
        if (participant.waitsAfterRemoval === true) {
            // Finished (or reported the pieces) again after a host removed the result
            chips.push(['warn', this.t('tile_waits_removal')]);
        } else if (Number.isFinite(participant.waitsLateMs)) {
            chips.push(['warn', this.t('tile_waits_late', { late: formatDelay(participant.waitsLateMs) })]);
        } else if (participant.waitsForPictures === true) {
            chips.push(['warn', this.t('tile_waits_pictures')]);
        }

        // The extra time (extra-time.md): who stopped - at the limit or later -, and while it runs who is still going
        if ((view.stop ?? null) !== null) {
            chips.push(['info', this.t(view.stop.atLimit ? 'row_stopped_at_limit' : 'row_stopped_extra')]);
        } else if (this.phase === EXTRA && stillGoing(view)) {
            chips.push(['ok', this.t('row_still_going')]);
        }

        let finish = '';
        let finishKind = '';
        const clock = (ms) => (ms === null ? '' : formatClock(ms));

        if (view.finished) {
            if (view.finishAfterEnd) {
                finish = this.t('tile_finished_after_end');
            } else if (view.finishInExtraTime === true) {
                finish = this.t('tile_finished_extra', { time: clock(view.finishElapsedMs) });
            } else if (view.finishSource === 'detection') {
                finish = this.t('tile_finished_detected', { time: clock(view.finishElapsedMs) });

                if (view.tapElapsedMs !== null) {
                    finish += ` · ${this.t('tile_tap_at', { time: clock(view.tapElapsedMs) })}`;
                }
            } else {
                finish = this.t('tile_finished', { time: clock(view.finishElapsedMs) });

                // Raised hands detected before the tap - both moments for the moderator
                if (view.detectedElapsedMs !== null) {
                    finish += ` · ${this.t('tile_detected_at', { time: clock(view.detectedElapsedMs) })}`;
                }
            }

            finishKind = view.finishAfterEnd ? 'warn' : 'ok';
        } else if (view.reported) {
            finish = view.reported.measure === 'placed'
                ? this.tc('tile_reported_placed', view.reported.pieces)
                : this.tc('tile_reported_left', view.reported.pieces);
            finishKind = 'info';
        }

        return { chips, finish, finishKind };
    }

    nameNodes(participant) {
        const name = document.createElement('span');
        name.textContent = participant.name;
        const nodes = [];

        if (typeof participant.country === 'string' && /^[a-z]{2}$/.test(participant.country)) {
            const flag = document.createElement('span');
            flag.className = `fi fi-${participant.country} shadow-custom me-1`;
            flag.setAttribute('aria-hidden', 'true');
            nodes.push(flag);
        }

        nodes.push(name);

        return nodes;
    }

    drawChips(list, chips) {
        list.replaceChildren(...chips.map(([kind, text]) => {
            const chip = document.createElement('li');
            chip.className = `online-chip online-chip--${kind}`;
            chip.textContent = text;

            return chip;
        }));
    }

    drawFinish(element, finish, finishKind) {
        element.textContent = finish;
        element.className = `online-tile-finish${finishKind ? ` online-tile-finish--${finishKind}` : ''}`;
        element.hidden = finish === '';
    }
}
