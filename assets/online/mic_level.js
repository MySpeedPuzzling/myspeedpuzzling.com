/**
 * The microphone's level, on this device only (docs/features/online-competitions/venue-parts.md §2 "Get ready" - "Test
 * my microphone", and the practice's lounge step): opens the microphone (the tap also asks the system for the
 * permission now, so the question does not come in the lounge), measures how loud it is for the bar, and closes it.
 * **Nothing is sent or recorded**: no track goes to a room, no sample is kept - only a number from 0 to 1 for a bar.
 *
 * Every way out stops the tracks and closes the audio context: stop(), the time running out (`durationMs`, the test's
 * 10 s), a failure. No DOM at import; getUserMedia, the AudioContext and the timers are injected
 * (tests/online-round-screens-harness.mjs).
 */

export const MIC_TEST_MS = 10_000;
export const LEVEL_EVERY_MS = 100;

/**
 * The level of one frame of samples (0-128 around 128, an AnalyserNode's byte time domain): the peak distance from the
 * middle, scaled so speech at a normal distance fills most of the bar
 */
export function levelOf(samples) {
    let peak = 0;

    for (const sample of samples) {
        peak = Math.max(peak, Math.abs(sample - 128));
    }

    return Math.min(1, (peak / 128) * 2);
}

/**
 * Opens the microphone and reports its level until stop() or `durationMs`.
 *
 * @param {object} options
 * @param {function(object): Promise<MediaStream>|null} [options.getUserMedia]
 * @param {function(new: AudioContext)|null} [options.AudioContext]
 * @param {function(number): void} options.onLevel     0..1, every LEVEL_EVERY_MS
 * @param {function('done'|'stopped'|'denied'|'failed'): void} [options.onEnd]   once, whichever way it ended
 * @param {number|null} [options.durationMs]           null = until stop()
 * @param {{set: function, clear: function}} [options.timers]
 * @returns {{stop: function(): void, opened: Promise<boolean>}}
 */
export function openMicLevel({
    getUserMedia = typeof globalThis.navigator?.mediaDevices?.getUserMedia === 'function'
        ? (constraints) => globalThis.navigator.mediaDevices.getUserMedia(constraints)
        : null,
    AudioContext = globalThis.AudioContext ?? globalThis.webkitAudioContext ?? null,
    onLevel,
    onEnd = () => {},
    durationMs = MIC_TEST_MS,
    timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
}) {
    let stream = null;
    let context = null;
    let ticker = null;
    let deadline = null;
    let ended = false;

    const close = (how) => {
        if (ended) {
            return;
        }

        ended = true;
        timers.clear(ticker);
        timers.clear(deadline);
        ticker = null;
        deadline = null;

        try {
            stream?.getTracks?.().forEach((track) => track.stop());
        } catch (e) {
            // Gone already
        }

        try {
            context?.close?.();
        } catch (e) {
            // Closed already
        }

        stream = null;
        context = null;

        try {
            onLevel(0);
        } catch (e) {
            // A bar that went
        }

        try {
            onEnd(how);
        } catch (e) {
            // The caller went
        }
    };

    const opened = (async () => {
        if (getUserMedia === null) {
            close('failed');

            return false;
        }

        // The audio context is made in the tap itself (this part runs before the first await): iOS starts one made later
        // suspended, and its bar would stay empty - "we heard nothing" from a microphone that works
        if (AudioContext !== null) {
            try {
                context = new AudioContext();
                context.resume?.()?.catch?.(() => {});
            } catch (e) {
                context = null;
            }
        }

        let got;

        try {
            got = await getUserMedia({ audio: true, video: false });
        } catch (error) {
            close(error?.name === 'NotAllowedError' || error?.name === 'SecurityError' ? 'denied' : 'failed');

            return false;
        }

        // Stopped while the system asked
        if (ended) {
            got?.getTracks?.().forEach((track) => track.stop());

            return false;
        }

        stream = got;

        if (context === null) {
            // The permission is asked and the microphone opens - just no bar
            deadline = durationMs === null ? null : timers.set(() => close('done'), durationMs);

            return true;
        }

        try {
            const source = context.createMediaStreamSource(stream);
            const analyser = context.createAnalyser();
            analyser.fftSize = 512;
            source.connect(analyser);
            const samples = new Uint8Array(analyser.fftSize);
            const tick = () => {
                if (ended) {
                    return;
                }

                analyser.getByteTimeDomainData(samples);
                onLevel(levelOf(samples));
                ticker = timers.set(tick, LEVEL_EVERY_MS);
            };
            tick();
        } catch (e) {
            close('failed');

            return false;
        }

        deadline = durationMs === null ? null : timers.set(() => close('done'), durationMs);

        return true;
    })();

    return {
        stop: () => close('stopped'),
        opened,
        isOpen: () => !ended,
    };
}
