/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { createAdvanceApi } from '../online/advance_api.js';
import {
    CAMERA_STEPS,
    codeRanOut,
    emptyProgress,
    filmsHere,
    finishedInVain,
    finishOf,
    picturesLeft,
    readProgress,
    resultOf,
    stepOf,
    UNDO_WINDOW_MS,
    writeProgress,
} from '../online/advance_flow.js';
import { forgetRun, forgetSentRun, scopeOf } from '../online/advance_store.js';
import { Beeps } from '../online/beeps.js';
import { Camera } from '../online/camera.js';
import { createClock, fetchServerTime } from '../online/clock_sync.js';
import { buildEvent, clockText, countdownText, deviceIdFrom, fill, FinishTap, memoryStorage, readPieces, shortClock } from '../online/compete_flow.js';
import { createBeforeUnloadHandler, openEventOutbox, uuidv7 } from '../online/event_outbox.js';
import { FrameGrabber } from '../online/frame_grabber.js';
import { openMediaOutbox } from '../online/media_outbox.js';
import { FRAMES_PER_ADVANCE_CHUNK, TimelapseCapture } from '../online/timelapse.js';
import { ScreenWakeLock } from '../online/wake_lock.js';
import { chooseTranslation } from '../translation_choice.js';

// The recording is the evidence here, not a souvenir: the pictures of a whole long round may wait on the device
const MAX_WAITING_BYTES = 600 * 1024 * 1024;
const TICK_MS = 100;
// Another device's Done, a host's answer, the video: asked for calmly
const POLL_MS = 15000;
// The result goes to the profile within seconds of being official - or not for now (an event that is not public yet)
const PROFILE_WAIT_MS = 5 * 60 * 1000;

/** Every step, whatever the one before did - a page that goes away never keeps the camera for one that failed */
function letGo(steps) {
    for (const step of steps) {
        try {
            step();
        } catch (e) {
            // The next one all the same
        }
    }
}

/**
 * The page of a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7, templates/compete/
 * advance.html.twig): Prepare → the box with the code → Start → the solve → Done → Check and send. What it shows is decided
 * by assets/online/advance_flow.js; the pictures and events go through the compete page's outboxes to addresses of their
 * own. One document for the whole session, as the compete page: nothing here navigates.
 */
export default class extends Controller {
    static targets = ['initialState', 'video', 'cameraBox', 'consent', 'consentAgain', 'boxPreview', 'pieces', 'piecesError', 'note', 'notice', 'playback'];
    static values = { urls: Object, texts: Object };

    connect() {
        this.disableTurboDrive();
        this.storage = deviceStorage();
        this.state = JSON.parse(this.initialStateTarget.textContent);
        this.deviceId = deviceIdFrom(this.storage, () => uuidv7());
        this.progress = emptyProgress();
        this.runId = null;
        // When this page first saw the run's result official
        this.officialSince = null;
        // Runs that no longer count, whose pictures were taken off this device
        this.cleared = new Set();
        this.opening = Promise.resolve();
        // The last question that changes something: an older read arriving after it is not shown
        this.asked = 0;
        this.events = null;
        this.media = null;
        this.filmHere = false;
        this.busy = false;
        this.step = null;
        // Done's touch, until its click makes it the finish (a scroll never does)
        this.doneTap = new FinishTap();
        // The run whose clock this page has been at, "Start again instead", and a finished solve that counts no more
        this.at = null;
        this.again = false;
        this.beginning = false;
        this.earlierGone = false;
        this.boxBusy = false;
        this.closed = false;
        this.gone = this.state.run?.startedAtMs !== null && this.state.run?.startedAtMs !== undefined;

        this.clock = createClock({ fetchTime: () => fetchServerTime(this.urlsValue.time) });
        this.api = createAdvanceApi({ urls: this.urlsValue, onSample: (sample) => this.clock.observe(sample) });
        this.camera = new Camera({
            storage: this.storage,
            onChange: () => this.cameraChanged(),
            onTrackEvent: (event) => this.cameraEvent(event),
        });
        this.grabber = new FrameGrabber({ video: this.videoTarget, toServerMs: (perf) => this.clock.toServerMs(perf) });
        this.timelapse = new TimelapseCapture({
            grab: () => this.grabber.timelapse(),
            enqueue: (item) => this.media?.enqueue(item) ?? Promise.resolve(),
            everyMs: this.state.frameEveryMs,
            framesPerChunk: FRAMES_PER_ADVANCE_CHUNK,
            growing: () => uuidv7(),
        });
        this.wakeLock = new ScreenWakeLock({ onChange: () => this.paint() }).attach();
        this.beeps = new Beeps();
        this.listen();
        this.clock.sync();
        this.timer = window.setInterval(() => this.tick(), TICK_MS);
        this.poll = window.setInterval(() => this.polled(), POLL_MS);
        this.runChanged().then(() => {
            if (this.runId !== null && this.state.run.status === 'running') {
                this.record('page.reloaded', { goneMs: null });
            }

            this.paint();
            this.clearSent();
        });
    }

