/**
 * The running stopwatch on the phone's lock screen (docs/features/mobile-apps/lock-screen.md "The contract"). A pure module: the
 * storage, the clock and the way to the app are handed in, so tests/live-card-harness.mjs runs it under node.
 *
 * It only tells what the page already did: native_live_card_controller.js calls it after a tap was read, shown and kept in the
 * outbox (stopwatch_sync.js). Nothing here starts, stops or changes a stopwatch.
 */

export const MEMORY_KEY = 'msp-live-card';
export const USED_TAP_KEY = 'msp-live-card-tap';
export const CARRIED_TAP_KEY = 'msp-live-card-carried';

// "Stopped" stays this long, then the card goes
export const STOPPED_SHOWN_MS = 2 * 3_600_000;
// A start by voice or button older than this is no start any more
export const TAP_MAX_AGE_MS = 10 * 60_000;
// A page rendered right before this phone's last tap reached the server does not know that stopwatch yet
const TAP_IN_FLIGHT_MS = 30_000;
// The whole card stays under 3 KB, also in Japanese
const MAX_TITLE = 120;

const ID_PREFIX = 'stopwatch-';

export function cardIdOf(stopwatchId) {
    return ID_PREFIX + stopwatchId;
}

function stopwatchIdOf(cardId) {
    return typeof cardId === 'string' && /^stopwatch-[0-9a-f-]{36}$/i.test(cardId) ? cardId.slice(ID_PREFIX.length) : null;
}

/**
 * To the apps only a number that never falls: the only place of the formula
 */
export function revisionOf(state) {
    return state.laps * 2 + (state.status === 'running' ? 0 : 1);
}

// 45:12, 1:21:05
export function cardTime(totalSeconds) {
    const seconds = Math.max(0, Math.floor(totalSeconds));
    const hours = Math.floor(seconds / 3600);
    const two = (number) => String(number).padStart(2, '0');
    const minutes = Math.floor((seconds % 3600) / 60);

    return hours > 0 ? `${hours}:${two(minutes)}:${two(seconds % 60)}` : `${minutes}:${two(seconds % 60)}`;
}

function shortened(text) {
    const letters = Array.from(String(text));

    return letters.length > MAX_TITLE ? `${letters.slice(0, MAX_TITLE - 1).join('')}…` : letters.join('');
}

/**
 * The card of a running or stopped stopwatch.
 *
 * state: {status, laps, totalMs, lastStartAt} as the stopwatch page has it; stoppedAt: the moment of the last Stop;
 * name: the player's own name for it or null; facts: {title, shortTitle, bestSeconds} from the server, which leaves out a
 * secret puzzle; words: ready in the player's language, with %time% where a time belongs
 */
export function composeStopwatchCard({ stopwatchId, state, stoppedAt, name, facts, words, path }) {
    const running = state.status === 'running';
    const best = Number.isInteger(facts.bestSeconds) && facts.bestSeconds > 0 ? facts.bestSeconds : null;
    // Breaks taken out: the moment it would have started without them
    const from = running ? Math.round(state.lastStartAt - state.totalMs) : null;
    const total = cardTime(state.totalMs / 1000);
    const withTime = (text, time) => text.replace('%time%', () => time);

    let line = words.running;
    if (!running) {
        line = withTime(words.stoppedLine, total);
    } else if (best !== null) {
        line = withTime(words.bestLine, cardTime(best));
    }

    return {
        v: 1,
        id: cardIdOf(stopwatchId),
        kind: 'stopwatch',
        rev: revisionOf(state),
        title: shortened(name ?? facts.title),
        left: running
            ? { label: words.running, clock: { mode: 'up', atMs: from } }
            : { label: words.stopped, text: total },
        right: best === null ? null : { label: words.best, text: cardTime(best) },
        progress: running && best !== null ? { fromMs: from, toMs: from + best * 1000 } : null,
        note: null,
        button: running ? words.open : words.continue,
        action: running ? 'open' : 'continue',
        path,
        line: { title: shortened(name ?? facts.shortTitle), text: line },
        goneAtMs: running ? null : Math.round(stoppedAt) + STOPPED_SHOWN_MS,
    };
}

/**
 * A card the server put together (a competition round's), its moments moved to this phone's clock
 */
