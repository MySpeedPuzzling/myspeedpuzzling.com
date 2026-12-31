/**
 * The People tab on a phone (< 768 px - contract O13, D4; docs/features/competitions-management/participants-spreadsheet.md
 * §8): no grid - a search, a filter select and a round select ("In Group A" / "Not in Group A") at the top, the
 * registration counters of a managed event, "+ Add a person" (a name field + Add), and one card per person (name, flag,
 * "Solo · Pairs: Pinecones · Teams", problems in words: "In Pairs, no pair yet", "On the waitlist", "Same name as …").
 * A tap opens the person editor full screen, with previous/next through the list as filtered. `?filter=<key>` in the
 * page URL opens the list with that filter on (like the desktop grid).
 *
 * Link suggestions (participant-linking.md §7.2, as on the desktop grid): read when the list renders (one read), the
 * "Suggestions (N)" filter - choosing it (or `?filter=suggestions`) opens the same dialog as the desktop's; a card of a
 * person with a suggestion says who they may be, and their editor offers [Link] per candidate.
 *
 * At an event with questions of its organiser (registration_answers.js) a third select filters by where one of them stands, and the
 * cards then say that answer; all of a person's answers are in their editor.
 *
 * A long list stays fast: cards are rendered in chunks of 50 ("Show 50 more"), an update re-renders only the cards of
 * the people it names (the list when who is shown changed). Native controls, 44 px targets, no sideways scroll.
 */

import { escapeHtml } from '../sheet_grid.js';
import { addPerson } from '../sheet_changes.js';
import { parsePlace } from '../sheet_model.js';
import { searchFieldHtml } from '../sheet_search.js';
import { isGuest, performRegistrationAction, registrationStatus } from '../registration_actions.js';
import { answerHtml, namelessTeam, parseAnswerFilter, questionLabel, questionsOf, answerNow } from '../registration_answers.js';
import { changedAnswersHtml, openChangedAnswers } from '../changed_answers.js';
import { askForAnswersHtml, openAskForAnswers } from '../ask_for_answers.js';
import { currentSuggestions, loadSuggestions, openSuggestionsDialog, rememberSuggested, suggestionAction, suggestionFor } from '../link_suggestions.js';
import {
    FILTERS,
    HIDDEN_WHEN_EMPTY,
    answerOptionsHtml,
    hiddenBadgeHtml,
    isNameHidden,
    requestedBy,
    filterCounts,
    notify,
    offeredFor,
    parseRoundFilter,
    reasonFor,
    registrationOf,
    registrationSummaryHtml,
    replaceKeepingFocus,
    formatDate,
    suggestionLabels,
    takeUrlFilter,
    visiblePeople,
} from './people_view.js';

export const CHUNK = 50;
const SEARCH_DELAY_MS = 150;

export default function createPeopleListView(context) {
    return new PeopleListView(context);
}

export class PeopleListView {
    constructor(context) {
        this.context = context;
        this.model = context.model;
        this.core = context.texts.core;
        this.people = context.texts.people;
        this.filter = 'all';
        this.query = '';
        this.roundFilter = '';
        this.answerFilter = '';
        this.limit = CHUNK;
        this.held = new Set();
        this.ids = [];
        this.cards = new Map();
        this.cleanups = [];
        this.searchTimer = null;
        this.frame = null;
        this.openId = null;
    }

    say(key, params) {
        return this.people.t(key, params);
    }

    sayCount(key, count, params) {
        return this.people.tc(key, count, params);
    }

    t(key, params) {
        return this.core.t(key, params);
    }

    /** The event as the model has it now (a fetched state may switch the managed registration). */
    get competition() {
        return this.model.competition ?? {};
    }

    get managed() {
        return this.competition.registrationManaged === true;
    }

    offeredFilters() {
        return offeredFor(FILTERS, this.competition, this.model.rounds(), { suggestions: Boolean(this.context.urls?.linkSuggestions) });
    }

    // ---------------------------------------------------------------- the view interface

