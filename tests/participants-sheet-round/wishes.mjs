// "Asked for on a free place" (round/team_wishes.js) on the real round views in jsdom: what a yes does is said before, what a yes and a no
// send, and that the undo of a yes asks again. The rules themselves are the server's (AnswerTeamWishTest).

import assert from 'node:assert/strict';
import { tick } from '../participants-sheet-core/dom.mjs';
import { ROUND_PAIRS, ROUND_TEAMS, person, place, smallState } from '../participants-sheet-core/fixture.mjs';
import { mount } from './views.mjs';

const wish = (name, extra = {}) => ({ id: `w-${name}`, roundId: ROUND_TEAMS, teamId: 't-edge', name, playerId: null, askedById: 'p-t1', places: 4, addedAsId: null, ...extra });
const profile = (id) => ({ id, visible: false, name: null, code: null, country: null, avatar: null, profileUrl: null });

const mounted = (viewName, wishes, overrides = {}) => mount(viewName, { state: smallState({ wishes, ...overrides }), roundId: ROUND_TEAMS });

const row = (it, name) => [...it.root.querySelectorAll('[data-wish]')].find((element) => element.dataset.wish === `w-${name}`) ?? null;
// Between two answers there is time, unless a test is about it
let clock = 0;
const realNow = Date.now;
Date.now = () => realNow() + clock;

const press = async (it, name, answer, after = 1000) => {
    clock += after;
    row(it, name).querySelector(`[data-wish-answer^="${answer}:"]`).click();
    await tick();
};