    disconnect() {
        this.closed = true;
        window.clearInterval(this.timer);
        window.clearInterval(this.poll);

        // Back inside the apps and the browser's own: the pictures not sent yet stay on the device. Whatever fails, the camera
        // and the screen are let go
        letGo([
            () => this.unlisten(),
            () => this.timelapse.flush(),
            () => this.timelapse.close(),
            () => this.camera.stop(),
            () => this.wakeLock.detach(),
            () => this.beeps.close(),
            () => this.events?.close(),
            () => this.media?.close(),
            () => this.clock.close(),
            () => this.enableTurboDrive(),
        ]);
    }

    // ---- what the buttons do

    async openCamera() {
        this.awake();
        this.filmHere = true;
        await this.camera.open();
        this.paint();
    }

    async switchCamera() {
        await this.camera.switchFacing();
    }

    consentChanged() {
        this.paint();
    }

    async prepare() {
        this.awake();

        if (!this.hasConsentTarget || this.consentTarget.checked || this.state.run?.status === 'prepared') {
            const consented = !this.hasConsentTarget || this.consentTarget.checked;
            const before = this.runId;
            this.earlierGone = false;
            // Whoever begins the new try here was told before the tap
            this.beginning = true;
            await this.ask(() => this.api.prepare({ deviceId: this.deviceId }));
            this.beginning = false;

            // A new code of the same run: agreed to before its first one
            if (consented && this.state.run?.status === 'prepared' && (this.runId !== before || this.progress.consent !== true)) {
                this.consent();
            }
        }
    }

    /**
     * "I agree that the pictures of my table are recorded" - for this very run. The device remembers it, so one lost on its way
     * is said again instead of locking the person out (start())
     */
    consent() {
        this.progress.consent = true;
        this.keep();
        this.record('consent.given', {});
    }

    /**
     * Another try although the one before could still be finished
     */
    startAgain() {
        this.again = true;
        this.timelapse.flush();
        this.paint();
    }

    /**
     * Tapped by mistake: until the new code is shown nothing is lost
     */
    backToSolve() {
        this.again = false;
        this.paint();
    }

    /**
     * The closed box beside the code: uploaded and checked in before Start is offered
     */
    async photographBox() {
        this.awake();

        if (this.boxBusy || this.media === null) {
            return;
        }

        this.boxBusy = true;
        this.notice(null);
        this.paint();

        try {
            const shot = await this.grabber.still();

            if (shot === null) {
                this.notice('camera_first');

                return;
            }

            this.showBoxPicture(shot.blob);
            await this.media.enqueue({ kind: 'start', blob: shot.blob, takenMs: Math.round(shot.captureMs), roundId: this.state.round.id });
            await this.allSent(30000);
            await this.refresh();

            if (this.state.run?.boxPicture !== true) {
                this.notice('box_waiting');
            }
        } finally {
            this.boxBusy = false;
            this.paint();
        }
    }

    async start() {
        this.awake();

        if (this.camera.status !== 'live') {
            this.notice('camera_first');

            return;
        }

        this.earlierGone = false;

        // The server holds no consent to this recording (lost on its way, another device): said again before the start
        if (this.state.run?.consent === false) {
            if (this.progress.consent !== true && !this.agreedAgain()) {
                this.notice('no_consent');

                return;
            }

            this.consent();
            await this.opening;
            await this.events?.retryNow();
        }

        await this.ask(() => this.api.start({ deviceId: this.deviceId, runId: this.runId }));
    }

    agreedAgain() {
        return this.hasConsentAgainTarget && this.consentAgainTarget.checked;
    }

