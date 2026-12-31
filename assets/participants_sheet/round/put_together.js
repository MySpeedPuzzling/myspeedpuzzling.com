/**
 * "Put together" (docs/features/competitions-management/registration.md "Own questions"): the pairs and teams people wished for in their
 * registration, for the organiser to look at and confirm. Only ever adds: whoever is in a pair or team of the round stays where they are.
 *
 * Three kinds of lines, the window's three parts (put_together_window.js):
 * - `ready`: everybody in it agreed - they named each other, or gave the same name for the pair or team. Ticked.
 * - `check`: only one side said it. Not ticked. More people than places are there too, without a box to tick (`byHand`): the organiser chooses.
 * - `waits`: nothing can be done yet, and why.
 *
 * Pure - pinned by tests/participants-sheet-round/put-together.mjs.
 */

import { foldSearchText } from '../../search_fold.js';
import { cleanName, cleanTeamName, IN, nameKey, OUT, parsePlace, teamPlace } from '../sheet_model.js';
import { buildAction } from '../sheet_changes.js';
import { asksAboutTeams } from '../registration_answers.js';
import { newClientId } from '../../official_results_api.js';

export const READY = 'ready';
export const CHECK = 'check';
export const WAITS = 'waits';

/** `{name?, people}` as somebody answered about the pairs or teams of this round, or null: not asked, not answered, not known yet */
export function wantedBy(model, person, roundId) {
    for (const question of model.competition?.questions ?? []) {
        if (question.aside !== true && (question.teamRounds ?? []).includes(roundId)) {
            const wants = person.answers?.[question.id]?.wants ?? null;

            if (wants !== null) {
                return wants;
            }
        }
    }

    return null;
}

/**
 * Who can be put into a pair or team: in the round without one. Where people do not choose their rounds an entry exists only once the
 * organiser made it, so there also whoever has a place at the event and answered for this round. Nobody on the waitlist.
 */
function freePeople(model, roundId) {
    const choosesRounds = model.competition?.registrationByRound === true;

    return model.people().filter((person) => {
        const place = model.placeValue(person.id, roundId);

        return !model.isWaitlisted(person.id) && (place === IN || (place === OUT && !choosesRounds && wantedBy(model, person, roundId) !== null));
    });
}

/**
 * Whom a name means: `{id}`, `{several: true}` or `{}` - the row of the account that was picked, else the one person called so, as
 * matchPerson() of a paste. The names are read once for everybody.
 */
function resolver(model) {
    const exactly = new Map();

    for (const person of model.people()) {
        const name = cleanName(person.name);
        exactly.set(name, [...(exactly.get(name) ?? []), person]);
    }

    return (named) => {
        if (named.id && model.person(named.id) !== null && !model.isRemoved(named.id)) {
            return { id: named.id };
        }

        const name = cleanName(named.name);
        const found = name === '' ? [] : (exactly.get(name) ?? model.peopleNamed(name));

        return found.length === 1 ? { id: found[0].id } : { several: found.length > 1 };
    };
}

const nameFold = (name) => foldSearchText(cleanTeamName(name ?? null) ?? '');
const bareWords = (name) => nameFold(name).replace(/[^\p{L}\p{N}]+/gu, '');

// What people write where they have no name yet, in the languages of the site: two strangers who both wrote it have agreed on nothing
const NO_NAME = new Set([
    'tbd', 'tba', 'tbc', 'n/a', 'none', 'no', 'no name', 'nothing', 'nobody', 'unknown', 'undecided', 'not decided', 'not decided yet', 'not sure', 'not sure yet', 'not yet', 'no idea',
    'don\'t know', 'don\'t know yet', 'I don\'t know', 'I don\'t know yet', 'idk', 'later', 'x', 'xx', 'xxx',
    'ne', 'nic', 'žádný', 'žádná', 'žádné', 'bez názvu', 'beze jména', 'bez jména', 'nevím', 'ještě nevím', 'zatím nevím', 'nevíme', 'ještě nevíme', 'zatím nevíme', 'nemáme', 'zatím nemáme', 'zatím nic', 'nikdo', 'neznámý',
    'nein', 'kein', 'keine', 'keiner', 'kein Name', 'keinen', 'ohne Name', 'ohne Namen', 'nichts', 'niemand', 'unbekannt', 'offen', 'noch offen', 'noch nicht', 'noch keine', 'noch keiner', 'noch keinen', 'weiß nicht', 'weiß ich nicht',
    'weiß noch nicht', 'weiß ich noch nicht', 'wissen wir noch nicht', 'keine Ahnung', 'später',
    'ninguno', 'ninguna', 'nada', 'nadie', 'sin nombre', 'no sé', 'no lo sé', 'aún no', 'aún no lo sé', 'todavía no', 'todavía no lo sé', 'por definir', 'por decidir', 'pendiente', 'desconocido',
    'non', 'aucun', 'aucune', 'aucun nom', 'rien', 'personne', 'sans nom', 'inconnu', 'je ne sais pas', 'je ne sais pas encore', 'ne sais pas', 'sais pas', 'pas encore', 'pas de nom', 'à définir', 'à décider', 'plus tard',
    'なし', '無し', '無', '特になし', '名前なし', '未定', '未決定', '不明', 'まだ', 'わからない', '分からない', 'わかりません', '分かりません', 'まだわからない', 'まだ分からない', 'まだわかりません', 'まだ分かりません', '決まっていない',
    'まだ決まっていない', '決まっていません', 'まだ決まっていません',
].map(bareWords));

