import { Controller } from '@hotwired/stimulus';
import { haptic } from '../haptics.js';

// Milestone labels are player names: whatever a player typed is escaped before it goes into innerHTML
const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));

export default class extends Controller {
    static targets = [
        'hours', 'minutes', 'seconds',
        'startBtn', 'pauseBtn', 'resumeBtn', 'finishBtn', 'finishLink',
        'nameDisplay', 'nameInput',
        'milestoneBar', 'milestoneLabel', 'milestoneProgress', 'milestoneAvatar',
        'wakeLockToggle', 'wakeLockCheckbox',
        'otherStopwatches',
        'rankDisplay',
    ];

    static values = {
        status: String,
        stopwatchId: String,
        totalMilliseconds: Number,
        lastStart: String,
        serverNow: String,
        startUrl: String,
        puzzleId: String,
        finishUrlTemplate: String,
        resetUrl: String,
        milestones: Array,
        soloTimes: Array,
        labelSolvedTimes: String,
        labelCurrentRanking: String,
        labelDeleteConfirm: String,
    };

    connect() {
        this._serverOffset = this._calculateServerOffset();
        this._totalPreviousMs = this.totalMillisecondsValue;
        // The server's moment on this phone's clock, so a reloaded running stopwatch goes on from where it was
        this._lastStartTimestamp = this.lastStartValue ? new Date(this.lastStartValue).getTime() + this._serverOffset : null;
        this._rafId = null;
        this._wakeLock = null;
        this._currentMilestoneIndex = 0;
        this._actionQueue = JSON.parse(localStorage.getItem('stopwatch-queue') || '[]');
        this._lastRank = null;

        this._updateButtons();
        this._hideWakeLockIfUnsupported();
        this._undoTextZoom();
        this._initRankDisplay();

        if (this.statusValue === 'running') {
            this._startRaf();
            this._requestWakeLock();
        } else {
            this._renderTime(this._totalPreviousMs);
        }

        this._initMilestones();
        this._replayQueue();

        this._onlineHandler = () => this._replayQueue();
        window.addEventListener('online', this._onlineHandler);

        this._visibilityHandler = () => {
            if (document.visibilityState === 'visible' && this.statusValue === 'running' && this._wakeLock === null) {
                if (this.hasWakeLockCheckboxTarget && this.wakeLockCheckboxTarget.checked) {
                    this._requestWakeLock();
                }
            }
        };
        document.addEventListener('visibilitychange', this._visibilityHandler);

        this._starting = false;
        this._swallowSpaceKeyUp = false;
        this._keyDownHandler = (event) => this._onKeyDown(event);
        this._keyUpHandler = (event) => this._onKeyUp(event);
        document.addEventListener('keydown', this._keyDownHandler);
        document.addEventListener('keyup', this._keyUpHandler);
    }

    disconnect() {
        this._stopRaf();
        this._releaseWakeLock();
        window.removeEventListener('online', this._onlineHandler);
        document.removeEventListener('visibilitychange', this._visibilityHandler);
        document.removeEventListener('keydown', this._keyDownHandler);
        document.removeEventListener('keyup', this._keyUpHandler);
    }

    // --- Actions ---

    async start() {
        // The apps' haptic tap (native-chrome.md WP17) - nothing on the web
        haptic('light');

        if (!navigator.onLine || this._starting) return;
        this._starting = true;

        // Counting starts at the tap, not when the server answers
        const tappedAt = Date.now();
        this._setButtonsLoading();

        try {
            const body = {};
            if (this.puzzleIdValue) {
                body.puzzleId = this.puzzleIdValue;
            }

            const response = await this._apiPost(this.startUrlValue, body);
            const data = await response.json();

            this.stopwatchIdValue = data.stopwatchId;
            this.statusValue = 'running';
            this._totalPreviousMs = 0;
            this._lastStartTimestamp = tappedAt;

            this._updateFinishLink();
            this._updateButtons();
            this._startRaf();
            this._requestWakeLock();

            history.replaceState(null, '', window.location.href);
        } catch {
            this._updateButtons();
        } finally {
            this._starting = false;
        }
    }

