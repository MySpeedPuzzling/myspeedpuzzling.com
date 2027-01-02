import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { visit } from '@hotwired/turbo';
import { haptic } from '../haptics.js';
import { disposeBootstrapInstance } from '../left_page_release.js';
import { ask } from '../question.js';
import { dateLocale } from '../date_locale.js';
import { ScreenWakeLock } from '../online/wake_lock.js';
import { isLive } from '../live_stream.js';
import { beganAt, createPartyAsker, createServerClock } from '../stopwatch_party.js';
import { createSharedClock, keptServerClock } from '../stopwatch_shared_clock.js';
import { createTapLag } from '../stopwatch_tap_lag.js';
import {
    browserRandomBytes,
    elapsedAt,
    onSharedAnswer,
    readAnchor,
    saveAnchor,
    sendWaitingSharedTaps,
    sharedOutbox,
    startingState,
    stopwatchOutbox,
    takeCarriedStart,
    uuidv7,
} from '../stopwatch_sync.js';
import { undoTextZoom } from '../stopwatch_text_zoom.js';

// Milestone labels are player names: whatever a player typed is escaped before it goes into innerHTML
const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));

// "Sending…" only for a tap not through after this long - a tap sent at once shows nothing (no blip)
const SYNC_SHOW_AFTER_MS = 1500;
const SYNC_SAVED_SHOWN_MS = 2500;
// "Back to 0:00 for everybody" is there that long after the start (StopwatchCommonStart::SECONDS_TO_GO_BACK)
const MISTAKE_SHOWN_MS = 60_000;
// Reset waits this long for the server before it opens a fresh stopwatch (the outbox keeps the reset anyway)
const RESET_WAIT_MS = 4000;
// One clock on several phones: somebody is in the middle of something when the page should be drawn again, so a moment later
const BUSY_WAIT_MS = 1000;

/**
 * The player's stopwatch (docs/features/stopwatch.md). Precision first: every tap reads the clock as its first statement,
 * the screen changes at once and nothing waits for the network - the tap goes into the outbox (stopwatch_sync.js), which
 * keeps it on the phone and sends it, in order, whenever it can. Asked "X is still running" (another stopwatch runs),
 * the answer's tap is the moment for both: the other one stops and this one starts at the same instant.
 *
 * One clock on several phones (`shared`) keeps nothing of its own: it goes by the server's answers and by the taps still on their way
 * (stopwatch_shared_clock.js). A tap is the same as ever, the clock first and no waiting; only what comes after it goes to `_shared`.
 *
 * The apps' lock screen card (native_live_card_controller.js) only hears what was done, after the outbox has it: `_tell()`. A tap
 * the app noted (voice, a tile, the card's Continue) comes back as `live-card:tap` with its moment and goes the way of a finger.
 */
export default class extends Controller {
    static targets = [
        'hours', 'minutes', 'seconds',
        'startBtn', 'pauseBtn', 'resumeBtn', 'finishBtn', 'finishLink',
        'nameDisplay', 'nameInput', 'titleText', 'header',
        'pickCompact', 'puzzleAsk', 'puzzleChange', 'puzzlePicker', 'puzzleError',
        'switchDialog', 'switchTitle', 'switchText', 'switchPauseBtn', 'switchKeepBtn',
        'syncStatus', 'syncText', 'syncRetry', 'syncAnnounce',
        'milestoneBar', 'milestoneLabel', 'milestoneProgress', 'milestoneAvatar', 'favoriteIcon',
        'wakeLockToggle', 'wakeLockCheckbox',
        'otherStopwatches',
        'rankDisplay',
        'nameInstead', 'people', 'peopleLink', 'peopleWhen', 'prepared', 'tapLag',
        'timer', 'countdown', 'getReady', 'code', 'mistake',
        'keyboardHint', 'late', 'lateAnnounce', 'lateGoesTo', 'lateIsRight', 'lateStoppedAt', 'leave',
    ];

    static values = {
        status: String,
        stopwatchId: String,
        totalMilliseconds: Number,
        lastStart: String,
        lapCount: Number,
        serverNow: String,
        startUrl: String,
        puzzleId: String,
        finishUrlTemplate: String,
        resetUrl: String,
        pageUrlTemplate: String,
        milestones: Array,
        soloTimes: Array,
        fallbackTitle: String,
        labelSolvedTimes: String,
        labelCurrentRanking: String,
        labelDeleteConfirm: String,
        labelDelete: String,
        labelRunning: String,
        labelPaused: String,
        labelSwitchOne: String,
        labelSwitchMany: String,
        labelSwitchTextContinue: String,
        labelSwitchTextContinueMany: String,
        labelSwitchTextStart: String,
        labelSwitchTextStartMany: String,
        labelSwitchPauseContinue: String,
        labelSwitchPauseStart: String,
        labelSwitchKeep: String,
        labelSwitchKeepMany: String,
        labelSyncNotSent: String,
        labelSyncOffline: String,
        labelSyncOfflineIdle: String,
        labelSyncWaiting: String,
        labelSyncSending: String,
        labelSyncSaved: String,
        labelSyncDropped: String,
        labelSyncFinishWaits: String,
        labelNeedsConnection: String,
        // A stopwatch for several people (docs/features/stopwatch.md "Together") - nothing of it is there while it is switched off
        puzzleBeforeStart: Boolean,
        puzzleUrlTemplate: String,
        newUrl: String,
        lastEnd: String,
        whenTexts: Object,
        // Everybody at their own pace: the start lies this many seconds after the tap
        countdown: Number,
        // The player switched "Display always on" off here: Start and Continue leave it off (kept by Turbo's Back)
        screenMaySleep: Boolean,
        // One clock on several phones: what the server said when it drew the page
        shared: Object,
    };

    connect() {
        this._outbox = stopwatchOutbox();
        this._serverOffset = this._calculateServerOffset();
        this._rafId = null;
        this._wakeLock = new ScreenWakeLock({ onChange: () => this._showWakeLock() }).attach();
        this._askedOnceMore = false;
        this._onAwayOrBack = () => {
            this._askedOnceMore = false;
            this._tellHeldStart();
        };
        this._onTap = (event) => this._askWithTap(event);
        document.addEventListener('visibilitychange', this._onAwayOrBack);
        document.addEventListener('pointerup', this._onTap);
        this._currentMilestoneIndex = 0;
        this._lastRank = null;
        this._asking = false;
        this._switchDecide = null;
        this._syncTimers = [];
        this._syncTick = null;
        this._syncProblemShown = false;
        this._droppedSeen = this._outbox.state().dropped;
        this._note = null;
        this._noteTimer = null;
        this._rowsTick = null;
        this._savedUntil = 0;
        this._announced = '';
        this._beginTimer = null;
        this._mistakeTimer = null;
        this._countdownShown = null;
        this._isLeaving = false;
        this._backToZeroId = null;
        this._shared = null;

        if (this.hasSharedValue) this._openShared();

        this._restoreState();
        this._rows = this._readShelf();
        this._rows.forEach((entry) => this._renderRow(entry));
        this._tickRunningRows();

        this._updateButtons();
        this._hideWakeLockIfUnsupported();
        undoTextZoom(this.hoursTarget.parentElement);
        this._initRankDisplay();

        if (this.statusValue === 'running') {
            this._startRaf();
            this._keepScreenOn();
        } else {
            this._renderTime(this._totalPreviousMs);
        }

        this._waitForBegin();
        this._initMilestones();

        this._onSwitchHidden = () => {
            // Closed without an answer (Cancel, Escape, the Android Back): nothing happens
            this._asking = false;
            this._switchDecide = null;
        };
        if (this.hasSwitchDialogTarget) {
            this.switchDialogTarget.addEventListener('hidden.bs.modal', this._onSwitchHidden);
        }

        this._unsubscribeSync = this._outbox.subscribe(() => this._renderSync(this._syncState()));
        this._onOnlineChange = () => this._renderSync(this._syncState());
        window.addEventListener('online', this._onOnlineChange);
        window.addEventListener('offline', this._onOnlineChange);
        this._renderSync(this._syncState());
        this._outbox.drain();
        sendWaitingSharedTaps();
        this._followShared();

        // A tap from before the card's script was there is told as one, once. So is a start this phone slept through on the page that
        // waits for it (stopwatch_waiting_controller.js)
        this._heldStart = false;
        this._untoldTap = !document.documentElement.hasAttribute('data-turbo-preview')
            && takeCarriedStart(sessionStorage, this.stopwatchIdValue) && this.statusValue === 'running';
        this._onCardReady = () => this._tellWhatIsShown();
        this._onNotedTap = (event) => this._doNotedTap(event);
        document.addEventListener('live-card:ready', this._onCardReady);
        document.addEventListener('live-card:tap', this._onNotedTap);
        this._tellWhatIsShown();

        this._swallowSpaceKeyUp = false;
        this._keyDownHandler = (event) => this._onKeyDown(event);
        this._keyUpHandler = (event) => this._onKeyUp(event);
        document.addEventListener('keydown', this._keyDownHandler);
        document.addEventListener('keyup', this._keyUpHandler);
    }

