/**
 * An answer to one of the organiser's own registration questions as the change `answer` carries it - the browser's twin of
 * SheetAnswerValue and RegistrationQuestion::read() (PHP): null = none, `?` = not known yet, else `=` and the answer (the words, the
 * digits, `yes` / `no`, option ids with commas between them). A question's `edit` (`text`, `lines`, `number`, `one`, `several`) says
 * how it is corrected; without one its answers are only read.
 *
 * Pure - pinned by tests/participants-sheet-people/answers.mjs.
 */

import { foldSearchText } from '../search_fold.js';
import { cleanName, cleanOptionalText, textLength } from './sheet_model.js';

export const NOT_KNOWN_YET_VALUE = '?';
const GIVEN = '=';

/** The state's answer as a change says it. */
export function answerValue(answer) {
    if (answer?.state === 'not_known_yet') {
        return NOT_KNOWN_YET_VALUE;
    }

    return answer?.state === 'answered' ? (answer.value ?? `${GIVEN}${answer.text ?? ''}`) : null;
}

/** ... and back, as the state would say it. */
export function answerFromValue(question, value) {
    if (value === null) {
        return { state: 'not_answered' };
    }

    if (value === NOT_KNOWN_YET_VALUE) {
        return { state: 'not_known_yet' };
    }

    const text = valueText(question, value);

    return { state: 'answered', text, ...(value === `${GIVEN}${text}` ? {} : { value }) };
}

export function hasOptions(question) {
    return question?.edit === 'one' || question?.edit === 'several';
}

export function chosenIds(value) {
    return value === null || value === undefined || value === NOT_KNOWN_YET_VALUE || value === GIVEN ? [] : value.slice(GIVEN.length).split(',');
}

export function valueOfIds(ids) {
    return ids.length === 0 ? null : `${GIVEN}${ids.join(',')}`;
}

/** The answer in words; empty for none and "not known yet" - whose words are the page's. */
export function valueText(question, value) {
    if (value === null || value === undefined || value === NOT_KNOWN_YET_VALUE) {
        return '';
    }

    return hasOptions(question)
        ? chosenIds(value).map((id) => question.options?.find((option) => option.id === id)?.label ?? '').filter(Boolean).join(', ')
        : value.slice(GIVEN.length);
}

/**
 * The value as the server keeps it, or why it does not take it (its reason codes). Unlike the person, an organiser may leave a
 * question open that has to be answered.
 *
 * @param {string|null} kept what is there now: an option put aside since stays with whoever chose it, and so does a number above a new limit
 * @returns {{value: string|null}|{reason: string}}
 */
export function cleanAnswer(question, value, kept = null) {
    if (value === null || value === undefined) {
        return { value: null };
    }

    if (value === NOT_KNOWN_YET_VALUE) {
        return question.notKnownYet === true ? { value } : { reason: 'question_changed' };
    }

    if (hasOptions(question)) {
        const sent = chosenIds(value);
        const before = chosenIds(kept);
        const chosen = (question.options ?? []).filter((option) => sent.includes(option.id) && (option.aside !== true || before.includes(option.id))).map((option) => option.id);

        return sent.some((id) => !chosen.includes(id)) || (question.edit === 'one' && chosen.length > 1) ? { reason: 'answer_choose_again' } : { value: valueOfIds(chosen) };
    }

    const typed = value.slice(GIVEN.length);

    if (question.edit === 'number') {
        const digits = typed.replace(/[０-９]/g, (digit) => String.fromCharCode(digit.charCodeAt(0) - 0xfee0)).replace(/\s+/g, '');
        const number = digits.replace(/^0+(?=\d)/, '');

        if (digits === '') {
            return { value: null };
        }

        if (!/^\d+$/.test(number) || number.length > (question.max ?? 6)) {
            return { reason: 'answer_number_invalid' };
        }

        // One given before the limit was lowered stays
        return question.limit !== undefined && Number(number) > question.limit && `${GIVEN}${number}` !== kept
            ? { reason: 'answer_number_too_high' }
            : { value: `${GIVEN}${number}` };
    }

    const text = question.edit === 'lines' ? (cleanOptionalText(typed.replace(/\r\n?/g, '\n')) ?? '') : cleanName(typed);

    if (text === '') {
        return { value: null };
    }

    return question.max !== undefined && textLength(text) > question.max ? { reason: 'answer_text_too_long' } : { value: `${GIVEN}${text}` };
}

/**
 * What somebody typed or pasted into a cell: the words, or the name of an option (several with commas between them).
 *
 * @param {string} notKnownYet the page's words for it - typed or pasted back they mean it
 * @returns {{value: string|null}|{reason: string}}
 */
export function typedAnswer(question, text, notKnownYet, kept = null) {
    const typed = String(text ?? '');
    const wanted = foldSearchText(typed.trim());

    if (wanted === '') {
        return { value: null };
    }

    if (question.notKnownYet === true && wanted === foldSearchText(notKnownYet)) {
        return { value: NOT_KNOWN_YET_VALUE };
    }

    if (!hasOptions(question)) {
        return cleanAnswer(question, `${GIVEN}${typed}`, kept);
    }

    const named = (name) => (question.options ?? []).find((option) => foldSearchText(option.label) === name && (option.aside !== true || chosenIds(kept).includes(option.id)));
    // An option may have a comma in its name
    const whole = named(wanted);
    const options = whole ? [whole] : (question.edit === 'several' ? typed.split(',').map((part) => foldSearchText(part.trim())).filter(Boolean).map(named) : [undefined]);

    return options.includes(undefined) ? { reason: 'answer_choose_again' } : cleanAnswer(question, valueOfIds(options.map((option) => option.id)), kept);
}

/** The editor's list in the grid: what can be chosen, and "Not known yet" where the question takes it. */
export function answerOptions(question, query, notKnownYet, kept = null, asideName = (label) => label) {
    const wanted = foldSearchText(String(query ?? '').trim());
    // The cell opens with what it says: every option is there to choose instead, until something else is typed
    const isAsItSays = kept !== null && wanted === foldSearchText(kept === NOT_KNOWN_YET_VALUE ? notKnownYet : valueText(question, kept));
    const matches = (label) => wanted === '' || isAsItSays || foldSearchText(label).includes(wanted);
    const options = question.edit === 'one'
        ? (question.options ?? [])
            .filter((option) => (option.aside !== true || chosenIds(kept).includes(option.id)) && matches(option.label))
            .map((option) => ({ label: option.aside === true ? asideName(option.label) : option.label, value: `${GIVEN}${option.id}`, exact: wanted !== '' && foldSearchText(option.label) === wanted }))
        : [];

    if (question.notKnownYet === true && (question.edit !== 'one' || matches(notKnownYet))) {
        options.push({ label: notKnownYet, value: NOT_KNOWN_YET_VALUE, exact: wanted !== '' && foldSearchText(notKnownYet) === wanted, className: 'sheet-option-action' });
    }

    return options;
}