/** The name somebody gave their pair or team, null for a word that says there is none, or signs without a letter or number ("?", "-") */
export function givenName(name) {
    const words = bareWords(name);

    return words === '' || NO_NAME.has(words) ? null : cleanTeamName(name);
}

/** Groups of ids that hang together by the links */
function groupsOf(ids, linked) {
    const left = new Set(ids);
    const groups = [];

    for (const id of ids) {
        if (!left.delete(id)) {
            continue;
        }

        const group = [id];

        for (const one of group) {
            for (const other of linked(one)) {
                if (left.delete(other)) {
                    group.push(other);
                }
            }
        }

        groups.push(ids.filter((candidate) => group.includes(candidate)));
    }

    return groups;
}

/**
 * @returns {{roundId: string, lines: Array<{id: string, kind: string, people: string[], teamId: string|null, name: string|null,
 *     reason: string, byHand: boolean, by: string|null, named: string|null, other: string|null, sameName: boolean, oneSided: boolean, names: string[]}>}}
 *     `people`: who is put in. `teamId`: the pair or team that is there already, null = a new one. `by` names `named` (words) = `other` (id).
 *     `sameName`: they agree by the name they gave, not all of them named each other. `names`: the different names they gave.
 */
export function planTogether(model, roundId) {
    const free = freePeople(model, roundId);
    const ids = free.map((person) => person.id);
    const isFree = new Set(ids);
    const size = model.expectedSize(roundId);
    const wishes = new Map();
    const lines = [];

    if (!asksAboutTeams(model, roundId)) {
        return { roundId, lines };
    }

    const resolve = resolver(model);
    const line = (kind, reason, fields) => {
        const made = { kind, reason, byHand: false, people: [], teamId: null, name: null, by: null, named: null, other: null, sameName: false, oneSided: false, names: [], ...fields };
        lines.push({ id: [kind, made.teamId ?? 'new', ...(kind === WAITS ? [made.by, nameKey(made.named ?? '')] : made.people)].join(':'), ...made });
    };

    for (const person of model.people()) {
        const wants = wantedBy(model, person, roundId);
        const people = (wants?.people ?? []).map((named) => ({ words: named.name, ...resolve(named) })).filter((named) => named.id !== person.id);
        wishes.set(person.id, { name: givenName(wants?.name), people, ids: new Set(people.map((named) => named.id).filter(Boolean)) });
    }

    const names = (one, other) => wishes.get(one)?.ids.has(other) ?? false;
    const nameFolds = new Map(ids.map((id) => [id, nameFold(wishes.get(id).name)]));
    const sameName = new Map();
    nameFolds.forEach((fold, id) => sameName.set(fold, [...(sameName.get(fold) ?? []), id]));
    // Only those they name, and those of their name: not everybody with everybody
    const eachOther = (id) => [...wishes.get(id).ids].filter((other) => isFree.has(other) && names(other, id));
    const agreed = (id) => [...eachOther(id), ...(nameFolds.get(id) === '' ? [] : sameName.get(nameFolds.get(id)))];
    const nameOf = (people) => {
        const given = new Map(people.map((id) => wishes.get(id).name).filter(Boolean).map((name) => [nameFold(name), name]));

        return { name: given.size === 1 ? [...given.values()][0] : null, names: given.size > 1 ? [...given.values()] : [], differ: given.size > 1 };
    };
    // Whoever has a line with somebody already, by id
    const together = new Map();

    for (const people of groupsOf(ids, agreed).filter((group) => group.length > 1)) {
        const { name, names: different, differ } = nameOf(people);
        const tooMany = people.length > size;
        line(tooMany || differ ? CHECK : READY, tooMany ? 'too_many' : (differ ? 'names_differ' : 'agreed'), {
            byHand: tooMany, people, name, by: people[0], names: different, sameName: groupsOf(people, eachOther).length > 1,
        });

        if (!tooMany) {
            people.forEach((id) => together.set(id, people));
        }
    }

    const tooMany = new Set(lines.filter((made) => made.reason === 'too_many').flatMap((made) => made.people));

    for (const id of ids.filter((one) => !together.has(one) && !tooMany.has(one))) {
        const mine = wishes.get(id);
        const teams = new Map();
        const others = [];

        // Whose pair or team they want to be in is there already
        const team = (teamId, named) => teams.set(teamId, teams.get(teamId) ?? named);

        for (const named of mine.people) {
            const place = named.id ? parsePlace(model.placeValue(named.id, roundId)) : null;

            if (place?.teamId) {
                team(place.teamId, named);
            } else if (named.id && isFree.has(named.id) && !together.has(named.id) && !tooMany.has(named.id)) {
                others.push(named);
            } else {
                line(WAITS, named.several ? 'several' : (named.id === undefined ? 'not_here' : (together.has(named.id) ? 'with_others' : (tooMany.has(named.id) ? 'too_many_there' : (model.isWaitlisted(named.id) ? 'waitlisted' : 'not_in_round')))), {
                    by: id, named: named.words, other: named.id ?? null,
                });
            }
        }

        for (const teamOfRound of model.teamsOf(roundId)) {
            const wanted = model.membersOf(teamOfRound.id).find((member) => names(member.id, id));

            if (wanted) {
                teams.set(teamOfRound.id, teams.get(teamOfRound.id) ?? { words: null, id: wanted.id, onlyThey: true });
            }
        }

        for (const [teamId, named] of teams) {
            const members = model.membersOf(teamId);
            const theyNamed = members.some((member) => names(member.id, id));

            if (members.length >= size) {
                // Only what this person wrote is theirs to be told of: whoever is full does not wait
                if (!named.onlyThey) {
                    line(WAITS, 'full', { by: id, named: named.words, other: named.id, teamId });
                }
            } else {
                line(theyNamed && !named.onlyThey && teams.size === 1 ? READY : CHECK, theyNamed && !named.onlyThey ? 'joins_agreed' : (named.onlyThey ? 'joins_named' : 'joins'), {
                    people: [id], teamId, by: named.onlyThey ? named.id : id, named: named.words, other: named.onlyThey ? id : named.id,
                });
            }
        }

        if (others.length > 0) {
            const people = [id, ...others.map((named) => named.id)];

            if (people.length > size) {
                line(CHECK, 'too_many', { byHand: true, people, by: id });
            } else {
                const { name, names: different, differ } = nameOf(people);
                line(CHECK, differ ? 'names_differ' : 'one_sided', { people, name, by: id, named: others[0].words, other: others[0].id, names: different, oneSided: true });
            }
        }
    }

    const order = [READY, CHECK, WAITS];

    return { roundId, lines: lines.sort((a, b) => order.indexOf(a.kind) - order.indexOf(b.kind) || Number(a.byHand) - Number(b.byHand)) };
}

