/**
 * The lobby on the compete page (docs/features/online-competitions/venue-parts.md §2 "Get ready", "As built: screens"):
 * today's waiting screen plus "96 of 150 people are ready" ("Ready: 12 of 20 pairs" - the board's `unit`). The hosts' last message is the messages panel's (it draws it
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
// This device just said it is ready ("I'm ready" tapped on this page - context.readyTappedAt()): a read started this
// long after the tap holds it (the ready event's way + the board answer's 2 s cache) - until then the lobby counts it
// itself, and asks again then. A page that was ready before (a reload) counts nothing itself: the server has it
export const SELF_SETTLE_MS = 4000;

/**
 * What the lobby says: the read's count, with this device counted while the read may not hold it yet (never over the
 * total). The next read started after SELF_SETTLE_MS corrects it. `selfHere`: this page stands in the lobby of a round
 * without the "I'm ready" step - it has joined, so never "Joined: 0 of 6" while a read from before its first contact
 * is the latest (the next read counts it among the others).
 */
export function shownCount(count, selfPending, selfHere = false) {
    if (count === null) {
        return null;
    }

    const ready = Math.min(count.total, count.ready + (selfPending ? 1 : 0));
    const joined = Math.min(count.total, Math.max(ready, count.joined ?? count.ready, selfHere ? 1 : 0));

    return { ready, joined, total: count.total };
}

/**
 * The count the lobby says: `{ready, total}` from a board answer, null when it says nothing usable
 */
export function readyCount(answer) {
    const counts = answer !== null && typeof answer === 'object' ? answer.counts : null;

    if (counts === null || typeof counts !== 'object' || !Number.isInteger(counts.total) || counts.total <= 0) {
        return null;
    }

    const ready = Number.isInteger(counts.ready) ? Math.max(0, Math.min(counts.ready, counts.total)) : 0;
    // Who opened the page (OnlineBoard `joined`) - never fewer than the ready ones; an answer of before has only those
    const joined = Number.isInteger(counts.joined) ? Math.max(ready, Math.min(counts.joined, counts.total)) : ready;

    return { ready, joined, total: counts.total };
}

/**
 * What the board's count counts (OnlineBoard `unit`): `people` in a solo round, `pairs` / `teams` in the others - the
 * lobby says it ("Ready: 1 of 6 pairs", never people for pairs); an answer without one counts people
 */
export function readyUnit(answer) {
    const unit = answer !== null && typeof answer === 'object' ? answer.unit : null;

    return unit === 'pairs' || unit === 'teams' ? unit : 'people';
}

export function createLobbyPanel({ readerOptions = {} } = {}) {
    let element = null;
    let context = null;
    let reader = null;
    let line = null;
    let count = null;
    let unit = 'people';
    let roundId = null;
    // The round asks for "I'm ready" (compete_flow.js asksReadyOf(), ready-step.md)
    let asksReady = true;
    let tappedAt = null;
    let selfPending = false;
    let settleTimer = null;
    const timers = readerOptions.timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };
    const now = readerOptions.now ?? (() => Date.now());

    const draw = () => {
        if (line === null) {
            return;
        }

        const shown = shownCount(count, selfPending, !asksReady);

        if (shown === null) {
            line.textContent = '';
        } else if (!asksReady) {
            // Without the "I'm ready" step every page is ready by itself on its way into the lobby: who came, not who is ready
            // - a page still waiting for its camera has come too (`joined`)
            if (unit === 'pairs') {
                line.textContent = context.tc('lobby_joined_pairs', shown.total, { ready: shown.joined });
            } else if (unit === 'teams') {
                line.textContent = context.tc('lobby_joined_teams', shown.total, { ready: shown.joined });
            } else {
                line.textContent = context.tc('lobby_joined', shown.total, { ready: shown.joined });
            }
        } else if (unit === 'pairs') {
            line.textContent = context.tc('lobby_ready_pairs', shown.total, { ready: shown.ready });
        } else if (unit === 'teams') {
            line.textContent = context.tc('lobby_ready_teams', shown.total, { ready: shown.ready });
        } else {
            line.textContent = context.tc('lobby_ready', shown.total, { ready: shown.ready });
        }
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
            const tapped = typeof context.readyTappedAt === 'function' ? context.readyTappedAt() : null;
            tappedAt = Number.isFinite(tapped) && now() - tapped < SELF_SETTLE_MS ? tapped : null;
            selfPending = tappedAt !== null;

            reader = new PacedReader({
                load: async () => {
                    const startedAt = now();
                    const read = await context.api.board();

                    return read?.kind === 'ok' ? { data: read.data, startedAt } : null;
                },
                onAnswer: (answer) => {
                    const next = readyCount(answer?.data ?? null);

                    if (next !== null) {
                        if (tappedAt === null || answer.startedAt - tappedAt >= SELF_SETTLE_MS) {
                            selfPending = false;
                        }

                        count = next;
                        unit = readyUnit(answer.data);
                        draw();
                    }
                },
                // Getting ready signals nothing: asked every 20 s, stream or not
                streamLive: () => false,
                ...readerOptions,
            });
            reader.start();

            // The read that holds this device: asked for once it surely does, not 20 s later
            if (tappedAt !== null) {
                settleTimer = timers.set(() => {
                    settleTimer = null;
                    reader?.signal();
                }, Math.max(0, tappedAt + SELF_SETTLE_MS - now()));
            }
        },

        update(state) {
            const nextRoundId = typeof state?.round?.id === 'string' ? state.round.id.toLowerCase() : null;
            const nextAsksReady = state?.round?.settings?.asksReady !== false;

            if (nextAsksReady !== asksReady) {
                asksReady = nextAsksReady;
                draw();
            }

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
            timers.clear(settleTimer);
            settleTimer = null;
            reader?.stop();
            reader = null;
            selfPending = false;
            tappedAt = null;
            element?.replaceChildren();
            element = null;
            context = null;
            line = null;
            count = null;
            unit = 'people';
            roundId = null;
            asksReady = true;
        },
    };
}

export default register(createLobbyPanel());