    async pause() {
        // The apps' haptic tap (native-chrome.md WP17) - nothing on the web
        haptic('light');

        if (!this.stopwatchIdValue) return;

        const elapsedMs = this._getElapsedMs();
        this._stopRaf();
        this.statusValue = 'paused';
        this._totalPreviousMs = elapsedMs;
        this._lastStartTimestamp = null;
        this._updateButtons();
        this._renderTime(elapsedMs);
        this._releaseWakeLock();

        // The time saved is what the stopwatch shows, not when this request happens to reach the server
        const shownTotalMs = Math.floor(elapsedMs);

        try {
            await this._apiPost(`/api/stopwatch/${this.stopwatchIdValue}/pause`, { shownTotalMs });
        } catch {
            this._enqueueAction('pause', this.stopwatchIdValue, { shownTotalMs });
        }
    }

    async resume() {
        // The apps' haptic tap (native-chrome.md WP17) - nothing on the web
        haptic('light');

        if (!this.stopwatchIdValue) return;

        const tappedAt = Date.now();
        this.statusValue = 'running';
        this._lastStartTimestamp = tappedAt;
        this._updateButtons();
        this._startRaf();
        this._requestWakeLock();

        try {
            await this._apiPost(`/api/stopwatch/${this.stopwatchIdValue}/resume`, { tappedMsAgo: Date.now() - tappedAt });
        } catch {
            this._enqueueAction('resume', this.stopwatchIdValue, {}, tappedAt);
        }
    }

    async reset(event) {
        if (!this.stopwatchIdValue) return;

        // The apps' Reset asks first (stopwatch.html.twig, R4-7); the web's button carries no question
        const question = event?.params?.confirm;
        if (question && !confirm(question)) return;

        this._stopRaf();
        this._releaseWakeLock();

        const stopwatchId = this.stopwatchIdValue;

        try {
            await this._apiPost(`/api/stopwatch/${stopwatchId}/reset`);
        } catch {
            this._enqueueAction('reset', stopwatchId);
        }

        window.location.replace(this.resetUrlValue);
    }

    async deleteOther(event) {
        const stopwatchId = event.params.stopwatchId;
        if (!stopwatchId) return;

        if (!confirm(this.labelDeleteConfirmValue)) return;

        const row = event.currentTarget.closest('.list-group-item');

        try {
            await this._apiPost(`/api/stopwatch/${stopwatchId}/reset`);
            if (row) row.remove();
        } catch {
            // Silent fail
        }
    }

    async toggleWakeLock() {
        if (!this.hasWakeLockCheckboxTarget) return;

        if (this.wakeLockCheckboxTarget.checked) {
            await this._requestWakeLock();
        } else {
            this._releaseWakeLock();
        }
    }

    editName() {
        if (!this.hasNameInputTarget) return;
        this.nameDisplayTarget.classList.add('d-none');
        this.nameInputTarget.classList.remove('d-none');
        this.nameInputTarget.focus();
    }

    async saveName() {
        if (!this.hasNameInputTarget) return;
        const name = this.nameInputTarget.value.trim() || null;

        this.nameDisplayTarget.textContent = name || '';
        this.nameDisplayTarget.classList.remove('d-none');
        this.nameInputTarget.classList.add('d-none');

        if (!this.stopwatchIdValue) return;

        try {
            await this._apiPost(`/api/stopwatch/${this.stopwatchIdValue}/rename`, { name });
        } catch {
            // Silent fail for rename
        }
    }