export default function (test) {
    test('what a yes does is said by where the person is now', async () => {
        const state = smallState();
        const people = [...state.people, person('p-out', 'Out Side'), person('p-wait', 'Wai Ting', { registration: { status: 'paid', rounds: [{ round: ROUND_TEAMS, status: 'waitlisted' }] } }), person('p-tray', 'Tray One'), person('p-two', 'Twin Name'), person('p-two2', 'twin  name'), person('p-acc', 'Other Name', { player: profile('pl-acc') }), person('p-gone', 'Gone One', { removedAt: '2026-10-01T10:00:00+00:00', player: profile('pl-gone') })];
        const places = [...state.places, place('e-tray', 'p-tray', ROUND_TEAMS), place('e-acc', 'p-acc', ROUND_TEAMS, 't-flat')];
        const said = {
            'Nobody Yet': 'wish_new',
            'Out Side': 'wish_not_in_round',
            'Wai Ting': 'wish_waits',
            'Tray One': 'wish_tray_team',
            'Uma Four': 'wish_moves',
            'Twin Name': 'wish_choose',
            'Tia One': 'wish_in_already',
        };
        const wishes = [
            ...Object.keys(said).map((name) => wish(name)),
            // An account says who it is, whatever the row is called
            wish('With Account', { playerId: 'pl-acc' }),
            wish('Gone Account', { playerId: 'pl-gone' }),
            // Somebody of that name without an account: the organiser says whether it is them
            wish('Out Side', { id: 'w-Out Account', playerId: 'pl-new' }),
        ];

        for (const viewName of ['team', 'cards']) {
            const it = await mounted(viewName, wishes, { people, places });

            for (const [name, words] of [...Object.entries(said), ['With Account', 'wish_moves'], ['Gone Account', 'wish_removed'], ['Out Account', 'wish_choose']]) {
                assert.match(row(it, name).querySelector('.sheet-wish-does').textContent, new RegExp(`^${words}`), `${viewName}: ${name}`);
            }
        }
    });

    test('a yes to somebody new: on the list, linked, in the team, answered - one group; its undo asks again', async () => {
        for (const viewName of ['team', 'cards']) {
            const it = await mounted(viewName, [wish('Alex Rowe', { playerId: 'pl-alex' })]);
            await press(it, 'Alex Rowe', 'yes');
            assert.equal(it.log.acted[0].groups.length, 1);
            const id = it.changes()[0].id;
            assert.deepEqual(it.changes().map(({ _player, ...change }) => change), [
                { op: 'newParticipant', id, name: 'Alex Rowe', country: null, externalId: null },
                { op: 'player', participant: id, from: null, to: 'pl-alex' },
                { op: 'place', participant: id, round: ROUND_TEAMS, from: 'out', to: 'team:t-edge' },
                { op: 'teamWish', wish: 'w-Alex Rowe', participant: id, from: 'waiting', to: 'added' },
            ]);
            assert.equal(row(it, 'Alex Rowe'), null);

            it.model.applyLocalMany(it.log.acted[0].inverse);
            assert.notEqual(row(it, 'Alex Rowe'), null, 'asked for as before');
        }
    });

    test('a yes to somebody who is on the list takes them from where they are', async () => {
        const state = smallState();
        const it = await mounted('team', [wish('Uma Four', { places: 5 }), wish('Gone One', { playerId: 'pl-gone', places: 5 })], {
            people: [...state.people, person('p-gone', 'Gone One', { removedAt: '2026-10-01T10:00:00+00:00', player: profile('pl-gone') })],
        });
        await press(it, 'Uma Four', 'yes');
        await press(it, 'Gone One', 'yes');
        assert.deepEqual(it.changes().map(({ op, participant, from, to }) => [op, participant, from, to]), [
            ['place', 'p-t4', 'team:t-flat', 'team:t-edge'],
            ['teamWish', 'p-t4', 'waiting', 'added'],
            ['restore', 'p-gone', undefined, undefined],
            ['place', 'p-gone', 'out', 'team:t-edge'],
            ['teamWish', 'p-gone', 'waiting', 'added'],
        ]);
    });

    test('of several with the name the organiser chooses; one typed twice in the same team is answered once', async () => {
        const state = smallState();
        const it = await mounted('team', [wish('Twin Name'), wish('twin name', { askedById: 'p-t2' }), wish('Twin Name', { id: 'w-elsewhere', teamId: 't-flat', askedById: 'p-t4', places: 5 })], { people: [...state.people, person('p-two', 'Twin Name'), person('p-two2', 'Twin Name')] });
        await press(it, 'Twin Name', 'yes');
        const items = [...it.root.querySelectorAll('.sheet-round-dialog-item')];
        assert.equal(items.length, 3);
        items[1].click();
        await tick();
        assert.deepEqual(it.changes().map((change) => [change.op, change.participant]), [['place', 'p-two2'], ['teamWish', 'p-two2']]);
        assert.equal(row(it, 'twin name'), null);
        assert.notEqual(row(it, 'elsewhere'), null, 'another team asked for itself');
    });

    test('a double press answers one person: the next row takes no answer for half a second, and the focus is on it, not on a button', async () => {
        for (const viewName of ['team', 'cards']) {
            const it = await mounted(viewName, [wish('Alex Rowe', { places: 6 }), wish('Kim Novak', { places: 6 }), wish('Sam Hill', { places: 6 })]);
            const added = () => it.changes().filter((change) => change.op === 'teamWish').map((change) => change.wish);
            await press(it, 'Kim Novak', 'yes');
            assert.equal(document.activeElement, row(it, 'Sam Hill'), `${viewName}: the row in its place`);
            // The browser moves the focus when the button goes down, unless that is stopped
            const down = () => row(it, 'Sam Hill').querySelector('button').dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }));
            assert.equal(down(), false, `${viewName}: the focus stays on the row`);
            await press(it, 'Sam Hill', 'yes', 0);
            await press(it, 'Alex Rowe', 'no', 300);
            assert.deepEqual(added(), ['w-Kim Novak']);
            assert.equal(it.log.announced.length, 1);
            assert.match(it.log.announced[0], /^wish_added .*Kim Novak/);

            clock += 300;
            assert.equal(down(), true, `${viewName}: half a second later it is a press as any other`);
            await press(it, 'Sam Hill', 'yes', 0);
            assert.deepEqual(added(), ['w-Kim Novak', 'w-Sam Hill']);
            assert.equal(document.activeElement, row(it, 'Alex Rowe'), `${viewName}: the last one went`);
            await press(it, 'Alex Rowe', 'yes');
            assert.notEqual(document.activeElement, document.body, `${viewName}: nobody left, the focus is not lost`);
        }
    });

    test('a no asks first, sends the answer alone and is never undone', async () => {
        const it = await mounted('team', [wish('Alex Rowe')]);
        const asked = [];
        window.confirm = (words) => asked.push(words) > 1;
        await press(it, 'Alex Rowe', 'no');
        assert.deepEqual(it.changes(), []);
        await press(it, 'Alex Rowe', 'no');
        assert.match(asked[0], /wish_no_question/);
        assert.deepEqual(it.changes(), [{ op: 'teamWish', wish: 'w-Alex Rowe', participant: null, from: 'waiting', to: 'declined' }]);
        assert.equal(it.log.acted[0].irreversible, true);
        assert.deepEqual(it.log.acted[0].inverse, []);
        assert.equal(row(it, 'Alex Rowe'), null);
        assert.equal(it.view.wishes.hidden, true);
    });

    test('nobody waits in a full team, in a team brought back, for whoever left, in another round', async () => {
        const it = await mounted('team', [wish('Alex Rowe', { places: 3 }), wish('Elsewhere', { roundId: ROUND_PAIRS, teamId: 't-corners', askedById: 'p-kim', places: 3 }), wish('No Asker', { askedById: 'p-jo' }), wish('Kept')]);
        assert.deepEqual(it.model.wishesOf(ROUND_TEAMS).map((entry) => entry.name), ['Kept']);
        it.model.applyLocalMany([{ id: 'g1', changes: [{ op: 'deleteTeam', team: 't-edge' }] }, { id: 'g2', changes: [{ op: 'newTeam', id: 't-edge', round: ROUND_TEAMS, name: 'Edge' }, { op: 'place', participant: 'p-t1', round: ROUND_TEAMS, from: 'in', to: 'team:t-edge' }] }]);
        assert.deepEqual(it.model.wishesOf(ROUND_TEAMS), []);
    });
}
