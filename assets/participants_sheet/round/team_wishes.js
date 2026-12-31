/**
 * "Asked for on a free place" (docs/features/competitions-management/registration.md "Own questions"): somebody in a pair or team wants
 * another person on a free place of it, the organisers answer here - above the people without a pair or team, on the desktop and on a
 * phone. What a yes does is said before anybody presses it: on the list, too, from another pair, from the waitlist. Nobody is moved
 * silently.
 */

import { escapeHtml } from '../sheet_grid.js';
import { addAskedFor, declineAskedFor } from '../sheet_changes.js';
import { nameKey, parsePlace, teamPlace } from '../sheet_model.js';
import { ask } from '../../question.js';
import { teamShortLabel } from './round_common.js';

// The choice "somebody new" of those with the same name
const NEW = 'new';
// A row that is answered goes and the next one moves up under the same finger or mouse: for this long no answer is taken
const NEXT_ANSWER_AFTER = 500;
const answeredAt = new WeakMap();
const justAnswered = (box) => Date.now() - (answeredAt.get(box) ?? -Infinity) < NEXT_ANSWER_AFTER;

/** The second press of a double click does not take the focus to the button that came under it either. */
export function onWishMouseDown(event) {
    if (justAnswered(event.currentTarget)) {
        event.preventDefault();
    }
}

/**
 * Whose row it is: the account's, else the one person of this name. `choices` = those of the name, where an organiser has to say who it
 * is: several, or somebody without an account while an account is asked for.
 *
 * @returns {{personId: string|null, choices: Array<object>}}
 */
export function whoIsAskedFor(model, wish) {
    const everybody = model.people({ includeRemoved: true });
    const isIn = (person) => person.removedAt === null && model.placeValue(person.id, wish.roundId) === teamPlace(wish.teamId);

    if (wish.playerId) {
        const theirs = everybody.filter((person) => person.player?.id === wish.playerId);
        const row = theirs.find((person) => person.removedAt === null) ?? theirs[0] ?? null;

        if (row !== null) {
            return { personId: row.id, choices: [] };
        }
    }

    const named = everybody.filter((person) => person.removedAt === null && nameKey(person.name) === nameKey(wish.name) && (!wish.playerId || !person.player));
    // Put in by hand meanwhile
    const already = named.find(isIn) ?? null;

    if (already !== null) {
        return { personId: already.id, choices: [] };
    }

    return named.length > 1 || (wish.playerId && named.length > 0) ? { personId: null, choices: named } : { personId: named[0]?.id ?? null, choices: [] };
}

/** What a yes does, by where the person is now */
export function whatAYesDoes(model, wish, texts) {
    const { personId, choices } = whoIsAskedFor(model, wish);

    if (choices.length > 0) {
        return texts.t('wish_choose');
    }

    if (personId === null) {
        return texts.t('wish_new');
    }

    const kind = model.round(wish.roundId)?.category === 'duo' ? 'pair' : 'team';
    const person = model.person(personId);

    if (model.isRemoved(personId)) {
        return texts.t('wish_removed');
    }

    const place = parsePlace(model.placeValue(personId, wish.roundId));

    if (place.kind === 'team') {
        return place.teamId === wish.teamId ? texts.t('wish_in_already') : texts.t('wish_moves', { team: teamShortLabel(model, place.teamId, texts) });
    }

    if (model.isWaitlisted(personId) || (person?.registration?.rounds ?? []).some((round) => round.round === wish.roundId && round.status === 'waitlisted')) {
        return texts.t('wish_waits');
    }

    return place.kind === 'in' ? texts.t(`wish_tray_${kind}`) : texts.t('wish_not_in_round');
}

