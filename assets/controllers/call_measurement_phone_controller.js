/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { MeasurementLog, TYPED, hasMiddleSize, measurementPlan, resultText, resultToSave, stepAt } from '../online/call_measurement.js';
import { ResultOutbox } from '../online/call_measurement_outbox.js';
import { hookPeers, limitSending, lostBetween, readPeers, SignReader } from '../online/call_measurement_peers.js';
import { MeasurementApi, joinMeasurement } from '../online/call_measurement_room.js';
import { CallPictures, StepLadder } from '../online/call_plan.js';
import { Camera } from '../online/camera.js';
import { createFrameBuffer } from '../online/frame_buffer.js';
import { FrameGrabber } from '../online/frame_grabber.js';
import { SOURCE_CAMERA } from '../online/live_session.js';
import { streamAnalysers } from '../online/lounge_sound.js';
import { TimelapseCapture } from '../online/timelapse.js';
import { VoiceActivity } from '../online/voice_activity.js';
import { ScreenWakeLock } from '../online/wake_lock.js';

const SAVED = 'msp-call-measurement';
const PHONE_NAME = 'msp-call-measurement-phone';
const SAMPLE_EVERY_MS = 5000;
const LAG_EVERY_MS = 100;
// A round takes a regular picture every 30 s
const PHOTO_EVERY_MS = 30000;
const PICTURES_WAIT_MS = 120000;
// The made-up voice buzzes for the whole run: heard, but bearable
const VOICE_VOLUME = 0.1;
const BIG = { width: 1280, height: 720 };
const KEPT_BIG = { ...BIG, keep: true };
const SMALL = { width: 320, height: 180 };

/**
 * The filming phone of the call's measuring page (/admin/call): films, takes every picture a real round takes, sends its
 * camera and receives the step's pictures. Nothing it films is kept or uploaded: pictures are counted and let go. The
 * finished result goes to our server by itself (ResultOutbox).
 */
export default class extends Controller {
    static targets = ['setup', 'mode', 'codec', 'detection', 'battery', 'last', 'running', 'video', 'line', 'step', 'pictures', 'result', 'text', 'batteryAfter', 'warmth', 'phone', 'outbox', 'outboxText', 'sendAgain', 'error', 'errorText', 'copied'];

    static values = { url: String, resultUrl: String, csrfToken: String, detector: Object };

