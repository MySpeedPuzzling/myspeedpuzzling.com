/**
 * Whom this person plays with in the event's pair and team rounds to come (docs/features/online-competitions/
 * venue-parts.md §9), a line for each round: "Pairs: you are in with Ben", "Pairs: with Sam Double - the organiser will
 * confirm" (what they typed at check-in, whatever the reason; once the round is over "was not confirmed"), "Pairs: the
 * organiser put you together with Ben" (they had typed somebody else) or "Pairs: no partner yet".
 *
 * - **First paint**: the server put the lines on the mount element (`data-compete-partners`), so they stand there at
 *   once; `GET /api/compete/{token}/partners` (compete_api.js partners()) follows on the data-free `online.people` signal
 *   (a host answered, the partner came), every 20 s without a live stream and when the page is back (paced_reader.js).
 *   Drawn anew only when something changed: an answer changes the line by itself, nothing blinks.
 * - The round the page is about shows its pair in its own team box, so "in with" is left out for it - "will confirm" and
 *   "no partner yet" never are.
 * - Who is in a pair/team on the page already and asked for somebody else reads one question that waits ("you asked to play
 *   with Jana. Your team stays as it is until the organiser answers"), not a second partner beside the team box.
 * - Who typed another team name than the pair/team has (`teamName`) reads what it is called, on the round's own page too.
 * - Another answer than the one held = the person's pair or round changed: the page's state is asked for too (context.refresh()),
 *   so "checked in, the organiser will confirm" becomes their round without a reload.
 * - A round that has begun takes "in with" and "no partner yet" away at the start itself; "will confirm" stays while it
 *   runs - a host's yes still lets them in - and then says it was not confirmed (who plays in the round already only asked to
 *   play with somebody else: that ends with the start). Known from the state (the page's round) or from the
 *   clock's push (any round of the event), no read for it; a round that is over asks for the state once, so the page goes
 *   on. A reset asks again.
 * - Only between rounds: never near the clock or Finished. The element exists only for an event with such rounds.
 * - Names only ever as textContent. No DOM at import; the reading's timers are injected (tests/online-partners-panel-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { PEOPLE_MESSAGE } from './people.js';
import { readClock } from './round_state.js';

// A timer set further ahead than about 24 days fires at once
const LONGEST_TIMER_MS = 3_600_000;

export const SCREENS = Object.freeze(['welcome', 'checklist', 'waiting', 'finished', 'after', 'no_round', 'not_entered']);
const TEXTS = Object.freeze({ with: 'partners_with', by_organiser: 'partners_by_organiser', to_confirm: 'partners_to_confirm', nobody: 'partners_nobody', not_confirmed: 'partners_not_confirmed' });

/**
 * The lines of an answer, each checked - anything else is dropped
 */
