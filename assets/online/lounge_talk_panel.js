/**
 * "Hear the stage" while solving (docs/features/online-competitions/venue-parts.md §2 "Running", §3 "As built: A -
 * Stage") - a panel on the seam (panels.js) without anything to see: on the running screen the page plays the stage's
 * voices - its hosts and whoever stands on it - only while the device's switch is on (round_settings.js hearTheTalk():
 * off by default, set on Get ready) and only on the device with the sound (context.device().sound - two devices of one
 * entry play it once). **Never the Lounge** and never a picture: who is still solving hears the stage only.
 *
 * - **Off** (the default): it reads nothing and plays nothing - a hall of 150 puzzlers does not ask for it.
 * - **On**: `GET …/stage?hear=1` (the server counts the person as watching - StageAudience - and tells somebody who
 *   still solves two things of the stage: `live` and its `voices`) at once, on `online.stage` after a random 0-2 s, never
 *   closer than 3 s, every 20 s without a live stream (paced_reader.js), POLL_MS after each answer anyway (the
 *   audience forgets a listener after 45 s), again in resumed(). Never `…/venue`: the Lounge is not read. A read that
 *   fails keeps what was playing.
 * - **Off, with the hosts always heard** (host_sound.js STAGE_HOSTS_ALWAYS_HEARD, not decided yet): it reads as On and
 *   plays the hosts of the stage only, never a guest.
 * - Leaving the running screen (Done, the round's end) silences it; the stage panel takes over with its own read.
 *
 * No DOM at import; storage and the reader's timers are injected (tests/online-lounge-panel-harness.mjs).
 */
import { STAGE_HOSTS_ALWAYS_HEARD } from './host_sound.js';
import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { hearTheTalk } from './round_settings.js';
import { POLL_MS, readStage, STAGE_MESSAGE, URL_ATTRIBUTE } from './stage_panel.js';

export const SCREENS = Object.freeze(['running']);
// The read that counts this page as listening (ApiStageController)
export const HEAR_QUERY = 'hear=1';

// A host's id in the hall (host_voices.js) - a guest's never begins so
const HOST_IDENTITY = /^h:/;

/** The stage's address with the listening mark */
export function hearUrl(url) {
    if (typeof url !== 'string' || url === '') {
        return null;
    }

    return `${url}${url.includes('?') ? '&' : '?'}${HEAR_QUERY}`;
}

export function createLoungeTalkPanel({ storage = globalThis.localStorage ?? null, fetch: request, readerOptions = {}, hostsAlwaysHeard = STAGE_HOSTS_ALWAYS_HEARD } = {}) {
    const timers = readerOptions.timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };
    let context = null;
    let stageReader = null;
    let poll = null;
    let stageLive = false;
    let voices = null;
    // "Hear the stage" is off: its hosts only
    let hostsOnly = false;

    const soundHere = () => {
        try {
            return context?.device?.()?.sound !== false;
        } catch (e) {
            return true;
        }
    };

    const play = (leaving = false) => {
        const video = context?.video?.() ?? null;
        const live = !leaving && soundHere() && stageLive;

        const heard = hostsOnly && voices !== null ? voices.filter((identity) => HOST_IDENTITY.test(identity)) : voices;

        video?.stage?.(live ? { live: true, voices: heard } : {});
    };

    return {
        name: 'lounge_talk',
        screens: [...SCREENS],

        mount(element, panelContext) {
            context = panelContext;
            stageLive = false;
            voices = null;

            const switchedOn = hearTheTalk(storage, { inLounge: false });
            hostsOnly = !switchedOn;

            if (!switchedOn && !hostsAlwaysHeard) {
                return;
            }

            stageReader = new PacedReader({
                load: () => readStage(hearUrl(element?.getAttribute?.(URL_ATTRIBUTE) ?? null), request === undefined ? {} : { fetch: request }),
                onAnswer: (read) => {
                    // Counted as listening while it listens: read again before the audience forgets this page
                    timers.clear(poll);
                    poll = timers.set(() => stageReader?.signal(), POLL_MS);

                    // A read that failed: what played goes on
                    if (read !== null) {
                        stageLive = read.live === true || read.stage?.live === true;
                        voices = Array.isArray(read.voices) ? read.voices.filter((identity) => typeof identity === 'string') : null;
                        play();
                    }
                },
                streamLive: () => context?.streamLive?.() === true,
                ...readerOptions,
            });
            stageReader.start();
        },

        // The device's sound may have moved to the other device of the entry
        update() {
            if (stageReader !== null) {
                play();
            }
        },

        resumed() {
            stageReader?.resume();
        },

        received(data) {
            if (data?.type === STAGE_MESSAGE) {
                stageReader?.signal();
            }
        },

        unmount() {
            if (stageReader !== null) {
                play(true);
            }

            stageReader?.stop();
            stageReader = null;
            timers.clear(poll);
            poll = null;
            stageLive = false;
            voices = null;
            context = null;
        },
    };
}

register(createLoungeTalkPanel());