    /**
     * Done's touch: only its moment is kept (FinishTap) - the finish is the click
     */
    pressDone(event) {
        this.doneTap.press(event);
    }

    /**
     * The browser took the touch for a scroll: no click comes, nothing is a finish
     */
    cancelDone() {
        this.doneTap.cancel();
    }

    /**
     * Done, on its click: the moment of the touch (FinishTap), kept on the device first - the network may be away
     */
    finish(event) {
        event.preventDefault();
        const perf = this.doneTap.click(event);

        if (this.step !== 'running') {
            return;
        }

        const tap = this.record('finish.button', {}, perf);

        if (tap === null) {
            return;
        }

        this.progress.taps.push({ id: tap.id, ms: tap.clientMs, undone: false });
        this.keep();
        this.photo('button', tap.id);
        this.beeps.tap();
        this.paint();
    }

    undo() {
        const finish = finishOf(this.state.run, this.progress);

        if (finish === null || this.step !== 'undo') {
            return;
        }

        const own = this.progress.taps.find((tap) => tap.id === finish.id);

        if (own !== undefined) {
            own.undone = true;
        } else {
            // Another device's Done, taken back here
            this.progress.taps.push({ id: finish.id, ms: finish.ms, undone: true });
        }

        this.keep();
        this.record('finish.button.undone', { eventId: finish.id });
        this.paint();
    }

    reportPieces(event) {
        event.preventDefault();
        const read = readPieces(this.piecesTarget.value);

        if (!read.ok) {
            this.piecesErrorTarget.textContent = this.t(read.reason === 'empty' ? 'pieces_empty' : 'pieces_invalid');
            this.piecesErrorTarget.hidden = false;

            return;
        }

        this.piecesErrorTarget.hidden = true;
        this.progress.pieces = { count: read.pieces, measure: 'left' };
        this.keep();
        this.record('timeup.pieces', { pieces: read.pieces, measure: 'left' });
        this.paint();
    }

    async send() {
        await this.sendNow();
    }

    async sendWithout() {
        await this.sendNow();
    }

    async sendNow() {
        // The Done itself must be there; pictures may follow. What is missing the server works out from what arrived
        this.events?.retryNow();
        await this.events?.flush();

        if ((this.events?.pendingCount() ?? 0) > 0 && this.hasFinishWaiting()) {
            this.notice('offline');

            return;
        }

        await this.ask(() => this.api.send({
            runId: this.runId,
            note: this.hasNoteTarget ? this.noteTarget.value : null,
            firstTry: this.progress.firstTry,
        }));
    }

    /**
     * "Was this your first try?": kept on the device until it goes with the recording, then changed on the server
     */
    answerFirstTry({ params }) {
        if (this.state.run?.status === 'running') {
            this.progress.firstTry = params.firstTry;
            this.keep();
            this.paint();

            return;
        }

        this.ask(() => this.api.firstTry({ runId: this.runId, firstTry: params.firstTry }));
    }

    // ---- the state

    /**
     * A request that answers with the state - or with why not, and the state as it is
     */
    async ask(request) {
        if (this.busy) {
            return;
        }

        this.busy = true;
        this.asked += 1;
        this.notice(null);
        this.paint();

        try {
            const answer = await request();
            this.asked += 1;

            if (answer.kind === 'ok') {
                await this.take(answer.data);
            } else if (answer.data?.state) {
                await this.take({ ...answer.data.state });

                // The server does not have it, whatever this device remembers: asked for right here, ticked by nobody but them
                if (answer.data.error === 'no_consent') {
                    this.progress.consent = false;
                    this.keep();

                    if (this.hasConsentAgainTarget) {
                        this.consentAgainTarget.checked = false;
                    }
                }

                // "replaced" has its own lasting line
                this.earlierGone = this.earlierGone || answer.data.error === 'replaced';
                this.notice(answer.data.error === 'replaced' ? null : answer.data.error);
            } else {
                this.notice(answer.kind === 'offline' || answer.kind === 'server' ? 'offline' : 'refused');
            }
        } finally {
            this.busy = false;
            this.paint();
        }
    }

    async refresh() {
        const asked = this.asked;
        const answer = await this.api.state();

        if (answer.kind === 'ok' && asked === this.asked) {
            await this.take(answer.data);
        }
    }