    render() {
        const fromUrl = takeUrlFilter();

        if (fromUrl !== null && parseRoundFilter(fromUrl) !== null) {
            this.roundFilter = this.model.round(parseRoundFilter(fromUrl).roundId) !== null ? fromUrl : '';
        } else if (fromUrl !== null) {
            this.filter = this.offeredFilters().some((item) => item.key === fromUrl) ? fromUrl : 'all';
        }

        const root = this.context.root;
        root.classList.add('sheet-view', 'sheet-view-people-list');
        root.innerHTML = `<div class="sheet-plist">
                <div class="sheet-plist-top">
                    ${searchFieldHtml(`type="search" data-plist-search aria-label="${escapeHtml(this.say('search_label'))}"`, { placeholder: this.say('search_placeholder'), clear: this.say('search_clear') })}
                    <select class="form-select" data-plist-filter aria-label="${escapeHtml(this.say('filters_label'))}"></select>
                    <select class="form-select sheet-plist-round" data-plist-round aria-label="${escapeHtml(this.say('round_filter_label'))}" hidden></select>
                    ${questionsOf(this.competition).length > 0 ? this.answerSelectHtml() : ''}
                    <span class="sheet-plist-changed" data-plist-changed></span>
                    <span class="sheet-plist-changed" data-plist-ask></span>
                </div>
                <div class="sheet-people-registration" data-plist-registration${this.managed ? '' : ' hidden'}></div>
                <form class="sheet-plist-add" data-plist-add novalidate>
                    <label class="visually-hidden" for="sheet-plist-new">${escapeHtml(this.say('add_label'))}</label>
                    <input type="text" class="form-control" id="sheet-plist-new" data-plist-new autocomplete="off" spellcheck="false" enterkeyhint="done"
                           placeholder="${escapeHtml(this.say('add_placeholder'))}">
                    <button type="submit" class="btn btn-primary">${escapeHtml(this.say('add_button'))}</button>
                </form>
                <div class="sheet-plist-added" data-plist-added hidden></div>
                <p class="sheet-plist-count small text-body-secondary" data-plist-count></p>
                <ul class="sheet-plist-list list-unstyled" data-plist-list></ul>
                <button type="button" class="btn btn-outline-secondary sheet-plist-more" data-plist-more hidden></button>
            </div>`;

        this.searchInput = root.querySelector('[data-plist-search]');
        this.filterSelect = root.querySelector('[data-plist-filter]');
        this.roundSelect = root.querySelector('[data-plist-round]');
        this.answerSelect = root.querySelector('[data-plist-answer]');
        this.registrationElement = root.querySelector('[data-plist-registration]');
        this.list = root.querySelector('[data-plist-list]');
        this.more = root.querySelector('[data-plist-more]');
        this.countElement = root.querySelector('[data-plist-count]');
        this.addedElement = root.querySelector('[data-plist-added]');

        this.listen(this.searchInput, 'input', () => {
            clearTimeout(this.searchTimer);
            this.searchTimer = setTimeout(() => this.setFilter(this.filter, this.searchInput.value), SEARCH_DELAY_MS);
        });
        this.listen(this.filterSelect, 'change', () => {
            this.setFilter(this.filterSelect.value, this.query);

            // The suggestions are read again and shown to decide on, as on the desktop (participant-linking.md §7.2)
            if (this.filter === 'suggestions') {
                this.readSuggestions({ open: true });
            }
        });
        this.listen(this.roundSelect, 'change', () => this.setFilter(this.filter, this.query, this.roundSelect.value));
        // The select comes with the first question (renderAnswerSelect())
        this.listen(root.querySelector('.sheet-plist-top'), 'change', (event) => {
            if (event.target === this.answerSelect) {
                this.setFilter(this.filter, this.query, this.roundFilter, this.answerSelect.value);
                this.renderAnswerSelect(true);
            }
        });
        this.listen(root.querySelector('[data-plist-add]'), 'submit', (event) => {
            event.preventDefault();
            this.add();
        });
        this.listen(this.list, 'click', (event) => {
            const card = event.target.closest('[data-open]');

            if (card) {
                this.openEditor(card.dataset.open);
            }
        });
        this.listen(this.addedElement, 'click', (event) => {
            const button = event.target.closest('[data-open]');

            if (button) {
                this.openEditor(button.dataset.open);
            }
        });
        this.listen(root.querySelector('[data-plist-changed]'), 'click', (event) => {
            if (event.target.closest('[data-changed-answers]')) {
                openChangedAnswers(this.context, {
                    say: (key, params) => this.say(key, params),
                    formatDate: (at) => formatDate(at, this.context.locale, true),
                    onPerson: (personId, field) => this.openEditor(personId, field),
                    onLooked: () => this.renderChanged(),
                });
            }
        });
        this.listen(root.querySelector('[data-plist-ask]'), 'click', (event) => {
            if (event.target.closest('[data-ask-for-answers]')) {
                openAskForAnswers(this.context, {
                    say: (key, params) => this.say(key, params),
                    sayCount: (key, count) => this.sayCount(key, count),
                    notify: (text) => notify(this.context, text, { kind: 'info' }),
                });
            }
        });
        this.listen(this.registrationElement, 'click', (event) => {
            const button = event.target.closest('[data-promote]');

            if (button) {
                performRegistrationAction(this.context, button.dataset.promote, 'promote', { anchor: button });
            }
        });
        this.listen(this.more, 'click', () => {
            const first = this.ids[this.limit] ?? null;
            this.limit += CHUNK;
            this.renderList();

            // The first new card gets the focus - the button moved below it
            if (first !== null) {
                this.list.querySelector(`[data-open="${CSS.escape(first)}"]`)?.focus();
            }
        });

        this.ids = this.visibleIds();
        this.renderControls();
        this.renderList();
        // The count of the "Suggestions" filter - `?filter=suggestions` (the hub, the import's flash) opens them too
        this.readSuggestions({ open: this.filter === 'suggestions' });

        // A fetched state can change the event itself (managed registration, the capacity) and nothing else
        if (typeof this.context.queue?.subscribe === 'function') {
            this.cleanups.push(this.context.queue.subscribe((event) => {
                if (event?.type === 'state') {
                    this.forgetGoneQuestion();
                    this.renderControls();
                }
            }));
        }
    }