export function cardOnThisPhone(card, clockOffset) {
    const moved = (moment) => (Number.isFinite(moment) ? moment + clockOffset : null);
    const side = (half) => (half?.clock ? { ...half, clock: { ...half.clock, atMs: moved(half.clock.atMs) } } : half);

    return {
        ...card,
        left: side(card.left),
        right: side(card.right),
        progress: card.progress ? { fromMs: moved(card.progress.fromMs), toMs: moved(card.progress.toMs) } : null,
        goneAtMs: moved(card.goneAtMs),
    };
}

function readJson(storage, key) {
    try {
        const value = JSON.parse(storage.getItem(key) ?? 'null');

        return value !== null && typeof value === 'object' ? value : null;
    } catch {
        return null;
    }
}

function writeJson(storage, key, value) {
    try {
        if (value === null) {
            storage.removeItem(key);
        } else {
            storage.setItem(key, JSON.stringify(value));
        }
    } catch {
        // Storage full or blocked: the card still shows, only the next page knows less about it
    }
}

/**
 * What the app has to hear after a change, and which card it shows now. Whether a card replaces another one is the app's
 * decision (`tapped` = this follows a Start or Continue on this phone); what is remembered here follows the same rule, so that
 * a page can end the card of a stopwatch that is over, and Settings the one that is switched off.
 *
 * - clockOffset: this phone's clock less the server's; shown: the switch "Running stopwatch"; facts: {<stopwatch id>: {name, title, shortTitle, bestSeconds, stoppedAtMs}},
 *   '' = a stopwatch not started yet; withoutCard: the ids of stopwatches that may have none, whatever happens to them;
 *   playerId: somebody else's card is never touched (the app takes it away itself)
 */
export function createLiveCard({ storage, now, clockOffset = 0, playerId, shown, facts, withoutCard = [], words, pathOf }) {
    const stoppedAt = new Map(Object.entries(facts).map(([id, fact]) => [id, Number.isFinite(fact.stoppedAtMs) ? fact.stoppedAtMs + clockOffset : null]));

    const remembered = () => {
        const memory = readJson(storage, MEMORY_KEY);

        if (memory === null || memory.playerId !== playerId || typeof memory.id !== 'string' || (memory.goneAtMs !== null && memory.goneAtMs <= now())) {
            return null;
        }

        return memory;
    };

    const show = (stopwatchId, state, name, tapped = false) => {
        const card = composeStopwatchCard({
            stopwatchId,
            state,
            stoppedAt: stoppedAt.get(stopwatchId) ?? now(),
            name,
            facts: facts[stopwatchId] ?? facts[''],
            words,
            path: pathOf(stopwatchId),
        });

        const current = remembered();

        if (tapped || current === null || current.id === stopwatchId) {
            writeJson(storage, MEMORY_KEY, { playerId, id: stopwatchId, running: state.status === 'running', rev: card.rev, at: now(), goneAtMs: card.goneAtMs, card });
        }

        return [{ event: 'show', data: { card, tapped } }];
    };

    const end = (stopwatchId) => {
        if (remembered()?.id === stopwatchId) {
            writeJson(storage, MEMORY_KEY, null);
        }

        return [{ event: 'end', data: { id: cardIdOf(stopwatchId) } }];
    };

    const isStale = (stopwatchId, state) => state.status === 'paused' && (stoppedAt.get(stopwatchId) ?? now()) + STOPPED_SHOWN_MS <= now();

    /**
     * A page of the player's stopwatches says what the server knows: a card of one that is over goes, one stopped or
     * continued on another device is put right
     */
    const reconcile = (change) => {
        const current = remembered();

        if (current !== null && current.id !== change.stopwatchId && withoutCard.includes(current.id)) {
            return end(current.id);
        }

        if (current === null || current.id === change.stopwatchId || (change.pending ?? []).includes(current.id)) {
            return [];
        }

        const row = (change.others ?? []).find((other) => other.stopwatchId === current.id);

        if (row === undefined) {
            return now() - current.at > TAP_IN_FLIGHT_MS ? end(current.id) : [];
        }

        if (revisionOf(row.state) <= current.rev) {
            return [];
        }

        return isStale(row.stopwatchId, row.state) ? end(row.stopwatchId) : show(row.stopwatchId, row.state, facts[row.stopwatchId]?.name ?? null);
    };

    const messagesAfter = (change) => {
        const { cause, stopwatchId, state } = change;

        if (cause === 'over') {
            return end(stopwatchId);
        }

        if (cause === 'stopped') {
            stoppedAt.set(stopwatchId, change.at);
        }

        if (!shown) {
            const current = remembered();

            return current === null ? [] : end(current.id);
        }

        const first = cause === 'opened' ? reconcile(change) : [];

        // The page says so without asking whether one stands there: what is remembered here may be another stopwatch's
        if (withoutCard.includes(stopwatchId)) {
            return cause === 'opened' || remembered()?.id === stopwatchId ? [...first, ...end(stopwatchId)] : first;
        }

        if (!stopwatchId || (state.status !== 'running' && state.status !== 'paused')) {
            return stopwatchId && remembered()?.id === stopwatchId ? [...first, ...end(stopwatchId)] : first;
        }

        if (isStale(stopwatchId, state)) {
            return remembered()?.id === stopwatchId ? [...first, ...end(stopwatchId)] : first;
        }

        return [...first, ...show(stopwatchId, state, change.name === undefined ? facts[stopwatchId]?.name ?? null : change.name, cause === 'started')];
    };

    // The card of the next message takes this one's place at once
    const isPassedOver = (message, next) => message.event === 'show' && next?.event === 'show'
        && (next.data.tapped || (!message.data.tapped && next.data.card.id === message.data.card.id));

    return {
        /** The messages for the app after these changes, in order; "Stop it and start this one" shows only this one */
        after(changes) {
            const messages = changes.flatMap(messagesAfter);

            return messages.filter((message, index) => !isPassedOver(message, messages[index + 1]));
        },
        /**
         * A Continue tapped before that stopwatch was stopped the last time (elsewhere, meanwhile) is done already. The Stop
         * may stand on the server's clock moved by the page's delay, so only what is clearly older counts
         */
        isBeforeLastStop: (tap) => tap.stopwatchId !== null && tap.at < (stoppedAt.get(tap.stopwatchId) ?? 0) - TAP_IN_FLIGHT_MS,
    };
}