    disconnect() {
        this._stopRaf();
        this._wakeLock.release();
        this._wakeLock.detach();
        document.removeEventListener('visibilitychange', this._onAwayOrBack);
        document.removeEventListener('pointerup', this._onTap);
        this._unsubscribeSync?.();
        this._leaveShared();
        this._clearSyncTimers();
        window.clearTimeout(this._noteTimer);
        window.clearTimeout(this._beginTimer);
        window.clearTimeout(this._mistakeTimer);
        window.clearInterval(this._rowsTick);
        window.removeEventListener('online', this._onOnlineChange);
        window.removeEventListener('offline', this._onOnlineChange);
        document.removeEventListener('live-card:ready', this._onCardReady);
        document.removeEventListener('live-card:tap', this._onNotedTap);
        document.removeEventListener('keydown', this._keyDownHandler);
        document.removeEventListener('keyup', this._keyUpHandler);

        if (this.hasPuzzlePickerTarget) {
            disposeBootstrapInstance(Modal.getInstance(this.puzzlePickerTarget));
        }

        if (this.hasSwitchDialogTarget) {
            this.switchDialogTarget.removeEventListener('hidden.bs.modal', this._onSwitchHidden);
            disposeBootstrapInstance(Modal.getInstance(this.switchDialogTarget));
        }
    }

    // --- State: the server's, what this phone showed, the taps not sent yet ---

    _restoreState() {
        if (this._shared) {
            // What this phone kept of it while it was its own says nothing any more
            saveAnchor(localStorage, this.stopwatchIdValue, null, Date.now());
            this._applyState(this._shared.state());
            this._stoppedAt = this.statusValue === 'paused' ? this._shared.tappedAt() : null;

            return;
        }

        let id = this.stopwatchIdValue;
        const server = {
            status: this.statusValue || '',
            laps: this.lapCountValue,
            totalMs: this.totalMillisecondsValue,
            // The server's moment on this phone's clock (moved by the page's own delay - the anchor is exact)
            lastStartAt: this.statusValue === 'running' && this.lastStartValue
                ? new Date(this.lastStartValue).getTime() + this._serverOffset
                : null,
        };

        // A fresh page while a Start of this kind is still on its way (the page was reloaded before it got through)
        if (!id) {
            const pendingStart = this._outbox.items()
                .filter((item) => item.action === 'start' && (item.body?.puzzleId ?? '') === (this.puzzleIdValue || ''))
                .pop();

            if (pendingStart) {
                id = pendingStart.stopwatchId;
                this.stopwatchIdValue = id;
                this._updateFinishLink();
            }
        }

        let state = server;
        if (id) {
            state = startingState(server, readAnchor(localStorage, id), this._outbox.pendingFor(id));
        }

        if (state.status === 'gone') {
            // Reset on this phone, not through yet: a fresh stopwatch
            this.stopwatchIdValue = '';
            state = { status: '', laps: 0, totalMs: 0, lastStartAt: null };
        }

        this._applyState(state);

        if (state.status === 'paused') {
            const lastStop = this._outbox.pendingFor(id).filter((item) => item.action === 'pause').pop();
            this._stoppedAt = lastStop?.at ?? (this.lastEndValue ? new Date(this.lastEndValue).getTime() + this._serverOffset : null);
        }

        // What this page shows becomes the anchor: a reload (picking the puzzle) goes on from exactly this
        if (this.stopwatchIdValue && this.statusValue) {
            this._saveAnchor(Date.now());
        }
    }

    _applyState(state) {
        this.statusValue = state.status;
        this._lapCount = state.laps;
        this._totalPreviousMs = state.totalMs;
        this._lastStartTimestamp = state.status === 'running' ? state.lastStartAt : null;
    }

    _currentState() {
        return {
            status: this.statusValue,
            laps: this._lapCount,
            totalMs: this._totalPreviousMs,
            lastStartAt: this._lastStartTimestamp,
        };
    }

    _saveAnchor(nowMs) {
        if (!this.stopwatchIdValue || this._shared) return;
        saveAnchor(localStorage, this.stopwatchIdValue, this._currentState(), nowMs);
    }

    // --- Taps: the clock first, the screen at once, the outbox after ---

    start() {
        const tappedAt = Date.now();
        // The apps' haptic tap (native-chrome.md WP17) - nothing on the web
        haptic('light');

        if ((this.statusValue && this.statusValue !== 'not_started') || this._asking || this._shared?.isResting(tappedAt)) return;

        this._decide(null, tappedAt, { title: null }, (at) => this._startAt(at));
    }

    pause() {
        const tappedAt = Date.now();
        haptic('light');

        // While it counts down there is nothing to stop: a double tap on Start does not end it at 0:00
        if (!this.stopwatchIdValue || this.statusValue !== 'running' || this._isCountingDown(tappedAt) || this._shared?.isResting(tappedAt)) return;

        this._pauseAt(tappedAt);
    }

    resume() {
        const tappedAt = Date.now();
        haptic('light');

        if (!this.stopwatchIdValue || this.statusValue !== 'paused' || this._asking || this._shared?.isResting(tappedAt)) return;

        this._decide(this.stopwatchIdValue, tappedAt, { title: this._currentTitle() }, (at) => this._resumeAt(at));
    }

    _startAt(at) {
        if (this._shared) {
            this._tapShared('start', at);

            return;
        }

        // A prepared one is there already: started by its own id it stays one stopwatch, with its people
        const isPrepared = this.statusValue === 'not_started' && this.stopwatchIdValue !== '';
        const stopwatchId = isPrepared ? this.stopwatchIdValue : uuidv7(at, browserRandomBytes);

        this.stopwatchIdValue = stopwatchId;
        // With others the start lies some seconds ahead, and every phone counts down to it
        const lead = this.countdownValue * 1000;
        this._applyState({ status: 'running', laps: 1, totalMs: 0, lastStartAt: at + lead });
        this._updateFinishLink();
        this._updateButtons();
        this._startRaf();
        this._keepScreenOn();
        this._saveAnchor(at);

        this._outbox.add({ action: 'start', stopwatchId, at, body: { puzzleId: this.puzzleIdValue || null }, ...(lead > 0 ? { lead } : {}) });

        // The address of this stopwatch: a reload comes back to it (not to a fresh one, nor "New stopwatch")
        history.replaceState(history.state, '', this._pageUrl(stopwatchId));

        if (lead > 0) {
            this._waitForBegin();

            return;
        }

        this._tell('started', stopwatchId, this._currentState(), at);
    }

    // --- One clock on several phones (docs/features/stopwatch.md "The same clock") ---

    _openShared() {
        const { clock, me } = this.sharedValue;
        // Turbo's Back shows the same element much later: how far apart the clocks are stays what it was when it was drawn
        const drawnAt = beganAt(this.element, clock.serverNowMs, Date.now() + clock.serverNowMs);
        this._serverClock = createServerClock(keptServerClock(sessionStorage));
        this._shared = createSharedClock({
            clock,
            me,
            pageOffsetMs: clock.serverNowMs - drawnAt,
            serverClock: this._serverClock,
            outbox: sharedOutbox(),
            storage: localStorage,
            now: () => Date.now(),
            newId: (at) => uuidv7(at, browserRandomBytes),
            onChange: () => this._showShared(),
            onNotCounted: (stop) => this._sayNotCounted(stop),
            onSaved: () => this._goOnFrom(this.stopwatchIdValue, this.stopwatchIdValue),
            onLedOn: (nextId) => this._goOnFrom(this.stopwatchIdValue, nextId),
            onOtherPage: () => this._drawAgainSoon(),
        });
    }

    // Hears the others, once the page shows its own clock
    _followShared() {
        if (!this._shared || this._isLeaving) return;

        this._asker = createPartyAsker({
            url: () => this.sharedValue.askUrl,
            fetchFn: (url, options) => window.fetch(url, options),
            now: () => Date.now(),
            setTimer: (callback, ms) => window.setTimeout(callback, ms),
            clearTimer: (timer) => window.clearTimeout(timer),
            isLive,
            isHidden: () => document.visibilityState === 'hidden',
            random: Math.random,
            serverClock: this._serverClock,
            onState: (answer) => {
                if (!this._shared.hearAnswer(answer)) this._asker?.askNow();
                this._followServerClock();
            },
            // Deleted, left on another phone, taken out: the server says it in one sentence
            onGone: () => this._goOnFrom(this.stopwatchIdValue, this.stopwatchIdValue),
        });
        this._onSharedMessage = (event) => {
            if (event.detail?.type !== 'stopwatch' || event.detail.stopwatchId !== this.stopwatchIdValue) return;

            this._noteTapLag('news', event.detail.tappedAtMs);
            this._asker.askNow();
        };
        this._onSharedAsk = () => this._asker.askNow();
        this._onSharedRhythm = () => this._asker.rhythmChanged();
        this._onSharedVisibility = () => {
            this._watchingSince = Date.now();
            document.visibilityState === 'hidden' ? this._asker.rhythmChanged() : this._asker.askNow();
        };
        // Somebody added or taken out in the window over this page
        this._onSharedSent = (event) => event.detail?.success && this._asker.askNow();
        this._watchingSince = Date.now();
        this._tapLag = this.hasTapLagTarget ? createTapLag(sessionStorage) : null;
        this._listenToOthers('addEventListener');
        this._unfollow = [
            onSharedAnswer((answer) => {
                this._serverClock.heard(answer.data.clock?.serverNowMs ?? Date.now(), answer.sentAt, answer.heardAt);
                this._shared?.hearTap(answer);
                this._followServerClock();
            }),
            sharedOutbox().subscribe((state) => {
                // Refused: they are not in it any more, and the answer to this question says so
                if (state.dropped > this._sharedDropped) {
                    this._sharedDropped = state.dropped;
                    this._asker?.askNow();
                }

                this._renderSync(this._syncState());
            }),
        ];
        this._sharedDropped = sharedOutbox().state().dropped;
        this._asker.start();
    }

