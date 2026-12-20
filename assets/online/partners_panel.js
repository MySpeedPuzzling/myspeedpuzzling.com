/**
 * Whom this person plays with in the event's pair and team rounds to come (docs/features/online-competitions/
 * venue-parts.md §9), a line for each round: "Pairs: you are in with Ben", "Pairs: with Sam Double - the organiser will
 * confirm" (what they typed at check-in, whatever the reason) or "Pairs: no partner yet".
 *
 * - **First paint**: the server put the lines on the mount element (`data-compete-partners`), so they stand there at
 *   once; `GET /api/compete/{token}/partners` (compete_api.js partners()) follows on the data-free `online.people` signal
 *   (a host answered, the partner came), every 20 s without a live stream and when the page is back (paced_reader.js).
 *   Drawn anew only when something changed: an answer changes the line by itself, nothing blinks.
 * - The round the page is about shows its pair in its own team box, so "in with" is left out for it - "will confirm" and
 *   "no partner yet" never are.
 * - Another answer than the one held = the person's pair or round changed: the page's state is asked for too (context.refresh()),
 *   so "checked in, the organiser will confirm" becomes their round without a reload.
 * - Only between rounds: never near the clock or Finished. The element exists only for an event with such rounds.
 * - Names only ever as textContent. No DOM at import; the reading's timers are injected (tests/online-partners-panel-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { PEOPLE_MESSAGE } from './people.js';

export const SCREENS = Object.freeze(['welcome', 'checklist', 'waiting', 'finished', 'after', 'no_round', 'not_entered']);
const TEXTS = Object.freeze({ with: 'partners_with', to_confirm: 'partners_to_confirm', nobody: 'partners_nobody' });

/**
 * The lines of an answer, each checked - anything else is dropped
 */
export function partnersOf(data) {
    return (Array.isArray(data) ? data : [])
        .filter((line) => line !== null && typeof line === 'object' && typeof line.roundId === 'string' && typeof line.round === 'string' && typeof line.names === 'string' && Object.hasOwn(TEXTS, line.state))
        .map(({ roundId, round, state, names }) => ({ roundId, round, state, names }));
}

function firstOf(element) {
    try {
        return partnersOf(JSON.parse(element.getAttribute('data-compete-partners') ?? '[]'));
    } catch (e) {
        return [];
    }
}

export function createPartnersPanel({ readerOptions = {} } = {}) {
    let element = null;
    let context = null;
    let reader = null;
    let lines = null;
    let roundId = null;
    let drawn = null;

    const text = (line) => {
        const params = { round: line.round, names: line.names };

        if (line.state === 'with') {
            return context.t('partners_with', params);
        }

        return line.state === 'to_confirm' ? context.t('partners_to_confirm', params) : context.t('partners_nobody', params);
    };

    function draw() {
        if (element === null || context === null) {
            return;
        }

        const shown = (lines ?? []).filter((line) => line.state !== 'with' || line.roundId !== roundId);
        const key = JSON.stringify(shown);

        if (key === drawn) {
            return;
        }

        drawn = key;
        element.replaceChildren(...shown.map((line) => {
            const node = element.ownerDocument.createElement('p');
            node.className = 'compete-your-round';
            node.setAttribute('data-compete-partner', line.state);
            node.textContent = text(line);

            return node;
        }));
    }

    return {
        name: 'partners',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            drawn = null;
            // What was read on an earlier screen is newer than what came with the page
            lines ??= firstOf(element);
            // A change is read out, the first lines are not
            element.setAttribute('role', 'status');
            draw();

            reader = new PacedReader({
                load: async () => {
                    const read = await context.api.partners();

                    return read?.kind === 'ok' ? read.data : null;
                },
                onAnswer: (data) => {
                    // A failed read keeps what is known
                    if (Array.isArray(data?.partners)) {
                        const before = JSON.stringify(lines);
                        lines = partnersOf(data.partners);
                        draw();

                        if (JSON.stringify(lines) !== before) {
                            context?.refresh?.();
                        }
                    }
                },
                streamLive: () => (typeof context?.streamLive === 'function' ? context.streamLive() : false),
                ...readerOptions,
            });
            reader.start();
        },

        update(state) {
            roundId = state?.round?.id ?? null;
            draw();
        },

        received(data) {
            if (data?.type === PEOPLE_MESSAGE) {
                reader?.signal();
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
            drawn = null;
        },
    };
}

export default register(createPartnersPanel());