    /** The question filtered by was deleted meanwhile: everybody again. */
    forgetGoneQuestion() {
        if (this.answerFilter !== '' && parseAnswerFilter(this.competition, this.answerFilter) === null) {
            this.setFilter(this.filter, this.query, this.roundFilter, '');
        }
    }

    update(delta) {
        const ids = this.visibleIds();
        const changedList = ids.length !== this.ids.length || ids.some((id, index) => this.ids[index] !== id);
        this.ids = ids;

        if (changedList || delta.all) {
            this.renderList();
        } else {
            const people = new Set(delta.people);

            for (const teamId of delta.teams) {
                this.model.membersOf(teamId).forEach((person) => people.add(person.id));
            }

            for (const roundId of delta.rounds) {
                this.model.peopleIn(roundId).forEach((person) => people.add(person.id));
            }

            for (const id of people) {
                this.renderCard(id);
            }
        }

        cancelAnimationFrame(this.frame);
        this.frame = requestAnimationFrame(() => this.renderControls());
    }

    /** A jump to a person (another tab, the problems panel): their editor opens. */
    focus(target = null) {
        if (target?.personId && this.model.person(target.personId) !== null) {
            this.openEditor(target.personId);
        }
    }

    reveal(problem) {
        const [kind, id] = String(problem?.target?.key ?? '').split(':');

        if ((kind === 'person' || kind === 'place') && this.model.person(id) !== null) {
            this.openEditor(id);

            return true;
        }

        return false;
    }

    destroy() {
        this.destroyed = true;
        clearTimeout(this.searchTimer);
        cancelAnimationFrame(this.frame);
        this.cleanups.forEach((cleanup) => cleanup?.());
        this.cleanups = [];
        this.context.root.replaceChildren();
    }

    listen(target, type, handler) {
        target.addEventListener(type, handler);
        this.cleanups.push(() => target.removeEventListener(type, handler));
    }

    // ---------------------------------------------------------------- filter, search, list

    visibleIds() {
        return visiblePeople(this.model, this.filter, this.query, this.held, this.roundFilter, this.answerFilter);
    }

