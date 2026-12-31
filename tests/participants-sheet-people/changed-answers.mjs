// "Changed since you last looked" (assets/participants_sheet/changed_answers.js): the button of the People tab, the window with what the
// answers say now, and that opening it is the look which never empties the list.
import assert from 'node:assert/strict';
import { changedAnswers, setStart } from '../../assets/participants_sheet/changed_answers.js';
import { smallState } from '../participants-sheet-core/fixture.mjs';
import { setup } from './view.mjs';

const AT = '2026-10-14T09:30:00+00:00';
const line = (personId, questionId = 'q1') => ({ personId, questionId, at: AT });

function changed(list, overrides = {}) {
    const state = smallState();
    state.competition = { ...state.competition, questions: [{ id: 'q1', label: 'T-shirt <size>' }] };
    state.people = state.people.map((row) => ({ ...row, answers: { q1: row.id === 'p-kim' ? { state: 'answered', text: 'M <b>' } : { state: 'not_answered' } } }));

    return { ...state, changedAnswers: { hasStart: true, list }, ...overrides };
}

/** Every request the page sends, answered with this list */
function server(list, ok = true) {
    const sent = [];
    globalThis.fetch = async (url, options = {}) => {
        sent.push([url, options.method ?? 'GET']);

        return new Response(JSON.stringify(ok ? { changedAnswers: { hasStart: true, list } } : { error: 'x' }), { status: ok ? 200 : 500, headers: { 'Content-Type': 'application/json' } });
    };

    return sent;
}

const settled = () => new Promise((resolve) => setTimeout(resolve, 5));

export default function (test) {
    test('only people and questions that are there, the newest first as the server sent them', async () => {
        const { model } = await setup({ state: changed([line('p-pat'), line('p-kim'), line('p-gone'), line('p-jo', 'q-gone')]) });
        assert.deepEqual(changedAnswers(model).map(({ person }) => person.id), ['p-pat', 'p-kim']);
    });

    for (const phone of [false, true]) {
        test(`the button opens the window: who, which question, what it says now, when${phone ? ' - on a phone' : ''}`, async () => {
            const { context, model } = await setup({ state: changed([line('p-pat'), line('p-kim')]), phone });
            context.urls = { ...context.urls, changedAnswers: '/changed-answers' };
            const button = () => document.querySelector('[data-changed-answers]');
            assert.match(button().textContent, /changed_count/);

            const sent = server([line('p-pat'), line('p-kim')]);
            button().click();
            const dialog = document.querySelector('.sheet-changed-dialog');
            const lines = () => [...dialog.querySelectorAll('li')].map((row) => row.textContent.replace(/\s+/g, ' ').trim());
            assert.equal(lines().length, 2);
            assert.match(lines()[1], /^Kim Example .*T-shirt <size>: M <b>$/);
            assert.match(lines()[0], /changed_taken_back$/, 'Taken back: they had answered');
            assert.equal(dialog.querySelector('time').getAttribute('datetime'), AT);

            await settled();
            assert.deepEqual(sent, [['/changed-answers', 'POST']]);
            assert.equal(lines().length, 2, 'Looking empties nothing');
            assert.equal(changedAnswers(model).length, 2);

            // The line leads to the person
            const opened = [];
            context.openPersonEditor = (id, { field }) => opened.push([id, field]);
            dialog.querySelector('[data-changed-person="p-kim"]').click();
            assert.deepEqual(opened, [['p-kim', 'question:q1']], 'At the question that changed');
            assert.equal(document.querySelector('.sheet-changed-dialog'), null);
        });
    }

    test('nothing changed, or an event without questions: no button', async () => {
        for (const state of [changed([]), smallState()]) {
            await setup({ state });
            assert.equal(document.querySelector('[data-changed-answers]'), null);
        }
    });

    test('a look that did not reach the server leaves the list as it is', async () => {
        const { context, model } = await setup({ state: changed([line('p-kim')]) });
        context.urls = { ...context.urls, changedAnswers: '/changed-answers' };
        server([], false);
        document.querySelector('[data-changed-answers]').click();
        await settled();
        assert.equal(document.querySelectorAll('.sheet-changed-dialog li').length, 1);
        assert.equal(changedAnswers(model).length, 1);
    });

    test('somebody who never looked: the sheet sets their start, once, and only then', async () => {
        const urls = { changedAnswers: '/changed-answers' };
        const model = { changedAnswers: { hasStart: false, list: [] } };
        const sent = server([]);
        await setStart({ model, urls });
        await setStart({ model, urls });
        await setStart({ model: { changedAnswers: null }, urls });
        assert.deepEqual(sent, [['/changed-answers', 'POST']]);
    });
}
