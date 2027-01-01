/**
 * Pairs and teams registered as a whole in the participants sheet (docs/features/competitions-management/registration.md "One
 * person registers the whole pair or team"): who looks after one, how many of its places are free, that it is paid - all from
 * the people's registrations already loaded (`registration.rounds[].team`) - and what the organiser is asked before a change
 * ends one, leaves it without whoever looks after it, or gives a place to somebody who waits with one.
 *
 * Only for a round with `wholeTeams`; every other round answers null here and nothing of it is shown. Pure - pinned by
 * tests/participants-sheet-whole-teams-harness.mjs.
 */

const OUT = 'out';
const ASKED_AT_ONCE_MAX = 5;

const teamOfPlace = (value) => (typeof value === 'string' && value.startsWith('team:') ? value.slice(5) : null);

/** What the person's registration says about the round, or null */
function ofRound(person, roundId) {
    return person?.registration?.rounds?.find((round) => round.round === roundId) ?? null;
}

export const isWholeTeamRound = (round) => round?.wholeTeams === true;

/**
 * A pair or team with places: `{captainId, places, free, paid}` - or null: another round, or nobody in it is known to the
 * server yet. `captainId` is null when the organisers look after it; `known: false` when whoever did is not in it any more on
 * this page and the server has not answered who does now.
 */
export function wholeTeam(model, teamId) {
    const team = model.team(teamId);

    if (team === null || !isWholeTeamRound(model.round(team.roundId))) {
        return null;
    }

    const members = model.membersOf(teamId);
    const entries = members.map((person) => ofRound(person, team.roundId)).filter((entry) => entry?.team?.id === teamId);

    if (entries.length === 0) {
        return null;
    }

    const { captain, places } = entries[0].team;

    return {
        captainId: captain,
        known: captain === null || members.some((person) => person.id === captain),
        places,
        free: Math.max(0, places - members.length),
        paid: entries.some((entry) => entry.status === 'paid'),
    };
}

/** The pair or team somebody waits with: `{places, people, name}`, or null */
export function waitsWith(person, roundId) {
    const entry = ofRound(person, roundId);

    return entry?.status === 'waitlisted' && entry.team ? entry.team : null;
}

/** Free places of the pairs and teams of a round, or of the whole event: they take the event's spots too */
export function freePlaces(model, roundId = null) {
    return model.rounds()
        .filter((round) => isWholeTeamRound(round) && (roundId === null || round.id === roundId))
        .flatMap((round) => model.teamsOf(round.id))
        .reduce((sum, team) => sum + (wholeTeam(model, team.id)?.free ?? 0), 0);
}

/**
 * How full such a round is: every pair and team takes one place, somebody without one too - and one is paid or waits once.
 *
 * @param {object} counts registrationCounts() of the round's people
 */
export function inTeams(model, round, counts) {
    const teams = model.teamsOf(round.id).filter((team) => model.membersOf(team.id).length > 0);
    const alone = model.trayOf(round.id);
    const taken = teams.length + alone.length;
    const paid = teams.filter((team) => wholeTeam(model, team.id)?.paid === true).length + alone.filter((person) => ofRound(person, round.id)?.status === 'paid').length;

    const free = counts.capacity === null ? null : Math.max(0, counts.capacity - taken);

    return { ...counts, taken, paid, free, over: counts.capacity !== null && taken > counts.capacity };
}

/**
 * Who looks after it when whoever does leaves: of the people who stay the first with an account, unless they wait with one of
 * their own - the server's rule (TeamRegistrations::findCaptain()). Null = the organisers.
 */
function nextCaptain(model, roundId, staying) {
    const placeId = (person) => model.place(person.id, roundId)?.id ?? '~';

    return [...staying].sort((one, other) => (placeId(one) < placeId(other) ? -1 : 1))
        .find((person) => (person.player ?? null) !== null && ofRound(person, roundId)?.teamWaiting !== true) ?? null;
}

