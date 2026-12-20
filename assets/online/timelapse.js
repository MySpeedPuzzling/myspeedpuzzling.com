/**
 * The time-lapse of a camera round (docs/features/online-competitions/venue.md §5): while the round runs on the device
 * that films, one 1280×720 JPEG every TIMELAPSE_EVERY_MS; FRAMES_PER_CHUNK of them make one chunk for the media outbox
 * (kind `timelapse_chunk`, about one a minute).
 *
 * The chunk format - simple for ffmpeg: the JPEGs one after another in one object (`….mjpeg`, application/octet-stream),
 * which ffmpeg reads as it is (`-f mjpeg`, or `-f image2pipe`), with the burst's manifest [{offset, length, captureMs}]
 * in the `media.uploaded` event, so every frame keeps its moment on the round's clock. The chunk's `takenMs` is its first
 * frame's moment, its `runStartedAtMs` the round clock's start: a Reset starts another time-lapse (another run), and the
 * frames of the run before are dropped, never sent (the server would refuse them anyway).
 *
 * Never in the way of anything: a picture is taken only while the one before is done (a slow phone skips a beat instead
 * of piling up work), every failure is swallowed, and the outbox puts chunks behind all evidence (media_outbox.js).
 *
 * With `growing` (the page of a solve in advance, where the pictures are the evidence) the unfinished chunk is kept on the
 * device after every picture, so a reload, Back or a closed page costs the moment without a camera and no more.
 *
 * Everything that touches the page is injected (grab, enqueue, timers), so the harness runs it on a fake clock.
 */

export const TIMELAPSE_EVERY_MS = 3000;
export const FRAMES_PER_CHUNK = 20;
// A solve in advance (advance_run_controller.js): smaller chunks - what never comes back to this device is lost for good
export const FRAMES_PER_ADVANCE_CHUNK = 10;
export const TIMELAPSE_KIND = 'timelapse_chunk';
export const TIMELAPSE_CONTENT_TYPE = 'application/octet-stream';

/**
 * May this device take time-lapse pictures now? Only a camera round's filming device (a pairing's Done button films
 * nothing), only while the round runs, never in practice or an organiser's preview, only for a person who switched
 * "Make my time-lapse" on (a withdrawn media consent keeps the state's `timelapse` off) and may record.
 *
 * @param {object} input
 * @param {boolean} input.wanted       the state's participant.timelapse
 * @param {boolean} input.withCamera   a camera round, on the device that films
 * @param {boolean} input.cameraLive
 * @param {boolean} input.mayRecord
 * @param {boolean} input.practice
 * @param {string} input.screen        the page's screen
 * @returns {boolean}
 */
export function timelapseCapturing({ wanted, withCamera, cameraLive, mayRecord, practice, screen }) {
    return wanted === true && withCamera === true && cameraLive === true && mayRecord === true && practice !== true && screen === 'running';
}

/**
 * One blob of the frames one after another, and its manifest.
 *
 * @param {{blob: Blob, captureMs: number}[]} frames
 * @returns {{blob: Blob, manifest: {offset: number, length: number, captureMs: number}[]}}
 */
export function buildChunk(frames) {
    const manifest = [];
    let offset = 0;

    for (const frame of frames) {
        manifest.push({ offset, length: frame.blob.size, captureMs: frame.captureMs });
        offset += frame.blob.size;
    }

    return { blob: new Blob(frames.map((frame) => frame.blob), { type: TIMELAPSE_CONTENT_TYPE }), manifest };
}

export class TimelapseCapture {
    /**
     * @param {object} options
     * @param {function(): Promise<{blob: Blob, captureMs: number}|null>} options.grab   one picture (FrameGrabber.timelapse())
     * @param {function(object): Promise<unknown>} options.enqueue   into the media outbox
     * @param {function(function(), number): unknown} [options.schedule]
     * @param {function(unknown): void} [options.cancel]
     * @param {number} [options.everyMs]
     * @param {number} [options.framesPerChunk]
     * @param {function(): string} [options.growing]   a new chunk's id: the chunk is handed over after every picture too
     *        (`growing: true`, the same id), never sent as long as it grows (media_outbox.js)
     */
    constructor({
        grab,
        enqueue,
        schedule = (task, ms) => setTimeout(task, ms),
        cancel = (timer) => clearTimeout(timer),
        everyMs = TIMELAPSE_EVERY_MS,
        framesPerChunk = FRAMES_PER_CHUNK,
        growing = null,
    }) {
        this.grab = grab;
        this.enqueue = enqueue;
        this.schedule = schedule;
        this.cancel = cancel;
        this.everyMs = everyMs;
        this.framesPerChunk = framesPerChunk;
        this.growing = growing;
        this.chunkId = null;
        this.timer = null;
        this.busy = false;
        this.closed = false;
        // The run being captured: its round and the clock's start
        this.roundId = null;
        this.runStartedAtMs = null;
        this.frames = [];
        this.capturing = false;
    }