    async take(state) {
        if (this.closed || state === null || typeof state !== 'object' || !state.round) {
            return;
        }

        this.state = state;
        await this.runChanged();
        this.paint();
        this.clearSent();
    }

    polled() {
        if (document.visibilityState === 'visible' && this.state.run !== null && !this.busy && this.step !== 'blocked' && (this.step !== 'official' || this.waitsForProfile())) {
            this.refresh();
        }
    }

    /**
     * Official, and the result still on its way to the profile: the question goes once it is there. Not asked for ever - after
     * a few minutes only when the page is shown again (onVisibility)
     */
    waitsForProfile() {
        return this.state.asksFirstTry === true && !this.state.run?.onProfile && this.officialSince !== null && Date.now() - this.officialSince < PROFILE_WAIT_MS;
    }

    /**
     * The outboxes are one run's: another try brings its own
     */
    runChanged() {
        const runId = this.state.run?.id ?? null;

        this.clearGone();

        if (runId !== this.runId) {
            this.runId = runId;
            this.officialSince = null;
            this.again = false;
            this.hideBoxPicture();
            this.progress = runId === null ? emptyProgress() : readProgress(this.storage, runId);
            this.opening = this.openOutboxes(runId).catch(() => {});
        }

        return this.opening;
    }

    /**
     * The server says which runs of theirs no longer count (dropped, or another one was begun): their pictures have no reason
     * to stay on the device - only these, the runs of others who used it are none of this page's
     */
    clearGone() {
        const { goneRuns, run } = this.state;

        // Read before it is taken off
        if (!this.beginning && finishedInVain({ goneRuns: goneRuns?.filter((id) => !this.cleared.has(id)), run, read: (id) => (id === this.runId ? this.progress : readProgress(this.storage, id)) })) {
            this.earlierGone = true;
        }

        for (const runId of this.state.goneRuns ?? []) {
            if (this.cleared.has(runId)) {
                continue;
            }

            this.cleared.add(runId);

            if (runId === this.runId) {
                // Still open here: closed by it, so that nothing on its way is put back
                this.events?.forget({ evenUnsent: true });
                this.media?.forget({ evenUnsent: true });
            }

            forgetRun({
                runId,
                storage: this.storage,
                open: [
                    (scope) => openEventOutbox({ scope, autoFlush: false, send: async () => ({ kind: 'offline' }) }),
                    (scope) => openMediaOutbox({ scope, autoFlush: false, presign: async () => ({ kind: 'offline' }), reportUploaded: async () => {} }),
                ],
            });
        }
    }

    /**
     * Sent, and every picture with the server: nothing stays on the device
     */
    async clearSent() {
        await this.opening;

        if (this.media === null || this.events === null || this.clearing === true || this.cleared.has(this.runId) || !['sent', 'accepted', 'official', 'refused'].includes(this.step)
            || picturesLeft({ media: this.media, events: this.events }).waiting > 0) {
            return;
        }

        const runId = this.runId;
        this.clearing = true;

        if (await forgetSentRun({ runId, storage: this.storage, media: this.media, events: this.events })) {
            this.cleared.add(runId);
        }

        this.clearing = false;
    }

    async openOutboxes(runId) {
        this.events?.close();
        this.media?.close();
        this.events = null;
        this.media = null;

        if (runId === null) {
            return;
        }

        const scope = scopeOf(runId);
        const roundId = this.state.round.id;
        const events = await openEventOutbox({
            scope,
            send: (batch) => this.api.events({ deviceId: this.deviceId, runId, events: batch }),
            onChange: () => this.paint(),
        });
        const media = await openMediaOutbox({
            scope,
            maxBytes: MAX_WAITING_BYTES,
            maxTimelapseBytes: MAX_WAITING_BYTES,
            presign: (request) => this.api.media({
                deviceId: this.deviceId,
                runId,
                kind: request.kind,
                takenMs: Math.round(request.takenMs),
                bytes: request.bytes,
                contentType: request.contentType,
                relatedEventId: request.eventId,
                previousFailure: request.previousFailure,
            }),
            reportUploaded: (report) => {
                const data = { mediaId: report.mediaId, bytes: report.bytes, kind: report.kind };

                if (Array.isArray(report.manifest) && report.manifest.length > 0) {
                    data.manifest = report.manifest;
                }

                return events.enqueue(buildEvent('media.uploaded', this.clock.stamp(), { id: uuidv7(), roundId, data }));
            },
            onChange: () => this.paint(),
        });

        if (this.closed || this.runId !== runId) {
            events.close();
            media.close();

            return;
        }

        this.events = events;
        this.media = media;
        events.flush();
        media.flush();
    }