    _listenToOthers(how) {
        document[how]('mercure:message', this._onSharedMessage);
        document[how]('mercure:open', this._onSharedAsk);
        document[how]('mercure:lost', this._onSharedRhythm);
        document[how]('visibilitychange', this._onSharedVisibility);
        document[how]('msp:shown-again', this._onSharedAsk);
        document[how]('turbo:submit-end', this._onSharedSent);
        window[how]('online', this._onSharedAsk);
    }

    // Nothing is heard any more. What the clock shows stays, for a page that is on its way out
    _leaveShared() {
        if (!this._asker) return;

        this._asker.stop();
        this._asker = null;
        this._shared?.close();
        this._listenToOthers('removeEventListener');
        this._unfollow.forEach((unfollow) => unfollow());
        window.clearTimeout(this._drawAgainTimer);
        window.clearInterval(this._lateTick);
        this._lateTick = null;
    }

    // "Leave this stopwatch" is on its way: once it is through the server says 404, and that would open the address they are leaving
    leaves() {
        this._asker?.stop();
    }

    stays(event) {
        if (event.detail.success === false) this._asker?.start();
    }

    _tapShared(action, at) {
        if (!this._shared.tap(action, at, action === 'stop' ? elapsedAt(this._currentState(), at) : null)) {
            return;
        }

        this._drawShared();
        this._tell(action === 'stop' ? 'stopped' : 'started', this.stopwatchIdValue, this._currentState(), at);
    }

    keepGoing() {
        haptic('light');

        if (this._shared?.isAsking() && !this._shared.isResting(Date.now()) && this._shared.keepGoing()) {
            this._drawShared();
            this._tell('started', this.stopwatchIdValue, this._currentState(), this._lastStartTimestamp);
        }
    }

    stopWasRight() {
        if (!this._shared || this._shared.isResting(Date.now())) return;

        this._shared.stopWasRight();
        this._updateButtons();
        this.resumeBtnTarget.focus({ preventScroll: true });
    }

    // Somebody else's tap, or what the server made of one of this phone: shown, and only then told to the card
    _showShared() {
        const before = this._currentState();
        this._drawShared();
        const after = this._currentState();

        // To the card an older state is no news. Here it is: a tap of this phone did not count
        if (after.laps < before.laps || (after.laps === before.laps && before.status === 'paused' && after.status === 'running')) {
            this._tell('over', this.stopwatchIdValue);
        }

        // A start of this phone that the card has not heard of yet is told as one. What others did is only what the page shows now
        if (this._shared.shown().tappedBy !== this.sharedValue.me) {
            this._noteTapLag('screen', this._shared.shown().tappedAtMs);
            this._heldStart = false;
            this._untoldTap = false;
        }

        this._tellWhatIsShown();
    }

    _drawShared() {
        this._applyState(this._shared.state());
        this._stoppedAt = this.statusValue === 'paused' ? this._shared.tappedAt() : null;

        this._renderTime(this._getElapsedMs());

        if (this.statusValue === 'running') {
            this._startRaf();
            this._keepScreenOn();
        } else {
            this._stopRaf();
            this._wakeLock.release();
        }

        this._updateButtons();
    }

    // Each answer says a little better how far apart the two clocks are
    _followServerClock() {
        if (this._shared && this._asker && this.statusValue === 'running') this._applyState(this._shared.state());
    }

    // For admins: how long a tap of somebody else needed to this phone (stopwatch_tap_lag.js)
    _noteTapLag(until, tappedAtMs) {
        const { tappedBy, tappedAtMs: shownAtMs } = this._shared.shown();

        // The news of a tap comes to who tapped too
        if (!this._tapLag || !tappedAtMs || (tappedBy === this.sharedValue.me && Math.abs(shownAtMs - tappedAtMs) < 50)) return;

        const offset = this._shared.offsetMs();
        this._tapLag.note(until, tappedAtMs, Date.now() + offset, this._watchingSince + offset);
        this.tapLagTarget.textContent = this._tapLag.words();
    }

    _nameOf(key) {
        return this.sharedValue.names[key] ?? null;
    }

    /** @returns {?string} "Started by Eva, 14:05". Null: nobody is known, the moment alone is said */
    _whoTapped(time, locale) {
        const { texts, me } = this.sharedValue;
        const { tappedBy, keepsGoing } = this._shared.shown();
        const at = this._shared.tappedAt();
        const name = this._nameOf(tappedBy);

        // What the clock showed: the question above goes by it, and by no time of day
        if (this._shared.isAsking()) {
            return (name === null ? texts.stoppedClockNobody : texts.stoppedClock).replace('%time%', () => this._clockInWords(this._totalPreviousMs)).replace('%name%', () => name);
        }

        // Its moment is that of the Stop, maybe twenty minutes ago: beside "continued" it would read like a mistake
        if (this.statusValue === 'running' && keepsGoing) {
            return tappedBy === me ? texts.keptGoingByYou : (name === null ? texts.keptGoing : texts.keptGoingBy.replace('%name%', () => name));
        }

        if (at === null || (tappedBy !== me && name === null)) return null;

        const action = this.statusValue === 'running' ? (this._lapCount > 1 ? 'continuedBy' : 'startedBy') : 'stoppedBy';
        const isToday = this.statusValue === 'running' || new Date(at).toDateString() === new Date(Date.now()).toDateString();

        return texts[tappedBy === me ? `${action}You` : action]
            .replace('%time%', () => (isToday ? time(at) : new Intl.DateTimeFormat(locale, { dateStyle: 'medium' }).format(at)))
            .replace('%name%', () => name);
    }

    // A Stop that came late has taken minutes off this clock: the question, in the place of the buttons
    _renderLate() {
        if (!this.hasLateTarget) return;

        const isAsking = this._shared.isAsking();
        this._toggleTarget('late', isAsking);
        // The keys do nothing while it is asked
        this._toggleTarget('keyboardHint', !isAsking);

        if (!isAsking) {
            this.lateAnnounceTarget.textContent = '';
            window.clearInterval(this._lateTick);
            this._lateTick = null;

            return;
        }

        const { texts } = this.sharedValue;
        const name = this._nameOf(this._shared.shown().tappedBy);
        const stoppedAt = this._clockInWords(this._totalPreviousMs);
        const minutes = Math.round((Date.now() - this._shared.tappedAt()) / 60_000);
        const ago = new Intl.RelativeTimeFormat(document.documentElement.lang || 'en');
        this.lateIsRightTarget.textContent = name === null ? texts.stopIsRightNobody : texts.stopIsRight.replace('%name%', () => name);
        this.lateStoppedAtTarget.textContent = `${stoppedAt}, ${minutes < 60 ? ago.format(-minutes, 'minute') : ago.format(-Math.round(minutes / 60), 'hour')}`;
        this.lateGoesToTarget.textContent = texts.goesTo.replace('%time%', () => this._clockInWords(this._shared.totalIfKeptGoing(Date.now())));
        // For a screen reader, once: the same words every second are no change
        const said = `${this._whoTapped(null, null)}. ${texts.wentBack}`;
        if (this.lateAnnounceTarget.textContent !== said) this.lateAnnounceTarget.textContent = said;
        // The clock it would go to counts on, and after ten minutes nobody is asked any more
        this._lateTick ??= window.setInterval(() => (this._shared.isAsking() ? this._renderLate() : this._updateButtons()), 1000);
    }

    _sayNotCounted({ tappedBy, totalMs, shownMs }) {
        const [time, shown] = [totalMs, shownMs].map((ms) => this._clockInWords(ms));

        // Both stopped it in the same second
        if (time === shown) return;

        const { texts } = this.sharedValue;
        const name = this._nameOf(tappedBy);
        this._showNote((name === null ? texts.notCountedNobody : texts.notCounted).replace('%time%', () => time).replace('%shown%', () => shown).replace('%name%', () => name));
    }

    // Another name, another puzzle, somebody new: the server draws the page again, it knows what this player may see. Not under somebody's
    // hands, and a name written here is on the page already
    _drawAgainSoon() {
        if (this._isRenamedHere) {
            this._isRenamedHere = false;
            this._shared.isDrawn();

            return;
        }

        window.clearTimeout(this._drawAgainTimer);

        if (this._isBusy()) {
            this._drawAgainTimer = window.setTimeout(() => this._drawAgainSoon(), BUSY_WAIT_MS);

            return;
        }

        this._leaveShared();
        visit(this._pageUrl(this.stopwatchIdValue), { action: 'replace' });
    }

    _isBusy() {
        return this._asking || navigator.onLine === false || this._syncState().pending > 0 || document.visibilityState === 'hidden'
            || (this.hasNameInputTarget && !this.nameInputTarget.classList.contains('d-none'))
            || document.querySelector('.modal.show, dialog[open], .dropdown-menu.show, .desk-panel.is-open, .offcanvas.show') !== null;
    }

    // --- 3, 2, 1: the start everybody has in common ---

    // Only each their own time has a common start to wait for. On a clock several phones share the moment of a start is worked out from two
    // clocks and may lie a millisecond ahead: Stop would stay away
    _isCountingDown(nowMs = Date.now()) {
        return this._shared === null && this.statusValue === 'running' && this._lastStartTimestamp !== null && nowMs < this._lastStartTimestamp;
    }

    // The clock begins by the moment, not by what was drawn: a phone that slept is right again at once. The card on the lock screen is
    // told then, not at the tap: it would count from a moment still to come
    _waitForBegin() {
        window.clearTimeout(this._beginTimer);
        this._beginTimer = null;

        if (this._isCountingDown()) {
            this._beginTimer = window.setTimeout(() => {
                if (this._isCountingDown()) {
                    this._waitForBegin();

                    return;
                }

                this._beginTimer = null;
                this._updateButtons();
                this._tellStart();
            }, this._lastStartTimestamp - Date.now());
        }

        this._renderMistake();
    }

