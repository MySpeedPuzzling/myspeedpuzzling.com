/**
 * "Put 4 pairs together" (docs/features/competitions-management/registration.md "Own questions"): the button at the people without a pair
 * or team, and the window that lists everything it is about to do. The planner is put_together.js, the window the sheet's own preview with
 * its dry run (matchPreview), what is confirmed the sheet's own changes with their undo.
 */

import { escapeHtml } from '../sheet_grid.js';
import { isEmpty } from '../sheet_changes.js';
import { OUT } from '../sheet_model.js';
import { iconHtml } from '../sheet_icon.js';
import { snapshotModel } from '../round_paste.js';
import { matchPreview, roundRefusalText, teamLabelText, teamShortLabel } from './round_common.js';
import { asksAboutTeams } from '../registration_answers.js';
import { buildTogether, CHECK, planTogether, READY, togetherCounts, WAITS, wantedBy } from './put_together.js';

const kindOf = (model, roundId) => (model.round(roundId)?.category === 'duo' ? 'pair' : 'team');

/** Somebody can be ticked: not only people who wait, or more than there are places */
const canPutTogether = (plan) => plan.lines.some((line) => line.kind !== WAITS && !line.byHand);

/**
 * The button and what it does, nothing where there is nothing to put together. Only people to check = "Check 2 pairs".
 *
 * @param {{button: string, toRead?: string}} look `button` = its classes: coral on a computer, on a phone "New pair" is coral already;
 *     `toRead` = the same where nothing can be put together, only read
 */
export function togetherHtml(model, roundId, texts, { button, toRead = button }) {
    const plan = planTogether(model, roundId);
    const { ready, check } = togetherCounts(plan);

    if (ready + check === 0) {
        return '';
    }

    const kind = kindOf(model, roundId);
    const words = ready > 0 ? texts.tc(`together_put_${kind}`, ready) : texts.tc(`together_check_${kind}`, check);
    const about = [texts.t('together_hint'), ready > 0 && check > 0 ? texts.tc('together_more', check) : ''].filter(Boolean).join(' ');

    return `<button type="button" class="${canPutTogether(plan) ? button : toRead}" data-key="together" data-action="together" data-together aria-haspopup="dialog"><i class="bi bi-people" aria-hidden="true"></i> ${escapeHtml(words)}</button>
        <p class="sheet-together-hint small">${escapeHtml(about)}</p>`;
}

/** "Kim and Alex" as the language says it */
function listed(words, locale) {
    return typeof Intl.ListFormat === 'function' ? new Intl.ListFormat(locale, { type: 'conjunction' }).format(words) : words.join(', ');
}

/** The window's lines: `{id, kind, title, text, tick}` - plain words. Pure, pinned by tests/participants-sheet-round/put-together.mjs. */
export function togetherLines(model, plan, texts, locale) {
    const { roundId } = plan;
    const kind = kindOf(model, roundId);
    const size = model.expectedSize(roundId);
    const nameOf = (id) => model.person(id)?.name ?? '';
    const names = (ids) => listed(ids.map(nameOf), locale);
    const said = (id) => {
        const people = (wantedBy(model, model.person(id), roundId)?.people ?? []).map((named) => named.name);

        return people.length > 0 ? texts.t('together_named', { name: nameOf(id), named: listed(people, locale) }) : texts.t('together_named_nobody', { name: nameOf(id) });
    };
    // "Kim's team" has its first member in it already
    const joined = (teamId) => (model.team(teamId)?.name === null && kind === 'team' && asksAboutTeams(model, roundId)
        ? teamLabelText(model, teamId, texts, { members: false })
        : teamShortLabel(model, teamId, texts));
    const why = (line) => {
        const params = { name: line.other ? nameOf(line.other) : (line.named ?? ''), count: line.people.length, size, team: line.teamId ? joined(line.teamId) : '' };

        switch (line.reason) {
            case 'with_others': {
                const theirs = plan.lines.find((one) => one.kind !== WAITS && !one.byHand && one.people.includes(line.other));

                return texts.t('together_with_others', { ...params, others: names((theirs?.people ?? []).filter((id) => id !== line.other)) });
            }
            case 'too_many':
                return texts.t(`together_too_many_${kind}`, params);
            default:
                return texts.t(`together_${line.reason}`, params);
        }
    };

    return plan.lines.map((line) => {
        if (line.kind === WAITS || line.byHand) {
            return {
                id: line.id,
                kind: line.kind,
                title: line.people.length > 0 ? names(line.people) : texts.t('together_named', { name: nameOf(line.by), named: line.named ?? nameOf(line.other) }).replace(/[.。]$/u, ''),
                text: why(line),
            };
        }

        const sentences = [];
        const count = line.people.length + (line.teamId === null ? 0 : model.membersOf(line.teamId).length);
        // Not full is no mistake: the others come later, or the organisers fill it up
        const soFar = kind === 'team' && size !== null && count < size;

        if (line.teamId !== null) {
            sentences.push(...new Set([line.by, line.other].filter(Boolean).map(said)));
        } else if (line.names.length > 0) {
            sentences.push(...(line.oneSided ? line.people.map(said) : []), texts.t(`together_names_differ_${kind}`, { names: listed(line.names, locale) }));
        } else if (line.oneSided) {
            sentences.push(...line.people.map(said));
        } else {
            sentences.push(...(line.sameName
                ? [texts.t('together_people', { names: names(line.people) }), texts.t('together_same_name')]
                : [line.name === null ? texts.t('together_no_name') : (soFar ? texts.t('together_people', { names: names(line.people) }) : names(line.people))]));
        }

        if (soFar) {
            sentences.push(texts.t('together_so_far', { count, expected: size }));
        }

        return {
            id: line.id,
            kind: line.kind,
            title: line.teamId !== null
                ? texts.t('together_joins', { name: names(line.people), team: joined(line.teamId) })
                : (line.name ?? names(line.people)),
            // Japanese has no space between sentences
            text: sentences.join(' ').replaceAll('。 ', '。'),
            tick: line.kind === READY,
        };
    });
}