/** Settings: "Running stopwatch" switched off takes the card away */
export function endOfShownCard(storage) {
    const memory = readJson(storage, MEMORY_KEY);

    if (memory === null || typeof memory.id !== 'string') {
        return [];
    }

    writeJson(storage, MEMORY_KEY, null);

    return [{ event: 'end', data: { id: cardIdOf(memory.id) } }];
}

/** Settings: "My best time next to the clock" switched off takes it from the card that stands there */
export function shownCardWithoutBest(storage, words) {
    const memory = readJson(storage, MEMORY_KEY);

    if (memory === null || memory.card === undefined || memory.card.right === null) {
        return [];
    }

    const card = { ...memory.card, right: null, progress: null };

    if (memory.running) {
        card.line = { ...card.line, text: words.running };
    }

    writeJson(storage, MEMORY_KEY, { ...memory, card });

    return [{ event: 'show', data: { card, tapped: false } }];
}

// --- Taps the app noted: voice, a tile, a control, the card's Continue ---

/**
 * What a noted tap asks for, or null when it is not to be done: not ours, too old or done already
 */
export function readTap(raw, { nowMs, storage }) {
    if (raw === null || typeof raw !== 'object' || !Number.isFinite(raw.atMs) || (raw.action !== 'start' && raw.action !== 'continue')) {
        return null;
    }

    const stopwatchId = raw.action === 'continue' ? stopwatchIdOf(raw.id) : null;

    if (raw.action === 'continue' && stopwatchId === null) {
        return null;
    }

    // The same clock; whatever is ahead of it was tapped now
    const at = Math.min(Math.round(raw.atMs), nowMs);
    const key = `${raw.action}|${stopwatchId ?? ''}|${raw.atMs}`;

    if (nowMs - at > TAP_MAX_AGE_MS || readJson(storage, USED_TAP_KEY)?.key === key) {
        return null;
    }

    writeJson(storage, USED_TAP_KEY, { key });

    return { action: raw.action, stopwatchId, at };
}

/** The tap needs another page (a fresh stopwatch, the stopwatch itself): it goes along, once */
export function carryTap(storage, tap, playerId) {
    writeJson(storage, CARRIED_TAP_KEY, { ...tap, playerId });
}

export function carriedTap(storage, playerId, nowMs) {
    const tap = readJson(storage, CARRIED_TAP_KEY);
    writeJson(storage, CARRIED_TAP_KEY, null);

    if (tap === null || tap.playerId !== playerId || !Number.isFinite(tap.at) || nowMs - tap.at > TAP_MAX_AGE_MS) {
        return null;
    }

    return { action: tap.action, stopwatchId: tap.stopwatchId, at: tap.at };
}
