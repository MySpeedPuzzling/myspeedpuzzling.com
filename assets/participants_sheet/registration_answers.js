/**
 * The organiser's own registration questions in the People tab (docs/features/competitions-management/registration.md "Own
 * questions"): a read-only column per question, a filter by where a question stands with somebody, the answers in the person
 * editor. The state says it (`competition.questions`, `person.answers`) - only at an event with questions, so everywhere else
 * nothing here shows. A question that is not about somebody has no answer of theirs at all: neither given nor missing.
 *
 * Pure - pinned by tests/participants-sheet-people/answers.mjs.
 */

import { escapeHtml } from './sheet_grid.js';
import { OUT, parsePlace } from './sheet_model.js';

export const ANSWERED = 'answered';
export const NOT_KNOWN_YET = 'not_known_yet';
export const NOT_ANSWERED = 'not_answered';
// Asked whom they want in their pair or team, and in one by now: it says more than what they wished for
export const IN_TEAM = 'in_team';
export const ANSWER_STATES = [ANSWERED, NOT_KNOWN_YET, NOT_ANSWERED, IN_TEAM];
export const QUESTION_COLUMN = 'question:';

/** @returns {Array<{id: string, label: string, aside?: boolean}>} */
export function questionsOf(competition) {
    return competition?.questions ?? [];
}

/** The question of a column's key, or null. */
export function questionOfColumn(competition, column) {
    return String(column).startsWith(QUESTION_COLUMN)
        ? (questionsOf(competition).find((question) => `${QUESTION_COLUMN}${question.id}` === column) ?? null)
        : null;
}

export function questionLabel(question, say) {
    return question.aside === true ? say('question_aside', { question: question.label }) : question.label;
}

/** Whether anybody is asked whom they want in their pair or team of this round */
export function asksAboutTeams(model, roundId) {
    return (model.competition?.questions ?? []).some((question) => question.aside !== true && (question.teamRounds ?? []).includes(roundId));
}

/**
 * What a pair or team without a name is called: "(no name)"; a team of a round whose people are asked about it is known by the first
 * one in it ("Kim's team") until it has a name.
 */
export function namelessTeam(model, teamId, t) {
    const roundId = model.team(teamId)?.roundId ?? null;
    const first = model.membersOf(teamId)[0] ?? null;

    return first !== null && model.round(roundId)?.category === 'team' && asksAboutTeams(model, roundId) ? t('team_of', { name: first.name }) : t('team_no_name');
}

/** `{state, text?}`, or null: the question is not about them */
export function answerOf(person, questionId) {
    return person?.answers?.[questionId] ?? null;
}

/**
 * The answer as the page shows it. Whoever is in a pair or team in every round of the question that they are in is not asked any more:
 * the name it has now stands there in place of the wish, nothing while it has none. The server's twin:
 * RegistrationAnswersForOrganisers::inTeams().
 */
export function answerNow(model, person, question) {
    const answer = answerOf(person, question.id);

    if (answer === null || (question.teamRounds ?? []).length === 0) {
        return answer;
    }

    const places = question.teamRounds.map((roundId) => model.placeValue(person.id, roundId)).filter((place) => place !== OUT).map(parsePlace);

    return places.length > 0 && places.every((place) => place.teamId)
        ? { state: IN_TEAM, text: [...new Set(places.map((place) => model.team(place.teamId)?.name).filter(Boolean))].join(', ') }
        : answer;
}

/** What a cell or a line says: their words, else where the question stands. */
export function answerText(answer, say) {
    if (answer === null) {
        return '';
    }

    if (answer.state === IN_TEAM) {
        return answer.text;
    }

    return answer.state === ANSWERED ? (answer.text ?? '') : say(`answer_${answer.state}`);
}

/** The same for a page: what nobody wrote reads quieter than an answer. */
export function answerHtml(answer, say) {
    const text = escapeHtml(answerText(answer, say));

    return answer !== null && answer.state !== ANSWERED && answer.state !== IN_TEAM ? `<span class="sheet-answer-open">${text}</span>` : text;
}

/** `<question id>:<state>` (the answers select) → {question, state}, else null (anybody). */
export function parseAnswerFilter(competition, value) {
    const [id, state] = String(value ?? '').split(':');
    const question = questionsOf(competition).find((candidate) => candidate.id === id) ?? null;

    return question !== null && ANSWER_STATES.includes(state) ? { question, state } : null;
}

export function matchesAnswerFilter(model, person, value) {
    const parsed = parseAnswerFilter(model.competition, value);

    return parsed === null || answerNow(model, person, parsed.question)?.state === parsed.state;
}

/**
 * The select's options: each question with how many of the people stand where. "Not known yet" only where somebody said so, and a
 * question put aside waits for nobody, "Already in a pair or team" only where somebody is. The chosen one names its question too:
 * closed, the select shows nothing else of it.
 *
 * @param {object[]} people who the other filters show
 */
export function answerFilterHtml(model, people, selected, say) {
    const groups = questionsOf(model.competition).map((question) => {
        const states = people.map((person) => answerNow(model, person, question)?.state);
        const options = ANSWER_STATES.map((state) => {
            const value = `${question.id}:${state}`;
            const count = states.filter((one) => one === state).length;
            const text = say('filter_option', { filter: say(`answer_${state}`), count });

            return count === 0 && value !== selected && (state === NOT_KNOWN_YET || state === IN_TEAM || question.aside === true)
                ? ''
                : `<option value="${escapeHtml(value)}"${value === selected ? ' selected' : ''}>${escapeHtml(value === selected ? `${text} · ${questionLabel(question, say)}` : text)}</option>`;
        }).join('');

        return options === '' ? '' : `<optgroup label="${escapeHtml(questionLabel(question, say))}">${options}</optgroup>`;
    }).join('');

    return `<option value="">${escapeHtml(say('answer_filter_any'))}</option>${groups}`;
}