    saveNameOnEnter(event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            this.saveName();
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
        // An open modal or menu owns the keyboard
        if (document.querySelector('.modal.show, .dropdown-menu.show, .offcanvas.show')) return false;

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
        } else if (status === 'paused') {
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
        if (this.statusValue !== 'running' || this._lastStartTimestamp === null) {
            return this._totalPreviousMs;
        }
        return Date.now() - this._lastStartTimestamp + this._totalPreviousMs;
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

    /**
     * The digits are already as large as the width allows. A phone's larger text size (Android's WebView scales every
     * font by the system font scale) pushed them past the card: measure the scale once and size the digits back
     * (--stopwatch-text-zoom, _stopwatch.scss). The iOS app's text size is kept off them by CSS, so it measures 1 there.
     */
    _undoTextZoom() {
        const digits = this.hoursTarget.parentElement;
        const probe = document.createElement('span');
        probe.style.cssText = 'position:absolute;visibility:hidden;font-size:100px;line-height:1;';
        probe.textContent = '0';
        digits.appendChild(probe);
        const zoom = probe.getBoundingClientRect().height / 100;
        probe.remove();

        if (zoom > 1.05) {
            digits.style.setProperty('--stopwatch-text-zoom', zoom.toFixed(3));
        }
    }

    _pad(n) {
        return n < 10 ? '0' + n : String(n);
    }

    _calculateServerOffset() {
        if (!this.serverNowValue) return 0;
        const serverTime = new Date(this.serverNowValue).getTime();
        return Date.now() - serverTime;
    }

    // --- UI State ---

    _updateButtons() {
        const status = this.statusValue;

        this._toggleTarget('startBtn', !status || status === 'not_started');
        this._toggleTarget('pauseBtn', status === 'running');
        this._toggleTarget('resumeBtn', status === 'paused');
        this._toggleTarget('finishBtn', status === 'paused');
    }

    _setButtonsLoading() {
        this._toggleTarget('startBtn', false);
        this._toggleTarget('pauseBtn', false);
        this._toggleTarget('resumeBtn', false);
    }

    _toggleTarget(name, show) {
        const hasTarget = `has${name.charAt(0).toUpperCase()}${name.slice(1)}Target`;
        if (this[hasTarget]) {
            this[`${name}Target`].classList.toggle('d-none', !show);
        }
    }

    _hideWakeLockIfUnsupported() {
        if (!('wakeLock' in navigator) && this.hasWakeLockToggleTarget) {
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
        const starIcon = milestone.type === 'favorite' ? '<i class="ci-star-filled text-warning me-1"></i>' : '';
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

    async _requestWakeLock() {
        if (!('wakeLock' in navigator)) return;
        try {
            this._wakeLock = await navigator.wakeLock.request('screen');
            this._wakeLock.addEventListener('release', () => {
                this._wakeLock = null;
                this._syncWakeLockCheckbox();
            });
            this._syncWakeLockCheckbox();
        } catch {
            this._syncWakeLockCheckbox();
        }
    }

    _releaseWakeLock() {
        if (this._wakeLock) {
            this._wakeLock.release();
            this._wakeLock = null;
            this._syncWakeLockCheckbox();
        }
    }

    _syncWakeLockCheckbox() {
        if (!this.hasWakeLockCheckboxTarget) return;
        this.wakeLockCheckboxTarget.checked = this._wakeLock !== null;
    }

    // --- Offline Queue ---

    _enqueueAction(action, stopwatchId, body = {}, timestamp = Date.now()) {
        this._actionQueue.push({ action, stopwatchId, body, timestamp });
        localStorage.setItem('stopwatch-queue', JSON.stringify(this._actionQueue));
    }

    async _replayQueue() {
        if (this._actionQueue.length === 0) return;
        const queue = [...this._actionQueue];
        this._actionQueue = [];
        localStorage.removeItem('stopwatch-queue');

        for (const item of queue) {
            try {
                await this._apiPost(`/api/stopwatch/${item.stopwatchId}/${item.action}`, this._queuedBody(item));
            } catch {
                this._enqueueAction(item.action, item.stopwatchId, item.body ?? {}, item.timestamp);
                break;
            }
        }
    }

    // A queued Continue tells the server when it was tapped; a queued Stop carries what the stopwatch showed
    _queuedBody(item) {
        if (item.action === 'resume') {
            return { tappedMsAgo: Math.max(0, Date.now() - item.timestamp) };
        }

        return item.body ?? {};
    }

    async _apiPost(url, body = null) {
        const options = {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
        };

        if (body !== null) {
            options.body = JSON.stringify(body);
        }

        const response = await fetch(url, options);
        if (!response.ok) {
            throw new Error(`API error: ${response.status}`);
        }
        return response;
    }
}
