/**
 * The secret puzzles' rows in the control room (templates/online_rounds/_secret_puzzles.html.twig; join-link.md "As built:
 * the secret puzzles in the control room"): read again as HTML the server draws, so what is still secret never reaches the
 * page - on the `online.puzzle` push and a change of the clock (`signal()`), right after the next reveal's moment, every 20 s
 * without a live stream (paced_reader.js). The answer to "Reveal now" is the same one (`take()`).
 */

import { PacedReader, readDelayFor } from './paced_reader.js';

const PART = 'data-online-control-reveal-part';

/**
 * "Reveal … at GO" and "Test start" as the server draws them now: their words, the question and the hash of the list the
 * question is about, together - never the tick itself: a box ticked again under the host's hand would turn a test start into
 * a reveal nobody can take back.
 *
 * @param {Element} element the control room
 * @param {string} html online_rounds/_start_reveal_parts.html.twig
 */
export function takeStartParts(element, html) {
    const template = element.ownerDocument.createElement('template');
    template.innerHTML = html;

    for (const fresh of template.content.querySelectorAll(`[${PART}]`)) {
        const shown = element.querySelector(`[${PART}="${fresh.getAttribute(PART)}"]`);

        if (shown !== null && shown.innerHTML !== fresh.innerHTML) {
            shown.innerHTML = fresh.innerHTML;
        }
    }

    for (const selector of ['input[data-reveal-hash]', 'button[data-confirm]']) {
        const fresh = template.content.querySelector(selector);
        const shown = element.querySelector(selector === 'button[data-confirm]' ? '[data-online-control-test-start] button' : selector);

        for (const name of ['data-reveal-hash', 'data-reveal-delay-minutes', 'data-reveal-confirm', 'data-confirm']) {
            if (fresh?.hasAttribute(name)) {
                shown?.setAttribute(name, fresh.getAttribute(name));
            }
        }
    }
}

// The rows as they read, without the tokens
function wordsOf(rows) {
    return [...rows.children].map((row) => {
        const copy = row.cloneNode(true);
        copy.querySelector('[data-reveal-token]')?.removeAttribute('data-reveal-token');
        copy.querySelector('button')?.removeAttribute('disabled');

        return copy.outerHTML;
    }).join('');
}

/**
 * @param {Element|null} list null on a page that shows no rows, only "Reveal … at GO" (the hosts' Stage page): `url` then
 * @param {{url?: null|string, taken?: function(object): void, streamLive?: function(): boolean, fetchImpl?: function, timers?: object,
 *   now?: function(): number, random?: function(): number}} [options] `taken`: after each answer that counts
 * @returns {null|{start(): void, signal(): void, resume(): void, stop(): void, take(object): void, hold(): void, release(): void}}
 *   null for a round without secret puzzles
 */
export function createSecretPuzzles(list, { url = list?.dataset.url ?? null, taken = () => {}, streamLive = () => false, fetchImpl = null, timers = null, now = () => Date.now(), random = Math.random } = {}) {
    if (url === null) {
        return null;
    }

    const clockTimers = timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };
    const load = fetchImpl ?? ((address) => fetch(address, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' }));
    let revealTimer = null;
    // The moment whose read has been made
    let readFor = null;
    let takenAtMs = -Infinity;
    let held = false;
    let waiting = null;

    const take = (answer) => {
        // A read sent before a reveal and answered after it would show the puzzle as secret again
        if (typeof answer?.puzzles !== 'string' || !(answer.serverNowMs >= takenAtMs)) {
            return;
        }

        // The host reads a question about these rows: they change once it is answered
        if (held) {
            waiting = answer;

            return;
        }

        takenAtMs = answer.serverNowMs;

        if (list !== null) {
            draw(answer.puzzles);
        }

        taken(answer);

        clockTimers.clear(revealTimer);
        revealTimer = null;
        const atMs = answer.nextRevealAtMs ?? NaN;
        const delay = readDelayFor(atMs, answer.serverNowMs);

        if (delay !== null && !(atMs === readFor && atMs <= answer.serverNowMs)) {
            revealTimer = clockTimers.set(() => {
                revealTimer = null;
                readFor = atMs;
                reader.readAtOnce();
            }, delay);
        }
    };

    const draw = (html) => {
        const template = list.ownerDocument.createElement('template');
        template.innerHTML = html;

        // The same rows again (every read brings new form tokens, the ones on the page stay good): nothing to say aloud
        if (wordsOf(template.content) === wordsOf(list)) {
            return;
        }

        // "Reveal now" goes with its press: the keyboard stays on the row it was about
        const row = list.ownerDocument.activeElement?.closest?.('[data-secret-puzzle]') ?? null;
        const focused = row !== null && list.contains(row) ? row.dataset.secretPuzzle : null;
        const onButton = focused !== null && list.ownerDocument.activeElement !== row;
        list.replaceChildren(template.content);

        if (focused !== null) {
            const fresh = list.querySelector(`[data-secret-puzzle="${focused}"]`);
            ((onButton ? fresh?.querySelector('button') : null) ?? fresh)?.focus({ preventScroll: true });
        }
    };

    const reader = new PacedReader({
        load: async () => {
            const response = await load(url);

            return response?.ok ? response.json() : null;
        },
        onAnswer: take,
        streamLive,
        now,
        random,
        timers: clockTimers,
    });

    return {
        take,
        start() {
            reader.start();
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
        hold() {
            held = true;
        },
        release() {
            held = false;
            const answer = waiting;
            waiting = null;

            if (answer !== null) {
                take(answer);
            }
        },
    };
}