export function partnersOf(data) {
    return (Array.isArray(data) ? data : [])
        .filter((line) => line !== null && typeof line === 'object' && typeof line.roundId === 'string' && typeof line.round === 'string' && typeof line.names === 'string' && Object.prototype.hasOwnProperty.call(TEXTS, line.state))
        .map(({ roundId, round, state, names, teamName }) => ({ roundId, round, state, names, ...(typeof teamName === 'string' ? { teamName } : {}) }));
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
    // They are in the page's round (an entry): whatever a host answers changes it only before the start
    let isIn = false;
    // ... with somebody: the page's own team box says with whom
    let hasTeam = false;
    let drawn = null;
    // The round that ended unanswered and whose page asked for its state already
    let askedForNext = null;
    // Round id => its start and end ({ startedAtMs, endsAtMs }), only for rounds whose start is known
    const clocks = new Map();
    let momentTimer = null;
    // The page was away: a reset may have been missed, so the next answer decides (it leaves a begun round out by itself) -
    // not before it, or the line of a begun round would stand there again for a moment
    let clocksMayBeOld = false;
    const timers = readerOptions.timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };
    const now = () => context?.clock?.serverNow?.() ?? (readerOptions.now ?? Date.now)();

    /** @returns {boolean} whether a known start was taken back (a reset) */
    function keepClock(id, read) {
        const key = id.toLowerCase();
        const startedAtMs = read?.startedAtMs ?? null;

        if (startedAtMs === null) {
            return clocks.delete(key);
        }

        // A stop ends the round, its time limit at the latest
        clocks.set(key, { startedAtMs, endsAtMs: Math.min(read.stoppedAtMs ?? Infinity, read.endsAtMs ?? Infinity) });

        return false;
    }

    function drawAtNextMoment() {
        timers.clear(momentTimer);
        const coming = [...clocks.values()].flatMap(({ startedAtMs, endsAtMs }) => [startedAtMs, endsAtMs]).filter((at) => at > now() && at !== Infinity);
        momentTimer = coming.length === 0 ? null : timers.set(draw, Math.min(Math.min(...coming) - now(), LONGEST_TIMER_MS));
    }

    const isOver = (line) => now() >= (clocks.get(line.roundId.toLowerCase())?.endsAtMs ?? Infinity);

    const stands = (line) => {
        const known = clocks.get(line.roundId.toLowerCase());

        if (line.state === 'not_confirmed') {
            // Stays to the end: the page's own words do not say whom they had named
            return true;
        }

        return known === undefined || now() < (line.state === 'to_confirm' && !(isIn && line.roundId === roundId) ? known.endsAtMs : known.startedAtMs);
    };

    // The round is over before the server said so
    const asItIsNow = (line) => (line.state === 'to_confirm' && isOver(line) && !(isIn && line.roundId === roundId) ? { ...line, state: 'not_confirmed' } : line);

    const text = (line) => {
        const params = { round: line.round, names: line.names };

        if (line.state === 'team_name') {
            return context.t('partners_team_name', { name: line.teamName });
        }

        if (line.asked) {
            return context.t('partners_asked', params);
        }

        if (line.state === 'with') {
            return context.t('partners_with', params);
        }

        if (line.state === 'by_organiser') {
            return context.t('partners_by_organiser', params);
        }

        if (line.state === 'not_confirmed') {
            return context.t('partners_not_confirmed', params);
        }

        return line.state === 'to_confirm' ? context.t('partners_to_confirm', params) : context.t('partners_nobody', params);
    };

    function draw() {
        if (element === null || context === null) {
            return;
        }

        drawAtNextMoment();

        // Nobody confirmed them and the round is over: what the page is about now is the server's to say, once
        if ((lines ?? []).some((line) => line.state === 'to_confirm' && line.roundId === roundId && !isIn && isOver(line))) {
            if (askedForNext !== roundId) {
                askedForNext = roundId;
                context.refresh?.();
            }
        } else {
            askedForNext = null;
        }

        const shown = (lines ?? []).map(asItIsNow).filter(stands).flatMap((line) => {
            const isOnThePage = line.roundId === roundId;

            return [
                ...(line.state === 'with' && isOnThePage ? [] : [line.state === 'to_confirm' && isOnThePage && hasTeam ? { ...line, asked: true } : line]),
                ...(line.teamName === undefined ? [] : [{ ...line, state: 'team_name' }]),
            ];
        });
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

                        if (clocksMayBeOld) {
                            clocks.clear();
                            clocksMayBeOld = false;
                        }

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
            isIn = state?.entry !== null && typeof state?.entry === 'object';
            hasTeam = isIn && (state.team?.members?.length ?? 0) > 1;

            if (roundId !== null && keepClock(roundId, readClock(state))) {
                reader?.signal();
            }

            draw();
        },

        received(data) {
            if (data?.type === PEOPLE_MESSAGE) {
                reader?.signal();
            } else if (typeof data?.type !== 'string' && typeof data?.roundId === 'string') {
                // A round's clock: started, scheduled, called off, reset
                if (keepClock(data.roundId, readClock(data))) {
                    reader?.signal();
                }

                draw();
            }
        },

        resumed() {
            clocksMayBeOld = true;
            reader?.resume();
        },

        unmount() {
            reader?.stop();
            reader = null;
            timers.clear(momentTimer);
            momentTimer = null;
            clocks.clear();
            clocksMayBeOld = false;
            element?.replaceChildren();
            element = null;
            context = null;
            drawn = null;
            askedForNext = null;
        },
    };
}

export default register(createPartnersPanel());
