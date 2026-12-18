/**
 * The lobby on the compete page (docs/features/online-competitions/venue-parts.md §2 "Get ready", "As built: screens"):
 * today's waiting screen plus "96 of 150 people are ready". The hosts' last message is the messages panel's (it draws it
 * on this screen - one reader of the messages), "Change my settings" the settings panel's, the stage part E's mount
 * element - nothing of them here.
 *
 * - **What it reads**: `GET /api/compete/{token}/board` (the live board's answer - before the start it holds `counts
 *   {ready, total}`; the same cached answer for the whole round, compete_api.js board()). A device getting ready sends
 *   no `online.board` signal, so the lobby asks every WITHOUT_STREAM_MS (20 s) whether or not the stream is live - and
 *   at once on an `online.board` signal (somebody joined), spread over 0-2 s, never closer than 3 s (paced_reader.js).
 *   Only while the lobby is on the screen.
 * - The line keeps its height: nothing under it moves when the count comes in. A failed read keeps the last count.
 * - No DOM at import; the reading's timers are injected (tests/online-round-screens-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';

export const BOARD_MESSAGE = 'online.board';

/**
 * The count the lobby says: `{ready, total}` from a board answer, null when it says nothing usable
 */
export function readyCount(answer) {
    const counts = answer !== null && typeof answer === 'object' ? answer.counts : null;

    if (counts === null || typeof counts !== 'object' || !Number.isInteger(counts.total) || counts.total <= 0) {
        return null;
    }

    const ready = Number.isInteger(counts.ready) ? Math.max(0, Math.min(counts.ready, counts.total)) : 0;

    return { ready, total: counts.total };
}

export function createLobbyPanel({ readerOptions = {} } = {}) {
    let element = null;
    let context = null;
    let reader = null;
    let line = null;
    let count = null;
    let roundId = null;

    const draw = () => {
        if (line === null) {
            return;
        }

        line.textContent = count === null ? '' : context.tc('lobby_ready', count.total, { ready: count.ready });
    };

    return {
        name: 'lobby',
        screens: ['waiting'],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            const doc = element.ownerDocument;
            const box = doc.createElement('section');
            box.className = 'compete-lobby';
            line = doc.createElement('p');
            line.className = 'compete-lobby__ready';
            line.setAttribute('role', 'status');
            box.append(line);
            element.replaceChildren(box);

            reader = new PacedReader({
                load: async () => {
                    const read = await context.api.board();

                    return read?.kind === 'ok' ? read.data : null;
                },
                onAnswer: (answer) => {
                    const next = readyCount(answer);

                    if (next !== null) {
                        count = next;
                        draw();
                    }
                },
                // Getting ready signals nothing: asked every 20 s, stream or not
                streamLive: () => false,
                ...readerOptions,
            });
            reader.start();
        },

        update(state) {
            const nextRoundId = typeof state?.round?.id === 'string' ? state.round.id.toLowerCase() : null;

            if (roundId !== null && nextRoundId !== roundId) {
                count = null;
                draw();
                reader?.signal();
            }

            roundId = nextRoundId;
        },

        received(data) {
            if (data?.type === BOARD_MESSAGE && reader !== null && (roundId === null || String(data.roundId ?? '').toLowerCase() === roundId)) {
                reader.signal();
            }
        },

        resumed() {
            reader?.resume();
        },

        unmount() {
            reader?.stop();
            reader = null;
            element?.replaceChildren();
            element = null;
            context = null;
            line = null;
            count = null;
            roundId = null;
        },
    };
}

export default register(createLobbyPanel());
