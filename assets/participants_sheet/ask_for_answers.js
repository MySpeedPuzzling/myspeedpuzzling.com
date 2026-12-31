/**
 * "Ask 6 people by e-mail" in the participants sheet (docs/features/competitions-management/registration.md "Asking by e-mail"): the
 * people whose answers are missing get one e-mail each. Whom it goes to is the server's to say (AnswerReminders, `answerReminders` of the
 * state, only at an event with questions people can still answer) - here only whoever was answered for or removed since is left out.
 *
 * - peopleToAsk(model): who would get it, with what they would be asked about;
 * - askForAnswersHtml(model, sayCount): the button of the People tab, nothing while there is nobody to ask;
 * - askedFact(model, say, locale) / askedOf(model, personId, say, locale): that and when somebody was asked;
 * - openAskForAnswers(context, {...}): the window. It sends to the people it shows, nobody is added meanwhile.
 */

import { dateLocale } from '../date_locale.js';
import { officialResultsRequest } from '../official_results_api.js';
import { windowEndHtml, windowHtml } from '../window_html.js';
import { ANSWERED, answerNow, IN_TEAM, questionsOf } from './registration_answers.js';
import { escapeHtml } from './sheet_grid.js';

// A longer list starts with the first few
const MOST_AT_ONCE = 8;
const FIRST = 5;

const isThere = (person) => person !== null && (person.removedAt ?? null) === null;

/** @returns {Array<{person: object, questions: string[]}>} */
export function peopleToAsk(model) {
    const reminders = model.answerReminders;
    const questions = new Map(questionsOf(model.competition).map((question) => [question.id, question]));

    return Object.entries(reminders?.ask ?? {})
        .map(([personId, ids]) => ({ person: model.person(personId), ids }))
        .filter(({ person }) => isThere(person))
        .map(({ person, ids }) => ({
            person,
            questions: ids
                .filter((id) => questions.has(id) && ![ANSWERED, IN_TEAM].includes(answerNow(model, person, questions.get(id))?.state))
                .map((id) => reminders.labels[id] ?? questions.get(id).label),
        }))
        .filter(({ questions: open }) => open.length > 0);
}

export function askForAnswersHtml(model, sayCount) {
    const count = peopleToAsk(model).length;

    return count === 0 ? '' : `<button type="button" class="btn btn-sm btn-outline-secondary" data-ask-for-answers>${escapeHtml(sayCount('ask_button', count))}</button>`;
}

/** "31 Dec", never broken after the day */
function day(at, locale, options) {
    return new Intl.DateTimeFormat(dateLocale(locale), { day: 'numeric', month: 'short', ...options }).format(new Date(at)).replaceAll(' ', '\u00a0');
}

/** "6 asked by e-mail on 31 Dec": the last time, for the line of facts - null when nobody was */
export function askedFact(model, say, locale) {
    const days = Object.entries(model.answerReminders?.askedAt ?? {}).filter(([personId]) => isThere(model.person(personId))).map(([, at]) => at).sort();

    if (days.length === 0) {
        return null;
    }

    const date = day(days[days.length - 1], locale);

    return say('ask_fact', { count: days.filter((at) => day(at, locale) === date).length, date });
}

/** "Asked by e-mail on 31 Dec 2026", at the person's answers */
export function askedOf(model, personId, say, locale) {
    const at = model.answerReminders?.askedAt?.[personId] ?? null;

    return at === null ? null : say('ask_person', { date: day(at, locale, { year: 'numeric' }) });
}

function emailHtml(email) {
    return `<div class="sheet-ask-email">
        <p class="fw-semibold">${escapeHtml(email.subject)}</p>
        <p>${email.introHtml}</p>
        <ul>${email.questions.map((question) => `<li>${escapeHtml(question)}</li>`).join('')}</ul>
        ${email.untilHtml === '' ? '' : `<p>${email.untilHtml}</p>`}
        <p><span class="btn btn-sm btn-outline-secondary sheet-ask-picture">${escapeHtml(email.button)}</span></p>
        <p class="small text-body-secondary mb-0">${escapeHtml(email.reply)}</p>
    </div>`;
}

/** The e-mail as the first of them gets it, and the languages of all of them unless it is one, the organiser's own */
function emailFoldHtml(model, people, { say, locale }) {
    const { ask, email, languages } = model.answerReminders;
    const [first, open] = Object.entries(ask)[0] ?? [];

    if (!email || people[0].person.id !== first || people[0].questions.length !== open.length) {
        return '';
    }

    const inLanguages = Object.entries(languages);
    const saysLanguages = inLanguages.reduce((sum, [, count]) => sum + count, 0) === people.length && !(inLanguages.length === 1 && inLanguages[0][0] === locale);

    return `<div class="fold-list sheet-ask-fold"><details class="fold fold--wide">
        <summary class="fold-line"><span class="fold-title">${escapeHtml(say('ask_see_email'))}</span>
            <svg class="fold-arrow" viewBox="0 0 16 16" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3.5 6 4.5 4.5L12.5 6"/></svg></summary>
        <div class="fold-body">
            <p class="small text-body-secondary">${escapeHtml(say('ask_example', { name: people[0].person.name }))} ${escapeHtml(saysLanguages ? say('ask_languages', { languages: inLanguages.map(([language, count]) => say(`ask_in_${language}`, { count })).join(locale === 'ja' ? '、' : ', ') }) : say('ask_own_questions'))}</p>
            ${emailHtml(email)}
        </div>
    </details></div>`;
}

