/**
 * "Copy people to other rounds" of a pair/team round tab (docs/features/competitions-management/
 * participants-spreadsheet.md "People to other rounds"): the partners typed into one night join the same pairs/teams of
 * the event's other rounds of the same category.
 *
 * Who goes where is decided on the server alone (RoundPeopleCopyPlanner, asked through the save queue - so after every
 * save before it); the page shows the plan, and what the organiser confirmed goes out as the sheet's ordinary `place`
 * changes: one undo step, conflicts and the save state like for any other change.
 *
 * - openCopyPeople(): the dialog - a tick per round with what it would get, who goes where and who is left out, why.
 * - PeopleOffer: the light path - after somebody was put into a pair/team by hand and that is saved, a message with one
 *   button offers the other rounds too. Never automatic, never takes the focus; everybody added since the last offer
 *   taken is in the next one, so partners can be typed in one go and copied with one click at the end.
 */

import { escapeHtml } from '../sheet_grid.js';
import { PreviewDialog } from '../preview_dialog.js';
import { buildAction } from '../sheet_changes.js';
import { OUT, IN, parsePlace, teamPlace } from '../sheet_model.js';

// The organiser may be typing the next partner already: asked once they pause
export const OFFER_AFTER_MS = 700;
export const OFFER_SHOWN_MS = 20000;
const OFFERED_FOR = new Set(['put_in_team', 'new_team']);

/** The event's other rounds of the category that have pairs/teams - without any there is nowhere to copy to. */
export function otherTeamRounds(model, roundId) {
    const category = model.round(roundId)?.category;

    return category === undefined || category === 'solo'
        ? []
        : model.rounds().filter((round) => round.id !== roundId && round.category === category && model.teamsOf(round.id).length > 0);
}

/** The plan's additions of the chosen rounds as one action (one undo step) - a group per pair/team. */
export function copyPeopleAction(model, rounds, options = {}) {
    const groups = [];

    for (const round of rounds) {
        const byTeam = new Map();

        for (const person of round.added) {
            const change = { op: 'place', participant: person.participantId, round: round.roundId, from: person.wasInRound ? IN : OUT, to: teamPlace(person.teamId) };
            byTeam.set(person.teamId, [...(byTeam.get(person.teamId) ?? []), change]);
        }

        groups.push(...byTeam.values());
    }

    return buildAction(model, groups, { label: { key: 'copy_people' }, ...options });
}

/** Sends the additions and says what was done, with Undo. Returns the refusal to show, or null. */
async function addPeople(context, rounds, texts) {
    const unknown = rounds.some((round) => round.added.some((person) => context.model.person(person.participantId) === null || context.model.team(person.teamId) === null));

    if (unknown) {
        // Somebody else added people or pairs this page has not heard of yet
        await context.queue.refetch();
    }

    const action = copyPeopleAction(context.model, rounds, { countries: context.countryCodes });
    const outcome = context.act(action, { quiet: true, origin: rounds[0].roundId });

    if (!outcome.performed) {
        return outcome.errors.length > 0 ? context.errorText(outcome.errors[0]) : texts.t('copy_people_failed');
    }

    context.notify?.(texts.t('copy_people_done', { rounds: rounds.map((round) => `${round.name} (${round.added.length})`).join(', ') }), {
        kind: 'info',
        duration: OFFER_SHOWN_MS,
        actions: [{
            label: texts.t('copy_people_undo'),
            run: () => {
                if (context.undo.peekUndo?.()?.groups === action.groups) {
                    context.undoLast();
                } else {
                    context.notify(texts.t('copy_people_undo_later'), { kind: 'info' });
                }
            },
        }],
    });

    return null;
}

/** The preview dialog with a tick per round; the confirm button says how many rounds and waits for one. */
export class CopyPeopleDialog extends PreviewDialog {
    render() {
        super.render();
        this.refreshConfirm();
    }

    onChange(event) {
        super.onChange(event);
        this.refreshConfirm();
    }

    chosen() {
        return (this.options.lines ?? []).filter((line) => line.tick && (this.ticks[line.id] ?? line.tick.checked === true));
    }