    // The first second says only "Get ready": the time the others' phones need to hear of it
    _renderCountdown() {
        if (!this.hasCountdownTarget) return;

        const left = this._isCountingDown() ? Math.ceil((this._lastStartTimestamp - Date.now()) / 1000) : 0;
        const shown = left > 3 ? this.countdownTarget.dataset.getReady : (left > 0 ? String(left) : '');

        if (shown === this._countdownShown) return;

        this._countdownShown = shown;
        this.countdownTarget.textContent = shown;
        this.countdownTarget.classList.toggle('stopwatch-countdown--words', left > 3);
        this.timerTarget.classList.toggle('is-counting-down', left > 0);
        // For the second the large place says the same words this line is only heard
        this.getReadyTarget.classList.toggle('stopwatch-get-ready--heard', left > 3);
    }

    // Started by mistake? Only while the server would still do it
    _renderMistake() {
        window.clearTimeout(this._mistakeTimer);

        if (!this.hasMistakeTarget) return;

        const left = this.statusValue === 'running' && this._lapCount === 1 && !this._isCountingDown()
            ? this._lastStartTimestamp + MISTAKE_SHOWN_MS - Date.now()
            : 0;
        this.mistakeTarget.classList.toggle('d-none', left <= 0);

        if (left > 0) {
            this._mistakeTimer = window.setTimeout(() => this._renderMistake(), left);
        }
    }

    _pauseAt(at) {
        if (this._shared) {
            this._tapShared('stop', at);

            return;
        }

        const elapsedMs = elapsedAt(this._currentState(), at);
        // The time saved is what the stopwatch shows - whenever the server hears of it
        const shownTotalMs = Math.floor(elapsedMs);
        const lap = this._lapCount;

        this._stopRaf();
        this._stoppedAt = at;
        this._applyState({ status: 'paused', laps: lap, totalMs: shownTotalMs, lastStartAt: null });
        this._updateButtons();
        this._renderTime(shownTotalMs);
        this._wakeLock.release();
        this._saveAnchor(at);

        this._outbox.add({ action: 'pause', stopwatchId: this.stopwatchIdValue, at, body: { shownTotalMs, lap } });
        this._tell('stopped', this.stopwatchIdValue, this._currentState(), at);
    }

    _resumeAt(at) {
        if (this._shared) {
            this._tapShared('continue', at);

            return;
        }

        const lap = this._lapCount;

        this._applyState({ status: 'running', laps: lap + 1, totalMs: this._totalPreviousMs, lastStartAt: at });
        this._updateButtons();
        this._startRaf();
        this._keepScreenOn();
        this._saveAnchor(at);

        this._outbox.add({ action: 'resume', stopwatchId: this.stopwatchIdValue, at, body: { lap } });
        this._tell('started', this.stopwatchIdValue, this._currentState(), at);
    }

    // Completed! Add time: the add form reads the time from the server, so the taps go first
    finish(event) {
        // Somebody else's Stop put it under a finger on its way to Stop
        if (this._shared?.isResting(Date.now())) {
            event.preventDefault();

            return;
        }

        if (!this.stopwatchIdValue || this._pendingHere(this.stopwatchIdValue) === 0) return;

        event.preventDefault();
        const href = this.finishLinkTarget.getAttribute('href');
        const stopwatchId = this.stopwatchIdValue;

        this._sendNow().then(() => {
            if (this._pendingHere(stopwatchId) === 0) {
                visit(href);
            } else {
                this._showNote(this.labelSyncFinishWaitsValue);
            }
        });
    }

    async reset(event) {
        const stopwatchId = this.stopwatchIdValue;
        if (!stopwatchId) return;

        // Only a stopped stopwatch has Reset (stopwatch.html.twig): no time runs on while the question is open
        const button = event.currentTarget;
        const yes = button.getAttribute('data-native-confirm-button');
        if (!await ask(event.params.confirm, { yes, danger: true, opener: button })) return;
        if (this.stopwatchIdValue !== stopwatchId) return;

        // A prepared one is deleted with its puzzle and people, so the page after it has none of them
        const url = event.params.then ?? this.resetUrlValue;

        this._stopRaf();
        this._wakeLock.release();
        this._leaveShared();

        saveAnchor(localStorage, stopwatchId, null, Date.now());
        this._outbox.add({ action: 'reset', stopwatchId, at: Date.now(), body: {} });
        this._tell('over', stopwatchId);

        if (navigator.onLine === false) {
            // Offline: a fresh stopwatch right here, the reset is sent later
            this._showFresh();

            return;
        }

        this._isLeaving = true;
        const waited = new Promise((resolve) => window.setTimeout(resolve, RESET_WAIT_MS));
        Promise.race([this._outbox.drain(), waited]).then(() => window.location.replace(url));
    }

    /**
     * For several people: the time goes, the puzzle, the name and the people stay. The stopwatch goes on under a new id, made
     * here, so a tap that waits somewhere for the old one changes nothing. Like every tap it is done at once and sent when it
     * can be, before the next Start
     */
    async backToZero(event) {
        const oldId = this.stopwatchIdValue;
        const button = event.currentTarget;
        if (!oldId || this.statusValue !== 'paused') return;

        const yes = button.getAttribute('data-native-confirm-button');
        if (!await ask(event.params.confirm, { yes, danger: true, opener: button })) return;
        if (this.stopwatchIdValue !== oldId || this.statusValue !== 'paused') return;

        if (this._shared) {
            await this._sharedBackToZero(button);

            return;
        }

        const at = Date.now();
        const newStopwatchId = uuidv7(at, browserRandomBytes);

        saveAnchor(localStorage, oldId, null, at);
        this._outbox.add({ action: 'back-to-zero', stopwatchId: oldId, at, body: { newStopwatchId } });
        this._tell('over', oldId);

        this.stopwatchIdValue = newStopwatchId;
        this.lapCountValue = 0;
        this.totalMillisecondsValue = 0;
        this.lastStartValue = '';
        this._applyState({ status: 'not_started', laps: 0, totalMs: 0, lastStartAt: null });
        this._updateFinishLink();
        this._updateButtons();
        this._renderTime(0);
        this._saveAnchor(at);
        history.replaceState(history.state, '', this._pageUrl(newStopwatchId));
        this.startBtnTarget.focus({ preventScroll: true });
    }

    /**
     * Started by mistake: everybody waits again. Asked of the server first and never kept for later - once the others puzzle, it must
     * not reach them. The new id is the same until the server has answered: it may have done it and its answer got lost
     */
    async everybodyBackToZero(event) {
        const oldId = this.stopwatchIdValue;
        const button = event.currentTarget;
        const tooLate = event.params.tooLate;

        if (navigator.onLine === false || this._outbox.state().pending > 0) {
            this._showNote(this.labelNeedsConnectionValue);

            return;
        }

        if (await this._askForZero(oldId, button, tooLate)) {
            this._goOnFrom(oldId, this._backToZeroId);
        }
    }

    // For one clock on several phones: it stands, and the others' phones go on with the new one as soon as they hear of it. So it is asked
    // of the server first, and nothing of the page changes before the answer
    async _sharedBackToZero(button) {
        const oldId = this.stopwatchIdValue;

        if (navigator.onLine === false || this._syncState().pending > 0) {
            this._showNote(this.labelNeedsConnectionValue);

            return;
        }

        // Its own news would come first and lead on by itself
        this._asker.stop();

        if (await this._askForZero(oldId, button, this.labelNeedsConnectionValue)) {
            this._goOnFrom(oldId, this._backToZeroId);
        } else if (!this._isLeaving) {
            this._asker?.start();
        }
    }