    /**
     * @param {number|null} [perf] the moment on performance.now()'s clock (default: now)
     */
    record(type, data, perf = null) {
        if (this.runId === null) {
            return null;
        }

        const stamp = this.clock.stamp(perf);
        const event = buildEvent(type, stamp, { id: uuidv7(stamp.clientMs), roundId: this.state.round.id, data });
        const runId = this.runId;
        // A tap before the device's store is open waits for it - its moment is taken already
        this.opening.then(() => (runId === this.runId ? this.events?.enqueue(event) : undefined));

        return event;
    }

    keep() {
        writeProgress(this.storage, this.runId, this.progress);
    }

    hasFinishWaiting() {
        return this.progress.taps.some((tap) => this.events?.isPending(tap.id)) || (this.progress.pieces !== null && this.state.run?.pieces === null);
    }

    async photo(kind, eventId = null) {
        const runId = this.runId;

        try {
            const shot = await this.grabber.still();

            if (shot !== null && this.media !== null && runId === this.runId) {
                await this.media.enqueue({ kind, blob: shot.blob, takenMs: Math.round(shot.captureMs), eventId, roundId: this.state.round.id });
            }
        } catch (e) {
            // Without this photo the time-lapse's last pictures are there
        }
    }

    /**
     * Everything on the device is with the server - or the time given is over
     */
    async allSent(ms) {
        const until = Date.now() + ms;
        this.media?.flush();

        while (Date.now() < until && !this.closed && picturesLeft({ media: this.media, events: this.events }).waiting > 0) {
            await new Promise((resolve) => setTimeout(resolve, 250));
            this.events?.flush();
        }
    }

    // ---- the clock

    tick() {
        const before = this.step;
        this.paint();

        if (this.step === 'countdown') {
            this.beeps.scheduleCountdown(this.state.run.startedAtMs, this.clock.serverNow());
        }

        if (this.step === 'running' && this.state.run.anotherTry !== true) {
            this.at = this.runId;
        }

        if (before === 'countdown' && this.step === 'running') {
            this.beeps.goVibration();
            this.record('start.seen', {});
        }

        if (before === 'running' && this.step === 'pieces') {
            this.beeps.alarm();
        }

        if (this.step === 'pieces' && !this.progress.endPhoto && this.camera.status === 'live') {
            this.progress.endPhoto = true;
            this.keep();
            this.photo('end');
        }

        const run = this.state.run;
        this.timelapse.update({
            capturing: ['countdown', 'running'].includes(this.step) && this.camera.status === 'live' && this.media !== null && filmsHere({ run, deviceId: this.deviceId, chosen: this.filmHere }),
            consent: true,
            roundId: this.state.round.id,
            runStartedAtMs: run?.status === 'running' ? run.startedAtMs : null,
        });
        this.cameraFollows();
    }

    /**
     * On while there is something to film and this is the device that films; off as soon as the run is checked. After a
     * reload of a running solve it opens by itself - the browser asks nothing it has been told already.
     */
    cameraFollows() {
        const wanted = CAMERA_STEPS.includes(this.step);

        if (!wanted && this.camera.status !== 'idle') {
            this.camera.stop();
        } else if (wanted && this.camera.status === 'idle' && this.gone && this.state.run?.anotherTry !== true && ['countdown', 'running'].includes(this.step)
            && filmsHere({ run: this.state.run, deviceId: this.deviceId, chosen: this.filmHere })) {
            this.gone = false;
            this.camera.open();
        }

        if (['countdown', 'running'].includes(this.step)) {
            this.wakeLock.keep();
        }
    }

    cameraChanged() {
        if (this.videoTarget.srcObject !== this.camera.stream) {
            this.videoTarget.srcObject = this.camera.stream;
            this.videoTarget.play?.().catch?.(() => {});
        }

        this.element.dataset.camera = this.camera.status;
        this.element.dataset.facing = this.camera.facing;

        if (['countdown', 'running'].includes(this.step)) {
            if (this.camera.status === 'live' && this.cameraLost) {
                this.cameraLost = false;
                this.record('camera.back', {});
            } else if (!['live', 'opening'].includes(this.camera.status) && !this.cameraLost) {
                this.cameraLost = true;
                this.record('camera.lost', {});
            }
        }

        this.paint();
    }