    refreshConfirm() {
        const confirm = this.dialog.querySelector('[data-preview-confirm]');
        const count = this.chosen().length;
        confirm.textContent = this.options.confirmText(count);
        confirm.disabled = this.options.loading || this.confirming === true || count === 0;
        // Nothing to choose from (still asking, or nobody to add anywhere): only the way out
        confirm.hidden = !(this.options.lines ?? []).some((line) => line.tick);
    }

    lineHtml(line) {
        const { round, roundTexts } = line;
        const id = `${this.id}-${line.id}`;
        const adds = round.added.length;
        // Whoever does not play there is no news - named in the details only
        const absent = round.skipped.filter((skip) => skip.reason === 'not_there');
        const left = round.skipped.filter((skip) => skip.reason !== 'not_there');
        const summary = [
            adds > 0 ? roundTexts.tc('copy_people_adds', adds) : roundTexts.t('copy_people_nobody'),
            left.length > 0 ? roundTexts.tc('copy_people_left_out', left.length) : null,
        ].filter(Boolean).join(' · ');
        const byTeam = new Map();
        round.added.forEach((person) => byTeam.set(person.teamId, { team: person.team, names: [...(byTeam.get(person.teamId)?.names ?? []), person.name] }));
        const details = [
            ...[...byTeam.values()].map(({ team, names }) => `<li><span>${escapeHtml(team)}</span> <strong>+ ${escapeHtml(names.join(', '))}</strong></li>`),
            ...left.map((skip) => `<li class="sheet-copy-left"><i class="bi bi-dash-circle" aria-hidden="true"></i> <span>${escapeHtml(skip.people.length > 0 && !['two_match', 'people_apart', 'same_name'].includes(skip.reason) ? `${skip.team}: ${skip.people.map((person) => person.name).join(', ')}` : skip.team)}</span> - ${escapeHtml(skip.message)}</li>`),
            ...(absent.length > 0 ? [`<li class="sheet-muted">${escapeHtml(roundTexts.t('copy_people_absent', { teams: absent.map((skip) => skip.team).join(' · ') }))}</li>`] : []),
        ];

        return `<li class="sheet-copy-round">
            <div class="form-check mb-0">
                <input type="checkbox" class="form-check-input" id="${escapeHtml(id)}" data-tick="${escapeHtml(line.id)}"${line.tick && (this.ticks[line.id] ?? line.tick.checked === true) ? ' checked' : ''}${line.tick ? '' : ' disabled'}>
                <label class="form-check-label" for="${escapeHtml(id)}"><strong>${escapeHtml(round.name)}</strong> <span class="sheet-copy-summary${adds > 0 ? '' : ' sheet-muted'}">${escapeHtml(summary)}</span></label>
            </div>
            ${details.length > 0 ? `<details class="sheet-copy-details"><summary>${escapeHtml(roundTexts.t('copy_people_show'))}</summary><ul class="list-unstyled">${details.join('')}</ul></details>` : ''}
            ${round.added.some((person) => person.teamHasResult) ? `<p class="sheet-copy-note small mb-0">${escapeHtml(roundTexts.t('copy_people_results'))}</p>` : ''}
        </li>`;
    }
}

/** The dialog of the toolbar's "Copy people to other rounds…". Resolves when it is closed. */
export async function openCopyPeople(context, roundId, { host = null } = {}) {
    const texts = context.texts.round;
    const round = context.model.round(roundId);
    const dialog = new CopyPeopleDialog({
        // Over the page, not inside the view: a live update may replace the view's markup
        host: host ?? context.root.closest('[data-controller]') ?? context.root,
        texts: context.texts.core,
        title: texts.t('copy_people_title'),
        intro: texts.t(round?.category === 'duo' ? 'copy_people_intro_pair' : 'copy_people_intro_team', { round: round?.name ?? '' }),
        loading: true,
        confirmText: (count) => (count > 0 ? texts.tc('copy_people_confirm', count) : texts.t('copy_people_confirm_none')),
        onConfirm: async (selection) => {
            const chosen = plan.filter((target) => selection.ticks[target.roundId] === true);
            const error = await addPeople(context, chosen, texts);

            return error === null ? undefined : { error };
        },
    });
    let plan = [];
    dialog.open();

    const answer = await context.queue.previewCopiedPeople({ roundId });

    if (answer.kind !== 'ok') {
        dialog.update({ loading: false, message: answer.data?.message ?? texts.t('copy_people_failed') });

        return dialog.result;
    }

    plan = answer.data.rounds;
    // The rounds somebody can be added to first, each group in the event's order
    const adding = plan.filter((target) => target.added.length > 0);
    const shown = [...adding, ...plan.filter((target) => target.added.length === 0)];
    dialog.update({
        loading: false,
        intro: adding.length > 0 ? dialog.options.intro : texts.t('copy_people_none'),
        lines: shown.map((target) => ({ id: target.roundId, round: target, roundTexts: texts, ...(target.added.length > 0 ? { tick: { checked: true } } : {}) })),
    });

    return dialog.result;
}