/**
 * Everything of an action the organiser is asked about first, in its order.
 *
 * @param {object[]} changes of all its groups
 * @returns {Array<{kind: 'waits'|'last'|'rests'|'captain'|'dissolved', person: object|null, teamId: string|null, roundId: string}>}
 */
export function wholeTeamsTouched(model, changes) {
    if (!model.rounds().some(isWholeTeamRound)) {
        return [];
    }

    const touched = [];
    const leaving = new Map();
    const leaves = (teamId, person, removed) => {
        if (wholeTeam(model, teamId) !== null) {
            leaving.set(teamId, [...(leaving.get(teamId) ?? []), { person, removed }]);
        }
    };

    for (const change of changes) {
        if (change.op === 'place') {
            const person = model.person(change.participant);
            const round = model.round(change.round);

            if (person === null || !isWholeTeamRound(round)) {
                continue;
            }

            if (change.from === OUT && change.to !== OUT && waitsWith(person, round.id) !== null) {
                touched.push({ kind: 'waits', person, teamId: null, roundId: round.id });
            } else if (teamOfPlace(change.from) !== null && change.to !== change.from) {
                leaves(teamOfPlace(change.from), person, false);
            }
        } else if (change.op === 'remove') {
            const person = model.person(change.participant);

            for (const place of person === null ? [] : model.placesOf(person.id).values()) {
                if (place.teamId !== null) {
                    leaves(place.teamId, person, true);
                }
            }
        }
    }

    const deleted = new Set(changes.filter((change) => change.op === 'deleteTeam').map((change) => change.team));

    for (const teamId of new Set([...leaving.keys(), ...deleted])) {
        const team = wholeTeam(model, teamId);

        if (team === null) {
            continue;
        }

        const gone = leaving.get(teamId) ?? [];
        const staying = model.membersOf(teamId).filter((person) => !gone.some((left) => left.person.id === person.id));
        const { roundId } = model.team(teamId);

        if (staying.length === 0 || deleted.has(teamId)) {
            // Nobody has paid: it just ends, as every other one
            if (team.paid) {
                const payer = (team.known ? model.person(team.captainId ?? '') : null) ?? staying[0] ?? gone[0]?.person ?? null;
                // Removed from the event's list: the team only rests, and is back with its payment when they are (TeamRegistrations::removed())
                const rests = !deleted.has(teamId) && gone.every((left) => left.removed);
                touched.push({ kind: rests ? 'rests' : (staying.length === 0 ? 'last' : 'dissolved'), person: gone[gone.length - 1]?.person ?? null, teamId, roundId, payer, removed: rests, people: gone.length });
            }
        } else if (team.captainId !== null && gone.some((left) => left.person.id === team.captainId)) {
            touched.push({ kind: 'captain', removed: gone.some((left) => left.removed && left.person.id === team.captainId), person: model.person(team.captainId), teamId, roundId, next: nextCaptain(model, roundId, staying), places: team.places, paid: team.paid, people: 1 });
        }
    }

    return touched;
}

/** Another round where people pay one by one: what somebody paid for the team can pay for it */
const paysForAnotherRound = (model, roundId) => model.rounds().some((round) => round.id !== roundId && !isWholeTeamRound(round));

function paymentWords(model, touched, t) {
    return [
        t(`whole_paid_${model.round(touched.roundId).category}`),
        touched.payer === null ? null : t(paysForAnotherRound(model, touched.roundId) ? 'whole_payment_another_round' : 'whole_payment_stays', { name: touched.payer.name }),
    ];
}