    connect() {
        this.api = new MeasurementApi({ url: this.urlValue, csrfToken: this.csrfTokenValue, from: 'phone' });
        this.outbox = new ResultOutbox({
            storage: localStorage,
            api: new MeasurementApi({ url: this.resultUrlValue, csrfToken: this.csrfTokenValue, from: 'phone' }),
            onChange: (state) => this.showOutbox(state),
        });
        this.tiles = new Map();
        this.participants = [];
        this.ladder = new StepLadder();
        this.callPictures = new CallPictures();
        this.signs = new SignReader();
        this.timers = [];
        this.lagMs = 0;
        this.onVisibility = () => this.visibilityChanged();
        this.onPageHide = () => {
            this.save();
            // The session says goodbye now - that is the page going, not a lost connection
            this.leaving = true;
        };
        this.onPageShow = () => {
            this.leaving = false;
        };
        document.addEventListener('visibilitychange', this.onVisibility);
        window.addEventListener('pagehide', this.onPageHide);
        window.addEventListener('pageshow', this.onPageShow);
        this.phoneTarget.value = localStorage.getItem(PHONE_NAME) ?? '';
        this.goOnAfterReload();
        this.outbox.send();
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.onVisibility);
        window.removeEventListener('pagehide', this.onPageHide);
        window.removeEventListener('pageshow', this.onPageShow);
        this.stopEverything();
    }

    async start(event) {
        event.preventDefault();
        this.errorTarget.hidden = true;
        const query = new URLSearchParams(window.location.search);
        this.settings = {
            mode: this.modeTarget.value,
            codec: this.codecTarget.value,
            detection: this.detectionTarget.checked,
            stepMs: Number(query.get('step')) * 1000 || null,
            settleMs: Number(query.get('settle')) * 1000 || null,
        };
        localStorage.setItem(PHONE_NAME, this.phoneTarget.value);
        this.unlockSound();

        try {
            await this.openCamera();
            const { run } = await this.api.ask({ do: 'start', ...this.settings });
            this.run = run;
            await this.join();
            await this.waitForPictures();
            await this.cameraMoves();
            this.plan = measurementPlan(run.mode, this.settings);
            this.log = new MeasurementLog({ runId: run.id, plan: this.plan, startedAtMs: Date.now() });
            // A second run in this tab starts with every picture again
            this.ladder = new StepLadder();
            this.callPictures = new CallPictures();
            this.signs = new SignReader();
            await this.describeDevice();
            this.measure();
        } catch (e) {
            await this.giveUp(e);
        }
    }

    /** A start that failed: everybody out (each open minute costs) and the button again */
    async giveUp(e) {
        this.fail(e);
        this.stopEverything();
        this.runningTarget.hidden = true;
        this.setupTarget.hidden = false;

        if (this.run) {
            await this.closeRun();
            this.run = null;
            this.pictures = null;
        }
    }

    /** What a tab of this browser saved last - another tab's run too */
    saved() {
        try {
            return JSON.parse(localStorage.getItem(SAVED) ?? 'null');
        } catch (e) {
            // Nothing usable
            return null;
        }
    }

    /**
     * The page was loaded again in the middle of a run: it goes on by itself, and the load is counted. A run that is over
     * never comes back by itself: the page starts a new one, its result waits behind a button.
     */
    async goOnAfterReload() {
        const saved = this.saved();

        if (saved === null) {
            return;
        }

        const plan = measurementPlan(saved.log.mode, saved.settings);

        if (stepAt(plan, Date.now() - saved.log.startedAtMs) === null) {
            this.offerLast(saved);

            return;
        }

        try {
            const { run } = await this.api.ask({ do: 'look', run: saved.log.runId });

            if (run === null) {
                // Closed meanwhile: what was measured until then is still worth reading
                saved.log.environment['Cut short'] = 'the run was closed before its end';
                this.offerLast(saved);

                return;
            }

            this.run = run;
            this.settings = saved.settings;
            this.plan = plan;
            this.log = MeasurementLog.fromJSON(saved.log, plan);
            this.log.tell('Discarded by the browser', document.wasDiscarded === true ? 'yes' : 'no');
            this.unlockSound();
            await this.openCamera();
            await this.join();
            this.log.event('no pictures taken while the page loaded again', Date.now() - saved.atMs);
            this.measure();
        } catch (e) {
            this.fail(e);
        }
    }

    offerLast(saved) {
        this.last = saved;
        this.lastTarget.hidden = false;
    }

    showLast() {
        const { environment } = this.last.log;
        this.finished = true;
        this.endedAtMs = this.last.atMs ?? null;
        this.settings = this.last.settings;
        this.plan = measurementPlan(this.last.log.mode, this.last.settings);
        this.log = new MeasurementLog({ plan: this.plan, saved: this.last.log });
        // What was typed then is typed still; a run from before the page asked for the phone's name takes the one above
        this.phoneTarget.value = environment[TYPED.phone] || this.phoneTarget.value;
        this.batteryAfterTarget.value = environment[TYPED.batteryAfter] ?? '';
        this.warmthTarget.value = environment[TYPED.warmth] ?? '';
        this.showResult();
        this.saveResult();
    }

    unlockSound() {
        this.audioContext ??= new (window.AudioContext ?? window.webkitAudioContext)();
        this.audioContext.resume().catch(() => {});
    }

    async openCamera() {
        this.setupTarget.hidden = true;
        this.runningTarget.hidden = false;
        this.say('Opening the camera');
        this.camera = new Camera({
            storage: localStorage,
            onChange: () => {},
            onTrackEvent: (event) => this.log?.event(`camera ${typeof event === 'string' ? event : event?.type}`),
        });
        const status = await this.camera.open();

        if (status !== 'live') {
            throw new Error(`The camera is ${status}`);
        }

        this.videoTarget.srcObject = this.camera.stream;
        await this.videoTarget.play();
        await new Promise((resolve) => { setTimeout(resolve, 1000); });
        // Not every browser has to count the pictures of its own camera: only a counter that has moved is believed
        this.countsPictures = (this.picturesShown() ?? 0) > 1;
        this.wakeLock = new ScreenWakeLock().attach();
        this.wakeLock.request();
        this.grabber = new FrameGrabber({ video: this.videoTarget, toServerMs: (perf) => Date.now() - performance.now() + perf });
    }

    async join() {
        this.say('Joining');
        this.hook ??= hookPeers();
        const { key } = await this.api.ask({ do: 'key', run: this.run.id, as: 'phone' });
        this.identity = key.identity;
        const session = await joinMeasurement({ key, run: this.run, puzzleCamera: true, audioContext: this.audioContext, large: true });
        this.session = session;
        this.voices?.stop();
        this.voices = new VoiceActivity({ createAnalysers: () => streamAnalysers({ context: () => this.audioContext }) });
        session.onParticipants((list) => {
            if (this.session === session) {
                this.participants = list;
                this.showStep();
            }
        });
        // All that a round's page hears of a weak line: does it say anything when only the way to us is thin?
        session.room?.on?.('connectionQualityChanged', (value) => this.log?.moment(Date.now(), 'connection quality', `connection quality: ${value}`));
        session.onConnectionState(({ state, reason }) => {
            if (this.session === session) {
                this.connectionChanged(state, reason);
            }
        });
        // The session sends a copy of its own (track_copies.js), the proof pictures come from the page's track
        await this.session.publish(this.camera.track, { source: SOURCE_CAMERA });
        // A new connection knows nothing of the step's limits
        this.limitedFor = null;
        await this.beat({ step: 'joined' });
    }

    async waitForPictures() {
        const until = Date.now() + PICTURES_WAIT_MS;

        while (!(this.pictures?.length > 0)) {
            if (Date.now() > until) {
                throw new Error('No pictures came. Is /admin/call/pictures open on the computer?');
            }

            this.say('Waiting for the pictures of the computer');
            await new Promise((resolve) => { setTimeout(resolve, 2000); });
            await this.beat({ step: 'waiting' });
        }
    }

    picturesShown() {
        return this.videoTarget.getVideoPlaybackQuality?.().totalVideoFrames ?? null;
    }

    /** A camera that gives a few pictures and then stands still would spoil the whole run: better said now */
    async cameraMoves() {
        if (!this.countsPictures) {
            return;
        }

        const before = this.picturesShown();
        await new Promise((resolve) => { setTimeout(resolve, 2000); });

        if (this.picturesShown() - before < 10) {
            throw new Error('The camera stands still. Close other programs that use it and start again.');
        }
    }

    /** One after another: the last word must not be overtaken by an earlier one */
    beat(says) {
        this.beating = (this.beating ?? Promise.resolve()).then(() => this.sayBeat(says));

        return this.beating;
    }

    async sayBeat(says) {
        try {
            const { run, other } = await this.api.ask({ do: 'beat', run: this.run.id, says: { identity: this.identity, ...says } });
            this.pictures = Array.isArray(other?.identities) ? other.identities : this.pictures;
            this.judge = other?.judge ?? null;
            this.source = other?.source ?? null;

            // What the host did about our camera's picture when it stood still, each step once
            for (const { at, what } of Array.isArray(other?.standing) ? other.standing : []) {
                if (Number.isFinite(at) && at > (this.standingToldAt ?? 0)) {
                    this.standingToldAt = at;
                    this.log?.moment(at, 'the picture at the host', `this phone's picture at the host ${what}`);
                }
            }

            if (other?.voice === false) {
                this.log?.tell('Voice of the computer', 'missing for a while, so "voice recognised" is too low');
            }

            if (run === null) {
                this.log?.event('the run was closed on the server');
            }
        } catch (e) {
            this.log?.event('a call to our server failed');
        }
    }

    async describeDevice() {
        const settings = this.camera.settings();
        this.log.tell('Browser', navigator.userAgent);
        this.log.tell('Counts the pictures of its own camera', this.countsPictures ? 'yes' : 'no: a camera that stands still is not told');
        this.log.tell('Processor cores', navigator.hardwareConcurrency ?? null);
        this.log.tell('Memory (GB)', navigator.deviceMemory ?? null);
        this.log.tell('Camera', `${settings.width}x${settings.height} at ${settings.frameRate}`);
        this.log.tell('Codec', this.run.codec);
        this.log.tell('Hands-up detection', this.run.detection ? 'on' : 'off');
        this.log.tell(TYPED.phone, this.phoneTarget.value.trim());
        this.log.tell(TYPED.batteryBefore, this.batteryTarget.value);
        this.batteryManager = await navigator.getBattery?.().catch(() => null) ?? null;
    }

    measure() {
        this.say('');
        const buffer = createFrameBuffer({ now: () => Date.now() });
        this.grabber.start({
            wants: (atMs) => buffer.wants(atMs),
            onFrame: (blob, atMs) => {
                buffer.push(blob, atMs);
                this.log.ring(atMs, blob.size);
            },
        });
        this.timelapse = new TimelapseCapture({
            grab: async () => {
                const shot = await this.grabber.timelapse();

                if (shot !== null) {
                    this.log.timelapse(shot.captureMs, { bytes: shot.blob.size, size: `${shot.width}x${shot.height}` });
                }

                return shot;
            },
            // A round sends it; here it is let go
            enqueue: () => {},
        });
        this.timelapse.update({ capturing: true, consent: true, roundId: this.run.id, runStartedAtMs: this.log.data.startedAtMs });

        if (this.run.detection) {
            this.startDetection();
        }

        let lagFrom = performance.now();
        this.every(LAG_EVERY_MS, () => {
            const now = performance.now();
            this.lagMs = Math.max(this.lagMs, now - lagFrom - LAG_EVERY_MS);
            lagFrom = now;
        });
        this.every(PHOTO_EVERY_MS, () => this.photo('regular', () => this.grabber.small()));
        this.every(SAMPLE_EVERY_MS, () => this.sample());
        this.every(1000, () => this.showStep());
        this.every(1000, () => this.lookAtSecond());
        this.showStep();
    }

    every(ms, task) {
        this.timers.push(setInterval(task, ms));
    }

    async photo(kind, take) {
        const shot = await take().catch(() => null);

        if (shot !== null) {
            this.log.picture(shot.captureMs, kind, { bytes: shot.blob.size, size: `${shot.width}x${shot.height}` });
        }
    }

    async startDetection() {
        const { CompeteDetectionPage } = await import(/* webpackChunkName: "compete-detection" */ '../online/compete_detection_page.js');
        const none = () => {};
        this.detection = new CompeteDetectionPage({
            assets: this.detectorValue,
            grabber: this.grabber,
            clock: { toServerMs: (perf) => Date.now() - performance.now() + perf, serverNow: () => Date.now() },
            storage: localStorage,
            participantId: 'call-measurement',
            parts: new Map(),
            paint: { field: none, shown: none, data: none, t: (key) => key, tc: (key) => key },
            recordCandidate: () => this.log.event('hands up seen'),
            captureBurst: none,
            capturePhoto: none,
            onDetection: none,
            recordDetector: none,
            beeps: { chime: none },
            serverNow: () => Date.now(),
            requestRender: none,
        });
        // The set-up test of a round is left out: it asks the player to raise their hands
        this.detection.choice = { ...this.detection.choice, test: 'passed' };
        this.every(250, () => {
            this.detection.plan({
                mode: 'on',
                state: null,
                screen: 'running',
                ready: true,
                visible: document.visibilityState === 'visible',
                cameraLive: this.camera.status === 'live',
                practice: false,
                preview: false,
                secondScreen: false,
                takenOver: false,
                linkDead: false,
                entryConfirmed: false,
                runKey: this.run.id,
                startedAtMs: this.log.data.startedAtMs,
                detections: [],
                serverNowMs: Date.now(),
            });
            this.detection.tick();
        });
    }

    async sample() {
        const at = Date.now();
        const { groups, rttMs } = await readPeers(this.hook.peers, { middleSize: hasMiddleSize(this.run.mode) });

        if (this.finished) {
            // The result is on its way already, nothing may come after it
            return;
        }

        // The preview is where the proof pictures come from: when it stands still, they are worth nothing, whatever is sent
        const shown = this.countsPictures ? this.picturesShown() : null;

        if (shown !== null && this.shownBefore && shown - this.shownBefore.frames < (at - this.shownBefore.at) / 1000 && document.visibilityState === 'visible') {
            this.log.event('the camera of the proof pictures stood still', at - this.shownBefore.at);
        }

        this.shownBefore = shown === null ? null : { frames: shown, at };
        this.lookAtRules(at, groups, this.lagMs);

        this.log.sample(at, {
            groups,
            rttMs,
            lagMs: this.lagMs,
            voiceHeard: this.voices.speaking().size > 0,
            detector: this.detection?.telemetry() ?? null,
            judge: this.judge,
            source: this.source,
            battery: this.batteryManager === null || this.batteryManager === undefined
                ? null
                : { level: this.batteryManager.level, charging: this.batteryManager.charging },
        });
        this.lagMs = 0;
        this.save();
        await this.beat({ step: this.stepKey });
    }

    /** The step that follows our own rules (call_plan.js): what this reading says, and what they do about it */
    lookAtRules(at, groups, stoodStillMs) {
        const step = stepAt(this.plan, at - this.log.data.startedAtMs)?.step;
        const idOf = (tile) => tile?.track.mediaStreamTrack?.id ?? null;
        const signs = this.signs.read(groups, at, {
            tracks: new Set([...this.tiles.values()].map(idOf)),
            bigTrack: idOf(this.tiles.get(this.bigKey)),
            stoodStillMs,
        });

        if (step?.ownRules) {
            const changed = this.ladder.look(signs, at);
            const { element } = this.tiles.get(this.bigKey) ?? {};
            // The computer's own count beside it: did it really send as many as before?
            this.log.moment(at, 'reading', `big: ${element ? `${element.videoWidth}x${element.videoHeight}` : 'none'}, sent ${this.source?.fps?.toFixed(0) ?? 'not told'} a second; signs: ${JSON.stringify(signs, (name, value) => (typeof value === 'number' ? Math.round(value * 10) / 10 : value))}`);

            this.follow(changed, step, at);
        }
    }

    follow(changed, step, at) {
        if (changed !== null) {
            this.log.moment(at, 'step', `STEP ${changed.down ? 'down' : 'back'}: ${changed.step}${changed.sign === null ? '' : ` (${changed.sign})`}; now ${JSON.stringify(this.ladder.view())}`);
            this.receive(step);
        }
    }

    /** Only in the runs on a thin line: reading every second costs a phone something */
    async lookAtSecond() {
        const step = stepAt(this.plan, Date.now() - this.log.data.startedAtMs)?.step;

        if (!step?.watchVoice || this.readingSecond || this.finished) {
            return;
        }

        this.readingSecond = true;
        const { groups } = await readPeers(this.hook.peers, { middleSize: hasMiddleSize(this.run.mode) });
        this.readingSecond = false;
        const at = Date.now();
        const before = this.secondBefore;
        this.secondBefore = groups;

        if (before === undefined || this.finished) {
            return;
        }

        const { voice, pictures } = lostBetween(before, groups);
        this.log.voiceSecond(at, voice);

        if (step.ownRules) {
            this.follow(this.ladder.second(voice ?? pictures, at), step, at);
        }
    }

    save() {
        if (this.log && this.finished !== true) {
            this.keep();
        }
    }

    /** Never over a run that another tab began later */
    keep() {
        const other = this.saved();

        if (other !== null && other.log.startedAtMs > this.log.data.startedAtMs) {
            return;
        }

        localStorage.setItem(SAVED, JSON.stringify({ atMs: this.finished ? this.endedAtMs : Date.now(), log: this.log.toJSON(), settings: this.settings }));
    }

    showStep() {
        if (!this.log || this.finished) {
            return;
        }

        const now = stepAt(this.plan, Date.now() - this.log.data.startedAtMs);

        if (now === null) {
            this.finish();

            return;
        }

        this.stepTarget.textContent = `Step ${now.index + 1} of ${this.plan.steps.length}: ${now.step.label}, ${Math.ceil(now.leftMs / 1000)} s${now.judged ? '' : ' (settling)'}`;

        if (this.limitedFor !== now.step.key && this.session) {
            this.limitedFor = now.step.key;
            limitSending(this.hook.peers, now.step).catch(() => this.log.event('the sender refused a limit'));
        }

        if (this.stepKey !== now.step.key) {
            this.stepKey = now.step.key;
            // A full picture in every step: the same size and weight as without pictures = nothing lost for judging
            setTimeout(() => this.photo('full', () => this.grabber.still()), this.plan.settleMs + 2000);
        }

        this.receive(now.step);
    }

    /** Subscribes to the step's pictures, and only to them */
    receive(step) {
        const cameras = this.participants.filter((entry) => entry.camera && this.pictures?.includes(entry.identity));
        const host = cameras.find((entry) => entry.identity.startsWith('h:'));
        const small = cameras.filter((entry) => entry !== host).slice(0, step.small);
        const wanted = step.ownRules ? this.wantedByRules(cameras, step) : new Map(small.map((entry) => [entry.identity, SMALL]));

        if (step.big && host && !step.ownRules) {
            wanted.set(host.identity, step.keep ? KEPT_BIG : BIG);
        }

        for (const entry of cameras) {
            const size = wanted.get(entry.identity) ?? null;
            entry.camera.setSubscribed(size !== null, { atOnce: step.ownRules });

            if (size !== null) {
                entry.camera.setVideoDimensions(size);
            }

            this.paint(entry, size);
        }

        for (const identity of [...this.tiles.keys()]) {
            if (!wanted.has(identity)) {
                this.dropTile(identity);
            }
        }

        const voices = this.participants.filter((entry) => entry.microphone);
        // The last step without pictures is silent: is a voice at volume 0 still recognised?
        voices.forEach((entry) => {
            const track = entry.microphone.track;
            entry.microphone.setSubscribed(true);

            if (track && this.voiceTrack !== track) {
                this.voiceTrack = track;
                this.voiceElement ??= document.createElement('audio');
                track.attach(this.voiceElement);
            }

            track?.setVolume(step.key === 'none_again' ? 0 : VOICE_VOLUME);
        });
        this.voices.follow(voices.map((entry) => ({ key: entry.identity, track: entry.microphone.track?.mediaStreamTrack })));
    }

    wantedByRules(cameras, step) {
        const plan = this.callPictures.update({
            people: cameras.map((entry) => ({
                key: entry.identity,
                kind: entry.identity.startsWith('h:') ? 'host' : 'puzzler',
                camera: true,
                frame: (this.tiles.get(entry.identity)?.element.videoWidth ?? 0) > 0,
            })),
            stretches: this.voices.stretches(),
            steps: this.ladder.view(),
            room: step.small,
        }, Date.now());
        this.bigKey = plan.big?.key ?? plan.coming;

        return new Map([...plan.receive].map(([key, size]) => [key, size === 'keep' ? KEPT_BIG : SMALL]));
    }

    paint(entry, size) {
        const track = size === null ? null : entry.camera.track ?? null;
        const tile = this.tiles.get(entry.identity);

        if (tile?.track === track) {
            tile?.element.classList.toggle('is-big', size !== SMALL);

            return;
        }

        this.dropTile(entry.identity);

        if (track === null) {
            return;
        }

        const element = document.createElement('video');
        element.muted = true;
        element.playsInline = true;
        element.autoplay = true;
        element.classList.toggle('is-big', size !== SMALL);
        track.attach(element);
        this.picturesTarget.append(element);
        this.tiles.set(entry.identity, { element, track });
    }

    dropTile(identity) {
        const tile = this.tiles.get(identity);

        if (tile) {
            tile.track.detach(tile.element);
            tile.element.remove();
            this.tiles.delete(identity);
        }
    }

    connectionChanged(state, reason) {
        if (this.leaving) {
            return;
        }

        this.log?.event(`connection ${state}`);

        if (state === 'disconnected' && !this.finished) {
            this.log?.event(`joined again (${reason ?? 'no reason told'})`);
            setTimeout(() => this.join().catch((e) => this.fail(e)), 2000);
        }
    }

    visibilityChanged() {
        if (document.visibilityState === 'hidden') {
            this.hiddenAt = Date.now();
            this.save();
        } else if (this.hiddenAt) {
            this.log?.event('hidden', Date.now() - this.hiddenAt);
            this.hiddenAt = null;
        }
    }

    async finish() {
        this.finished = true;
        this.endedAtMs = Date.now();
        this.showResult();
        this.saveResult();
        // The computer takes the result from the last beat, then the meeting is closed: every open minute costs
        await this.beat({ step: 'finished', result: this.textTarget.value });
        this.stopEverything();
        await new Promise((resolve) => { setTimeout(resolve, 12000); });
        await this.closeRun();
    }

    /** Asked for again when the video service does not answer: the next pictures page would join a run left open */
    async closeRun() {
        for (let attempt = 1; attempt <= 3; attempt += 1) {
            try {
                await this.api.ask({ do: 'end', run: this.run.id });

                return;
            } catch (e) {
                await new Promise((resolve) => { setTimeout(resolve, 5000); });
            }
        }
    }

    showResult() {
        this.setupTarget.hidden = true;
        this.runningTarget.hidden = true;
        this.resultTarget.hidden = false;
        this.log.tell(TYPED.phone, this.phoneTarget.value.trim());
        this.log.tell(TYPED.batteryAfter, this.batteryAfterTarget.value);
        this.log.tell(TYPED.warmth, this.warmthTarget.value);
        this.textTarget.value = resultText(this.log.toJSON(), this.plan);
    }

    retell() {
        this.showResult();
        this.saveResult();
    }

    /** On the phone first, then to our server */
    saveResult() {
        try {
            this.keep();
            this.outbox.put(resultToSave(this.log.toJSON(), this.plan, { endedAtMs: this.endedAtMs }));
        } catch (e) {
            // The phone's storage is full: the text is there to be copied
            this.fail(e);

            return;
        }

        this.sendResults();
    }

    sendResults() {
        this.outbox.send();
    }

    showOutbox({ waiting, saved, error }) {
        this.outboxTarget.hidden = false;
        this.sendAgainTarget.hidden = waiting === 0;
        this.outboxTextTarget.textContent = waiting === 0
            ? `Saved: ${saved === 1 ? 'the result is' : `${saved} results are`} in the list.`
            : `Not saved yet${waiting > 1 ? ` (${waiting} results)` : ''}: ${error ?? 'something was typed meanwhile'}.`;
    }

    async copy() {
        this.textTarget.select();
        await navigator.clipboard.writeText(this.textTarget.value);
        this.copiedTarget.hidden = false;
    }

    again() {
        window.location.reload();
    }

    stopEverything() {
        this.timers.splice(0).forEach((timer) => clearInterval(timer));
        this.grabber?.stop();
        this.timelapse?.close();
        this.detection?.close();
        this.voices?.stop();
        [...this.tiles.keys()].forEach((identity) => this.dropTile(identity));
        this.session?.leave().catch(() => {});
        this.session = null;
        this.camera?.stop();
        this.wakeLock?.detach();
        this.hook?.restore();
        this.hook = null;
    }

    say(text) {
        this.lineTarget.textContent = text;
    }

    fail(e) {
        this.errorTarget.hidden = false;
        this.errorTextTarget.textContent = e?.message ?? String(e);
    }
}
