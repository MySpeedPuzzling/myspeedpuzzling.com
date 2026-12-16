// "Copy people to other rounds" (round/copy_people.js) on the real round views in jsdom: the dialog with a tick per
// round, what it sends, the undo; the offer after somebody was put into a pair by hand. Who goes where is the server's
// plan (RoundPeopleCopyPlannerTest) - here its answer is given.

import assert from 'node:assert/strict';
import { tick } from '../participants-sheet-core/dom.mjs';
import { ROUND_PAIRS, ROUND_SOLO, person, place, smallState, team } from '../participants-sheet-core/fixture.mjs';
import { mount } from './views.mjs';

const WEEK_2 = 'r-week2';
const WEEK_3 = 'r-week3';

/** The pairs round is week 1 of three; weeks 2 and 3 have the pair Corners with Kim alone, week 3 nobody else. */
function weeks() {
    const state = smallState();
    const pairs = state.rounds.find((round) => round.id === ROUND_PAIRS);

    return {
        ...state,
        rounds: [...state.rounds, { ...pairs, id: WEEK_2, name: 'Week 2' }, { ...pairs, id: WEEK_3, name: 'Week 3' }],
        teams: [...state.teams, team('t-w2', WEEK_2, 'Corners'), team('t-w3', WEEK_3, 'Corners', { result: { seconds: 4000 } })],
        places: [...state.places, place('e-kim-w2', 'p-kim', WEEK_2, 't-w2'), place('e-kim-w3', 'p-kim', WEEK_3, 't-w3'), place('e-pat-w3', 'p-pat', WEEK_3)],
    };
}

const added = (participantId, name, teamId, extra = {}) => ({ participantId, name, teamId, team: 'Corners', wasInRound: false, teamHasResult: false, ...extra });

const PLAN = [
    { roundId: WEEK_2, name: 'Week 2', added: [added('p-pat', 'Pat Sample', 't-w2')], skipped: [{ reason: 'not_there', message: 'not in this round', team: 'Edges', sourceTeamId: 'x', teamId: null, people: [], other: null }] },
    { roundId: WEEK_3, name: 'Week 3', added: [added('p-pat', 'Pat Sample', 't-w3', { wasInRound: true, teamHasResult: true })], skipped: [{ reason: 'full', message: 'no free place', team: 'Bats <b>', sourceTeamId: 'y', teamId: 'z', people: [{ participantId: 'p-lee', name: 'Lee <Mock>' }], other: null }] },
];

async function mounted(viewName, rounds, options = {}) {
    const it = await mount(viewName, { state: weeks(), ...options });
    it.asked = [];
    it.undone = 0;
    it.context.queue.previewCopiedPeople = async (body) => {
        it.asked.push(body);

        return typeof rounds === 'function' ? rounds(body) : { kind: 'ok', data: { rounds } };
    };
    it.context.queue.refetch = async () => {};
    // No waiting for real: asked as soon as the timers run
    it.view.offer.delay = 0;
    it.context.undoLast = () => it.undone++;
    it.context.undo.peekUndo = () => it.log.undoTop ?? null;

    return it;
}

const dialogOf = () => document.querySelector('dialog.sheet-preview');