function sentences(model, touched, t, label) {
    const words = { name: touched.person?.name ?? '', team: label(touched.teamId), next: touched.next?.name ?? '', places: touched.places ?? 0 };
    const kind = model.round(touched.roundId).category;
    // One without a name is called by its people, and "Kim is the last one in Kim" says nothing
    const named = (model.team(touched.teamId)?.name ?? '') !== '';
    const last = touched.people > 1 ? `whole_all_go_${kind}` : `whole_last_${kind}${named ? '' : '_unnamed'}`;

    switch (touched.kind) {
        case 'last':
            return [t(last, words), ...paymentWords(model, touched, t)];
        case 'rests':
            return [t(last, words), t(`whole_paid_${kind}`), t(`whole_rests_${kind}`, words)];
        case 'dissolved':
            return paymentWords(model, touched, t);
        case 'captain':
            return [t(named ? 'whole_captain' : `whole_captain_${kind}_unnamed`, words), t(touched.next === null ? 'whole_next_organisers' : 'whole_next', words), t(`whole_keeps${touched.paid ? '_paid' : ''}_${kind}`, words)];
        default:
            return [];
    }
}

// A name on a button stays on one line, unless it is as long as the button
const together = (name) => (name.length > 20 ? name : name.replaceAll(' ', '\u00a0'));

/**
 * The question about the one thing an action touches, or about several at once - null when there is nothing to ask.
 *
 * @param {{t: function(string, object=): string, label: function(string): string}} words
 * @returns {null|{title: string, text: string[], answers: Array<{answer: string, words: string, look: string, note?: string}>, touched: object[]}}
 */
export function wholeTeamQuestion(model, touched, { t, label }) {
    if (touched.length === 0) {
        return null;
    }

    const first = touched[0];
    const round = model.round(first.roundId);
    const kind = round.category;

    if (touched.length === 1 && first.kind === 'waits') {
        const { people, places } = waitsWith(first.person, round.id);
        const name = first.person.name;
        const taken = inTeams(model, round, { capacity: round.registrationCapacity ?? null }).taken;
        const capacity = round.registrationCapacity ?? null;
        const position = ofRound(first.person, round.id).waitlistPosition;
        const others = people.join(', ');

        return {
            title: t(`whole_waits_title_${kind}`, { name }),
            text: [
                `${t(others === '' ? `whole_waits_alone_${kind}` : `whole_waits_${kind}`, { name, others })} ${t('whole_waits_number', { position })}`,
                capacity !== null && taken >= capacity ? t(`whole_waits_full_${kind}`, { taken: taken + 1, capacity }) : null,
            ].filter(Boolean),
            answers: [
                { answer: 'team', words: t(`whole_waits_give_${kind}`, { places }), look: 'btn-primary' },
                { answer: 'person', words: t('whole_waits_only', { name: together(name) }), look: 'btn-outline-secondary', note: t(others === '' ? `whole_waits_only_alone_${kind}` : `whole_waits_only_text_${kind}`, { name, others }) },
            ],
            touched,
        };
    }

    if (touched.length === 1) {
        const title = first.kind === 'dissolved' || first.people > 1
            ? t('whole_end_title', { team: label(first.teamId) })
            : t(first.removed ? 'whole_remove_title' : 'whole_take_out_title', { name: first.person.name, round: round.name });

        return {
            title,
            text: [sentences(model, first, t, label).filter(Boolean).join(' ')],
            answers: [{ answer: 'yes', words: first.kind === 'dissolved' || first.people > 1 ? t('whole_end_yes') : t(first.removed ? 'whole_remove_yes' : 'whole_take_out_yes', { name: together(first.person.name) }), look: 'btn-delete' }],
            touched,
        };
    }

    const lines = touched.slice(0, ASKED_AT_ONCE_MAX).map((one) => (one.kind === 'waits'
        ? t(`whole_waits_stops_${model.round(one.roundId).category}`, { name: one.person.name })
        : `${label(one.teamId)}: ${sentences(model, one, t, label).filter(Boolean).join(' ')}`));

    return {
        title: t('whole_many_title', { count: touched.length }),
        text: [...lines, touched.length > ASKED_AT_ONCE_MAX ? t('whole_many_more', { count: touched.length - ASKED_AT_ONCE_MAX }) : null].filter(Boolean),
        answers: [{ answer: 'yes', words: t('whole_many_yes'), look: 'btn-primary' }],
        touched,
    };
}