function personHtml({ person, questions }) {
    return `<li><span class="sheet-pcard-name">${escapeHtml(person.name)}</span> <span class="sheet-ask-questions">${escapeHtml(questions.join(' · '))}</span></li>`;
}

function notAskedHtml(model, say) {
    const { askedRecently, askYourself, somebodyLeftSomeEmpty } = model.answerReminders;
    const groups = [['ask_recently', askedRecently], ['ask_yourself', askYourself]]
        .map(([title, ids]) => [title, ids.map((id) => model.person(id)).filter(isThere)])
        .filter(([, people]) => people.length > 0);

    return (groups.length === 0 ? '' : `<h3 class="h6 sheet-ask-title">${escapeHtml(say('ask_out'))}</h3>
        ${groups.map(([title, people]) => `<p class="mb-2"><span class="sheet-ask-group">${escapeHtml(say(title))}</span>${escapeHtml(people.map((person) => person.name).join(', '))}</p>`).join('')}`)
        + (somebodyLeftSomeEmpty ? `<p class="small text-body-secondary mt-3 mb-0">${escapeHtml(say('ask_left_empty'))}</p>` : '');
}

/**
 * @param {object} context the view's (model, urls, csrfToken, root, queue, locale)
 * @param {{say: function, sayCount: function, notify: function(string, string): void, request?: function}} options
 * @returns {HTMLDialogElement|null}
 */
export function openAskForAnswers(context, { say, sayCount, notify, request = officialResultsRequest }) {
    const { model, root, locale } = context;
    const people = peopleToAsk(model);

    if (people.length === 0) {
        return null;
    }

    const { lastDay } = model.answerReminders;
    const isLong = people.length > MOST_AT_ONCE;
    // The day is bold and stays in one piece: put into the sentence once that is escaped
    const until = lastDay === null ? '' : escapeHtml(say('ask_until', { date: '\u0000' })).replace('\u0000', `<strong class="text-nowrap">${escapeHtml(lastDay)}</strong>`);
    const before = root.ownerDocument.activeElement;
    const dialog = root.ownerDocument.createElement('dialog');
    dialog.className = 'modal sheet-ask-dialog';
    dialog.setAttribute('aria-labelledby', 'sheet-ask-title');
    dialog.innerHTML = windowHtml({
        titleId: 'sheet-ask-title',
        title: say('ask_title'),
        closeLabel: say('changed_close'),
        closeAttributes: 'data-ask-close',
        body: `<p>${escapeHtml(sayCount('ask_lead', people.length))} ${until}</p>
            <h3 class="h6 sheet-ask-title">${escapeHtml(say('ask_who'))} <span class="fw-normal text-body-secondary">${people.length}</span></h3>
            <ul class="sheet-changed-list list-unstyled" data-ask-people>${people.slice(0, isLong ? FIRST : MOST_AT_ONCE).map(personHtml).join('')}</ul>
            ${isLong ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-ask-all>${escapeHtml(say('ask_show_all', { count: people.length }))}</button>` : ''}
            ${emailFoldHtml(model, people, { say, locale })}
            ${notAskedHtml(model, say)}
            <div class="alert alert-danger mt-3 mb-0" role="alert" data-ask-error hidden></div>`,
        end: windowEndHtml({
            main: { words: sayCount('ask_send', people.length), attributes: 'type="button" data-ask-send' },
            cancel: { words: say('ask_cancel'), attributes: 'data-ask-close autofocus' },
        }),
    });
    root.append(dialog);

    let closed = false;
    const close = () => {
        if (closed) {
            return;
        }

        closed = true;

        if (dialog.open && typeof dialog.close === 'function') {
            dialog.close();
        }

        dialog.remove();
        // The button is gone once everybody was asked
        (before?.isConnected ? before : root.querySelector('[data-ask-for-answers], [data-counters]'))?.focus();
    };
    const send = async (button) => {
        const error = dialog.querySelector('[data-ask-error]');
        button.disabled = true;
        error.hidden = true;
        const answer = await request(context.urls.askForAnswers, { method: 'POST', body: { participants: people.map(({ person }) => person.id) }, csrfToken: context.csrfToken });

        if (answer.kind !== 'ok' || !Number.isInteger(answer.data?.sent)) {
            button.disabled = false;
            error.textContent = typeof answer.data?.message === 'string' ? answer.data.message : say('ask_failed');
            error.hidden = false;
            error.scrollIntoView?.({ block: 'nearest' });

            return;
        }

        // Fewer than shown when somebody answered meanwhile: the button stays for whoever is still open
        await context.queue?.refetch?.();
        close();
        notify(answer.data.sent > 0 ? sayCount('ask_sent', answer.data.sent) : say('ask_nobody'));
    };

    dialog.addEventListener('click', (event) => {
        const button = event.target.closest?.('button');

        if (event.target === dialog || button?.matches('[data-ask-close]')) {
            close();
        } else if (button?.matches('[data-ask-send]')) {
            send(button);
        } else if (button?.matches('[data-ask-all]')) {
            const list = dialog.querySelector('[data-ask-people]');
            list.innerHTML = people.map(personHtml).join('');
            button.remove();
            list.children[FIRST].tabIndex = -1;
            list.children[FIRST].focus();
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

    return dialog;
}
