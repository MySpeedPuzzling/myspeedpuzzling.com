/**
 * The round's puzzle card on the hosts' video pages (templates/online_rounds/_host_puzzle.html.twig; join-link.md "As
 * built: the puzzle card on the hosts' pages") - the compete page's card, its words and painting (round_puzzle.js via
 * watch_puzzle.js), from the public rule only: a host may share the page's screen, so it shows what a puzzler sees.
 *
 * - With a read (`data-host-puzzle-url`, the control room): the watch page's reader (createWatchPuzzle) - at once, on the
 *   `online.puzzle` push (`signal()`), whenever the page's stream opens again (a push meanwhile is lost), on a change of
 *   the clock, every 20 s without a live stream, right after a reveal moment.
 * - Without one (the stage tab): painted from the page's state (`took()` with `online_stage_state`'s `puzzle` - the
 *   day's round now; the state is read every 5 s and on every hosts' signal, so no reader of its own). The state names
 *   the zone of the round it shows (`puzzle.zone`), which wins over the element's.
 *
 * Its words come with the element (`data-host-puzzle-texts`), the round's zone too (`data-host-puzzle-zone`: the reveal
 * line names the viewer's zone when it differs). Nothing here decides what is secret.
 */

import { revealClock, zoneWords } from './round_puzzle.js';
import { createWatchPuzzle, paintCardAnswer } from './watch_puzzle.js';

// A text with its %placeholders% filled (compete_flow.js fill() - not imported: the hosts' pages never load that module)
function fill(text, params = {}) {
    let result = String(text ?? '');

    for (const [name, value] of Object.entries(params ?? {})) {
        result = result.replaceAll(`%${name}%`, () => String(value));
    }

    return result;
}

function wordsOf(box) {
    try {
        const texts = JSON.parse(box.getAttribute('data-host-puzzle-texts') || '{}');

        return texts !== null && typeof texts === 'object' ? texts : {};
    } catch (e) {
        return {};
    }
}

/**
 * @param {Element|null} element where to look for the card's box (the page's controller element)
 * @param {{streamLive?: function(): boolean, painted?: function(): void, fetchImpl?: function, timers?: object,
 *   now?: function(): number, random?: function(): number, lang?: string, viewerZone?: string|null}} [options]
 * @returns {null|{start(): void, signal(): void, resume(): void, stop(): void, took(object): void}} null without a card
 */
export function createHostPuzzle(element, { streamLive = () => false, painted = () => {}, fetchImpl = null, timers = null, now = () => Date.now(), random = Math.random, lang = undefined, viewerZone = null } = {}) {
    const box = element?.querySelector?.('[data-host-puzzle]') ?? null;
    const root = box?.querySelector('[data-puzzle-card="card"]') ?? null;

    if (box === null || root === null) {
        return null;
    }

    const texts = wordsOf(box);
    const zone = box.getAttribute('data-host-puzzle-zone') || null;
    const url = box.getAttribute('data-host-puzzle-url') || '';
    const locale = lang ?? globalThis.document?.documentElement?.lang;
    const t = (key, params) => fill(typeof texts[key] === 'string' ? texts[key] : '', params);
    const timeIn = (roundZone) => (atMs) => revealClock(atMs, locale, roundZone, viewerZone, zoneWords(texts));
    const time = timeIn(zone);

    if (url === '') {
        return {
            start() {},
            signal() {},
            resume() {},
            stop() {},
            // Every state paints the day's round now - another round's card replaces the last one whole
            took(state) {
                const puzzle = state?.puzzle;

                if (puzzle === null || typeof puzzle !== 'object') {
                    return;
                }

                // The zone of the round shown (a day's rounds may be planned in different zones), else the element's
                const roundZone = typeof puzzle.zone === 'string' && puzzle.zone !== '' ? puzzle.zone : zone;
                paintCardAnswer(root, { round: puzzle.round ?? null, serverNowMs: state.serverNowMs }, { t, time: timeIn(roundZone) });
                painted();
            },
        };
    }

    const reader = createWatchPuzzle({ root, url, t, time, streamLive, fetchImpl, timers, now, random, painted });

    return { ...reader, took() {} };
}