    async _askForZero(oldId, button, tooLate) {
        this._backToZeroId ??= uuidv7(Date.now(), browserRandomBytes);
        const newStopwatchId = this._backToZeroId;
        button.disabled = true;

        try {
            const response = await window.fetch(`/api/stopwatch/${encodeURIComponent(oldId)}/back-to-zero`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ newStopwatchId }),
                credentials: 'same-origin',
                redirect: 'manual',
            });

            if (!response.ok) {
                if (response.status === 409) {
                    this._backToZeroId = null;
                }

                this._showNote(response.status === 409 ? tooLate : this.labelNeedsConnectionValue);

                return false;
            }
        } catch {
            this._showNote(this.labelNeedsConnectionValue);

            return false;
        } finally {
            button.disabled = false;
        }

        return true;
    }

    // The player's own part is over on another phone's word: everybody is back at 0:00 (stopwatch_party_controller.js)
    partyIsOver() {
        this._endHere(this.stopwatchIdValue);
    }

    // The owner's own one is no longer there: deleted on another device, or everybody is back at 0:00 and nobody told this page
    partyIsGone(event) {
        event.preventDefault();
        this._goOnFrom(this.stopwatchIdValue, this._backToZeroId ?? this.stopwatchIdValue);
    }

    // The page of one that is gone says so
    _goOnFrom(stopwatchId, nextId) {
        if (this._isLeaving) return;

        this._isLeaving = true;
        this._endHere(stopwatchId);
        visit(this._pageUrl(nextId), { action: 'replace' });
    }

    _endHere(stopwatchId) {
        this._stopRaf();
        this._wakeLock.release();
        window.clearTimeout(this._beginTimer);
        this._leaveShared();
        saveAnchor(localStorage, stopwatchId, null, Date.now());
        this._tell('over', stopwatchId);
    }

    _showFresh() {
        this.stopwatchIdValue = '';
        this._partWithTheOthers();
        // The block above the clock stays: a fresh stopwatch has no name of its own yet
        if (this.hasNameInputTarget) {
            this.nameInputTarget.value = '';
            this.nameInputTarget.defaultValue = '';
        }
        if (this.hasTitleTextTarget) {
            this.titleTextTarget.textContent = this.fallbackTitleValue;
        }
        this._applyState({ status: '', laps: 0, totalMs: 0, lastStartAt: null });
        this._renderTime(0);
        this._updateButtons();
        // Whoever was in it was in the one that is gone
        this._toggleTarget('people', !this.hasPeopleWhenTarget);
    }

    // The fresh one is the player's own: it starts at the tap, and nothing says "everybody"
    _partWithTheOthers() {
        this.countdownValue = 0;
        this._shared = null;
        this.element.querySelector('[data-controller~="stopwatch-party"]')?.remove();
        this.codeTargets.concat(this.mistakeTargets).forEach((target) => target.remove());
        this.element.querySelectorAll('[data-alone-words]').forEach((words) => { words.textContent = words.dataset.aloneWords; });
        this.element.querySelectorAll('[data-alone-question]').forEach((button) => {
            button.setAttribute('data-stopwatch-confirm-param', button.dataset.aloneQuestion);
            button.setAttribute('data-turbo-confirm', button.dataset.aloneQuestion);
        });
    }

    // --- Who solves with the player ---

    // The windows are the server's: it must have heard of this stopwatch first
    openPeople(event) {
        if (navigator.onLine === false) {
            event.preventDefault();
            this._showNote(this.labelNeedsConnectionValue);

            return;
        }

        if (this._syncState().pending === 0) return;

        event.preventDefault();
        const link = event.currentTarget;

        this._sendNow().then(() => {
            if (this._syncState().pending === 0) {
                link.click();
            } else {
                this._showNote(this.labelSyncNotSentValue);
            }
        });
    }

    // The row comes again when somebody was taken out in the window
    peopleLinkTargetConnected() {
        if (this._lapCount !== undefined) this._renderPeople();
    }

    _renderPeople() {
        if (this.hasPeopleLinkTarget) {
            const { url, newUrl } = this.peopleLinkTarget.dataset;
            this.peopleLinkTarget.setAttribute('href', this.stopwatchIdValue ? url.replace('00000000-0000-0000-0000-000000000000', this.stopwatchIdValue) : newUrl);
        }

        this._renderWhen();
    }

    // "Started at 14:05", "Stopped at 15:31" in the device's own time
    _renderWhen() {
        if (!this.hasPeopleWhenTarget || !this.whenTextsValue.result) return;

        const texts = this.whenTextsValue;
        const locale = dateLocale(document.documentElement.lang);
        const time = (at) => new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(at);
        // Whose tap it was says more than the moment alone
        const who = this._shared ? this._whoTapped(time, locale) : null;
        let text = who ?? texts.result;

        if (who !== null) {
            // Nothing to add
        } else if (this.statusValue === 'running') {
            text = (this._lapCount > 1 ? texts.continued : texts.started).replace('%time%', time(this._lastStartTimestamp));
        } else if (this.statusValue === 'paused' && this._stoppedAt) {
            text = new Date(this._stoppedAt).toDateString() === new Date(Date.now()).toDateString()
                ? texts.stopped.replace('%time%', time(this._stoppedAt))
                : texts.stoppedOn.replace('%date%', new Intl.DateTimeFormat(locale, { dateStyle: 'medium' }).format(this._stoppedAt));
        }

        if (this.peopleWhenTarget.textContent.trim() !== text) this.peopleWhenTarget.textContent = text;
    }

    // --- The shelf: the other stopwatches ---

    _readShelf() {
        const rows = new Map();

        this.element.querySelectorAll('[data-stopwatch-shelf-id]').forEach((row) => {
            const id = row.dataset.stopwatchShelfId;
            const running = row.dataset.stopwatchShelfRunning === '1';
            const prepared = 'stopwatchShelfPrepared' in row.dataset;
            const isShared = 'stopwatchShelfShared' in row.dataset;
            const server = {
                status: running ? 'running' : (prepared ? 'not_started' : 'paused'),
                laps: Number(row.dataset.stopwatchShelfLapCount) || 0,
                totalMs: Number(row.dataset.stopwatchShelfTotalMs) || 0,
                lastStartAt: running && row.dataset.stopwatchShelfLastStart
                    ? new Date(row.dataset.stopwatchShelfLastStart).getTime() + this._serverOffset
                    : null,
            };
            // One clock on several phones goes by the server alone
            const state = isShared ? server : startingState(server, readAnchor(localStorage, id), this._outbox.pendingFor(id));

            rows.set(id, { id, row, title: row.dataset.stopwatchShelfTitle || '', state, serverRunning: running, isShared });
        });

        return rows;
    }

    _renderRow(entry) {
        const { row, state } = entry;

        if (state.status === 'gone') {
            row.remove();
            this._rows.delete(entry.id);

            return;
        }

        const running = state.status === 'running';
        const prepared = state.status === 'not_started';
        row.dataset.stopwatchShelfRunning = running ? '1' : '0';
        // Started on this phone and not through yet: a row like the others
        row.toggleAttribute('data-stopwatch-shelf-prepared', prepared);
        row.querySelector('[data-stopwatch-shelf-open]')?.classList.toggle('d-none', !prepared);
        row.querySelector('.stopwatch-other-time')?.classList.toggle('d-none', prepared);
        row.querySelector('[data-stopwatch-shelf-continue]')?.classList.toggle('d-none', running || prepared);
        row.querySelector('[data-stopwatch-shelf-stop]')?.classList.toggle('d-none', !running);

        // Changed on this phone (maybe not through yet) - the row says what the phone knows
        const status = row.querySelector('[data-stopwatch-shelf-status]');
        if (status && running !== entry.serverRunning) {
            status.textContent = running ? this.labelRunningValue : this.labelPausedValue;
            status.classList.toggle('is-running', running);
        }

        const time = row.querySelector('.stopwatch-other-time');
        if (time) {
            time.textContent = this._formatClock(Math.floor(elapsedAt(state, Date.now()) / 1000));
        }

        this._tickRunningRows();
    }

    // Another stopwatch that runs counts on in its row: once a second, apart from the main clock's frames
    _tickRunningRows() {
        const anyRunning = [...this._rows.values()].some((entry) => entry.state.status === 'running');

        if (anyRunning && this._rowsTick === null) {
            this._rowsTick = window.setInterval(() => {
                this._rows.forEach((entry) => {
                    if (entry.state.status !== 'running') return;
                    const time = entry.row.querySelector('.stopwatch-other-time');
                    if (time) time.textContent = this._formatClock(Math.floor(elapsedAt(entry.state, Date.now()) / 1000));
                });
            }, 1000);
        } else if (!anyRunning && this._rowsTick !== null) {
            window.clearInterval(this._rowsTick);
            this._rowsTick = null;
        }
    }

    // A row's Continue: that stopwatch runs from the tap, then it opens
    continueOther(event) {
        const tappedAt = Date.now();
        haptic('light');

        const stopwatchId = event.params.stopwatchId;
        const url = event.params.url;

        this._continueRowAt(this._rows.get(stopwatchId), url, tappedAt);
    }

    _continueRowAt(entry, url, tappedAt) {
        if (!url || !entry || entry.state.status !== 'paused' || this._asking) return;

        const stopwatchId = entry.id;

        // Opening another stopwatch needs the server's page
        if (navigator.onLine === false) {
            this._showNote(this.labelNeedsConnectionValue);

            return;
        }

        this._decide(stopwatchId, tappedAt, { title: entry.title }, (at) => {
            const lap = entry.state.laps;
            entry.state = { ...entry.state, status: 'running', laps: lap + 1, lastStartAt: at };
            saveAnchor(localStorage, stopwatchId, entry.state, at);
            this._outbox.add({ action: 'resume', stopwatchId, at, body: { lap } });
            this._tell('started', stopwatchId, entry.state, at);

            visit(url);
        });
    }

    // A running row's Stop: it stops at the tap, right here - also offline (no page to open)
    stopOther(event) {
        const tappedAt = Date.now();
        haptic('light');

        const entry = this._rows.get(event.params.stopwatchId);
        if (!entry || entry.state.status !== 'running') return;

        this._pauseRowAt(entry, tappedAt);
    }

    _pauseRowAt(entry, at) {
        // What that stopwatch showed at this instant - never the moment the server hears of it
        const shownTotalMs = Math.floor(elapsedAt(entry.state, at));
        const lap = entry.state.laps;
        entry.state = { ...entry.state, status: 'paused', totalMs: shownTotalMs, lastStartAt: null };
        saveAnchor(localStorage, entry.id, entry.state, at);
        this._outbox.add({ action: 'pause', stopwatchId: entry.id, at, body: { shownTotalMs, lap } });
        this._renderRow(entry);
        this._tell('stopped', entry.id, entry.state, at);
    }

    async deleteOther(event) {
        const stopwatchId = event.params.stopwatchId;
        if (!stopwatchId) return;

        if (!await ask(event.params.confirm ?? this.labelDeleteConfirmValue, { yes: this.labelDeleteValue, danger: true, opener: event.currentTarget })) return;

        saveAnchor(localStorage, stopwatchId, null, Date.now());
        this._outbox.add({ action: 'reset', stopwatchId, at: Date.now(), body: {} });
        this._rows.get(stopwatchId)?.row.remove();
        this._rows.delete(stopwatchId);
        this._tell('over', stopwatchId);
    }

    // --- The lock screen card of the apps: it hears what was done, and hands in taps the app noted ---

    /**
     * Only an event: without the apps' script nobody listens, and what a listener throws never comes back here. True when
     * somebody heard it.
     */
    _tell(cause, stopwatchId, state = null, at = Date.now()) {
        const isThisOne = stopwatchId === this.stopwatchIdValue;

        // Started, stopped or over meanwhile: the start that waits is old news
        if (isThisOne && ['started', 'stopped', 'over'].includes(cause)) {
            this._heldStart = false;
        }

        const heard = !document.dispatchEvent(new CustomEvent('stopwatch:changed', {
            cancelable: true,
            detail: {
                cause,
                stopwatchId,
                state: state === null ? null : { ...state },
                at,
                // A row's own name (undefined here) is in what the server gave the card
                name: isThisOne && this.hasNameInputTarget ? this.nameInputTarget.defaultValue.trim() || null : undefined,
                others: [...this._rows.values()].map((entry) => ({ stopwatchId: entry.id, state: { ...entry.state } })),
                pending: (this._shared ? [...this._outbox.items(), ...sharedOutbox().items()] : this._outbox.items()).map((item) => item.stopwatchId),
            },
        }));

        if (heard || cause === 'started' || cause === 'stopped') {
            this._untoldTap = !heard && cause === 'started' && isThisOne;
        }

        return heard;
    }

    _tellWhatIsShown() {
        // Told when it begins, or when the phone is looked at again
        if (this._isCountingDown() || this._heldStart) return;

        if (this._untoldTap) {
            this._tellStart();
        } else {
            this._tell('opened', this.stopwatchIdValue, this._currentState());
        }
    }

    // While the phone is locked nobody hears it: Android drops what a page says behind a locked screen, the iPhone refuses a new card. So
    // it is said once when the page is seen again. Only then: a card somebody swiped away must not come back at every look
    _tellStart() {
        if (document.visibilityState === 'hidden') {
            this._heldStart = true;

            return;
        }

        this._tell('started', this.stopwatchIdValue, this._currentState(), this._lastStartTimestamp);
    }

    _tellHeldStart() {
        if (!this._heldStart || document.visibilityState === 'hidden') return;

        this._heldStart = false;

        // Stopped or set back on another phone: nothing runs that a card could show
        if (this.statusValue === 'running') {
            this._tellStart();
        }
    }

    // Taken (preventDefault) = done here, or nothing to do; else the app's script opens the page that can do it
    _doNotedTap(event) {
        const { action, stopwatchId, at } = event.detail;
        const isFresh = !this.statusValue || this.statusValue === 'not_started';

        if (this._asking) {
            event.preventDefault();
        } else if (action === 'start' && isFresh) {
            event.preventDefault();
            this._decide(null, at, { title: null }, (decidedAt) => this._startAt(decidedAt));
        } else if (action === 'continue' && stopwatchId === this.stopwatchIdValue) {
            event.preventDefault();

            if (this.statusValue === 'paused') {
                this._decide(stopwatchId, at, { title: this._currentTitle() }, (decidedAt) => this._resumeAt(decidedAt));
            }
        } else if (action === 'continue' && this._rows.has(stopwatchId) && !this._rows.get(stopwatchId).isShared) {
            event.preventDefault();
            this._continueRowAt(this._rows.get(stopwatchId), this._pageUrl(stopwatchId), at);
        } else if (navigator.onLine === false) {
            event.preventDefault();
            this._showNote(this.labelNeedsConnectionValue);
        }
    }

    // --- Another stopwatch running: ask, then act at the answer's tap ---

    /**
     * Nothing else running: act at the tap, synchronously (the usual case - unchanged timing). Else ask; the answer's tap
     * is the moment - "Pause it" stops the others at that instant, this one starts at the same instant.
     */
    _decide(exceptId, tappedAt, next, act) {
        const others = this._othersRunning(exceptId);

        if (others.length === 0 || !this.hasSwitchDialogTarget) {
            act(tappedAt);

            return;
        }

        this._asking = true;
        this._switchDecide = (decidedAt, pauseOthers) => {
            if (pauseOthers) {
                this._pauseOthersAt(others, decidedAt);
            }

            act(decidedAt);
        };

        // Names both: the one still running (title) and the one that goes on (text, button)
        const one = others.length === 1;
        this.switchTitleTarget.textContent = one
            ? this.labelSwitchOneValue.replace('%title%', () => others[0].title)
            : this.labelSwitchManyValue.replace('%count%', String(others.length));
        if (this.hasSwitchTextTarget) {
            const text = next.title === null
                ? (one ? this.labelSwitchTextStartValue : this.labelSwitchTextStartManyValue)
                : (one ? this.labelSwitchTextContinueValue : this.labelSwitchTextContinueManyValue);
            this.switchTextTarget.textContent = text.replace('%title%', () => next.title ?? '');
        }
        if (this.hasSwitchPauseBtnTarget) {
            this.switchPauseBtnTarget.textContent = next.title === null ? this.labelSwitchPauseStartValue : this.labelSwitchPauseContinueValue;
        }
        if (this.hasSwitchKeepBtnTarget) {
            this.switchKeepBtnTarget.textContent = one ? this.labelSwitchKeepValue : this.labelSwitchKeepManyValue;
        }

        Modal.getOrCreateInstance(this.switchDialogTarget).show();
    }

    switchPause() {
        this._answerSwitch(Date.now(), true);
    }

    switchKeep() {
        this._answerSwitch(Date.now(), false);
    }

    _answerSwitch(decidedAt, pauseOthers) {
        const decide = this._switchDecide;
        this._switchDecide = null;
        this._asking = false;
        Modal.getInstance(this.switchDialogTarget)?.hide();

        // Acted on at once - the dialog fades out over a stopwatch already going
        decide?.(decidedAt, pauseOthers);
    }

    _othersRunning(exceptId) {
        const running = [];

        // Stopping one clock on several phones would stop it for everybody: nobody is asked about it, it goes on
        if (this.statusValue === 'running' && this.stopwatchIdValue && this.stopwatchIdValue !== exceptId && !this._shared) {
            running.push({ id: this.stopwatchIdValue, title: this._currentTitle(), entry: null });
        }

        this._rows.forEach((entry) => {
            if (entry.state.status === 'running' && entry.id !== exceptId && entry.id !== this.stopwatchIdValue && !entry.isShared) {
                running.push({ id: entry.id, title: entry.title, entry });
            }
        });

        return running;
    }

    _pauseOthersAt(others, at) {
        for (const other of others) {
            if (other.entry === null) {
                this._pauseAt(at);
                continue;
            }

            this._pauseRowAt(other.entry, at);
        }
    }

    _currentTitle() {
        return this.hasTitleTextTarget ? this.titleTextTarget.textContent.trim() : '';
    }

    // --- Which puzzle is this? ---

    openPuzzlePicker() {
        if ((!this.stopwatchIdValue && !this.puzzleBeforeStartValue) || !this.hasPuzzlePickerTarget) return;

        if (navigator.onLine === false) {
            this._showNote(this.labelNeedsConnectionValue);

            return;
        }

        this._togglePuzzleError(false);
        Modal.getOrCreateInstance(this.puzzlePickerTarget).show();
    }

    assignPuzzle(event) {
        const puzzleId = event.detail?.puzzleId;
        if (puzzleId) this._savePuzzle(puzzleId);
    }

    // "Not in the database yet? Name the stopwatch": the picker goes, the name field opens - in this one tap, so the
    // phone's keyboard comes up (iOS raises it only for a focus inside the tap). Bootstrap lets go of its focus trap at
    // hide(), and the picker was opened from code, so nothing hands the focus back to its button when it is gone
    nameInstead() {
        Modal.getInstance(this.puzzlePickerTarget)?.hide();
        this.editName();
    }

    removePuzzle() {
        this._savePuzzle(null);
    }

    async _savePuzzle(puzzleId) {
        const stopwatchId = this.stopwatchIdValue;

        if (!stopwatchId) {
            // Nothing to save before Start: the page of a stopwatch on that puzzle, so looking around leaves nothing behind
            Modal.getInstance(this.puzzlePickerTarget)?.hide();
            visit(puzzleId === null ? this.newUrlValue : this.puzzleUrlTemplateValue.replace('__PUZZLE_ID__', puzzleId), { action: 'replace' });

            return;
        }

        this._togglePuzzleError(false);

        try {
            // A Start still on its way goes first - the server must know the stopwatch
            await this._sendNow();

            const response = await fetch(`/api/stopwatch/${encodeURIComponent(stopwatchId)}/puzzle`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ puzzleId }),
                credentials: 'same-origin',
                redirect: 'manual',
            });
            const data = response.ok ? await response.json() : null;

            if (!data || data.ok !== true) throw new Error('Not saved');
        } catch {
            this._togglePuzzleError(true);

            return;
        }

        // The page again with the puzzle: its picture, and for members the rank and milestones. It goes on from exactly
        // what this phone shows (the anchor), so the digits do not move
        this._saveAnchor(Date.now());
        Modal.getInstance(this.puzzlePickerTarget)?.hide();
        visit(this._pageUrl(stopwatchId), { action: 'replace' });
    }

    _togglePuzzleError(show) {
        if (this.hasPuzzleErrorTarget) {
            this.puzzleErrorTarget.classList.toggle('d-none', !show);
        }
    }

    // --- Title ---

    editName() {
        if (!this.hasNameInputTarget || !this.stopwatchIdValue) return;
        this.nameDisplayTarget.classList.add('d-none');
        this.nameInputTarget.classList.remove('d-none');
        this.nameInputTarget.focus();
        this.nameInputTarget.select();
    }

    saveName() {
        if (!this.hasNameInputTarget || this.nameInputTarget.classList.contains('d-none')) return;
        const name = this.nameInputTarget.value.trim() || null;
        const changed = name !== (this.nameInputTarget.defaultValue.trim() || null);

        // No name of its own: called by its puzzle, else by the day it started
        if (this.hasTitleTextTarget) {
            this.titleTextTarget.textContent = name || this.fallbackTitleValue;
        }
        this.nameInputTarget.defaultValue = name ?? '';
        this.nameDisplayTarget.classList.remove('d-none');
        this.nameInputTarget.classList.add('d-none');

        if (changed && this.stopwatchIdValue) {
            this._outbox.add({ action: 'rename', stopwatchId: this.stopwatchIdValue, at: Date.now(), body: { name } });
            this._isRenamedHere = true;
            this._tell('renamed', this.stopwatchIdValue, this._currentState());
        }
    }

    saveNameOnEnter(event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            this.saveName();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            this.nameInputTarget.value = this.nameInputTarget.defaultValue;
            this.nameDisplayTarget.classList.remove('d-none');
            this.nameInputTarget.classList.add('d-none');
        }
    }

    toggleWakeLock() {
        this.screenMaySleepValue = !this.wakeLockCheckboxTarget.checked;

        if (this.screenMaySleepValue) {
            this._wakeLock.release();
        } else {
            this._keepScreenOn();
        }
    }

    // --- Whether the taps reached the server ---

    syncNow() {
        this._sendNow();
    }

    // With one clock on several phones there is a second outbox for its taps, and the page speaks of both as one
    _syncState() {
        const own = this._outbox.state();

        if (!this._shared) return own;

        const shared = sharedOutbox().state();
        const tries = [own.nextTryAt, shared.nextTryAt].filter((at) => at !== null);

        return {
            pending: own.pending + shared.pending,
            sending: own.sending || shared.sending,
            nextTryAt: tries.length === 0 ? null : Math.min(...tries),
            offline: own.offline,
            dropped: own.dropped,
        };
    }

    _sendNow() {
        return this._shared ? this._outbox.tryNow().then(() => sharedOutbox().tryNow()) : this._outbox.tryNow();
    }

    _pendingHere(stopwatchId) {
        return this._outbox.pendingFor(stopwatchId).length + (this._shared?.pending() ?? 0);
    }

    _renderSync(state) {
        if (!this.hasSyncStatusTarget) return;

        this._clearSyncTimers();

        if (state.dropped > this._droppedSeen) {
            this._droppedSeen = state.dropped;
            this._showNote(this.labelSyncDroppedValue);

            return;
        }

        if (this._note !== null) return;

        if (state.pending === 0) {
            if (this._syncProblemShown) {
                // A tap that waited went through: say so, for a moment (the outbox may tell again meanwhile)
                this._syncProblemShown = false;
                this._savedUntil = Date.now() + SYNC_SAVED_SHOWN_MS;
            }

            if (this._savedUntil > Date.now()) {
                this._setSync(this.labelSyncSavedValue, 'saved', false);
                this._syncTimers.push(window.setTimeout(() => this._renderSync(this._syncState()), this._savedUntil - Date.now()));

                return;
            }

            if (state.offline) {
                this._setSync(this.labelSyncOfflineIdleValue, 'offline', false);
            } else {
                this._hideSync();
            }

            return;
        }

        this._savedUntil = 0;

        if (state.offline) {
            this._syncProblemShown = true;
            this._setSync(this._shared ? this.sharedValue.texts.offline : this.labelSyncOfflineValue, 'offline', false);

            return;
        }

        if (state.nextTryAt !== null) {
            this._syncProblemShown = true;
            const update = () => {
                const seconds = Math.max(1, Math.ceil((state.nextTryAt - Date.now()) / 1000));
                this._setSync(this.labelSyncWaitingValue.replace('%seconds%', String(seconds)), 'waiting', true, this.labelSyncNotSentValue);
            };
            update();
            this._syncTick = window.setInterval(update, 1000);

            return;
        }

        // Sending: shown only when it takes a while. A retry during a failure is not announced again (each retry
        // would read "Sending…" and "Not sent yet" anew): a screen reader hears "Not sent yet" once, then "Saved"
        if (this._syncProblemShown) {
            this._setSync(this.labelSyncSendingValue, 'sending', false, this._announced || this.labelSyncSendingValue);
        } else {
            this._syncTimers.push(window.setTimeout(() => {
                if (this._syncState().pending > 0) {
                    this._syncProblemShown = true;
                    this._setSync(this.labelSyncSendingValue, 'sending', false);
                }
            }, SYNC_SHOW_AFTER_MS));
        }
    }

    // `announce`: what a screen reader hears - once per change, never the countdown's every second
    _setSync(text, kind, retry, announce = text) {
        this.syncTextTarget.textContent = text;
        this.syncStatusTarget.dataset.kind = kind;
        this.syncStatusTarget.classList.remove('d-none');
        if (this.hasSyncRetryTarget) {
            this.syncRetryTarget.classList.toggle('d-none', !retry);
        }
        this._announce(announce);
    }

    _hideSync() {
        this.syncStatusTarget.classList.add('d-none');
        this._announce('');
    }

    _announce(text) {
        if (!this.hasSyncAnnounceTarget || text === this._announced) return;
        this._announced = text;
        this.syncAnnounceTarget.textContent = text;
    }

    // A message that stays until the next tap on the page changes something (offline Continue, a refused change)
    _showNote(text) {
        if (!this.hasSyncStatusTarget) return;

        this._clearSyncTimers();
        window.clearTimeout(this._noteTimer);
        this._note = text;
        this._setSync(text, 'note', false);
        this._noteTimer = window.setTimeout(() => {
            this._note = null;
            this._noteTimer = null;
            this._renderSync(this._syncState());
        }, 6000);
    }

    _clearSyncTimers() {
        this._syncTimers.forEach((timer) => window.clearTimeout(timer));
        this._syncTimers = [];

        if (this._syncTick !== null) {
            window.clearInterval(this._syncTick);
            this._syncTick = null;
        }
    }

    // --- Keyboard: Space or Enter starts, stops and continues ---

    _onKeyDown(event) {
        if (event.key !== ' ' && event.key !== 'Enter') return;
        if (event.repeat || event.defaultPrevented || event.isComposing) return;
        if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
        if (!this._keyboardMayToggle(event.target)) return;

        // The key belongs to the stopwatch: no page scroll, no second click on a focused button
        event.preventDefault();
        if (event.key === ' ') {
            this._swallowSpaceKeyUp = true;
        }

        this._toggleByKeyboard();
    }

    // A focused button clicks itself on the Space key's keyup
    _onKeyUp(event) {
        if (event.key !== ' ' || !this._swallowSpaceKeyUp) return;
        this._swallowSpaceKeyUp = false;
        event.preventDefault();
    }

    _keyboardMayToggle(target) {
        // An open modal, question or menu owns the keyboard
        if (document.querySelector('.modal.show, dialog[open], .dropdown-menu.show, .desk-panel.is-open, .offcanvas.show')) return false;

        if (!(target instanceof Element) || target === document.body || target === document.documentElement) return true;

        // The stopwatch's own Start / Stop / Continue buttons keep focus after a click: the key toggles like the click did
        if (this._isMainButton(target)) return true;

        // Anything else that takes Space or Enter itself (fields, links, other buttons, the name input) keeps it
        return target.closest('input, textarea, select, button, a[href], summary, label, [contenteditable]:not([contenteditable="false"]), [role="button"], [role="link"], [role="checkbox"], [role="switch"], [role="menuitem"], [role="tab"], [tabindex]') === null;
    }

    _isMainButton(target) {
        return ['startBtn', 'pauseBtn', 'resumeBtn'].some((name) => {
            const has = `has${name.charAt(0).toUpperCase()}${name.slice(1)}Target`;
            return this[has] && this[`${name}Target`].contains(target);
        });
    }

    _toggleByKeyboard() {
        const status = this.statusValue;

        if (status === 'running') {
            this.pause();
        } else if (status === 'paused' && !this._shared?.isAsking()) {
            this.resume();
        } else if (!status || status === 'not_started') {
            this.start();
        }
    }

    // --- Timer Engine ---

    _startRaf() {
        this._stopRaf();
        const tick = () => {
            const elapsed = this._getElapsedMs();
            this._renderCountdown();
            this._renderTime(elapsed);
            this._updateMilestoneProgress(elapsed);
            this._updateRank(elapsed);
            this._rafId = requestAnimationFrame(tick);
        };
        this._rafId = requestAnimationFrame(tick);
    }

    _stopRaf() {
        if (this._rafId !== null) {
            cancelAnimationFrame(this._rafId);
            this._rafId = null;
        }
    }

    _getElapsedMs() {
        return elapsedAt(this._currentState(), Date.now());
    }

    _renderTime(ms) {
        const totalSeconds = Math.floor(ms / 1000);
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const seconds = totalSeconds % 60;

        const hoursText = this._pad(hours);
        this.hoursTarget.textContent = hoursText;
        // 3+ digit hours (a stopwatch left running for days): smaller digits on one line (_stopwatch.scss)
        if (hoursText.length > 2) {
            this.hoursTarget.parentElement.style.setProperty('--stopwatch-columns', String(hoursText.length + 4));
        } else {
            this.hoursTarget.parentElement.style.removeProperty('--stopwatch-columns');
        }
        this.minutesTarget.textContent = this._pad(minutes);
        this.secondsTarget.textContent = this._pad(seconds);
    }

    _pad(n) {
        return n < 10 ? '0' + n : String(n);
    }

    // In a sentence, without the first zero of the big digits: "1:20:14"
    _clockInWords(ms) {
        return this._formatClock(Math.floor(ms / 1000)).replace(/^0/, '');
    }

    _formatClock(totalSeconds) {
        const h = Math.floor(totalSeconds / 3600);
        const m = Math.floor((totalSeconds % 3600) / 60);
        const s = totalSeconds % 60;
        return `${this._pad(h)}:${this._pad(m)}:${this._pad(s)}`;
    }

    _calculateServerOffset() {
        if (!this.serverNowValue) return 0;
        const serverTime = new Date(this.serverNowValue).getTime();
        return Date.now() - serverTime;
    }

    _pageUrl(stopwatchId) {
        return this.pageUrlTemplateValue.replace('__STOPWATCH_ID__', stopwatchId);
    }

    // --- UI State ---

    _updateButtons() {
        const status = this.statusValue;

        const isCountingDown = this._isCountingDown();

        this._toggleTarget('startBtn', !status || status === 'not_started');
        this._toggleTarget('pauseBtn', status === 'running' && !isCountingDown);
        this._toggleTarget('getReady', isCountingDown);
        this._toggleTarget('resumeBtn', status === 'paused');
        this._toggleTarget('finishBtn', status === 'paused' && !this._shared?.isAsking());

        // The block above the clock keeps its height in every state (nothing under the thumb moves): only what is in it
        // changes - the pencil once the stopwatch exists; which puzzle: a small link while it runs, an accent line after
        // Stop, "Change" once there is a stopwatch to change
        const started = Boolean(status) && status !== 'not_started';
        if (this.hasHeaderTarget) {
            this.headerTarget.classList.toggle('is-fresh', !started);
            const titleButton = this.nameDisplayTarget.querySelector('button');
            if (started) {
                titleButton?.removeAttribute('tabindex');
            } else {
                titleButton?.setAttribute('tabindex', '-1');
            }
        }
        this._toggleTarget('pickCompact', status === 'running' || (this.puzzleBeforeStartValue && !started));
        this._toggleTarget('puzzleAsk', status === 'paused');
        this._toggleTarget('puzzleChange', started || this.puzzleBeforeStartValue);
        // A name is written once it runs
        this._toggleTarget('nameInstead', started || !this.puzzleBeforeStartValue);
        this._toggleTarget('prepared', status === 'not_started');
        if (this._shared) {
            this._toggleTarget('leave', status !== 'running');
            this._renderLate();
        }
        // Away, not hidden: the window for who comes late has the same frame
        if (started && this.hasCodeTarget) this.codeTarget.remove();
        this._renderCountdown();
        this._renderMistake();
        this._renderPeople();
    }

    _toggleTarget(name, show) {
        const hasTarget = `has${name.charAt(0).toUpperCase()}${name.slice(1)}Target`;
        if (this[hasTarget]) {
            this[`${name}Target`].classList.toggle('d-none', !show);
        }
    }

    _hideWakeLockIfUnsupported() {
        if (!this._wakeLock.isSupported() && this.hasWakeLockToggleTarget) {
            this.wakeLockToggleTarget.classList.add('d-none');
        }
    }

    _updateFinishLink() {
        if (!this.hasFinishLinkTarget || !this.stopwatchIdValue) return;
        const url = this.finishUrlTemplateValue.replace('__STOPWATCH_ID__', this.stopwatchIdValue);
        this.finishLinkTarget.setAttribute('href', url);
    }

    // --- Milestones ---

    _initMilestones() {
        if (!this.milestonesValue || this.milestonesValue.length === 0) return;

        this._milestones = this.milestonesValue;
        this._currentMilestoneIndex = 0;
        this._milestoneHoldUntil = null;

        const elapsed = this._getElapsedMs();
        while (this._currentMilestoneIndex < this._milestones.length &&
               this._milestones[this._currentMilestoneIndex].timeSeconds * 1000 <= elapsed) {
            this._currentMilestoneIndex++;
        }

        this._updateMilestoneProgress(elapsed);
    }

    _updateMilestoneProgress(elapsedMs) {
        if (!this._milestones || this._milestones.length === 0) return;
        if (!this.hasMilestoneBarTarget) return;

        // Hold at 100% briefly when a milestone is reached before advancing
        if (this._milestoneHoldUntil) {
            if (performance.now() < this._milestoneHoldUntil) {
                return;
            }
            // Hold period over — advance past all reached milestones
            this._milestoneHoldUntil = null;
            while (this._currentMilestoneIndex < this._milestones.length &&
                   this._milestones[this._currentMilestoneIndex].timeSeconds * 1000 <= elapsedMs) {
                this._currentMilestoneIndex++;
            }
        }

        // Check if current milestone was just reached
        if (this._currentMilestoneIndex < this._milestones.length &&
            this._milestones[this._currentMilestoneIndex].timeSeconds * 1000 <= elapsedMs) {
            this.milestoneProgressTarget.style.width = '100%';
            this._milestoneHoldUntil = performance.now() + 400;
            return;
        }

        if (this._currentMilestoneIndex >= this._milestones.length) {
            this.milestoneBarTarget.classList.add('d-none');
            return;
        }

        this.milestoneBarTarget.classList.remove('d-none');

        const milestone = this._milestones[this._currentMilestoneIndex];
        const milestoneMs = milestone.timeSeconds * 1000;

        const prevMs = this._currentMilestoneIndex > 0
            ? this._milestones[this._currentMilestoneIndex - 1].timeSeconds * 1000
            : 0;
        const range = milestoneMs - prevMs;
        const progress = range > 0 ? Math.min(((elapsedMs - prevMs) / range) * 100, 100) : 0;

        const timeStr = this._formatMilestoneTime(milestone.timeSeconds);
        const starIcon = milestone.type === 'favorite' && this.hasFavoriteIconTarget ? this.favoriteIconTarget.innerHTML : '';
        const rankStr = milestone.rank ? `<span class="stopwatch-milestone-rank">#${milestone.rank}</span> ` : '';
        this.milestoneLabelTarget.innerHTML = `${starIcon}${rankStr}${escapeHtml(milestone.label)} <span class="stopwatch-milestone-time">${timeStr}</span>`;
        this.milestoneProgressTarget.style.width = `${progress}%`;

        if (this.hasMilestoneAvatarTarget) {
            if (milestone.avatar) {
                this.milestoneAvatarTarget.innerHTML = `<img src="${escapeHtml(milestone.avatar)}" alt="" class="rounded-circle" style="width: 28px; height: 28px; object-fit: cover;">`;
                this.milestoneAvatarTarget.classList.remove('d-none');
            } else {
                this.milestoneAvatarTarget.classList.add('d-none');
                this.milestoneAvatarTarget.innerHTML = '';
            }
        }
    }

    _formatMilestoneTime(totalSeconds) {
        const h = Math.floor(totalSeconds / 3600);
        const m = Math.floor((totalSeconds % 3600) / 60);
        const s = totalSeconds % 60;
        return `${this._pad(h)}:${this._pad(m)}:${this._pad(s)}`;
    }

    // --- Live Rank ---

    _initRankDisplay() {
        if (!this.hasRankDisplayTarget) return;
        if (!this.soloTimesValue || this.soloTimesValue.length === 0) return;

        this.rankDisplayTarget.textContent = this.labelSolvedTimesValue;
    }

    _updateRank(elapsedMs) {
        if (!this.hasRankDisplayTarget) return;
        if (!this.soloTimesValue || this.soloTimesValue.length === 0) return;

        const currentSeconds = Math.floor(elapsedMs / 1000);
        let rank = 1;
        for (const time of this.soloTimesValue) {
            if (currentSeconds > time) {
                rank++;
            } else {
                break;
            }
        }

        const total = this.soloTimesValue.length + 1;

        if (rank !== this._lastRank) {
            this._lastRank = rank;
            this.rankDisplayTarget.textContent = this.labelCurrentRankingValue.replace('%rank%', rank).replace('%total%', total);
        }
    }

    // --- Wake Lock ---

    // While the clock runs, unless the player switched it off here
    _keepScreenOn() {
        if (!this.screenMaySleepValue) {
            this._askedOnceMore = false;
            this._wakeLock.request();
        }
    }

    // Safari grants the first lock only from a tap, and choosing the puzzle loads the page again: the next tap anywhere asks.
    // The switch asks for itself - granted before its own click, the click would turn it off
    _askWithTap(event) {
        const { state, wanted } = this._wakeLock;

        if (wanted && ['denied', 'released'].includes(state) && !(this.hasWakeLockToggleTarget && this.wakeLockToggleTarget.contains(event.target))) {
            this._wakeLock.request();
        }
    }

    /**
     * The switch says what the player wants, not what the browser holds just now: every browser takes the lock from a hidden page
     * (the phone locked, another tab) and ScreenWakeLock asks again on the way back, so nothing changes here meanwhile. It is off
     * only when nobody wants it (Stop, switched off) or when a page in sight gets none.
     *
     * A lock that goes while the page is in sight is asked for once more: a phone that froze the page tells it "visible" first and
     * of the lost lock after that. Lost again without having been away, it stays off - a browser that grants and takes at once is
     * not asked for ever
     */
    _showWakeLock() {
        if (!this.hasWakeLockCheckboxTarget) return;

        const { state, wanted } = this._wakeLock;
        const isLostInSight = wanted && state === 'released' && document.visibilityState === 'visible';

        if (state === 'active') {
            this.wakeLockCheckboxTarget.checked = true;
        } else if (isLostInSight && !this._askedOnceMore) {
            this._askedOnceMore = true;
            this._wakeLock.request();
        } else if (!wanted || state === 'denied' || isLostInSight) {
            this.wakeLockCheckboxTarget.checked = false;
        }
    }
}
