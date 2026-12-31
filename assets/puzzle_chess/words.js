import { chooseTranslation } from '../translation_choice.js';
import { leftOf, secondsOf } from './game.js';

// What stands on the two halves and in the middle, worked out from where the game stands (game.js) - no page in here.

const pad = (number) => String(number).padStart(2, '0');
const filled = (text, values) => Object.entries(values).reduce((all, [name, value]) => all.replaceAll(`%${name}%`, value), text);
const counted = ({ message, locale }, count) => chooseTranslation(message, count, locale) ?? '';

/** 7:12, 1:02:45 */
export function clockText(ms) {
    const seconds = secondsOf(ms);
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor(seconds / 60) % 60;

    return `${hours > 0 ? `${hours}:${pad(minutes)}` : minutes}:${pad(seconds % 60)}`;
}

/** The difference of the two times as they are shown: 7:12 and 7:46 are 0:34 */
const leadOf = ([first, second]) => Math.abs(secondsOf(first) - secondsOf(second)) * 1000;

export const nameOf = (side, colour) => side.people.map(({ name }) => name).filter((name) => name !== '').join(' + ') || colour;

function piecesText(pieces, used, texts) {
    if (pieces === 0) {
        return '';
    }

    const each = Math.round(used / pieces / 1000);
    const words = [counted(texts.pieces, pieces)];

    if (pieces > 1) {
        words.push(each < 60 ? counted(texts.each, each) : filled(texts.each_minutes, { time: clockText(each * 1000) }));
    }

    return words.join(', ');
}

const MINUTE = 60 * 1000;

/**
 * @param {object} standing standingOf() of the game
 * @param {number} going how long the side on turn has been at it since its last entry
 * @param {{names: string[], begins: number|null, isTossed: boolean, hasKeys: boolean, texts: object}} page
 * @return {{stage: string, halves: object[]}} a half: `isLit` (filled with its colour), `big` (its time or a sentence), `isTime`,
 *         `line`, `small`, `mayGoOn` ("Play on without a limit"), `label` for screen readers, null where it is no button
 */
export function faces(standing, going, { names, begins, isTossed, hasKeys, texts }) {
    const { state, turn, used, pieces, out, winner } = standing;
    const stage = state === 'ready' && begins !== null ? (isTossed ? 'tossed' : 'begun') : state;

    const half = (side) => {
        const name = names[side];
        const other = names[1 - side];
        const isOnTurn = side === turn;
        const face = { isLit: false, big: '', isTime: true, line: '', small: '', mayGoOn: false, label: null };

        if (stage === 'ready') {
            return { ...face, isTime: false, big: texts.i_begin, line: texts.how, label: filled(texts.label_begins, { name }) };
        }

        if (state === 'ready') {
            return side === begins
                ? { ...face, isTime: false, isLit: true, big: texts.you_begin, line: filled(texts.starts_when, { name: other }) }
                : { ...face, isTime: false, big: texts.tap_to_start, line: filled(texts.first_piece, { name: other }), label: filled(texts.label_starts, { name, other }) };
        }

        const spent = isOnTurn && state === 'running' ? going : 0;
        const left = leftOf(standing, side) - spent;
        const counts = left === Infinity || state === 'finished';
        // Counting down, the last second is 0:01: 0:00 is only there when the time is up
        const time = clockText(counts ? used[side] + spent : Math.max(0, Math.ceil(left / 1000) * 1000));

        if (state === 'running') {
            const isLastMinute = left < MINUTE;
            const yours = isLastMinute ? texts.last_minute : (hasKeys ? texts.your_turn_keys : texts.your_turn);

            return isOnTurn
                ? { ...face, isLit: true, big: time, line: yours, label: filled(texts.label_turn, { name }) }
                : { ...face, big: time, line: filled(texts.their_turn, { name: other }) };
        }

        if (state === 'paused') {
            return { ...face, big: time, line: isOnTurn ? texts.paused_your_turn : texts.paused };
        }

        const small = state === 'finished' ? piecesText(pieces[side], used[side], texts) : '';

        if (winner === 'tie') {
            return { ...face, isLit: true, big: time, line: texts.tie, small };
        }

        const lead = leadOf(used);

        if (side === winner) {
            return { ...face, isLit: true, big: time, line: out === null ? filled(texts.wins_by, { name, time: clockText(lead) }) : filled(texts.wins, { name }), small };
        }

        if (out !== null) {
            return { ...face, big: time, line: state === 'out' ? texts.time_up : texts.well_played, small, mayGoOn: state === 'out' };
        }

        return { ...face, big: time, line: filled(lead < MINUTE ? texts.only_more : texts.more, { time: clockText(lead) }), small };
    };

    return { stage, halves: [half(0), half(1)] };
}

/** "No time limit", "10 min for each side", "Anna 15 min · Tom no limit" */
export function limitText(minutes, names, texts) {
    const said = (count) => (count === null ? texts.limit_open : filled(texts.limit_minutes, { minutes: count }));

    if (minutes[0] === minutes[1]) {
        return minutes[0] === null ? texts.limit_none : filled(texts.limit_each, { minutes: minutes[0] });
    }

    return names.map((name, side) => `${name}: ${said(minutes[side])}`).join(' · ');
}