export default function (test) {
    test('the dialog: a tick per round, who goes where and who is left out, one step for the rounds still ticked', async () => {
        for (const viewName of ['team', 'cards']) {
            const it = await mounted(viewName, PLAN);
            it.root.querySelector('[data-copy-people], [data-action="copy-people"]').click();
            await tick();
            const dialog = dialogOf();
            assert.deepEqual(it.asked, [{ roundId: ROUND_PAIRS }]);
            assert.equal(dialog.querySelectorAll('[data-tick]:checked').length, 2);
            const [week2, week3] = dialog.querySelectorAll('.sheet-copy-round');
            assert.match(week2.textContent, /Week 2.*copy_people_adds 1/s);
            assert.match(week2.textContent, /Corners \+ Pat Sample/);
            assert.match(week2.textContent, /copy_people_absent/, 'a pair that does not play there is no "left out"');
            assert.doesNotMatch(week2.textContent, /copy_people_left_out|copy_people_results/);
            assert.match(week3.textContent, /copy_people_left_out 1/);
            assert.match(week3.textContent, /Bats <b>: Lee <Mock> - no free place/);
            assert.match(week3.textContent, /copy_people_results/);

            // Without any round there is nothing to confirm
            const confirm = dialog.querySelector('[data-preview-confirm]');
            const ticks = [...dialog.querySelectorAll('[data-tick]')];
            ticks.forEach((box) => box.click());
            assert.equal(confirm.disabled, true);
            ticks[1].click();
            assert.match(confirm.textContent, /copy_people_confirm 1/);
            confirm.click();
            await tick();
            assert.equal(dialogOf(), null);
            assert.deepEqual(it.changes(), [{ op: 'place', participant: 'p-pat', round: WEEK_3, from: 'in', to: 'team:t-w3' }]);
            assert.equal(it.log.acted[0].label.key, 'copy_people');

            // Undo only while the copy is the last step
            const said = it.log.notified.find((entry) => entry.text.startsWith('copy_people_done'));
            assert.match(said.text, /Week 3 \(1\)/);
            it.log.undoTop = { groups: [] };
            said.actions[0].run();
            assert.equal(it.undone, 0);
            it.log.undoTop = it.log.acted[0];
            said.actions[0].run();
            assert.equal(it.undone, 1);
            it.view.destroy();
        }
    });

    test('the dialog with nobody to add, or no answer: says so, nothing to confirm', async () => {
        const nobody = await mounted('team', [{ roundId: WEEK_2, name: 'Week 2', added: [], skipped: [] }]);
        nobody.root.querySelector('[data-copy-people]').click();
        await tick();
        assert.match(dialogOf().textContent, /copy_people_none/);
        assert.equal(dialogOf().querySelector('[data-preview-confirm]').hidden, true);
        nobody.view.destroy();
        dialogOf().remove();

        const offline = await mounted('team', () => ({ kind: 'offline', data: null }));
        offline.root.querySelector('[data-copy-people]').click();
        await tick();
        assert.match(dialogOf().querySelector('[data-preview-message]').textContent, /copy_people_failed/);
        assert.equal(dialogOf().querySelector('[data-preview-confirm]').hidden, true);
        offline.view.destroy();
    });

    test('no other round of the category with pairs: no button, no offer', async () => {
        const alone = await mount('team', { state: smallState() });
        assert.equal(alone.root.querySelector('[data-copy-people]'), null);
        alone.view.destroy();

        const solo = await mount('cards', { state: weeks(), roundId: ROUND_SOLO });
        assert.equal(solo.root.querySelector('[data-action="copy-people"]'), null);
        solo.view.destroy();
    });

    test('the offer: partners typed one after the other are offered together once saved; one click adds them', async () => {
        const it = await mounted('team', (body) => ({ kind: 'ok', data: { rounds: [{ ...PLAN[0], added: body.participantIds.includes('p-jo') ? [added('p-jo', 'Jo Do', 't-w2')] : [] }] } }));
        // Jo is in the round without a pair: typed into the free place of the pair without a name
        it.view.commit('t-empty', 'm0', { text: 'Jo Do', option: null }, {});
        const group = it.log.acted[0].groups[0];
        await tick();
        assert.equal(it.asked.length, 0, 'never before it is saved');

        it.view.onOutcome({ group, outcome: { status: 'applied' } });
        await tick();
        assert.deepEqual(it.asked, [{ roundId: ROUND_PAIRS, participantIds: ['p-jo'] }]);
        const offer = it.log.notified.at(-1);
        assert.match(offer.text, /copy_people_offer_one_pair 1/);
        assert.equal(it.log.acted.length, 1, 'never automatic');

        offer.actions[0].run();
        await tick();
        assert.deepEqual(it.log.acted[1].groups[0].changes, [{ op: 'place', participant: 'p-jo', round: WEEK_2, from: 'out', to: 'team:t-w2' }]);
        assert.match(it.log.notified.at(-1).text, /copy_people_done/);
        it.view.destroy();
    });

    test('people the page has not heard of yet: the state is fetched before anything is sent', async () => {
        const it = await mounted('team', [{ ...PLAN[0], added: [added('p-new', 'Nia New', 't-w2')] }]);
        it.context.queue.refetch = async () => {
            const state = weeks();
            it.model.replaceState({ ...state, version: 'v2', people: [...state.people, person('p-new', 'Nia New')] });
        };
        it.root.querySelector('[data-copy-people]').click();
        await tick();
        dialogOf().querySelector('[data-preview-confirm]').click();
        await tick();
        assert.deepEqual(it.changes().map((change) => [change.participant, change.to]), [['p-new', 'team:t-w2']]);
        it.view.destroy();
    });

    test('no offer for a refused change or when the other rounds have no place for the person', async () => {
        const it = await mounted('team', [{ ...PLAN[0], added: [] }]);
        it.view.commit('t-empty', 'm0', { text: 'Jo Do', option: null }, {});
        it.view.onOutcome({ group: it.log.acted[0].groups[0], outcome: { status: 'refused' } });
        await tick();
        assert.equal(it.asked.length, 0);

        it.view.offer.watch(it.log.acted[0]);
        it.view.onOutcome({ group: it.log.acted[0].groups[0], outcome: { status: 'applied' } });
        await tick();
        assert.equal(it.asked.length, 1);
        assert.equal(it.log.notified.some((entry) => /copy_people_offer/.test(entry.text)), false);
        it.view.destroy();
    });
}