    setFilter(filter, query, roundFilter = this.roundFilter, answerFilter = this.answerFilter) {
        this.filter = this.offeredFilters().some((item) => item.key === filter) ? filter : 'all';
        this.query = String(query ?? '');
        this.roundFilter = parseRoundFilter(roundFilter) !== null && this.model.round(parseRoundFilter(roundFilter).roundId) !== null ? roundFilter : '';
        this.answerFilter = parseAnswerFilter(this.competition, answerFilter) !== null ? answerFilter : '';
        this.held = new Set(this.openId ? [this.openId] : []);
        this.limit = CHUNK;
        this.ids = this.visibleIds();
        this.renderList();
        this.renderControls();
        this.context.announce(this.sayCount('shown_count', this.ids.length));
    }

    renderControls() {
        const filters = this.offeredFilters();

        if (!filters.some((item) => item.key === this.filter)) {
            // Not offered any more (registration management switched off): everybody again
            this.setFilter('all', this.query);

            return;
        }

        const counts = filterCounts(this.model, filters, this.query, this.roundFilter, this.answerFilter);
        const html = filters
            .filter(({ key }) => key === 'all' || key === this.filter || counts[key] > 0 || !HIDDEN_WHEN_EMPTY.includes(key))
            .map(({ key }) => `<option value="${escapeHtml(key)}"${key === this.filter ? ' selected' : ''}>${escapeHtml(this.say('filter_option', { filter: this.say(`filter_${key}`), count: counts[key] }))}</option>`)
            .join('');

        if (this.filterSelect.dataset.html !== html && document.activeElement !== this.filterSelect) {
            this.filterSelect.innerHTML = html;
            this.filterSelect.dataset.html = html;
        }

        const rounds = this.model.rounds();
        const roundsHtml = rounds.length === 0 ? '' : [
            `<option value="">${escapeHtml(this.say('round_filter_any'))}</option>`,
            ...rounds.map((round) => `<option value="in:${escapeHtml(round.id)}"${this.roundFilter === `in:${round.id}` ? ' selected' : ''}>${escapeHtml(this.say('round_filter_in', { round: round.name }))}</option><option value="out:${escapeHtml(round.id)}"${this.roundFilter === `out:${round.id}` ? ' selected' : ''}>${escapeHtml(this.say('round_filter_out', { round: round.name }))}</option>${this.competition.registrationByRound === true ? `<option value="wait:${escapeHtml(round.id)}"${this.roundFilter === `wait:${round.id}` ? ' selected' : ''}>${escapeHtml(this.say('round_filter_wait', { round: round.name }))}</option>` : ''}`),
        ].join('');

        if (this.roundSelect.dataset.html !== roundsHtml && document.activeElement !== this.roundSelect) {
            this.roundSelect.innerHTML = roundsHtml;
            this.roundSelect.dataset.html = roundsHtml;
        }

        this.roundSelect.hidden = rounds.length === 0;
        this.renderAnswerSelect();
        this.renderChanged();
        this.registrationElement.hidden = !this.managed;

        if (this.managed) {
            const summary = registrationSummaryHtml(this.model, this.competition, (key, params) => this.say(key, params), (key, count, params) => this.sayCount(key, count, params), this.roundFilter, this.context.locale);
            replaceKeepingFocus(this.registrationElement, summary);
        } else if (this.registrationElement.dataset.html) {
            this.registrationElement.innerHTML = '';
            this.registrationElement.dataset.html = '';
        }
    }

    renderChanged() {
        replaceKeepingFocus(this.context.root.querySelector('[data-plist-changed]'), changedAnswersHtml(this.model, (key, count) => this.sayCount(key, count)));
        replaceKeepingFocus(this.context.root.querySelector('[data-plist-ask]'), askForAnswersHtml(this.model, (key, count) => this.sayCount(key, count)));
    }

    answerSelectHtml() {
        return `<select class="form-select sheet-plist-answer" data-plist-answer aria-label="${escapeHtml(this.say('answer_filter_label'))}"></select>`;
    }

