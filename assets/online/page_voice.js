/**
 * The compete page's voice AudioContext: the host's voice, the lounge and the talk play through it
 * (`roomOptions.webAudioMix`, compete_video_runtime.js). Created and resumed inside a tap ("I'm ready", "Tap here once",
 * Join, any tap while it is held back) - browsers start sound only from one; resumed without a tap when the page is
 * back from the background where the browser lets it (puzzler_away.js).
 */

/** A new voice context - null where the browser has none */
export function createVoiceContext(win = globalThis) {
    try {
        const AudioContextClass = win.AudioContext ?? win.webkitAudioContext ?? null;

        return AudioContextClass === null ? null : new AudioContextClass();
    } catch (e) {
        return null;
    }
}

/** Inside a tap: the context runs, and iOS unlocks on a sound started by the tap itself */
export function unlockVoiceContext(context) {
    try {
        if (context !== null && context.state !== 'running') {
            context.resume?.()?.catch?.(() => {});
            const source = context.createBufferSource();
            source.buffer = context.createBuffer(1, 1, 22050);
            source.connect(context.destination);
            source.start(0);
        }
    } catch (e) {
        // Asked again with the next tap
    }
}

/** An AudioContext held back (`suspended`) or stopped by the platform (WebKit's `interrupted`) runs again */
export function resumeContext(context) {
    const state = context?.state;

    if ((state === 'suspended' || state === 'interrupted') && typeof context.resume === 'function') {
        try {
            context.resume()?.catch?.(() => {});
        } catch (e) {
            // Tried again by the next tap
        }

        return true;
    }

    return false;
}
