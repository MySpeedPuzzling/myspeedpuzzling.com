// The rules of puzzle chess (docs/features/puzzle-chess.md): a game is a list of entries that only grows, and everything shown is
// worked out from it. The same list is a game on one phone, a saved one and later one on two phones.
//
// - Times are sums of `tookMs`, the length of the stretch an entry ends, never differences of moments: a phone whose clock is
//   changed in the middle breaks nothing. `atMs` is only for the day and for a page that is loaded again.
// - "Take back the last tap" is an entry of its own. The turn it names never happened: its piece goes, and the time since belongs
//   to the side that was really on turn.
//
// No page and no clock in here.

export const VERSION = 1;

const ALLOWED = {
    start: ['ready'],
    turn: ['running'],
    pause: ['running'],
    out: ['running'],
    go: ['paused'],
    back: ['paused'],
    finish: ['paused'],
    nolimit: ['out'],
    drop: ['ready', 'running', 'paused', 'out'],
    alone: ['ready', 'running', 'paused', 'out'],
};
// A turn that was taken back is played again as `undone`: its time stays, the change of sides never happened
const UNDONE = 'undone';
const ENDS_A_STRETCH = ['turn', 'pause', 'out', UNDONE];

const isLength = (ms) => Number.isInteger(ms) && ms >= 0;
const other = (side) => 1 - side;

const beginning = (limits) => ({ state: 'ready', turn: null, used: [0, 0], pieces: [0, 0], out: null, alone: null, limits: [...limits] });

/** What `side` may still use, Infinity without a limit */
export const leftOf = (standing, side) => (standing.limits[side] === null ? Infinity : standing.limits[side] - standing.used[side]);

function apply(standing, entry) {
    const isAllowed = entry.type === UNDONE ? standing.state === 'running' : ALLOWED[entry.type]?.includes(standing.state) === true;

    if (!isAllowed) {
        return false;
    }

    if (ENDS_A_STRETCH.includes(entry.type)) {
        const left = leftOf(standing, standing.turn);

        // At zero the entry is `out`, never a turn or a pause
        if (!isLength(entry.tookMs) || (entry.type === 'out' ? entry.tookMs !== left : entry.tookMs >= left)) {
            return false;
        }

        standing.used[standing.turn] += entry.tookMs;
    }

    switch (entry.type) {
        case 'start':
            if (entry.side !== 0 && entry.side !== 1) return false;
            standing.turn = entry.side;
            standing.state = 'running';
            break;
        case 'turn':
            if (entry.side !== standing.turn) return false;
            standing.pieces[standing.turn]++;
            standing.turn = other(standing.turn);
            break;
        case 'pause':
            standing.state = 'paused';
            break;
        case 'go':
            standing.state = 'running';
            break;
        case 'out':
            standing.out ??= standing.turn;
            standing.state = 'out';
            break;
        case 'nolimit':
            standing.limits = [null, null];
            standing.state = 'running';
            break;
        case 'finish':
            standing.pieces[standing.turn]++;
            standing.state = 'finished';
            break;
        case 'drop':
            standing.state = 'dropped';
            break;
        case 'alone':
            standing.alone = entry.by;
            break;
    }

    return true;
}

const lastTurnIn = (kept) => kept.reduce((last, { type }, at) => (type === 'turn' ? at : last), -1);

/** Every entry in order. Null when one of them was not allowed where it stands */
function walk(limits, entries) {
    let standing = beginning(limits);
    const kept = [];

    for (const [step, entry] of entries.entries()) {
        if (entry?.step !== step || entry.type === UNDONE) {
            return null;
        }

        if (entry.type === 'back') {
            const turn = lastTurnIn(kept);

            if (standing.state !== 'paused' || turn < 0 || kept[turn].step !== entry.of) {
                return null;
            }

            kept[turn] = { ...kept[turn], type: UNDONE };
            standing = beginning(limits);

            if (!kept.every((one) => apply(standing, one))) {
                return null;
            }

            continue;
        }

        if (!apply(standing, entry)) {
            return null;
        }

        kept.push(entry);
    }

    return { standing, kept };
}

/** The seconds people read. Who needed less is decided by them: two sides that show the same time are a tie */
export const secondsOf = (ms) => Math.floor(ms / 1000);

function winnerOf({ state, out, used: [first, second] }) {
    if (out !== null) {
        return other(out);
    }

    if (state !== 'finished') {
        return null;
    }

    return secondsOf(first) === secondsOf(second) ? 'tie' : Number(first > second);
}

/**
 * Where a game stands after its last entry, null for a list that does not add up. `winner`: 0, 1, 'tie' or null; `lastTurn`: the
 * step "take back" would name, null when there is none.
 */
export function standingOf({ limits = [null, null], entries }) {
    const walked = walk(limits, entries);

    if (walked === null) {
        return null;
    }

    const { standing, kept } = walked;
    const turn = lastTurnIn(kept);

    return { ...standing, winner: winnerOf(standing), lastTurn: turn < 0 ? null : kept[turn].step };
}

export const limitsOf = (game) => game.sides.map(({ limitMs }) => limitMs);

/** The same game with one more entry, null when it is not allowed now */
export function withEntry(game, entry, atMs) {
    const entries = [...game.entries, { step: game.entries.length, by: null, atMs, ...entry }];

    if (standingOf({ limits: limitsOf(game), entries }) === null) {
        return null;
    }

    return { ...game, startedAtMs: game.startedAtMs ?? (entry.type === 'start' ? atMs : null), entries };
}

/**
 * @param {{people: {playerId: string|null, name: string}[], limitMs: number|null}[]} sides 0 = blue, 1 = amber
 * @param {string|null} startedBy the player signed in at "Play"
 */
export const newGame = (id, sides, startedBy = null) => ({ v: VERSION, id, startedAtMs: null, puzzleId: null, startedBy, sides, entries: [] });

/** One phone, two accounts: the game of one is not shown to the other. One that nobody started, or that nobody asks for, is */
export const isShownTo = (game, playerId) => game.startedBy === null || playerId === null || game.startedBy === playerId;

const isSide = (side) => Array.isArray(side?.people)
    && side.people.every((person) => typeof person?.name === 'string')
    && (side.limitMs === null || (Number.isInteger(side.limitMs) && side.limitMs > 0));

/** A kept game that this page can go on with */
export const isPlayable = (game) => game?.v === VERSION
    && typeof game.id === 'string'
    && (game.startedBy === null || typeof game.startedBy === 'string')
    && Array.isArray(game.sides) && game.sides.length === 2 && game.sides.every(isSide)
    && Array.isArray(game.entries)
    && standingOf({ limits: limitsOf(game), entries: game.entries }) !== null;