    /** @param {boolean} chosen somebody just chose in it: its list is closed, and only the chosen option names its question */
    renderAnswerSelect(chosen = false) {
        if (questionsOf(this.competition).length === 0) {
            this.answerSelect?.remove();
            this.answerSelect = null;

            return;
        }

        if (this.answerSelect === null) {
            this.roundSelect.insertAdjacentHTML('afterend', this.answerSelectHtml());
            this.answerSelect = this.context.root.querySelector('[data-plist-answer]');
        }

        const html = answerOptionsHtml(this.model, this.filter, this.query, this.roundFilter, this.answerFilter, (key, params) => this.say(key, params));

        // An open list never changes under the finger
        if (this.answerSelect.dataset.html !== html && (chosen || document.activeElement !== this.answerSelect)) {
            this.answerSelect.innerHTML = html;
            this.answerSelect.dataset.html = html;
        }
    }

    /** The answer the list is filtered by, on every card, under its question - as in the person's editor. */
    answerLineHtml(person) {
        const filtered = parseAnswerFilter(this.competition, this.answerFilter);

        if (filtered === null) {
            return '';
        }

        const say = (key, params) => this.say(key, params);

        return `<span class="sheet-pcard-question">${escapeHtml(questionLabel(filtered.question, say))}</span>
                <span class="sheet-pcard-answer">${answerHtml(answerNow(this.model, person, filtered.question), say)}</span>`;
    }

    renderList() {
        const shown = this.ids.slice(0, this.limit);
        this.cards = new Map();
        this.list.innerHTML = shown.map((id) => {
            const html = this.cardHtml(id);
            this.cards.set(id, html);

            return `<li data-card="${escapeHtml(id)}">${html}</li>`;
        }).join('');

        const rest = this.ids.length - shown.length;
        this.more.hidden = rest <= 0;
        this.more.textContent = rest > 0 ? this.sayCount('list_more', Math.min(CHUNK, rest)) : '';
        this.countElement.textContent = rest > 0 ? this.say('list_count_partial', { shown: shown.length, count: this.ids.length }) : this.sayCount('shown_count', this.ids.length);

        if (this.ids.length === 0) {
            this.list.innerHTML = `<li class="sheet-plist-empty">${escapeHtml(this.say(this.query ? 'list_empty_search' : 'list_empty'))}</li>`;
        }
    }

    renderCard(id) {
        if (!this.cards.has(id)) {
            return;
        }

        const html = this.cardHtml(id);

        if (this.cards.get(id) === html) {
            return;
        }

        const item = this.list.querySelector(`[data-card="${CSS.escape(id)}"]`);

        if (item === null) {
            return;
        }

        const focused = item.contains(document.activeElement);
        item.innerHTML = html;
        this.cards.set(id, html);

        if (focused) {
            item.querySelector('[data-open]')?.focus();
        }
    }

    /** A person's rounds on their card: up to three in words, more as their number - the card opens all of them. */
    roundsText(rounds) {
        if (rounds.length === 0) {
            return this.say('no_round_yet');
        }

        return rounds.length > 3 ? this.sayCount('card_rounds', rounds.length) : rounds.join(' · ');
    }