    /**
     * Called by the page on every look at the state.
     *
     * @param {object} input
     * @param {boolean} input.capturing           timelapseCapturing()
     * @param {boolean} input.consent             "Make my time-lapse" is on
     * @param {string|null} input.roundId
     * @param {number|null} input.runStartedAtMs  the round clock's start (null: not started)
     */
    update({ capturing, consent, roundId, runStartedAtMs }) {
        if (this.closed) {
            return;
        }

        const run = Number.isFinite(runStartedAtMs) ? runStartedAtMs : null;

        if (consent !== true) {
            // Switched off (or the media consent withdrawn): nothing more is taken, nothing waiting here is sent
            this.forget();
            this.stop();
        } else if (run !== this.runStartedAtMs || roundId !== this.roundId) {
            // A Reset, another round: the frames of the run before are no part of this one
            this.forget();
        }

        this.roundId = roundId;
        this.runStartedAtMs = run;

        if (consent === true && capturing === true && run !== null) {
            this.start();

            return;
        }

        if (this.capturing) {
            // The run stopped (Finished, the time is up, the camera went): what was taken goes as a shorter chunk
            this.stop();
            this.send();
        }
    }

    /**
     * The page goes away or behind another one: what was taken goes now, as a shorter chunk
     */
    flush() {
        this.send();
    }

    close() {
        this.closed = true;
        this.stop();
        this.forget();
    }

    // ---- internals

    forget() {
        this.frames = [];
        this.chunkId = null;
    }

    start() {
        if (this.capturing) {
            return;
        }

        this.capturing = true;
        this.tick();
    }

    stop() {
        this.capturing = false;

        if (this.timer !== null) {
            this.cancel(this.timer);
            this.timer = null;
        }
    }

    tick() {
        this.timer = this.schedule(() => {
            this.timer = null;

            if (this.capturing && !this.closed) {
                this.tick();
            }
        }, this.everyMs);

        if (this.busy) {
            // The picture before is not done yet: this beat is skipped
            return;
        }

        this.take();
    }

    async take() {
        this.busy = true;
        const run = this.runStartedAtMs;
        const roundId = this.roundId;

        try {
            const shot = await this.grab();

            // Kept only for the run it was taken in (a Reset or a stop meanwhile drops it)
            if (shot !== null && shot !== undefined && this.capturing && run === this.runStartedAtMs && roundId === this.roundId) {
                this.frames.push({ blob: shot.blob, captureMs: shot.captureMs });

                if (this.frames.length >= this.framesPerChunk) {
                    this.send();
                } else if (this.growing !== null) {
                    this.chunkId ??= this.growing();
                    this.hand(this.frames, { id: this.chunkId, growing: true });
                }
            }
        } catch (e) {
            // No picture this beat (the camera went away) - the next one tries again
        } finally {
            this.busy = false;
        }
    }

    send() {
        if (this.frames.length === 0 || this.runStartedAtMs === null) {
            this.forget();

            return;
        }

        const frames = this.frames;
        const id = this.chunkId;
        this.frames = [];
        this.chunkId = null;
        this.hand(frames, id === null ? {} : { id });
    }

    /**
     * At once, not in a task of its own: a page that is going away runs no more of them
     */
    hand(frames, more) {
        try {
            const { blob, manifest } = buildChunk(frames);

            Promise.resolve(this.enqueue({
                kind: TIMELAPSE_KIND,
                blob,
                takenMs: frames[0].captureMs,
                manifest,
                contentType: TIMELAPSE_CONTENT_TYPE,
                roundId: this.roundId,
                runStartedAtMs: this.runStartedAtMs,
                ...more,
            })).catch(() => {
                // The outbox gave it up - a time-lapse with a gap, never a broken page
            });
        } catch (e) {
            // As above
        }
    }
}
