/**
 * What both sides of the call's measuring page share: asking the server (`/admin/call/run`) and joining the run's meeting
 * through the site's own session (live_session.js), so the pictures travel exactly as in a round.
 */
import { hasMiddleSize } from './call_measurement.js';
import { joinRoom, keyOptions } from './live_session.js';

export class MeasurementApi {
    constructor({ url, csrfToken, from }) {
        this.url = url;
        this.csrfToken = csrfToken;
        this.from = from;
    }

    async ask(what) {
        const answer = await fetch(this.url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrfToken },
            body: JSON.stringify({ from: this.from, ...what }),
            signal: AbortSignal.timeout(15000),
        });

        if (!answer.ok) {
            throw new Error(`The server answered ${answer.status}`);
        }

        return answer.json();
    }
}

// Nobody has a name here: every made-up person of the meeting is shown
const EVERYBODY_KNOWN = {
    self: null,
    person: (identity) => ({ id: identity, name: '', strip: true }),
    host: () => ({ name: '' }),
    onChange: () => () => {},
    missed: () => {},
    onStrip: () => true,
};

/**
 * The SDK with another codec for what this browser sends. Everybody in the run has to be able to open it.
 */
async function sdkWith(codec) {
    const module = await import(/* webpackChunkName: "realtimekit" */ '@cloudflare/realtimekit');

    if (module.WITHOUT_DEVICE_NAMES !== true) {
        throw new Error('The RealtimeKit SDK was built with the real navigator');
    }

    if (codec === 'VP8') {
        return module;
    }

    return {
        default: {
            init: (options) => module.default.init({
                ...options,
                defaults: { ...options.defaults, mediaProducerConfiguration: { video: { codec } } },
            }),
        },
    };
}

/**
 * `large`: this one sends a large picture (the phone, the host) - in a run with three sizes also the middle one. The made-up
 * puzzlers' small pictures stay as they are, but ask as everybody in the run does
 */
export function joinMeasurement({ key, run, puzzleCamera, audioContext, large }) {
    const threeSizes = hasMiddleSize(run.mode);

    return joinRoom({
        ...keyOptions(key),
        people: EVERYBODY_KNOWN,
        showUnnamed: true,
        puzzleCamera,
        middleSize: large && threeSizes,
        largestSize: threeSizes ? 'f' : 'h',
        roomOptions: audioContext ? { webAudioMix: { audioContext } } : {},
        connectOptions: { autoSubscribe: false },
        loadClient: () => sdkWith(run.codec),
    });
}