    /** A person's card: name and flag, the rounds in words, the problems in words. */
    cardHtml(id) {
        const person = this.model.person(id);

        if (person === null) {
            return '';
        }

        const summary = [];
        const problems = [];

        for (const round of this.model.rounds()) {
            const place = parsePlace(this.model.placeValue(id, round.id));

            if (place.kind === 'out') {
                continue;
            }

            if (round.category === 'solo') {
                summary.push(round.name);
            } else if (place.kind === 'in') {
                summary.push(round.name);
                problems.push(this.say(round.category === 'duo' ? 'card_no_pair' : 'card_no_team', { round: round.name }));
            } else {
                const team = this.model.team(place.teamId);
                summary.push(this.say('card_round_team', { round: round.name, team: team?.name ?? namelessTeam(this.model, place.teamId, (key, params) => this.t(key, params)) }));
            }
        }

        // Of the selected round where people choose their rounds
        if (registrationStatus(registrationOf(person, this.roundFilter)) === 'waitlisted') {
            problems.push(this.t('people_badge_waitlisted'));
        }

        if (person.removedAt === null) {
            const same = this.model.peopleNamed(person.name).filter((other) => other.id !== id);

            if (same.length > 0) {
                problems.push(this.say('same_name_as', { name: same.map((other) => other.name).join(', ') }));
            }
        }

        const flag = person.country ? ` <span class="fi fi-${escapeHtml(person.country)} shadow-custom" role="img" aria-label="${escapeHtml(this.context.countries[person.country] ?? person.country.toUpperCase())}"></span>` : '';
        const removed = person.removedAt !== null ? ` <span class="sheet-badge sheet-badge-removed">${escapeHtml(this.say('badge_removed'))}</span>` : '';
        const hidden = isNameHidden(person) ? ` ${hiddenBadgeHtml((key) => this.say(key))}` : '';
        const joined = person.source === 'self_joined' ? ` <span class="sheet-fact-joined">${escapeHtml(isGuest(person) ? this.say('badge_guest') : this.t('people_badge_joined'))}</span>` : '';
        // Pending link requests (participant-linking.md §7.1) - decided in the person editor the card opens
        const requests = person.removedAt === null && typeof this.model.pendingRequests === 'function' ? this.model.pendingRequests(id) : [];
        const asks = requests.length === 1
            ? ` <span class="sheet-request-chip">${escapeHtml(this.t(requests[0].kind === 'dispute' ? 'link_request_dispute' : 'link_request_asks', { player: requestedBy(requests[0]) }))}</span>`
            : (requests.length > 1 ? ` <span class="sheet-request-chip">${escapeHtml(this.sayCount('link_requests_count', requests.length))}</span>` : '');
        // Who they may be (participant-linking.md §7.2) - linked in the editor the card opens
        const suggestion = person.removedAt === null && (person.player ?? null) === null ? this.suggestionText(id) : null;
        const marks = this.model.marks.withPrefix(`person:${id}:`).concat(this.model.marks.withPrefix(`place:${id}:`));
        const attention = marks.find((mark) => mark.state === 'conflict' || mark.state === 'refused');
        const saving = marks.some((mark) => mark.state === 'saving' || mark.state === 'waiting');

        return `<button type="button" class="sheet-pcard${person.removedAt !== null ? ' is-removed' : ''}" data-open="${escapeHtml(id)}">
                <span class="sheet-pcard-name">${person.removedAt !== null ? `<s>${escapeHtml(person.name)}</s>` : escapeHtml(person.name)}${flag}${removed}${hidden}${joined}${asks}</span>
                <span class="sheet-pcard-summary">${escapeHtml(this.roundsText(summary))}</span>
                ${this.answerLineHtml(person)}
                ${suggestion !== null ? `<span class="sheet-pcard-suggestion" data-pcard-suggestion><i class="bi bi-person-check" aria-hidden="true"></i> ${escapeHtml(suggestion)}</span>` : ''}
                ${problems.length > 0 ? `<span class="sheet-pcard-problems"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> ${escapeHtml(problems.join(' · '))}</span>` : ''}
                ${attention ? `<span class="sheet-pcard-problems sheet-pcard-refused"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> ${escapeHtml(this.context.markerFor(attention.key)?.text ?? '')}</span>` : ''}
                ${saving ? `<span class="visually-hidden">${escapeHtml(this.t('marker_saving'))}</span>` : ''}
                <i class="bi bi-chevron-right sheet-pcard-go" aria-hidden="true"></i>
            </button>`;
    }

    // ---------------------------------------------------------------- link suggestions (participant-linking.md §7.2)

    /**
     * The suggestions from their endpoint (the same read as the desktop grid's): the filter's people and the cards'
     * lines follow; `open` = the dialog too. A failed read is said only when the organiser asked (`open`).
     */
    async readSuggestions({ open = false } = {}) {
        const url = this.context.urls?.linkSuggestions;

        if (!url) {
            return null;
        }

        const result = await loadSuggestions(this.model, { url });

        if (this.destroyed) {
            return null;
        }

        if (!result.ok) {
            if (open) {
                notify(this.context, this.say('sug_failed'), { kind: 'error' });
            }

            return null;
        }

        this.ids = this.visibleIds();
        this.renderList();
        this.renderControls();

        if (open) {
            this.openSuggestions(result.entries);
        }

        return result.entries;
    }

