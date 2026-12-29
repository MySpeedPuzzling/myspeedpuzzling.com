/**
 * The hosts heard while solving (docs/features/online-competitions/venue-parts.md §2 "As built: hearing the hosts", §3 "As
 * built: A - Stage") - a panel on the seam (panels.js) without anything to see: from the countdown to Done the page plays
 * the Stage's voices - its hosts and whoever stands on it. **Never the Lounge** and never a picture. The row above the
 * clock says who talks and has "Sound off" (hosts_voice.js); the video page tells this panel what to do (hostsWish()):
 *
 * - **'hear'** (a round with the camera by itself, the simple timer after its tap): `GET …/stage?hear=1` (the server counts
 *   the person as watching - StageAudience - and tells somebody who still solves two things of the stage: `live` and its
 *   `voices`) within 2 s (at once after a tap), on `online.stage` after a random 0-2 s, never closer than 3 s, every 20 s without a live stream
 *   (paced_reader.js), POLL_MS after each answer anyway (the audience forgets a listener after 45 s) or sooner at the
 *   answer's `changesAtMs` - a host whose page died goes with nobody left to signal it -, again in resumed().
 *   Never `…/venue`: the Lounge is not read. A read that fails keeps what was playing.
 * - **'ask'** (the simple timer before "Hear the hosts"): the same reads without the mark, nothing plays - the row only
 *   learns whether there is somebody to hear.
 * - **'none'** (silenced): it reads nothing.
 * - **The countdown**: until the first answer the voices of the lobby's stage go on (voicesJustNow()), so a host counting
 *   down is not cut off.
 * - Only on the device with the sound (context.device().sound - two devices of one entry play it once). Leaving the
 *   running screen (Done, the round's end) silences it; the stage panel takes over with its own read.
 *
 * No DOM at import; the reader's timers are injected (tests/online-lounge-panel-harness.mjs).
 */
import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { changeReadDelayMs, POLL_MS, readStage, STAGE_MESSAGE, URL_ATTRIBUTE } from './stage_panel.js';

export const SCREENS = Object.freeze(['countdown', 'running']);
// The read that counts this page as listening (ApiStageController)
export const HEAR_QUERY = 'hear=1';
// After a reload the panel is there before the page's video (a chunk of its own)
export const VIDEO_CHECK_MS = 500;

/** The stage's address with the listening mark */
export function hearUrl(url) {
    if (typeof url !== 'string' || url === '') {
        return null;
    }

    return `${url}${url.includes('?') ? '&' : '?'}${HEAR_QUERY}`;
}

export function createLoungeTalkPanel({ fetch: request, readerOptions = {} } = {}) {
    const timers = readerOptions.timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };
    let context = null;
    let element = null;
    let reader = null;
    let poll = null;
    let check = null;
    let stopListening = null;
    let live = false;
    let voices = null;
    // Whether anything is known yet: an answer, or the lobby's a moment ago
    let known = false;

    const page = () => context?.video?.() ?? null;
    const wish = () => page()?.hostsWish?.() ?? 'hear';

    const soundHere = () => {
        try {
            return context?.device?.()?.sound !== false;
        } catch (e) {
            return true;
        }
    };

    const serverNow = () => {
        try {
            return context?.clock?.serverNow?.() ?? null;
        } catch (e) {
            return null;
        }
    };

    const play = () => {
        const video = page();
        const on = live && soundHere() && wish() === 'hear';

        video?.stage?.(on ? { live: true, voices } : { live: false, voices: [] });
        video?.stageAir?.(live);
    };

    const stopReading = () => {
        reader?.stop();
        reader = null;
        timers.clear(poll);
        poll = null;
    };

    const read = (spread) => {
        reader = new PacedReader({
            load: () => {
                const url = element?.getAttribute?.(URL_ATTRIBUTE) ?? null;

                return readStage(wish() === 'hear' ? hearUrl(url) : url, request === undefined ? {} : { fetch: request });
            },
            onAnswer: (answer) => {
                // Counted as listening while it listens: read again before the audience forgets this page
                timers.clear(poll);
                poll = timers.set(() => reader?.signal(), Math.min(POLL_MS, changeReadDelayMs(answer, serverNow()) ?? POLL_MS));

                // A read that failed: what played goes on
                if (answer !== null) {
                    known = true;
                    live = answer.live === true || answer.stage?.live === true;
                    voices = Array.isArray(answer.voices) ? answer.voices.filter((identity) => typeof identity === 'string') : null;
                    play();
                }
            },
            streamLive: () => context?.streamLive?.() === true,
            ...readerOptions,
        });
        reader.start({ spread });
    };

    // By the tap (reads at once) or as mounted (spread: the countdown comes to every page of the round at one moment)
    const follow = ({ spread = false } = {}) => {
        stopReading();

        if (wish() === 'none') {
            const wasLive = live;
            live = false;
            voices = null;
            page()?.stage?.({ live: false, voices: [] });
            // Silenced here is not "nobody is live": with the sound on again the row waits for the answer
            page()?.stageAir?.(wasLive);

            return;
        }

        if (live) {
            play();
        }

        read(spread);
    };

    const begin = () => {
        const video = page();

        if (video === null) {
            check = timers.set(begin, VIDEO_CHECK_MS);

            return;
        }

        check = null;
        stopListening = video.onHosts?.(() => follow()) ?? null;
        const before = video.voicesJustNow?.() ?? null;

        if (before !== null) {
            known = true;
            live = true;
            voices = before;
        }

        follow({ spread: true });
    };

    return {
        name: 'lounge_talk',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            live = false;
            voices = null;
            known = false;
            begin();
        },

        // The device's sound may have moved to the other device of the entry
        update() {
            if (reader !== null && known) {
                play();
            }
        },

        resumed() {
            reader?.resume();
        },

        received(data) {
            if (data?.type === STAGE_MESSAGE) {
                reader?.signal();
            }
        },

        unmount() {
            timers.clear(check);
            check = null;
            stopReading();
            stopListening?.();
            stopListening = null;
            // Nothing said about the hosts: the stage panel reads at once
            page()?.stage?.({});
            live = false;
            voices = null;
            element = null;
            context = null;
        },
    };
}

register(createLoungeTalkPanel());