export class PeopleOffer {
    constructor(context, roundId) {
        this.context = context;
        this.roundId = roundId;
        this.texts = context.texts.round;
        // Group id → the people it puts into a pair/team of the round, until the server answered
        this.waiting = new Map();
        // Saved, not offered to anywhere yet (or the offer was left unanswered)
        this.people = new Set();
        this.toast = null;
        this.timer = null;
        this.delay = OFFER_AFTER_MS;
        this.destroyed = false;
    }

    /** An action of the view was performed: whoever it put into a pair/team by hand is offered once it is saved. */
    watch(action) {
        if (!OFFERED_FOR.has(action.label?.key)) {
            return;
        }

        for (const group of action.groups) {
            const people = group.changes
                .filter((change) => change.op === 'place' && change.round === this.roundId && parsePlace(change.to).kind === 'team')
                .map((change) => change.participant)
                .filter((personId) => this.missingSomewhere(personId));

            if (people.length > 0) {
                this.waiting.set(group.id, people);
            }
        }
    }

    /** Worth asking the server: another round has pairs/teams and the person is in none of them. */
    missingSomewhere(personId) {
        const { model } = this.context;

        return otherTeamRounds(model, this.roundId).some((round) => parsePlace(model.placeValue(personId, round.id)).kind !== 'team');
    }

    onOutcome(event) {
        const people = this.waiting.get(event.group.id);

        if (people === undefined) {
            return;
        }

        this.waiting.delete(event.group.id);

        if (event.outcome.status === 'applied') {
            people.forEach((personId) => this.people.add(personId));
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.offer(), this.delay);
        }
    }

    async offer() {
        const rounds = await this.plan();

        if (this.destroyed || rounds === null || rounds.length === 0) {
            return;
        }

        const names = new Map(rounds.flatMap((round) => round.added.map((person) => [person.participantId, person.name])));
        const kind = this.context.model.round(this.roundId)?.category === 'duo' ? 'pair' : 'team';
        this.toast?.dismiss();
        this.toast = this.context.notify?.(names.size === 1
            ? this.texts.tc(`copy_people_offer_one_${kind}`, rounds.length, { name: [...names.values()][0] })
            : this.texts.tc(`copy_people_offer_many_${kind}`, names.size), {
            kind: 'info',
            duration: OFFER_SHOWN_MS,
            actions: [{ label: this.texts.t('copy_people_offer_add'), run: () => this.take() }],
        }) ?? null;
    }

    /** Taken: planned once more - the round may have changed while the offer was shown. */
    async take() {
        const rounds = await this.plan();

        if (rounds?.length === 0) {
            this.context.notify?.(this.texts.t('copy_people_none'), { kind: 'info' });

            return;
        }

        const error = rounds === null ? this.texts.t('copy_people_failed') : await addPeople(this.context, rounds, this.texts);

        if (error === null) {
            this.people.clear();
        } else {
            this.context.notify?.(error, { kind: 'error' });
        }
    }

    /** The rounds that would get somebody, null when the server could not be asked. */
    async plan() {
        const answer = await this.context.queue.previewCopiedPeople({ roundId: this.roundId, participantIds: [...this.people] });

        return answer.kind === 'ok' ? answer.data.rounds.filter((round) => round.added.length > 0) : null;
    }

    destroy() {
        this.destroyed = true;
        clearTimeout(this.timer);
        this.toast?.dismiss();
    }
}
