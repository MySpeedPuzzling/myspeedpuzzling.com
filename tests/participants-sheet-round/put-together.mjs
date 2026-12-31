// "Put together" (round/put_together.js): which pairs and teams the wishes of a registration make, what stays for the organiser to decide,
// and that nobody who is in one already is touched.

import assert from 'node:assert/strict';
import { ROUND_PAIRS, ROUND_TEAMS, person, place, smallState } from '../participants-sheet-core/fixture.mjs';
import { SheetModel } from '../../assets/participants_sheet/sheet_model.js';
import { buildTogether, planTogether, togetherCounts } from '../../assets/participants_sheet/round/put_together.js';
import { togetherLines } from '../../assets/participants_sheet/round/put_together_window.js';
import { dryRunNotes } from '../../assets/participants_sheet/round/round_common.js';
import { namelessTeam } from '../../assets/participants_sheet/registration_answers.js';
import { tick } from '../participants-sheet-core/dom.mjs';
import { mount } from './views.mjs';

/**
 * People of a round without a pair or team, by first name: `{Ann: ['Bea'], Bea: {name: 'Edge', people: ['Ann']}}`. `null` = said nothing.
 */
function event(roundId, wishes, { state = {}, out = [], extra = {} } = {}) {
    const base = smallState();
    const wants = (wish) => (Array.isArray(wish) ? { people: wish } : wish);
    const people = Object.entries(wishes).map(([name, wish]) => person(`p-${name}`, name, {
        ...(wish === null ? {} : { answers: { q: { state: 'answered', text: '-', wants: { ...wants(wish), people: (wants(wish).people ?? []).map((named) => (typeof named === 'string' ? { name: named } : named)) } } } }),
        ...(extra[name] ?? {}),
    }));

    return new SheetModel(smallState({
        ...state,
        competition: { ...base.competition, registrationManaged: true, questions: [{ id: 'q', label: 'Wants to puzzle with', teamRounds: [roundId] }], ...(state.competition ?? {}) },
        rounds: base.rounds.map((round) => (round.id === ROUND_TEAMS ? { ...round, teamSize: 4 } : round)),
        people: [...base.people, ...people],
        places: [...base.places, ...people.filter((one) => !out.includes(one.name)).map((one) => place(`e-${one.id}`, one.id, roundId)), ...(state.places ?? [])],
    }), { now: () => 0 });
}

/** The state of a model as the page gets it */
const stateOf = (model) => ({ ...smallState(), competition: model.competition, rounds: model.rounds(), people: model.people(), places: [...model.scratch().places.values()], teams: [...model.scratch().teams.values()] });

const said = (model, roundId) => planTogether(model, roundId).lines.map((line) => [line.kind, line.reason, line.people.map((id) => id.slice(2)).join('+') || `${line.by.slice(2)}>${line.named}`, line.name ?? line.teamId].filter(Boolean).join(' '));

let ids = 0;
const build = (model, roundId, ticks = {}, options = {}) => buildTogether(model, planTogether(model, roundId), ticks, { newId: () => `n${ids++}`, ...options });