/** A part's heading: the usual one, or one that is true of every line in it */
function partTitle(kind, lines, texts) {
    if (kind === READY) {
        return texts.t(lines.some((line) => line.sameName) ? 'together_part_agreed' : 'together_part_each_other');
    }

    return texts.t(kind === WAITS ? 'together_part_waits' : (lines.some((line) => line.byHand || line.reason === 'names_differ') ? 'together_part_check' : 'together_part_one_sided'));
}

/** The three parts with a big mark per line (docs/design-system/forms.md "Choices") */
function partsHtml(plan, lines, notes, ticks, texts) {
    return [READY, CHECK, WAITS].map((kind) => {
        const shown = lines.filter((line) => line.kind === kind);

        if (shown.length === 0) {
            return '';
        }

        const rows = shown.map((line, index) => {
            const id = `sheet-together-${kind}-${index}`;
            const note = notes.get(line.id)?.note ?? '';
            const facts = `<span class="sheet-together-text" id="${id}-text">${escapeHtml(line.text)}${note === '' ? '' : `<span class="sheet-together-note">${escapeHtml(note)}</span>`}</span>`;

            return line.tick === undefined
                ? `<li class="sheet-together-waits">${iconHtml(kind === WAITS ? 'wait' : 'info', 'sheet-together-icon')}<span class="field-choice-words">${escapeHtml(line.title)}${facts}</span></li>`
                : `<li class="field-choice"><input type="checkbox" class="form-check-input" id="${id}" data-tick="${escapeHtml(line.id)}" aria-describedby="${id}-text"${ticks[line.id] ?? line.tick ? ' checked' : ''}>
                    <div class="field-choice-words"><label class="form-check-label" for="${id}">${escapeHtml(line.title)}</label>${facts}</div></li>`;
        }).join('');

        return `<section class="sheet-together-part"><h3 class="h6">${escapeHtml(partTitle(kind, plan.lines.filter((line) => line.kind === kind), texts))} <span class="sheet-head-count">${shown.length}</span></h3>
            <ul class="list-unstyled">${rows}</ul></section>`;
    }).join('');
}

/**
 * The window, and what was confirmed in it.
 *
 * @param {{context: object, roundId: string, run: function(object, string): boolean, returnFocus: function(): void}} view
 */
export async function openTogether({ context, roundId, run, returnFocus }) {
    const model = context.model;
    const texts = context.texts.round;
    // What the organiser reads is what is done: a change that comes in meanwhile is the dry run's and the save's to refuse
    const snapshot = snapshotModel(model);
    const plan = planTogether(snapshot, roundId);
    const kind = kindOf(snapshot, roundId);
    const lines = togetherLines(snapshot, plan, texts, context.locale);
    const comeIn = plan.lines.some((line) => line.kind !== WAITS && !line.byHand && line.people.some((id) => snapshot.placeValue(id, roundId) === OUT));

    if (lines.length === 0) {
        return;
    }

    const refusal = (error) => (['together_twice', 'together_full'].includes(error?.reason)
        ? texts.t(error.reason === 'together_full' ? 'together_full_now' : 'together_twice', { name: error.person ? snapshot.person(error.person)?.name ?? '' : '' })
        : roundRefusalText(context, snapshot, texts, error));
    const action = await matchPreview(context, {
        title: texts.t(`together_title_${kind}`),
        // Nothing happens in a window to read, so nothing is said about it
        intro: canPutTogether(plan) ? [texts.t(`together_intro_${kind}`), comeIn ? texts.t('together_come_in') : ''].filter(Boolean).join(' ') : '',
        build: (selection, skip) => buildTogether(snapshot, plan, selection.ticks, { skip, countries: context.countryCodes }),
        describe: (selection, notes) => ({
            lines: lines.map((line) => (line.tick === undefined ? { id: line.id } : { id: line.id, tick: { checked: line.tick } })),
            linesHtml: (ticks) => partsHtml(plan, lines, notes, ticks, texts),
            counts: [],
        }),
        undecided: () => [],
        needsOne: true,
        // Only people the organiser puts together by hand: no button that could do nothing
        onlyToRead: !canPutTogether(plan),
        // Said by the line itself
        withoutWarnings: ['team_size_off'],
        confirmLabel: (count) => (count > 0 ? texts.tc(`together_put_${kind}`, count) : texts.t(`together_title_${kind}`)),
        refusalText: refusal,
        returnFocus,
        texts: {
            checking: texts.t('paste_checking'),
            unchecked: texts.t('together_unchecked'),
            notPossible: texts.t('paste_not_possible'),
            choose: () => '',
        },
    });

    if (action !== null && !isEmpty(action)) {
        run(action, texts.tc(`together_done_${kind}`, action.groups.length));
        returnFocus();
    }
}
