/**
 * "Hear the talk" while solving (docs/features/online-competitions/venue-parts.md §2 "Running", §4) - a panel on the
 * seam (panels.js) without anything to see: on the running screen the page plays the lounge's voices the server lists,
 * only while the device's switch is on (round_settings.js hearTheTalk(): off by default, set on Get ready) and only on the
 * device with the sound (context.device().sound - two devices of one entry play it once). Never a microphone: who is
 * still solving does not speak in the lounge (`speak` is always false here).
 *
 * - **Off** (the default): it reads nothing and plays nothing - a hall of 150 puzzlers does not ask the venue for it.
 * - **On**: `GET …/venue` (the same answer as the lounge's - `heard`, the hall's voices, a blocked person already left
 *   out for this viewer) at once, on `online.venue` after a random 0-2 s, never closer than 3 s, every 20 s without a
 *   live stream (paced_reader.js), again in resumed(). The voices play while the lounge is open and the person is not
 *   taken out; a read that fails keeps what was playing.
 *   **And the stage's hosts** (venue-parts.md §3): whether the stage is on air now, from the stage's own read on its own
 *   signal - the server tells somebody who still solves that and nothing else of it (`live`). Without the choice the page
 *   never asks, so it never hears them (host_voices.js). The lounge may be closed: the stage does not need it.
 * - Leaving the running screen (Done, the round's end) silences it; the lounge panel takes over with its own rule.
 *
 * No DOM at import; storage and the reader's timers are injected (tests/online-lounge-panel-harness.mjs).
 */
import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { hearTheTalk } from './round_settings.js';
import { readStage, STAGE_MESSAGE, URL_ATTRIBUTE } from './stage_panel.js';

export const SCREENS = Object.freeze(['running']);
const VENUE_SIGNAL = 'online.venue';

/**
 * Whether the talk plays while solving, from the venue answer: the lounge is open and the person may be there or is
 * only still solving (`still_solving` is why they cannot speak, not why they cannot listen)
 */
export function talkAudible(answer) {
    const lounge = answer?.lounge ?? null;
    const refused = answer?.me?.refused ?? null;

    return lounge !== null && lounge.open === true && (refused === null || refused === undefined || refused === 'still_solving');
}

export function createLoungeTalkPanel({ storage = globalThis.localStorage ?? null, fetch: request, readerOptions = {} } = {}) {
    let context = null;
    let reader = null;
    let answer = null;
    let stageReader = null;
    let stageLive = false;

    const soundHere = () => {
        try {
            return context?.device?.()?.sound !== false;
        } catch (e) {
            return true;
        }
    };

    const play = (leaving = false) => {
        const video = context?.video?.() ?? null;

        if (video === null || typeof video.lounge !== 'function') {
            return;
        }

        const lounge = answer?.lounge ?? null;
        video.lounge({
            voices: Array.isArray(lounge?.heard) ? lounge.heard : null,
            hear: !leaving && soundHere() && talkAudible(answer),
            speak: false,
        });
        video.stage?.({ live: !leaving && soundHere() && stageLive });
    };

    return {
        name: 'lounge_talk',
        screens: [...SCREENS],

        mount(element, panelContext) {
            context = panelContext;
            answer = null;
            stageLive = false;

            if (!hearTheTalk(storage, { inLounge: false })) {
                return;
            }

            reader = new PacedReader({
                load: async () => {
                    const read = await context.api.venue();

                    return read?.kind === 'ok' && read.data !== null && typeof read.data === 'object' ? read.data : null;
                },
                onAnswer: (read) => {
                    if (read !== null && 'lounge' in read) {
                        answer = read;
                        play();
                    }
                },
                streamLive: () => context?.streamLive?.() === true,
                ...readerOptions,
            });
            reader.start();
            stageReader = new PacedReader({
                load: () => readStage(element?.getAttribute?.(URL_ATTRIBUTE) ?? null, request === undefined ? {} : { fetch: request }),
                onAnswer: (read) => {
                    // A read that failed: what played goes on, as with the lounge
                    if (read !== null) {
                        stageLive = read.live === true || read.stage?.live === true;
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
            if (reader !== null) {
                play();
            }
        },

        resumed() {
            reader?.resume();
            stageReader?.resume();
        },

        received(data) {
            if (data?.type === VENUE_SIGNAL) {
                reader?.signal();
            } else if (data?.type === STAGE_MESSAGE) {
                stageReader?.signal();
            }
        },

        unmount() {
            if (reader !== null) {
                play(true);
            }

            reader?.stop();
            stageReader?.stop();
            reader = null;
            stageReader = null;
            answer = null;
            stageLive = false;
            context = null;
        },
    };
}

register(createLoungeTalkPanel());