export default function (test) {
    test('a pair: each named the other, or both gave the same name', () => {
        const model = event(ROUND_PAIRS, {
            Ann: ['Bea'], Bea: { name: 'Edge Pieces', people: ['Ann'] },
            Cid: { name: 'Loose Tabs' }, Dov: { name: 'loose  tabs' },
            Eve: ['Fay'], Fay: null,
            Gus: { name: 'North', people: ['Hal'] }, Hal: { name: 'South', people: ['Gus'] },
        });

        assert.deepEqual(said(model, ROUND_PAIRS), [
            'ready agreed Ann+Bea Edge Pieces',
            'ready agreed Cid+Dov loose tabs',
            'check names_differ Gus+Hal',
            'check one_sided Eve+Fay',
        ]);
        assert.deepEqual(togetherCounts(planTogether(model, ROUND_PAIRS)), { ready: 2, check: 2, waits: 0 });
    });

    test('nobody is decided for: a chain, two who want the same person, more people than a pair has', () => {
        assert.deepEqual(said(event(ROUND_PAIRS, { Ann: ['Bea'], Bea: ['Cid'], Cid: null }), ROUND_PAIRS), ['check one_sided Ann+Bea', 'check one_sided Bea+Cid']);
        assert.deepEqual(said(event(ROUND_PAIRS, { Ann: ['Cid'], Bea: ['Cid'], Cid: null }), ROUND_PAIRS), ['check one_sided Ann+Cid', 'check one_sided Bea+Cid']);
        // The two who agreed are a pair, the third is told why not
        assert.deepEqual(said(event(ROUND_PAIRS, { Ann: ['Bea'], Bea: ['Ann'], Cid: ['Ann'] }), ROUND_PAIRS), ['ready agreed Ann+Bea', 'waits with_others Cid>Ann']);
        assert.deepEqual(said(event(ROUND_PAIRS, { Ann: { name: 'Edge' }, Bea: { name: 'Edge' }, Cid: { name: 'Edge' } }), ROUND_PAIRS), ['waits too_many Ann+Bea+Cid Edge']);
    });

    test('a team: everybody agreed with somebody of it, and it fits', () => {
        assert.deepEqual(said(event(ROUND_TEAMS, { Ann: ['Bea', 'Cid'], Bea: ['Ann'], Cid: ['Ann'] }), ROUND_TEAMS), ['ready agreed Ann+Bea+Cid']);
        assert.deepEqual(said(event(ROUND_TEAMS, { Ann: ['Bea', 'Cid'], Bea: null, Cid: null }), ROUND_TEAMS), ['check one_sided Ann+Bea+Cid']);
    });

    test('who waits, and why', () => {
        const model = event(ROUND_PAIRS, {
            Ann: ['Nobody Here'], Bea: ['Ana Example'], Cid: ['Twin'], Dov: ['Kim Example'], Eve: ['Wai'], Wai: null, Twin: null,
        }, {
            out: ['Wai'],
            state: { competition: { registrationByRound: true } },
            extra: { Wai: { registration: { status: 'waitlisted' } } },
        });
        const twins = new SheetModel({ ...smallState(), competition: model.competition, people: [...model.people(), person('p-Twin2', 'Twin')], places: [...smallState().places, ...model.trayOf(ROUND_PAIRS).filter((one) => one.id !== 'p-jo').map((one) => place(`e-${one.id}`, one.id, ROUND_PAIRS))] }, { now: () => 0 });

        assert.deepEqual(said(twins, ROUND_PAIRS), [
            'waits not_here Ann>Nobody Here',
            'waits not_in_round Bea>Ana Example',
            'waits several Cid>Twin',
            'waits full Dov>Kim Example t-corners',
            'waits waitlisted Eve>Wai',
        ]);
    });

    test('a team that is there already keeps its people; somebody more only while there is room', () => {
        const answers = (name) => ({ answers: { q: { state: 'answered', text: name, wants: { people: [{ name }] } } } });
        const model = event(ROUND_TEAMS, { Ann: ['Tia One'], Bea: ['Uma Four'], Cid: null, Dov: ['Tom Two'] });
        // Tia named nobody, Tu named Cid, Tom named Dov back; Uma's team is full
        const state = smallState();
        const people = model.people().map((one) => (one.id === 'p-t3' ? { ...one, ...answers('Cid') } : (one.id === 'p-t2' ? { ...one, ...answers('Dov') } : one)));
        const again = new SheetModel({ ...state, competition: model.competition, rounds: model.rounds(), people, places: [...state.places, ...['Ann', 'Bea', 'Cid', 'Dov'].map((name) => place(`e-${name}`, `p-${name}`, ROUND_TEAMS))] }, { now: () => 0 });

        assert.deepEqual(said(again, ROUND_TEAMS), [
            'ready joins_agreed Dov t-edge',
            'check joins Ann t-edge',
            'check joins_named Cid t-edge',
            'waits full Bea>Uma Four t-flat',
        ]);
        // One place is free: the first line has it
        const action = build(again, ROUND_TEAMS, { 'check:t-edge:p-Ann': true });
        assert.deepEqual(action.groups.map((group) => group.changes), [[{ op: 'place', participant: 'p-Dov', round: ROUND_TEAMS, from: 'in', to: 'team:t-edge' }]]);
        assert.deepEqual(action.refusedLines, [{ lineId: 'check:t-edge:p-Ann', error: { reason: 'together_full' } }]);
    });

    test('confirming: a group for each pair, only what is ticked, nobody twice', () => {
        const model = event(ROUND_PAIRS, { Ann: { name: 'Edge', people: ['Bea'] }, Bea: ['Ann'], Cid: ['Dov'], Dov: ['Eve'], Eve: null });
        const first = build(model, ROUND_PAIRS);
        assert.equal(first.groups.length, 1);
        assert.deepEqual(first.errors, []);
        const team = first.groups[0].changes[0].id;
        assert.deepEqual(first.groups[0].changes, [
            { op: 'newTeam', id: team, round: ROUND_PAIRS, name: 'Edge' },
            { op: 'place', participant: 'p-Ann', round: ROUND_PAIRS, from: 'in', to: `team:${team}` },
            { op: 'place', participant: 'p-Bea', round: ROUND_PAIRS, from: 'in', to: `team:${team}` },
        ]);

        const both = build(model, ROUND_PAIRS, { 'ready:new:p-Ann:p-Bea': false, 'check:new:p-Cid:p-Dov': true, 'check:new:p-Dov:p-Eve': true });
        assert.deepEqual(both.lineIds, ['check:new:p-Cid:p-Dov']);
        assert.deepEqual(both.refusedLines, [{ lineId: 'check:new:p-Dov:p-Eve', error: { reason: 'together_twice', person: 'p-Dov' } }]);
    });

    test('where people do not choose their rounds whoever answered is put into the round, too', () => {
        const wishes = { Ann: ['Bea'], Bea: ['Ann'] };
        assert.deepEqual(said(event(ROUND_PAIRS, wishes, { out: ['Ann', 'Bea'] }), ROUND_PAIRS), ['ready agreed Ann+Bea']);
        assert.deepEqual(build(event(ROUND_PAIRS, wishes, { out: ['Bea'] }), ROUND_PAIRS).groups[0].changes.slice(1).map((change) => change.from), ['in', 'out']);
        assert.deepEqual(said(event(ROUND_PAIRS, wishes, { out: ['Bea'], state: { competition: { registrationByRound: true } } }), ROUND_PAIRS), ['waits not_in_round Ann>Bea']);
    });

    test('the row of the account that was picked, whatever it is called; a question put aside asks for nothing', () => {
        const model = event(ROUND_PAIRS, { Ann: [{ name: 'Beatrice', id: 'p-Bea' }], Bea: ['Ann'] });
        assert.deepEqual(said(model, ROUND_PAIRS), ['ready agreed Ann+Bea']);
        assert.deepEqual(said(event(ROUND_PAIRS, { Ann: ['Bea'], Bea: ['Ann'] }, { state: { competition: { questions: [{ id: 'q', label: '-', aside: true, teamRounds: [ROUND_PAIRS] }] } } }), ROUND_PAIRS), []);
        assert.deepEqual(planTogether(new SheetModel(smallState(), { now: () => 0 }), ROUND_PAIRS).lines, []);
    });

    test('the window says in words who said what', () => {
        const words = (key, params = {}) => `${key.replace('together_', '')}(${['name', 'named', 'team', 'others', 'names', 'count', 'size', 'expected'].filter((one) => params[one] !== undefined && params[one] !== '').map((one) => params[one]).join('|')})`;
        const lines = (wishes, roundId = ROUND_PAIRS, options = {}) => {
            const model = event(roundId, wishes, options);

            return togetherLines(model, planTogether(model, roundId), { t: words, tc: words }, 'en').map((line) => [line.title, line.text, line.tick]);
        };

        assert.deepEqual(lines({ Ann: { name: 'Edge', people: ['Bea'] }, Bea: ['Ann'], Cid: ['Dov'], Dov: ['Cid'], Eve: { name: 'Same' }, Fay: { name: 'Same' } }), [
            ['Edge', 'Ann and Bea', true],
            ['Cid and Dov', 'no_name()', true],
            ['Same', 'people(Eve and Fay) same_name()', true],
        ]);
        assert.deepEqual(lines({ Ann: ['Bea'], Bea: null, Cid: { name: 'Night', people: ['Dov'] }, Dov: ['Zed'] }), [
            ['Ann and Bea', 'named(Ann|Bea) named_nobody(Bea)', false],
            ['Night', 'named(Cid|Dov) named(Dov|Zed)', false],
            ['named(Dov|Zed)', 'not_here(Zed|0|2)', undefined],
        ]);
        assert.deepEqual(lines({ Ann: { name: 'North', people: ['Bea'] }, Bea: { name: 'South', people: ['Ann'] }, Cid: ['Ann'] }), [
            ['Ann and Bea', 'names_differ_pair(North and South)', false],
            ['named(Cid|Ann)', 'with_others(Ann|Bea|0|2)', undefined],
        ]);
        assert.deepEqual(lines({ Ann: ['Tia One'] }, ROUND_TEAMS).map(([title, text]) => [title, text]), [['joins(Ann|Edge)', 'named(Ann|Tia One) named_nobody(Tia One)']]);
        // A team that is not full yet says so itself, a full one nothing
        assert.deepEqual(lines({ Ann: { name: 'Four', people: ['Bea'] }, Bea: ['Ann'], Cid: ['Dov', 'Eve', 'Fay'], Dov: ['Cid', 'Eve', 'Fay'], Eve: ['Cid', 'Dov', 'Fay'], Fay: ['Cid', 'Dov', 'Eve'] }, ROUND_TEAMS), [
            ['Four', 'people(Ann and Bea) so_far(2|4)', true],
            ['Cid, Dov, Eve, and Fay', 'no_name()', true],
        ]);
    });

    test('the dry run: a warning the window says itself is left out, any other and every refusal stay', () => {
        const action = { groups: [{ id: 'a' }, { id: 'b' }, { id: 'c' }], lineIds: ['1', '2', '3'] };
        const size = { code: 'team_size_off', message: 'Too few' };
        const answer = { kind: 'ok', data: { groups: [{ id: 'a', status: 'ok', warnings: [size] }, { id: 'b', status: 'ok', warnings: [size, { code: 'team_name_shared', message: 'Twice' }] }, { id: 'c', status: 'refused', changes: [{ status: 'refused', message: 'No' }] }] } };

        assert.deepEqual([...dryRunNotes(answer, action, '-', ['team_size_off'])], [['2', { status: 'warning', note: 'Twice' }], ['3', { status: 'error', note: 'No' }]]);
        assert.equal(dryRunNotes(answer, action, '-').get('1').note, 'Too few');
    });

    test('the button and its window, on a computer and on a phone: what is ticked is put together, one step each', async () => {
        const wishes = { Ann: { name: 'Edge', people: ['Bea'] }, Bea: ['Ann'], Cid: ['Dov'], Dov: null, Eve: ['Nobody'] };

        for (const viewName of ['team', 'cards']) {
            const it = await mount(viewName, { state: stateOf(event(ROUND_PAIRS, wishes)), roundId: ROUND_PAIRS });
            const button = it.root.querySelector('[data-together]');
            assert.match(button.textContent, /together_put_pair/, viewName);
            button.click();
            await tick();
            const dialog = it.root.querySelector('dialog');
            const boxes = [...dialog.querySelectorAll('[data-tick]')];
            assert.deepEqual(boxes.map((box) => box.checked), [true, false], viewName);
            assert.equal(dialog.querySelectorAll('.sheet-together-waits').length, 1);
            assert.ok(boxes.every((box) => dialog.querySelector(`label[for="${box.id}"]`) !== null && dialog.querySelector(`#${box.getAttribute('aria-describedby')}`) !== null));

            // Nothing ticked: nothing to confirm
            const press = async (index) => {
                const box = dialog.querySelectorAll('[data-tick]')[index];
                box.checked = !box.checked;
                box.dispatchEvent(new window.Event('change', { bubbles: true }));
                await tick();
            };
            await press(0);
            assert.equal(dialog.querySelector('[data-preview-confirm]').disabled, true, viewName);
            await press(0);
            await press(1);
            assert.equal(dialog.querySelector('[data-preview-confirm]').disabled, false, viewName);
            dialog.querySelector('form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
            await tick();

            assert.equal(it.log.acted.length, 1);
            assert.deepEqual(it.log.acted[0].groups.map((group) => group.changes.length), [3, 3]);
            assert.deepEqual(it.log.acted[0].label, { key: 'put_together', count: 2 });
            assert.equal(it.root.querySelector('[data-together]'), null, 'only Eve is left, and waits');
            it.model.applyLocalMany(it.log.acted[0].inverse);
            assert.notEqual(it.root.querySelector('[data-together]') ?? planTogether(it.model, ROUND_PAIRS).lines[0], null);
        }
    });

    test('what the server refuses is said at its line and not confirmed; Cancel changes nothing', async () => {
        const refused = (groups) => ({ kind: 'ok', data: { groups: groups.map((group) => ({ id: group.id, status: 'refused', changes: [{ status: 'refused', message: 'No longer there' }], warnings: [] })) } });
        const it = await mount('team', { state: stateOf(event(ROUND_PAIRS, { Ann: ['Bea'], Bea: ['Ann'] })), roundId: ROUND_PAIRS, previewAnswer: refused });
        it.root.querySelector('[data-together]').click();
        await tick();
        const dialog = it.root.querySelector('dialog');
        assert.equal(dialog.querySelector('.sheet-together-note').textContent, 'No longer there');
        assert.equal(dialog.querySelector('[data-preview-confirm]').disabled, true);
        dialog.querySelector('.form-end-cancel').click();
        await tick();
        assert.equal(it.log.acted.length, 0);
        assert.equal(document.activeElement, it.root.querySelector('[data-together]'));
    });

    test('somebody asked for on a free place who also wished for it: one yes answers both', () => {
        const base = event(ROUND_TEAMS, { Ann: ['Tia One'] });
        const model = new SheetModel({ ...stateOf(base), wishes: [{ id: 'w1', roundId: ROUND_TEAMS, teamId: 't-edge', name: 'Ann', playerId: null, askedById: 'p-t1', places: 4, addedAsId: null }] }, { now: () => 0 });
        const action = build(model, ROUND_TEAMS, { 'check:t-edge:p-Ann': true });
        assert.deepEqual(action.groups[0].changes.map((change) => change.op), ['place', 'teamWish']);
    });

    test('a team without a name is known by the first one in it, only where people are asked about teams', () => {
        const t = (key, params = {}) => `${key} ${params.name ?? ''}`.trim();
        const nameless = (questions) => {
            const base = event(ROUND_TEAMS, {});
            const state = stateOf(base);

            return namelessTeam(new SheetModel({ ...state, competition: { ...state.competition, questions } }, { now: () => 0 }), 't-edge', t);
        };
        assert.equal(nameless([{ id: 'q', label: '-', teamRounds: [ROUND_TEAMS] }]), 'team_of Tia One');
        assert.equal(nameless([]), 'team_no_name');
    });
}
