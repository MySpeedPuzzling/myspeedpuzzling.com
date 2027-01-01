/**
 * "Changed since you last looked" in the participants sheet (docs/features/competitions-management/registration.md "Own questions"):
 * which answers to the organiser's questions their people have changed since this organiser last looked - `changedAnswers` of the state,
 * only at an event with questions, or with pairs and teams registered as a whole (then a changed name too). Who, which question, what it says now (from the sheet itself) and when; what it said before nobody
 * keeps.
 *
 * - changedAnswers(model): the lines, the newest first, without people and questions that are gone meanwhile;
 * - changedAnswersHtml(model, sayCount): the quiet button of the People tab, nothing while there is no change;
 * - setStart(context): somebody who never looked has nothing to compare with - the sheet looks for them, once;
 * - openChangedAnswers(context, {...}): the window. Opening it is the look: the server answers the list as it still is for this visit
 *   (RegistrationLookTimes), so it never empties while it is read.
 */

import { officialResultsRequest } from '../official_results_api.js';
import { windowEndHtml, windowHtml } from '../window_html.js';
import { answerHtml, answerNow, NOT_ANSWERED, QUESTION_COLUMN, questionLabel, questionsOf } from './registration_answers.js';
import { escapeHtml } from './sheet_grid.js';

export function changedAnswers(model) {
    const questions = new Map(questionsOf(model.competition).map((question) => [question.id, question]));

    return (model.changedAnswers?.list ?? [])
        .map(({ personId = null, questionId = null, teamId = null, at }) => ({
            // The name of a pair or team opens whoever is first in it
            person: teamId === null ? model.person(personId) : model.membersOf(teamId)[0] ?? null,
            question: questions.get(questionId) ?? null,
            team: teamId === null ? null : model.team(teamId),
            isName: questionId === null,
            at,
        }))
        .filter(({ person, question, isName }) => person !== null && (person.removedAt ?? null) === null && (isName || question !== null));
}

export function changedAnswersHtml(model, sayCount) {
    const count = changedAnswers(model).length;

    return count === 0 ? '' : `<button type="button" class="btn btn-sm btn-outline-secondary sheet-changed-answers" data-changed-answers>${escapeHtml(sayCount('changed_count', count))}</button>`;
}

/** Tells the server that they look. Quiet when it fails: the list stays as it is, and they have simply not looked yet. */
async function look({ model, urls, csrfToken }, request) {
    const answer = await request(urls.changedAnswers, { method: 'POST', body: {}, csrfToken });

    if (answer.kind === 'ok' && Array.isArray(answer.data?.changedAnswers?.list)) {
        model.changedAnswers = answer.data.changedAnswers;

        return true;
    }

    return false;
}

export async function setStart(context, request = officialResultsRequest) {
    if (context.urls?.changedAnswers && context.model.changedAnswers?.hasStart === false) {
        await look(context, request);
    }
}

/** Who took theirs back had answered: "Not answered yet" would not be true here */
function nowHtml(answer, say) {
    return answer?.state === NOT_ANSWERED ? `<span class="sheet-answer-open">${escapeHtml(say('changed_taken_back'))}</span>` : answerHtml(answer, say);
}

/** A line as in the phone's list of people: all of it opens the person, at that question */
function linesHtml(model, { say, formatDate }) {
    return changedAnswers(model).map(({ person, question, team, at }) => `<li><button type="button" class="sheet-pcard" data-changed-person="${escapeHtml(person.id)}"${question === null ? '' : ` data-changed-question="${escapeHtml(question.id)}"`}>
            <span class="sheet-changed-head"><span class="sheet-pcard-name">${escapeHtml(person.name)}</span> <time class="sheet-changed-at" datetime="${escapeHtml(at)}">${escapeHtml(formatDate(at))}</time></span>
            <span class="sheet-changed-answer"><span class="sheet-changed-question">${escapeHtml(question === null ? say(team === null ? 'changed_name' : `changed_team_name_${model.round(team.roundId)?.category}`) : questionLabel(question, say))}:</span> ${question === null ? escapeHtml(team === null ? person.name : team.name ?? '-') : nowHtml(answerNow(model, person, question), say)}</span>
            <i class="bi bi-chevron-right sheet-pcard-go" aria-hidden="true"></i>
        </button></li>`).join('');
}

/**
 * @param {object} context the view's (model, urls, csrfToken, root)
 * @param {{say: function, formatDate: function(string): string, onPerson: function(string, string): void, onLooked?: function(): void, request?: function}} options
 * @returns {HTMLDialogElement}
 */
export function openChangedAnswers(context, { say, formatDate, onPerson, onLooked = () => {}, request = officialResultsRequest }) {
    const { model, root } = context;
    const before = root.ownerDocument.activeElement;
    const dialog = root.ownerDocument.createElement('dialog');
    dialog.className = 'modal sheet-changed-dialog';
    dialog.setAttribute('aria-labelledby', 'sheet-changed-title');
    dialog.innerHTML = windowHtml({
        titleId: 'sheet-changed-title',
        title: say('changed_title'),
        closeLabel: say('changed_close'),
        closeAttributes: 'data-changed-close',
        body: `<p class="small text-body-secondary mb-2">${escapeHtml(say('changed_help'))}</p>
            <ul class="sheet-changed-list list-unstyled" data-changed-list>${linesHtml(model, { say, formatDate })}</ul>`,
        end: windowEndHtml({ cancel: { words: say('changed_close'), attributes: 'data-changed-close autofocus' } }),
    });
    root.append(dialog);

    let closed = false;
    const close = ({ focus = true } = {}) => {
        if (closed) {
            return;
        }

        closed = true;

        if (dialog.open && typeof dialog.close === 'function') {
            dialog.close();
        }

        dialog.remove();

        if (focus) {
            (before?.isConnected ? before : root.querySelector('[data-changed-answers]'))?.focus();
        }
    };

    dialog.addEventListener('click', (event) => {
        const person = event.target.closest?.('[data-changed-person]');

        if (person) {
            close({ focus: false });
            onPerson(person.dataset.changedPerson, person.dataset.changedQuestion ? `${QUESTION_COLUMN}${person.dataset.changedQuestion}` : 'name');
        } else if (event.target === dialog || event.target.closest?.('[data-changed-close]')) {
            close();
        }
    });
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        close();
    });
    // Android's system Back closes the <dialog> itself (native_overlay_controller.js): 'close' without a 'cancel' before it
    dialog.addEventListener('close', () => close());

    if (typeof dialog.showModal === 'function') {
        dialog.showModal();
    } else {
        dialog.setAttribute('open', '');
    }

    look(context, request).then((looked) => {
        if (!looked) {
            return;
        }

        onLooked();
        const list = dialog.querySelector('[data-changed-list]');
        const html = linesHtml(model, { say, formatDate });

        // Somebody changed theirs since the sheet was read
        if (!closed && !list.contains(root.ownerDocument.activeElement)) {
            list.innerHTML = html;
        }
    });

    return dialog;
}
