/**
 * The round's puzzle card on the public watch page (join-link.md "As built: the puzzle card on the watch page") - the
 * compete page's card (templates/compete/_round_puzzle.html.twig), its words and its painting (round_puzzle.js), fed by
 * the page's own read `GET …/watch/puzzle` (OnlineWatchPuzzleController: the same `puzzle` / `puzzleReveal` a puzzler
 * gets - a secret puzzle is "Secret puzzle · 500 pieces", nothing more).
 *
 * Read through paced_reader.js: at once, on the data-free `online.puzzle` push and on a change of the round's clock
 * (`signal()` - spread, a crowd of spectators never asks at one moment), every 20 s without a live stream, and once
 * more right after the moment the answer names for the reveal (`readDelayFor()`, spread too). Nothing here decides
 * what is secret: a card is painted from the answer alone.
 */

import { PacedReader, readDelayFor } from './paced_reader.js';
import { paintPuzzleCard, puzzleCard, puzzleCardLines } from './round_puzzle.js';

/**
 * Paints one card from an answer `{round: {puzzle, puzzleReveal, startedAtMs}}` - the watch read's, the stage tab's
 * state `puzzle` - and gives back the answer as read (`{round: null}` for anything else: no card)
 */
export function paintCardAnswer(root, answer, { t, time }) {
    const state = answer !== null && typeof answer === 'object' && answer.round !== null && typeof answer.round === 'object' ? answer : { round: null };
    const card = puzzleCard(state);
    const lines = card.kind === 'none' ? null : puzzleCardLines(card, { t, time, startedAtMs: state.round?.startedAtMs ?? null });
    paintPuzzleCard(root, lines);

    return state;
}

/**
 * @param {{root: Element|null, url: string, t: function(string, object=): string, time: function(number): string,
 *   streamLive?: function(): boolean, fetchImpl?: function, timers?: object, now?: function(): number, random?: function(): number,
 *   painted?: function(): void}} options - `painted`: after each paint (the card came, went or changed its height - the
 *   page measures its stage again)
 */
export function createWatchPuzzle({ root, url, t, time, streamLive = () => false, fetchImpl = null, timers = null, now = () => Date.now(), random = Math.random, painted = () => {} }) {
    const clockTimers = timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };
    const load = fetchImpl ?? ((address) => fetch(address, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' }));
    let revealTimer = null;
    // The moment whose read has been made
    let readFor = null;

    const paint = (answer) => {
        const state = paintCardAnswer(root, answer, { t, time });
        painted();

        // The reveal's moment: read again just after it (spread), so the picture comes without a push too - once per
        // moment: an answer still holding it back after its moment waits for the push or the poll, never a read every 3 s
        clockTimers.clear(revealTimer);
        revealTimer = null;
        const atMs = state.round?.puzzleReveal?.atMs ?? NaN;
        const delay = readDelayFor(atMs, Number(answer?.serverNowMs));

        if (delay !== null && !(atMs === readFor && atMs <= Number(answer?.serverNowMs))) {
            revealTimer = clockTimers.set(() => {
                revealTimer = null;
                readFor = atMs;
                reader.signal();
            }, delay);
        }
    };

    const reader = new PacedReader({
        load: async () => {
            const response = await load(url);

            if (!response?.ok) {
                return null;
            }

            return response.json();
        },
        // A failed read keeps what is shown (the reader tries again)
        onAnswer: (answer) => {
            if (answer !== null && answer !== undefined) {
                paint(answer);
            }
        },
        streamLive,
        now,
        random,
        timers: clockTimers,
    });

    return {
        start() {
            if (root && url) {
                reader.start({ spread: false });
            }
        },
        signal() {
            reader.signal();
        },
        resume() {
            reader.resume();
        },
        stop() {
            reader.stop();
            clockTimers.clear(revealTimer);
            revealTimer = null;
        },
    };
}