/** How many of each kind: the button's words, and whether there is a button at all */
export function togetherCounts(plan) {
    const count = (kind) => plan.lines.filter((made) => made.kind === kind).length;

    return { ready: count(READY), check: count(CHECK), waits: count(WAITS) };
}

/**
 * The ticked lines as the sheet's own changes, a group each. Nobody is put in twice: a line with somebody an earlier one took, or into a
 * pair or team that got full by one, is refused by itself.
 *
 * @param {Object<string, boolean>} ticks line id => ticked, where the organiser changed it
 * @param {Set<string>} skip lines the server refused
 */
export function buildTogether(model, plan, ticks = {}, { skip = new Set(), newId = newClientId, countries = null } = {}) {
    const taken = new Set();
    const added = new Map();
    const refusedLines = [];
    const groups = [];
    const lineIds = [];
    const size = model.expectedSize(plan.roundId);

    for (const line of plan.lines) {
        if (line.kind === WAITS || line.byHand || skip.has(line.id) || !(ticks[line.id] ?? line.kind === READY)) {
            continue;
        }

        const twice = line.people.find((id) => taken.has(id)) ?? null;
        const isFull = line.teamId !== null && model.membersOf(line.teamId).length + (added.get(line.teamId) ?? 0) + line.people.length > size;

        if (twice !== null || isFull) {
            refusedLines.push({ lineId: line.id, error: twice !== null ? { reason: 'together_twice', person: twice } : { reason: 'together_full' } });
            continue;
        }

        const teamId = line.teamId ?? newId();
        const changes = line.teamId === null ? [{ op: 'newTeam', id: teamId, round: plan.roundId, name: line.name }] : [];

        for (const id of line.people) {
            taken.add(id);
            changes.push({ op: 'place', participant: id, round: plan.roundId, from: model.placeValue(id, plan.roundId), to: teamPlace(teamId) });
            // Asked for on a free place of it as well: this is the yes
            const wish = line.teamId === null ? null : model.wishesOf(plan.roundId).find((one) => one.teamId === teamId && isAskedFor(model, one, id)) ?? null;

            if (wish !== null) {
                changes.push({ op: 'teamWish', wish: wish.id, participant: id, from: 'waiting', to: 'added' });
            }
        }

        added.set(teamId, (added.get(teamId) ?? 0) + line.people.length);
        groups.push(changes);
        lineIds.push(line.id);
    }

    return { ...buildAction(model, groups, { label: { key: 'put_together', count: groups.length }, newId, countries }), lineIds, refusedLines, each: true, keptIn: model.round(plan.roundId)?.category === 'duo' ? 'pair' : 'team' };
}

function isAskedFor(model, wish, personId) {
    const person = model.person(personId);

    return wish.playerId ? person?.player?.id === wish.playerId : nameKey(person?.name ?? '') === nameKey(wish.name);
}