    cameraEvent() {
        this.paint();
    }

    awake() {
        this.beeps.unlock();
        this.wakeLock.request();
    }

    listen() {
        this.onVisibility = () => {
            const hidden = document.visibilityState !== 'visible';

            if (['countdown', 'running'].includes(this.step)) {
                this.record(hidden ? 'page.hidden' : 'page.visible', {});
            }

            if (hidden) {
                this.timelapse.flush();
            } else {
                this.clock.check();
                this.refresh();

                if (['countdown', 'running'].includes(this.step) && ['ended', 'muted', 'error'].includes(this.camera.status)) {
                    this.camera.reopen();
                }
            }
        };
        this.onOnline = () => {
            this.record('network.online', {});
            this.events?.online();
            this.media?.online();
            this.refresh();
        };
        this.onOffline = () => {
            this.record('network.offline', {});
            this.paint();
        };
        // A reload, a closed page - also where it is asked first ("Leave this page?")
        this.onLeaving = () => this.timelapse.flush();
        this.onBeforeUnload = createBeforeUnloadHandler(() => ['countdown', 'running', 'undo', 'pieces', 'check'].includes(this.step)
            || picturesLeft({ media: this.media, events: this.events }).waiting > 0);
        // After a reload nobody has tapped yet, and a browser that denied the lock may grant it to a tap
        this.onTap = () => {
            if (['countdown', 'running'].includes(this.step) && this.wakeLock.state !== 'active') {
                this.awake();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);
        this.element.addEventListener('pointerup', this.onTap);
        window.addEventListener('online', this.onOnline);
        window.addEventListener('offline', this.onOffline);
        window.addEventListener('beforeunload', this.onLeaving);
        window.addEventListener('pagehide', this.onLeaving);
        window.addEventListener('beforeunload', this.onBeforeUnload);
    }

    unlisten() {
        this.element.removeEventListener('pointerup', this.onTap);
        document.removeEventListener('visibilitychange', this.onVisibility);
        window.removeEventListener('online', this.onOnline);
        window.removeEventListener('offline', this.onOffline);
        window.removeEventListener('beforeunload', this.onLeaving);
        window.removeEventListener('pagehide', this.onLeaving);
        window.removeEventListener('beforeunload', this.onBeforeUnload);
    }

    disableTurboDrive() {
        this.turboDrive = window.Turbo?.session?.drive ?? null;

        if (this.turboDrive !== null) {
            window.Turbo.session.drive = false;
        }
    }

    enableTurboDrive() {
        if (this.turboDrive !== null && window.Turbo?.session) {
            window.Turbo.session.drive = this.turboDrive;
        }
    }

    // ---- drawing

    paint() {
        if (this.closed || this.state === null) {
            return;
        }

        const now = this.clock.serverNow() ?? Date.now();
        const run = this.state.run;
        const step = stepOf({ state: this.state, progress: this.progress, nowMs: now, deviceId: this.deviceId, here: this.at !== null && this.at === this.runId, again: this.again });
        const finish = finishOf(run, this.progress);
        const limitMs = run?.startedAtMs ? run.endsAtMs - run.startedAtMs : null;

        if (step !== this.step) {
            const first = this.step === null;
            this.step = step;

            for (const section of this.element.querySelectorAll('[data-advance-step]')) {
                section.hidden = section.dataset.advanceStep !== step;
            }

            this.element.dataset.screen = { prepare: 'checklist', box: 'checklist', ready: 'checklist', countdown: 'countdown', running: 'running' }[step] ?? 'message';
            this.element.dataset.step = step;

            // Agreed to before every try, never ticked from the one before
            if (step === 'prepare' && this.hasConsentTarget) {
                this.consentTarget.checked = false;
            }

            if (!first) {
                window.scrollTo(0, 0);
                this.element.querySelector(`[data-advance-step="${step}"] [data-advance-heading]`)?.focus({ preventScroll: true });
            }
        }

        this.element.dataset.clock = shortClock(limitMs) ? 'short' : 'long';
        this.cameraBoxTarget.hidden = !CAMERA_STEPS.includes(step) || ['idle', 'denied', 'unavailable'].includes(this.camera.status);

        const live = this.camera.status === 'live';
        const left = picturesLeft({ media: this.media, events: this.events });
        const elapsed = run?.startedAtMs ? Math.max(0, Math.min(now, run.endsAtMs) - run.startedAtMs) : 0;
        this.field('elapsed', clockText(elapsed, { limitMs }));
        this.field('countdown', step === 'countdown' ? String(Math.max(1, Math.ceil((run.startedAtMs - now) / 1000))) : '');
        this.field('remaining', step === 'running' ? this.t('remaining', { time: countdownText(Math.max(0, run.endsAtMs - now)) }) : '');
        this.field('code', run?.code ?? '');
        this.field('undo', step === 'undo' ? this.t('undo', { seconds: Math.max(1, Math.ceil((finish.lastMs + UNDO_WINDOW_MS - now) / 1000)) }) : '');
        this.result(resultOf(run, this.progress), limitMs);
        this.field('problem', this.problemText());
        this.field('reason', run?.reason ?? '');
        this.field('pictures', left.waiting > 0 ? this.tc('pictures_waiting', Math.max(1, left.pictures)) : this.t('pictures_sent'));
        this.field('camera', this.cameraText());

        const consented = !this.hasConsentTarget || this.consentTarget.checked;
        this.show('openCamera', !live && this.camera.status !== 'opening');
        this.show('switchCamera', live);
        this.show('cameraAlert', ['countdown', 'running'].includes(step) && !live && this.camera.status !== 'opening' && filmsHere({ run, deviceId: this.deviceId, chosen: this.filmHere }));
        this.show('filmHere', ['countdown', 'running'].includes(step) && !live && !filmsHere({ run, deviceId: this.deviceId, chosen: this.filmHere }));
        this.show('offline', globalThis.navigator?.onLine === false);
        this.show('codeRanOut', step === 'box' && codeRanOut(run, now));
        this.show('codeGood', step === 'box' && !codeRanOut(run, now));
        this.show('reason', ['refused', 'prepare'].includes(step) && run?.status === 'refused' && (run.reason ?? '') !== '');
        this.show('sending', step === 'check' && left.waiting > 0);
        this.show('sendAll', step === 'check' && left.waiting === 0);
        this.show('lost', step === 'check' && left.lost > 0);
        this.show('uploading', ['sent', 'accepted', 'refused'].includes(step) && left.waiting > 0);
        this.show('video', run?.video?.status === 'ready' && typeof run.video.watchUrl === 'string');
        this.show('anotherTry', step === 'prepare' && run !== null);
        this.show('refusedBefore', step === 'prepare' && run?.status === 'refused');
        this.show('backToSolve', step === 'prepare' && this.again);
        this.show('earlierLost', step === 'prepare' && run?.status === 'running');
        this.show('stillCounts', ['running', 'undo', 'pieces', 'check'].includes(step) && run.anotherTry === true);

        if (step === 'official') {
            this.officialSince ??= Date.now();
        }

        this.show('startAgain', ['running', 'pieces', 'check'].includes(step) && run.anotherTry === true && !this.state.problem);
        this.show('sentLate', step === 'sent' && run.anotherTry === true);
        this.show('earlierGone', this.earlierGone);

        const askAgain = step === 'ready' && run.consent === false && this.progress.consent !== true;
        this.show('consentAgain', askAgain);
        this.enable('prepare', live && consented && !this.busy);
        this.enable('photographBox', live && !this.boxBusy && !this.busy && this.media !== null);
        this.enable('start', live && !this.busy && (!askAgain || this.agreedAgain()));
        this.enable('send', !this.busy);
        this.onProfile(step === 'official' ? run.onProfile ?? null : null);
        this.firstTry(this.state.asksFirstTry === true && !run?.onProfile && ['check', 'sent', 'accepted', 'official'].includes(step));
        this.video(run?.video ?? null);
    }

    problemText() {
        const key = `problem_${this.state.problem}`;

        return this.state.problem === null || this.textsValue[key] === undefined ? '' : this.t(key, { date: this.textsValue.from ?? '' });
    }

    cameraText() {
        const key = { live: 'camera_live', opening: 'camera_opening', denied: 'camera_denied', unavailable: 'camera_unavailable', busy: 'camera_busy' }[this.camera.status];

        return this.t(key ?? 'camera_idle');
    }

    /**
     * The result is on the profile: no question any more, but what the result says now and the way to it
     */
    onProfile(state) {
        this.show('onProfile', state !== null);
        this.field('onProfile', state === null ? '' : this.t(`profile_${state.says}`));

        for (const link of this.element.querySelectorAll('[data-advance-result-link]')) {
            link.hidden = typeof state?.url !== 'string';
            link.href = state?.url ?? '#';
        }
    }

    firstTry(asked) {
        this.show('firstTry', asked);
        const answer = this.state.run?.status === 'running' ? this.progress.firstTry : this.state.run?.firstTry ?? null;

        for (const button of this.element.querySelectorAll('[data-advance-first-try]')) {
            const chosen = answer !== null && String(answer) === button.dataset.advanceFirstTry;
            button.setAttribute('aria-pressed', String(chosen));
            button.classList.toggle('btn-primary', chosen);
            button.classList.toggle('btn-outline-primary', !chosen);
            button.disabled = this.busy;
        }
    }

    video(video) {
        const url = video?.status === 'ready' ? video.watchUrl : null;

        // The address is signed anew at every read: the one being played stays
        for (const player of this.playbackTargets) {
            if (url !== null && !player.getAttribute('src') && player.closest('[data-advance-step]')?.hidden === false) {
                player.src = url;
            }
        }

        for (const link of this.element.querySelectorAll('[data-advance-download]')) {
            if (typeof video?.downloadUrl === 'string') {
                link.href = video.downloadUrl;
            }
        }
    }

    showBoxPicture(blob) {
        if (this.boxUrl) {
            URL.revokeObjectURL(this.boxUrl);
        }

        this.boxUrl = URL.createObjectURL(blob);

        for (const image of this.boxPreviewTargets) {
            image.src = this.boxUrl;
            image.hidden = false;
        }
    }

    /**
     * Another run has a box picture of its own
     */
    hideBoxPicture() {
        if (this.boxUrl) {
            URL.revokeObjectURL(this.boxUrl);
            this.boxUrl = null;
        }

        for (const image of this.boxPreviewTargets) {
            image.removeAttribute('src');
            image.hidden = true;
        }
    }

    notice(code) {
        const key = code === null ? null : (this.textsValue[`notice_${code}`] !== undefined ? `notice_${code}` : 'notice_refused');
        this.noticeTarget.textContent = key === null ? '' : this.t(key);
        this.noticeTarget.hidden = key === null;
    }

    field(name, text) {
        for (const element of this.element.querySelectorAll(`[data-advance-field="${name}"]`)) {
            if (element.textContent !== text) {
                element.textContent = text;
            }
        }
    }

    /**
     * A time in the clock's size, pieces in words in the size of words
     */
    result({ seconds, piecesPlaced, piecesLeft }, limitMs) {
        const isTime = seconds !== null;
        const words = piecesPlaced !== null ? this.tc('pieces_placed', piecesPlaced) : (piecesLeft !== null ? this.tc('pieces_left', piecesLeft) : '');
        this.field('result', isTime ? clockText(seconds * 1000, { limitMs }) : words);

        for (const element of this.element.querySelectorAll('[data-advance-field="result"]')) {
            element.classList.toggle('compete-clock', isTime);
            element.classList.toggle('compete-clock--result', isTime);
        }
    }

    show(name, shown) {
        for (const element of this.element.querySelectorAll(`[data-advance-show="${name}"]`)) {
            element.hidden = !shown;
        }
    }

    enable(name, enabled) {
        for (const element of this.element.querySelectorAll(`[data-advance-button="${name}"]`)) {
            element.disabled = !enabled;
        }
    }

    t(key, params = {}) {
        const text = this.textsValue?.[key];

        return typeof text === 'string' ? fill(text, params) : key;
    }

    tc(key, count) {
        const text = this.textsValue?.[key];

        return text !== null && typeof text === 'object' ? fill(chooseTranslation(text.message, count, text.locale), { count }) : String(count);
    }
}

function deviceStorage() {
    try {
        window.localStorage.getItem('msp-advance');

        return window.localStorage;
    } catch (e) {
        return memoryStorage();
    }
}