    openSuggestions(entries) {
        openSuggestionsDialog(this.context.root, {
            entries,
            labels: suggestionLabels(this.context),
            onSubmit: (selection) => this.acceptSuggestions(entries, selection),
        });
    }

    /** [Link N people]: one group per person, one undo step - the refused ones are said (the first one's reason). */
    acceptSuggestions(entries, selection) {
        const action = suggestionAction(this.model, currentSuggestions(entries, this.model), selection, { countries: this.context.countryCodes });
        const outcome = this.context.act(action, { quiet: true });

        if (outcome.performed) {
            this.context.announce(this.sayCount('sug_done', action.groups.length));
            rememberSuggested(this.model, currentSuggestions(entries, this.model));
            this.ids = this.visibleIds();
            this.renderList();
            this.renderControls();
        } else if (action.errors.length === 0) {
            notify(this.context, this.say('bulk_nothing'), { kind: 'warning' });
        }

        if (action.errors.length > 0) {
            const first = this.model.person(action.errors[0].change.participant ?? action.errors[0].change.id)?.name ?? '';
            notify(this.context, action.errors.length === 1
                ? reasonFor(this.context, action.errors[0])
                : this.sayCount('bulk_refused', action.errors.length, { name: first, reason: reasonFor(this.context, action.errors[0]) }));
        }
    }

    /** "May be Jo D. #JO01" / "3 profiles may fit" on the card of a person with a suggestion. */
    suggestionText(id) {
        const entry = suggestionFor(this.model, id);

        if (entry === null) {
            return null;
        }

        if (entry.candidates.length > 1) {
            return this.sayCount('sug_card_several', entry.candidates.length);
        }

        const player = entry.candidates[0].player ?? {};
        const code = player.code ? `#${String(player.code).toUpperCase()}` : '';
        const who = player.visible === true ? [player.name, code].filter(Boolean).join(' ') : this.t('people_profile_hidden');

        return this.say('sug_card', { player: who });
    }

    // ---------------------------------------------------------------- adding, opening

    add() {
        const input = this.context.root.querySelector('[data-plist-new]');
        const name = input.value.trim();

        if (name === '') {
            input.focus();

            return;
        }

        const action = addPerson(this.model, { name }, { countries: this.context.countryCodes });
        this.held.add(action.personId);
        const outcome = this.context.act(action, { quiet: true });

        if (!outcome.performed) {
            this.held.delete(action.personId);
            notify(this.context, reasonFor(this.context, action.errors[0]), { anchor: input });

            return;
        }

        input.value = '';
        input.focus();

        // The new card is shown even when the list is longer than what is rendered
        const index = this.ids.indexOf(action.personId);

        if (index >= this.limit) {
            this.limit = index + 1;
            this.renderList();
        }

        const same = this.model.peopleNamed(name).filter((other) => other.id !== action.personId);
        const text = same.length > 0 ? `${this.t('people_added', { name })} ${this.t('people_same_name', { name: same[0].name })}` : this.t('people_added', { name });
        this.addedElement.innerHTML = `<span>${escapeHtml(text)}</span> <button type="button" class="link-button" data-open="${escapeHtml(action.personId)}">${escapeHtml(this.say('add_open', { name }))}</button>`;
        this.addedElement.hidden = false;
        this.context.announce(text);
    }

    openEditor(personId, field = null) {
        this.openId = personId;
        this.held.add(personId);
        this.context.openPersonEditor(personId, {
            field,
            list: () => this.visibleIds(),
            onShow: (id) => {
                this.openId = id;

                if (id !== null) {
                    this.held.add(id);
                }
            },
            returnFocus: (id) => {
                // The card of the person shown last (previous/next moved on) - rendered if it was beyond the chunk
                const index = this.ids.indexOf(id);

                if (index >= this.limit) {
                    this.limit = Math.ceil((index + 1) / CHUNK) * CHUNK;
                    this.renderList();
                }

                const card = this.list.querySelector(`[data-open="${CSS.escape(id)}"]`);

                if (card) {
                    card.focus();
                    card.scrollIntoView({ block: 'nearest' });
                }
            },
        });
    }
}
