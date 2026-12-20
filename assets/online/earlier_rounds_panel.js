/**
 * "Your earlier rounds" on the compete page (docs/features/online-competitions/README.md §5.4 "After a round"): whoever is
 * at another round already - or at their last one - still has the result and the time-lapse of the rounds before, guests too:
 * the personal link is the access right.
 *
 * - **When**: only while the state says that another round of the event is over (`earlierRounds`).
 * - **What it reads**: `GET …/earlier-rounds` once when it mounts (spread: a whole round ends, and goes on, at one moment), on the page's return and when a row is opened - never in
 *   the state, so the phones' frequent reads carry nothing of it. `{rounds: [{id, name, endedAtMs, result: {state, place,
 *   seconds, pieces}|null, timelapse, resultsUrl|null}]}`, the latest first; only the link's own rounds.
 * - **The time-lapse** is the panel of "Your time-lapse is ready" itself (timelapse_video_panel.js: being made, watch,
 *   download, the share switch), asked about that round and started when its row is opened.
 * - No DOM at import; the timers are injected (tests/online-after-round-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { formatClock } from './round_state.js';
import { createTimelapseVideoPanel, POLL_FOR_MS } from './timelapse_video_panel.js';

export const SCREENS = Object.freeze(['welcome', 'checklist', 'waiting', 'timeup', 'after', 'not_entered']);

/**
 * The rounds of an answer, without what does not read
 */
export function earlierRounds(answer) {
    const rounds = answer !== null && typeof answer === 'object' && Array.isArray(answer.rounds) ? answer.rounds : [];

    return rounds.filter((round) => typeof round?.id === 'string' && typeof round.name === 'string');
}

/**
 * A round's own result in one line: the time or the pieces, then the place - or why there is none yet
 */
export function resultLine(result, { t, tc }) {
    if (result === null || typeof result !== 'object') {
        return '';
    }

    if (result.state === 'no_result') {
        return t('earlier_rounds_no_result');
    }

    const parts = [];

    if (Number.isInteger(result.seconds)) {
        parts.push(formatClock(result.seconds * 1000));
    } else if (Number.isInteger(result.pieces)) {
        parts.push(tc('board_pieces', result.pieces));
    }

    if (result.state === 'waiting') {
        parts.push(t('board_waiting'));
    } else if (Number.isInteger(result.place)) {
        parts.push(t('earlier_rounds_place', { place: result.place }));
    }

    return parts.join(' · ');
}

export function createEarlierRoundsPanel({ readerOptions = {}, createVideo = createTimelapseVideoPanel } = {}) {
    let element = null;
    let context = null;
    let reader = null;
    let state = null;
    let roundId = null;
    let list = null;
    // round id → {item, line, link, video, videoElement}
    let rows = new Map();

    // The switch says what they want for the next round - a video of the one before is there all the same
    const stateForVideo = () => ({ ...state, participant: { ...state?.participant, timelapse: true } });

    const openVideo = (row, round) => {
        if (row.video !== null || round.timelapse !== true) {
            return;
        }

        const endedAgoMs = Number.isFinite(round.endedAtMs) ? context.clock.serverNow() - round.endedAtMs : 0;
        row.video = createVideo({ pollForMs: Math.max(0, POLL_FOR_MS - endedAgoMs), shareId: `compete-timelapse-share-${round.id}` });
        row.video.mount(row.videoElement, {
            ...context,
            api: { timelapseVideo: (body = null) => context.api.timelapseVideo(body, { roundId: round.id }) },
        });
        row.video.update(stateForVideo());
    };

    const rowOf = (round) => {
        const doc = element.ownerDocument;
        const item = doc.createElement('details');
        item.className = 'compete-earlier__round';
        const head = doc.createElement('summary');
        head.className = 'compete-earlier__head';
        const name = doc.createElement('span');
        name.className = 'compete-earlier__name';
        name.textContent = round.name;
        const line = doc.createElement('span');
        line.className = 'compete-earlier__result';
        head.append(name, line);
        item.append(head);

        if (round.timelapse === true) {
            const inside = doc.createElement('span');
            inside.className = 'compete-earlier__inside';
            inside.textContent = context.t('earlier_rounds_timelapse');
            head.append(inside);
        }

        const videoElement = doc.createElement('div');
        item.append(videoElement);

        if (typeof round.resultsUrl === 'string' && round.resultsUrl !== '') {
            const link = doc.createElement('a');
            link.className = 'btn btn-outline-primary btn-sm';
            link.href = round.resultsUrl;
            link.setAttribute('data-turbo', 'false');
            link.textContent = context.t('earlier_rounds_results');
            item.append(link);
        }

        const row = { item, line, videoElement, video: null };
        item.addEventListener('toggle', () => {
            if (item.open && element !== null) {
                openVideo(row, round);
                reader?.signal();
            }
        });

        return row;
    };

    const forgetRows = () => {
        for (const row of rows.values()) {
            row.video?.unmount();
        }

        rows = new Map();
    };

    const draw = (rounds) => {
        if (element === null) {
            return;
        }

        const ids = rounds.map((round) => round.id);

        // Another round ended, or one is gone: built anew (rare) - else only the result's line changes, an open row stays
        if (list === null || ids.join() !== [...rows.keys()].join()) {
            forgetRows();
            element.replaceChildren();
            list = null;

            if (rounds.length === 0) {
                return;
            }

            const doc = element.ownerDocument;
            const box = doc.createElement('section');
            box.className = 'compete-earlier';
            const title = doc.createElement('h2');
            title.className = 'compete-earlier__title';
            title.textContent = context.t('earlier_rounds_title');
            list = doc.createElement('div');

            for (const round of rounds) {
                const row = rowOf(round);
                rows.set(round.id, row);
                list.append(row.item);
            }

            box.append(title, list);
            element.replaceChildren(box);
        }

        for (const round of rounds) {
            rows.get(round.id).line.textContent = resultLine(round.result ?? null, context);
        }
    };

    return {
        name: 'earlier_rounds',
        screens: [...SCREENS],

        applies: (screen, current) => current?.earlierRounds === true,

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            reader = new PacedReader({
                load: async () => {
                    const read = await context.api.earlierRounds();

                    return read?.kind === 'ok' ? read.data : null;
                },
                onAnswer: (answer) => {
                    if (answer !== null) {
                        draw(earlierRounds(answer));
                    }
                },
                // Nothing here changes by itself: read on the page's return and when a row is opened, never by the clock
                streamLive: () => true,
                ...readerOptions,
            });
            reader.start({ spread: true });
        },

        update(current) {
            state = current ?? null;
            const shown = state?.round?.id ?? null;

            // The page is about another round now: the one before is an earlier one
            if (roundId !== null && shown !== roundId) {
                reader?.signal();
            }

            roundId = shown;

            for (const row of rows.values()) {
                row.video?.update(stateForVideo());
            }
        },

        resumed(options) {
            reader?.resume(options);
        },

        unmount() {
            reader?.stop();
            reader = null;
            forgetRows();
            element?.replaceChildren();
            element = null;
            context = null;
            state = null;
            roundId = null;
            list = null;
        },
    };
}

export default register(createEarlierRoundsPanel());