/** Nothing while nobody is asked for */
export function wishesHtml(model, roundId, texts, { large = false } = {}) {
    const wishes = model.wishesOf(roundId);

    if (wishes.length === 0) {
        return '';
    }

    const button = large ? 'btn sheet-cards-button' : 'btn btn-sm';
    const rows = wishes.map((wish) => {
        const id = escapeHtml(wish.id);
        const team = teamShortLabel(model, wish.teamId, texts);
        const label = (key) => escapeHtml(texts.t(key, { name: wish.name, team }));

        return `<li class="sheet-wish" data-wish="${id}" data-key="wish:${id}" tabindex="-1">
            <div class="sheet-wish-words"><strong>${escapeHtml(wish.name)}</strong> <span class="sheet-muted">${escapeHtml(texts.t('wish_for', { team, asker: model.person(wish.askedById)?.name ?? '' }))}</span>
                <span class="sheet-wish-does">${escapeHtml(whatAYesDoes(model, wish, texts))}</span></div>
            <div class="sheet-wish-answers"><button type="button" class="${button} btn-outline-primary" data-key="wish-yes:${id}" data-action="wish-yes" data-wish-answer="yes:${id}" aria-label="${label('wish_yes_label')}">${escapeHtml(texts.t('wish_yes'))}</button>
                <button type="button" class="${button} btn-outline-secondary" data-key="wish-no:${id}" data-action="wish-no" data-wish-answer="no:${id}" aria-label="${label('wish_no_label')}">${escapeHtml(texts.t('wish_no'))}</button></div>
        </li>`;
    }).join('');

    return `<h2 class="h6 sheet-wishes-title">${escapeHtml(texts.t('wishes_title'))} <span class="sheet-head-count">${wishes.length}</span></h2>
        <ul class="sheet-wishes list-unstyled">${rows}</ul>`;
}

/**
 * After an answer the focus is on the row that took its place - read out with what a yes does there, and never on a button: Enter held
 * down or pressed twice answers nobody else. Without another row: `elsewhere`.
 */
function rowAnswered({ box, elsewhere }, index) {
    answeredAt.set(box, Date.now());
    const rows = box.querySelectorAll('[data-wish]');

    if (rows.length === 0) {
        elsewhere();
    } else {
        rows[Math.min(index, rows.length - 1)].focus({ preventScroll: true });
    }
}

/**
 * The button of a row pressed. `box` = where the rows are.
 *
 * @param {{box: HTMLElement, model: object, texts: object, options: object, openDialog: function(object): Promise<object|null>, run: function(object, string): boolean, elsewhere: function(): void}} view
 */
export async function answerWish(view, answer, anchor) {
    const [word, wishId] = answer.split(':');
    const { model, texts } = view;
    const waiting = () => (model.wishWaits(wishId) ? model.wish(wishId) : null);
    const wish = waiting();

    if (wish === null || justAnswered(view.box)) {
        return;
    }

    const index = () => [...view.box.querySelectorAll('[data-wish]')].findIndex((row) => row.dataset.wish === wishId);
    const team = teamShortLabel(model, wish.teamId, texts);
    const asker = model.person(wish.askedById)?.name ?? '';

    if (word === 'no') {
        const sure = await ask(texts.t('wish_no_question', { name: wish.name, asker }), { yes: texts.t('wish_no_verb'), danger: true, opener: anchor });

        const place = index();

        if (sure && waiting() !== null && view.run(declineAskedFor(model, waiting(), view.options), texts.t('wish_declined', { name: wish.name }))) {
            rowAnswered(view, place);
        }

        return;
    }

    const { personId, choices } = whoIsAskedFor(model, wish);
    let chosen = personId;

    if (choices.length > 0) {
        const choice = await view.openDialog({
            title: texts.t('wish_who', { name: wish.name }),
            items: [
                ...choices.map((person) => {
                    const place = parsePlace(model.placeValue(person.id, wish.roundId));
                    const where = place.kind === 'team' ? teamShortLabel(model, place.teamId, texts) : texts.t(place.kind === 'in' ? 'where_in' : 'where_out');

                    return { value: person.id, label: `${person.name} · ${[person.externalId, where].filter(Boolean).join(' · ')}` };
                }),
                { value: NEW, label: texts.t('wish_somebody_new'), icon: 'plus' },
            ],
            anchor,
        });

        if (choice === null || waiting() === null) {
            return;
        }

        chosen = choice.value === NEW ? null : choice.value;
    }

    const place = index();

    if (view.run(addAskedFor(model, waiting(), chosen, view.options), texts.t('wish_added', { name: wish.name, team }))) {
        rowAnswered(view, place);
    }
}
